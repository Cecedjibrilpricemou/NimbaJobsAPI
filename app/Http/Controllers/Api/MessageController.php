<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\EmailSimple;
use App\Models\Message;
use App\Models\MessageReponse;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Messagerie de contact : formulaire de l'accueil, boîte de l'équipe
 * (statuts, réponses envoyées par email) et conversation du visiteur par
 * un lien sécurisé valable 30 jours, sans compte.
 */
class MessageController extends Controller
{
    /** Au plus une alerte email à l'équipe toutes les 10 minutes */
    private const ALERTE_SECONDES = 600;

    /* ------------------------------ Public ------------------------------ */

    public function store(Request $request)
    {
        // Piège anti-robots : champ invisible pour un humain. On répond comme si tout allait bien.
        if (filled($request->input('site_web'))) {
            return response()->json(['success' => true, 'message' => 'Message reçu avec succès.'], 201);
        }

        $validated = $request->validate([
            'nom' => 'required|string|max:100',
            'email' => 'required|email|max:150',
            'profil' => ['nullable', Rule::in(Message::PROFILS)],
            'sujet' => 'required|string|max:150',
            'message' => 'required|string|max:2000',
        ]);

        $user = $this->utilisateurConnecte();
        $dejaEcrit = Message::where('email', $validated['email'])->where('created_at', '>', now()->subHour())->exists();

        $message = Message::create([...$validated, 'user_id' => $user?->id, 'statut' => Message::NOUVEAU, 'derniere_activite_le' => now()]);

        // Accusé de réception (un seul par heure pour une même adresse : le formulaire ne sert pas à envoyer des emails en masse)
        if (!$dejaEcrit) {
            $this->envoyer($message->email, new EmailSimple(
                'Nous avons bien reçu votre message', "Bonjour {$message->nom}", 'Message bien reçu',
                ["Merci de nous avoir écrit. Notre équipe lit chaque message et vous répondra par email.", "Votre sujet : « {$message->sujet} »."],
                $this->plateforme(), 'Contact',
            ));
        }
        $this->alerterEquipe('Nouveau message de contact', "{$message->nom} a écrit : « {$message->sujet} ».");

        return response()->json(['success' => true, 'message' => 'Message reçu avec succès.'], 201);
    }

    /** Conversation vue par le visiteur (lien reçu par email) */
    public function conversation(string $jeton)
    {
        $message = $this->parJeton($jeton);
        if (!$message) return $this->lienInvalide();

        return response()->json($this->pourVisiteur($message));
    }

    public function repondreVisiteur(Request $request, string $jeton)
    {
        $message = $this->parJeton($jeton);
        if (!$message) return $this->lienInvalide();

        $donnees = $request->validate(['contenu' => 'required|string|max:2000'], ['contenu.required' => 'Écrivez votre réponse.']);

        $message->reponses()->create(['auteur' => MessageReponse::VISITEUR, 'contenu' => $donnees['contenu']]);
        $message->update(['statut' => Message::NOUVEAU, 'lu_le' => null, 'derniere_activite_le' => now()]);
        $this->alerterEquipe('Nouvelle réponse à un message de contact', "{$message->nom} a répondu à « {$message->sujet} ».");

        return response()->json(['message' => 'Réponse envoyée.', ...$this->pourVisiteur($message->fresh())], 201);
    }

    /* ------------------------------ Équipe ------------------------------ */

    public function index(Request $request)
    {
        $filtres = $request->validate([
            'statut' => ['nullable', Rule::in([...Message::STATUTS, 'actifs', 'tous'])],
            'q' => 'nullable|string|max:100',
        ]);
        $statut = $filtres['statut'] ?? 'actifs';

        $requete = Message::query()->withCount('reponses');
        if ($statut === 'actifs') {
            $requete->where('statut', '!=', Message::ARCHIVE);
        } elseif ($statut !== 'tous') {
            $requete->where('statut', $statut);
        }
        if ($q = trim($filtres['q'] ?? '')) {
            $motif = '%' . addcslashes(mb_strtolower($q), '%_\\') . '%';
            $requete->where(fn ($w) => $w->whereRaw('LOWER(nom) LIKE ?', [$motif])->orWhereRaw('LOWER(email) LIKE ?', [$motif])
                ->orWhereRaw('LOWER(sujet) LIKE ?', [$motif])->orWhereRaw('LOWER(message) LIKE ?', [$motif]));
        }

        $page = $requete->orderByRaw('COALESCE(derniere_activite_le, created_at) DESC')->orderByDesc('id')->paginate(20);
        $compteurs = Message::selectRaw('statut, COUNT(*) as n')->groupBy('statut')->pluck('n', 'statut');

        return response()->json([
            'data' => $page->items(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'compteurs' => collect(Message::STATUTS)->mapWithKeys(fn ($s) => [$s => (int) ($compteurs[$s] ?? 0)]),
        ]);
    }

    /** Nombre de messages à lire (pastille du menu) */
    public function nonLus()
    {
        return response()->json(['non_lus' => Message::where('statut', Message::NOUVEAU)->count()]);
    }

    public function show(int $id)
    {
        $message = Message::findOrFail($id);
        if ($message->statut === Message::NOUVEAU) {
            $message->update(['statut' => Message::LU, 'lu_le' => now()]);
        }

        return response()->json($this->pourEquipe($message));
    }

    public function repondre(Request $request, int $id)
    {
        $message = Message::findOrFail($id);
        $donnees = $request->validate(['contenu' => 'required|string|max:5000'], ['contenu.required' => 'Écrivez votre réponse.']);

        // Nouveau lien à chaque réponse : seul le dernier email reçu reste valable
        $jeton = Str::random(40);
        $message->reponses()->create(['auteur' => MessageReponse::EQUIPE, 'admin_id' => Auth::id(), 'contenu' => $donnees['contenu']]);
        $message->update([
            'statut' => Message::REPONDU, 'lu_le' => $message->lu_le ?? now(), 'derniere_activite_le' => now(),
            'jeton_hash' => hash('sha256', $jeton), 'jeton_expire_le' => now()->addDays(Message::JOURS_LIEN),
        ]);

        $envoye = $this->envoyer($message->email, new EmailSimple(
            "Réponse à votre message : {$message->sujet}", "Bonjour {$message->nom}", 'Notre équipe vous a répondu',
            ['Voici notre réponse à votre message.', 'Pour nous répondre, utilisez le bouton ci-dessous (le lien est valable ' . Message::JOURS_LIEN . ' jours). Merci de ne pas répondre directement à cet email.'],
            $this->plateforme(), 'Contact', 'Voir et répondre', config('app.front_url') . '/contact/' . $jeton, $donnees['contenu'],
        ));

        return response()->json([
            'message' => $envoye ? 'Réponse envoyée par email.' : "Réponse enregistrée, mais l'email n'a pas pu partir. Réessayez plus tard.",
            'email_envoye' => $envoye,
            ...$this->pourEquipe($message->fresh()),
        ], 201);
    }

    public function changerStatut(Request $request, int $id)
    {
        $message = Message::findOrFail($id);
        $donnees = $request->validate(['statut' => ['required', Rule::in(Message::STATUTS)]]);
        $message->update(['statut' => $donnees['statut'], 'lu_le' => $donnees['statut'] === Message::NOUVEAU ? null : ($message->lu_le ?? now())]);

        return response()->json(['message' => 'Statut mis à jour.', ...$this->pourEquipe($message->fresh())]);
    }

    /** Suppression définitive (la boîte propose d'abord d'archiver) */
    public function destroy(int $id)
    {
        Message::findOrFail($id)->delete();

        return response()->json(['message' => 'Message supprimé définitivement.']);
    }

    /* ------------------------------ Outils ------------------------------ */

    private function pourEquipe(Message $message): array
    {
        $message->load('reponses.admin:id,email');
        return [
            'data' => [
                ...$message->toArray(),
                'lien_actif' => $message->jeton_expire_le?->isFuture() ?? false,
                'reponses' => $message->reponses->map(fn (MessageReponse $r) => [
                    'id' => $r->id, 'auteur' => $r->auteur, 'contenu' => $r->contenu, 'created_at' => $r->created_at,
                    'par' => $r->auteur === MessageReponse::EQUIPE ? ($r->admin?->email ?? 'Équipe') : $message->nom,
                ])->values(),
            ],
        ];
    }

    /** Ce que voit le visiteur : jamais l'identité des membres de l'équipe */
    private function pourVisiteur(Message $message): array
    {
        return [
            'nom' => $message->nom,
            'sujet' => $message->sujet,
            'message' => $message->message,
            'created_at' => $message->created_at,
            'expire_le' => $message->jeton_expire_le,
            'reponses' => $message->reponses()->get(['auteur', 'contenu', 'created_at']),
        ];
    }

    private function parJeton(string $jeton): ?Message
    {
        $message = Message::where('jeton_hash', hash('sha256', $jeton))->first();
        return $message && $message->jeton_expire_le?->isFuture() ? $message : null;
    }

    private function lienInvalide()
    {
        return response()->json(['message' => "Ce lien n'est plus valable. Écrivez-nous depuis le formulaire de contact de l'accueil."], 404);
    }

    private function utilisateurConnecte(): ?User
    {
        try {
            return $this->estBearer() ? Auth::guard('api')->user() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function estBearer(): bool
    {
        return str_starts_with((string) request()->header('Authorization'), 'Bearer ');
    }

    private function alerterEquipe(string $objet, string $ligne): void
    {
        if (!Cache::add('contact:alerte-equipe', 1, self::ALERTE_SECONDES)) return;

        $contact = ParametresSite::tous()['email_contact'] ?? null;
        $destinataires = $contact ? [$contact] : User::where('role', 'admin')->pluck('email')->filter()->all();
        if (!$destinataires) return;

        $this->envoyer($destinataires, new EmailSimple(
            $objet, 'Bonjour', $objet, [$ligne, 'Pendant 10 minutes, les autres messages arrivent sans nouvelle alerte.'],
            $this->plateforme(), 'Contact', 'Ouvrir les messages', config('app.front_url') . '/admin/message',
        ));
    }

    private function envoyer(string|array $destinataires, EmailSimple $email): bool
    {
        try {
            Mail::to($destinataires)->send($email);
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
