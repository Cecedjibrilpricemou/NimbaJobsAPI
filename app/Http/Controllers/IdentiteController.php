<?php

namespace App\Http\Controllers;

use App\Mail\EmailSimple;
use App\Models\Profile;
use App\Models\User;
use App\Models\VerificationIdentite;
use App\Support\ParametresSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Lot A3.1 : vérification d'identité d'un particulier, une seule fois,
 * avant son premier petit boulot.
 *  - le candidat envoie sa pièce (recto obligatoire, verso facultatif) et son téléphone ;
 *  - l'admin ouvre la pièce, puis valide ou refuse (motif obligatoire) ;
 *  - après un refus, la personne peut renvoyer une pièce.
 * Les fichiers ne sont lisibles que par l'admin.
 */
class IdentiteController extends Controller
{
    private const REGLE_FICHIER = ['file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'];
    private const MESSAGES = [
        'type_piece.required' => 'Choisissez le type de pièce.',
        'type_piece.in' => 'Type de pièce inconnu.',
        'recto.required' => 'Ajoutez la photo ou le scan du recto de votre pièce.',
        'recto.mimes' => 'Formats acceptés : PDF, JPG ou PNG.',
        'verso.mimes' => 'Formats acceptés : PDF, JPG ou PNG.',
        'recto.max' => 'Le fichier ne doit pas dépasser 5 Mo.',
        'verso.max' => 'Le fichier ne doit pas dépasser 5 Mo.',
        'telephone.required' => 'Indiquez votre numéro de téléphone : il sera partagé seulement avec les personnes retenues.',
        'telephone.regex' => 'Numéro de téléphone invalide (chiffres, espaces et + seulement).',
    ];

    /** GET identite : où en est ma vérification ? */
    public function etat()
    {
        $user = Auth::user();
        $verification = VerificationIdentite::where('user_id', $user->id)->first();
        return response()->json([
            'verification' => $verification?->only(['statut', 'type_piece', 'motif', 'soumis_le', 'decide_le']),
            'telephone_requis' => !$this->telephone($user),
            'types' => VerificationIdentite::TYPES,
        ]);
    }

    /** POST identite (multipart) : envoyer sa pièce, ou la renvoyer après un refus */
    public function envoyer(Request $request)
    {
        $user = Auth::user();
        $verification = VerificationIdentite::where('user_id', $user->id)->first();
        if ($verification?->statut === VerificationIdentite::EN_ATTENTE) {
            return response()->json(['message' => 'Votre pièce est déjà en cours de vérification.'], 409);
        }
        if ($verification?->statut === VerificationIdentite::VERIFIEE) {
            return response()->json(['message' => 'Votre identité est déjà vérifiée.'], 409);
        }
        $profil = Profile::where('user_id', $user->id)->first();
        if (!$profil) {
            return response()->json(['message' => "Complétez d'abord votre profil (nom et prénom)."], 422);
        }

        $donnees = $request->validate([
            'type_piece' => ['required', Rule::in(array_keys(VerificationIdentite::TYPES))],
            'recto' => ['required', ...self::REGLE_FICHIER],
            'verso' => ['nullable', ...self::REGLE_FICHIER],
            'telephone' => [$this->telephone($user) ? 'nullable' : 'required', 'string', 'regex:/^\+?[0-9 ]{8,20}$/'],
        ], self::MESSAGES);

        $ancien = $verification ? array_filter([$verification->recto, $verification->verso]) : [];
        $dossier = "identites/{$user->id}";
        $champs = [
            'type_piece' => $donnees['type_piece'],
            'recto' => \App\Support\Fichiers::enregistrer($request->file('recto'), $dossier, VerificationIdentite::DISQUE),
            'verso' => $request->hasFile('verso') ? \App\Support\Fichiers::enregistrer($request->file('verso'), $dossier, VerificationIdentite::DISQUE) : null,
            'statut' => VerificationIdentite::EN_ATTENTE, 'motif' => null, 'decide_par' => null, 'decide_le' => null,
            'soumis_le' => now(),
        ];
        $verification = VerificationIdentite::updateOrCreate(['user_id' => $user->id], $champs);
        if ($ancien) {
            Storage::disk(VerificationIdentite::DISQUE)->delete($ancien);
        }
        if (!empty($donnees['telephone'])) {
            $profil->update(['telephone' => trim($donnees['telephone'])]);
        }

        $this->prevenirAdmins($user);

        return response()->json([
            'message' => "Pièce envoyée. Notre équipe la vérifie et vous prévient par email.",
            'verification' => $verification->only(['statut', 'type_piece', 'motif', 'soumis_le', 'decide_le']),
        ], 201);
    }

    /* ------------------------------ Admin ------------------------------ */

    /** GET admin/identites?statut=en_attente */
    public function liste(Request $request)
    {
        $statut = $request->query('statut');
        $liste = VerificationIdentite::with(['user:id,email', 'user.profile:id,user_id,prenom,nom,telephone,ville,pays'])
            ->when(in_array($statut, [VerificationIdentite::EN_ATTENTE, VerificationIdentite::VERIFIEE, VerificationIdentite::REFUSEE], true),
                fn ($q) => $q->where('statut', $statut))
            ->orderByRaw("CASE WHEN statut = 'en_attente' THEN 0 ELSE 1 END")
            ->orderByDesc('soumis_le')
            ->limit(200)->get();

        return response()->json(['identites' => $liste->map(fn (VerificationIdentite $v) => [
            'id' => $v->id,
            'statut' => $v->statut,
            'type_piece' => $v->type_piece,
            'type_libelle' => VerificationIdentite::TYPES[$v->type_piece] ?? $v->type_piece,
            'a_recto' => $v->a_recto,
            'a_verso' => $v->a_verso,
            'motif' => $v->motif,
            'soumis_le' => $v->soumis_le,
            'decide_le' => $v->decide_le,
            'personne' => [
                'email' => $v->user?->email,
                'prenom' => $v->user?->profile?->prenom,
                'nom' => $v->user?->profile?->nom,
                'telephone' => $v->user?->profile?->telephone,
                'ville' => $v->user?->profile?->ville,
                'pays' => $v->user?->profile?->pays,
            ],
        ])]);
    }

    /** GET admin/identites/{id}/{face} : ouvrir le recto ou le verso */
    public function piece($id, string $face)
    {
        $v = VerificationIdentite::find($id);
        $chemin = $v?->{$face};
        if (!$chemin || !Storage::disk(VerificationIdentite::DISQUE)->exists($chemin)) {
            return response()->json(['message' => 'Pièce introuvable.'], 404);
        }
        $mime = Storage::disk(VerificationIdentite::DISQUE)->mimeType($chemin) ?: 'application/octet-stream';
        return Storage::disk(VerificationIdentite::DISQUE)->response($chemin, "identite-{$v->id}-{$face}", [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'",
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }

    public function valider($id)
    {
        $v = VerificationIdentite::with('user.profile')->find($id);
        if (!$v) return response()->json(['message' => 'Vérification introuvable.'], 404);
        if ($v->statut !== VerificationIdentite::EN_ATTENTE) {
            return response()->json(['message' => "Cette pièce n'est pas en attente de vérification."], 422);
        }
        $v->update(['statut' => VerificationIdentite::VERIFIEE, 'decide_par' => Auth::id(), 'decide_le' => now(), 'motif' => null]);

        $envoye = $this->prevenir($v->user, 'Votre identité est vérifiée', 'Votre identité est vérifiée', [
            'Notre équipe a vérifié votre pièce d\'identité.',
            'Vous pouvez maintenant publier des petits boulots depuis votre espace candidat.',
        ], 'Mes petits boulots', config('app.front_url') . '/dashboardetudiant/petits-boulots');

        return response()->json([
            'message' => $envoye ? 'Identité validée. La personne en est informée par email.' : "Identité validée, mais l'email n'a pas pu être envoyé (voir le journal).",
            'email_envoye' => $envoye,
        ]);
    }

    public function refuser(Request $request, $id)
    {
        $v = VerificationIdentite::with('user.profile')->find($id);
        if (!$v) return response()->json(['message' => 'Vérification introuvable.'], 404);
        $donnees = $request->validate(['motif' => 'required|string|min:10|max:1000'], [
            'motif.required' => 'Indiquez le motif du refus : il sera envoyé à la personne.',
            'motif.min' => 'Le motif doit faire au moins 10 caractères.',
        ]);
        if ($v->statut !== VerificationIdentite::EN_ATTENTE) {
            return response()->json(['message' => "Cette pièce n'est pas en attente de vérification."], 422);
        }
        $motif = trim($donnees['motif']);
        $v->update(['statut' => VerificationIdentite::REFUSEE, 'decide_par' => Auth::id(), 'decide_le' => now(), 'motif' => $motif]);

        $envoye = $this->prevenir($v->user, "Votre pièce d'identité n'a pas été acceptée", "Votre pièce d'identité n'a pas été acceptée", [
            "Notre équipe n'a pas pu vérifier votre pièce d'identité.",
            "Motif : {$motif}",
            'Vous pouvez envoyer une nouvelle pièce depuis votre espace candidat.',
        ], 'Envoyer une nouvelle pièce', config('app.front_url') . '/dashboardetudiant/petits-boulots');

        return response()->json([
            'message' => $envoye ? 'Pièce refusée. La personne en est informée par email.' : "Pièce refusée, mais l'email n'a pas pu être envoyé (voir le journal).",
            'email_envoye' => $envoye,
        ]);
    }

    /* ------------------------------ Outils ------------------------------ */

    private function telephone(User $user): ?string
    {
        return Profile::where('user_id', $user->id)->value('telephone') ?: null;
    }

    private function prevenirAdmins(User $user): void
    {
        $admins = User::where('role', 'admin')->pluck('email')->filter()->all();
        if (!$admins) return;
        try {
            Mail::to($admins)->send(new EmailSimple(
                "Pièce d'identité à vérifier",
                'Bonjour',
                "Une pièce d'identité est à vérifier",
                ['Une personne veut publier des petits boulots et a envoyé sa pièce d\'identité.', 'Ouvrez la pièce dans le back-office pour la valider ou la refuser.'],
                $this->plateforme(), 'Sécurité', 'Vérifier la pièce', config('app.front_url') . '/admin/identites',
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function prevenir(?User $user, string $objet, string $titre, array $lignes, string $bouton, string $lien): bool
    {
        if (!$user?->email) return false;
        $prenom = $user->profile?->prenom;
        try {
            Mail::to($user->email)->send(new EmailSimple($objet, $prenom ? "Bonjour {$prenom}" : 'Bonjour', $titre, $lignes,
                $this->plateforme(), 'Petits boulots', $bouton, $lien));
            return true;
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }

    private function plateforme(): string
    {
        return ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
    }
}
