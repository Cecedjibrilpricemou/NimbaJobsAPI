<?php

namespace App\Http\Controllers;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Offre;
use App\Models\Profile;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lot A3.3 — répondre à un petit boulot.
 *
 *   envoyée -> vue -> retenue -> terminée
 *                  \-> refusée     \-> annulée (par la personne qui publie, ou désistement du candidat)
 *
 * - Pour répondre : un court message (20 à 500 caractères), le CV est facultatif,
 *   et un numéro de téléphone dans le profil (demandé s'il manque).
 * - Pas d'entretien obligatoire : la personne qui publie retient directement,
 *   dans la limite du nombre de personnes recherchées.
 * - Les numéros de téléphone ne sont partagés qu'entre la personne qui publie et
 *   les personnes retenues (jamais avant, plus après une annulation).
 * - Annuler une personne retenue ou se désister demande un motif, envoyé par email.
 */
class ReponsePetitBoulotController extends Controller
{
    public const MESSAGE_MIN = 20;
    public const MESSAGE_MAX = 500;
    private const DISQUE = 'local';

    /** Statuts où les numéros sont partagés */
    private const PARTAGE = [Candidature::STATUS_RETENUE, Candidature::STATUS_TERMINEE];

    // ------------------------------------------------------------------
    // Candidat
    // ------------------------------------------------------------------

    /** POST petits-boulots/{id}/postuler */
    public function postuler(Request $request, string $id)
    {
        $user = $request->user();
        $offre = Offre::with(['entreprise.user:id,email', 'auteur:id,email,bloque_le', 'auteur.profile:id,user_id,prenom,nom,ville'])
            ->where('type', Offre::TYPE_PETIT_BOULOT)->find($id);

        if (!$offre || !$offre->estVisible()) {
            return response()->json(['message' => "Ce petit boulot n'existe pas ou n'est plus disponible."], 404);
        }
        if ((int) $offre->user_id === (int) $user->id) {
            return response()->json(['message' => 'Vous ne pouvez pas répondre à votre propre petit boulot.'], 422);
        }

        $profil = Profile::where('user_id', $user->id)->first();
        if (!$profil) {
            return response()->json(['message' => "Complétez d'abord votre profil (prénom et nom) pour pouvoir répondre."], 422);
        }

        $donnees = $request->validate([
            'message' => 'required|string|min:' . self::MESSAGE_MIN . '|max:' . self::MESSAGE_MAX,
            'cv' => ['sometimes', 'file', 'mimes:pdf', 'max:2048'],
            'cv_profil' => 'sometimes|boolean',
            'telephone' => [$profil->telephone ? 'nullable' : 'required', 'string', 'regex:/^\+?[0-9 ]{8,20}$/'],
        ], [
            'message.required' => 'Écrivez un court message : présentez-vous et dites pourquoi vous pouvez aider.',
            'message.min' => 'Le message doit faire au moins ' . self::MESSAGE_MIN . ' caractères.',
            'message.max' => 'Le message doit faire au plus ' . self::MESSAGE_MAX . ' caractères.',
            'cv.file' => 'Le CV doit être un fichier PDF.',
            'cv.mimes' => 'Le CV doit être un fichier PDF.',
            'cv.max' => 'Le CV ne doit pas dépasser 2 Mo.',
            'telephone.required' => 'Indiquez votre numéro de téléphone : il sera partagé seulement si vous êtes retenu ou retenue.',
            'telephone.regex' => 'Numéro de téléphone invalide (chiffres, espaces et + seulement).',
        ]);

        if (Candidature::where('user_id', $user->id)->where('offre_id', $offre->id)->exists()) {
            return response()->json(['message' => 'Vous avez déjà répondu à ce petit boulot.'], 409);
        }

        // CV facultatif : fichier envoyé, ou copie du CV du profil si demandé
        $cv = null;
        if ($request->hasFile('cv')) {
            $cv = \App\Support\Fichiers::enregistrer($request->file('cv'), 'cvs', self::DISQUE);
        } elseif ($request->boolean('cv_profil') && $profil->cv && Storage::disk(self::DISQUE)->exists($profil->cv)) {
            $cv = 'cvs/' . Str::random(40) . '.pdf';
            \App\Support\Fichiers::copier($profil->cv, $cv, self::DISQUE);
        }

        try {
            $candidature = Candidature::create([
                'user_id' => $user->id,
                'offre_id' => $offre->id,
                'lettre_motivation' => trim($donnees['message']),
                'cv' => $cv,
                'status' => Candidature::STATUS_EN_ATTENTE,
            ]);
        } catch (UniqueConstraintViolationException) {
            if ($cv) Storage::disk(self::DISQUE)->delete($cv);
            return response()->json(['message' => 'Vous avez déjà répondu à ce petit boulot.'], 409);
        }

        if (!empty($donnees['telephone'])) {
            $profil->update(['telephone' => trim($donnees['telephone'])]);
        }

        $nom = Offre::nomCourt($profil->prenom, $profil->nom);
        $this->emailPublieur($offre, "Nouvelle réponse à votre petit boulot « {$offre->titre} »",
            'Quelqu\'un propose son aide', [
                "{$nom} a répondu à votre petit boulot « {$offre->titre} ».",
                'Message : ' . trim($donnees['message']),
                'Ouvrez la mission pour lire les réponses et retenir les personnes de votre choix. Les numéros de téléphone sont partagés seulement après « Retenir ».',
            ]);
        $this->email($user->email, $profil->prenom, "Réponse envoyée : {$offre->titre}", 'Votre réponse est bien envoyée', [
            "Votre réponse au petit boulot « {$offre->titre} » ({$offre->nomRecruteur()}) a bien été transmise.",
            'Vous recevrez un email si vous êtes retenu ou retenue. Votre numéro ne sera partagé qu\'à ce moment-là.',
        ], 'Suivre mes candidatures', '/dashboardetudiant/candidature',
            'Rappel : on ne paie jamais pour répondre à un petit boulot. Si quelqu\'un vous demande de l\'argent, signalez l\'annonce.');

        return response()->json([
            'message' => 'Votre réponse est envoyée. Vous serez prévenu ou prévenue par email.',
            'candidature' => $candidature,
        ], 201);
    }

    /** PUT petits-boulots/candidatures/{id}/desister : le candidat retenu se retire, avec un motif */
    public function desister(Request $request, string $id)
    {
        $user = $request->user();
        $candidature = Candidature::with('offre')->where('user_id', $user->id)->find($id);
        if (!$candidature || !$candidature->offre?->estPetitBoulot()) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }
        $motif = $this->motif($request, 'Indiquez pourquoi vous vous retirez : la personne qui a publié la mission sera prévenue.');

        if ($candidature->status !== Candidature::STATUS_RETENUE) {
            return response()->json(['message' => 'Vous pouvez vous désister seulement d\'une mission où vous êtes retenu ou retenue.'], 422);
        }

        $candidature->update(['status' => Candidature::STATUS_ANNULEE, 'annulee_le' => now(),
            'annulee_par' => Candidature::ANNULEE_PAR_CANDIDAT, 'motif_annulation' => $motif]);

        $offre = $candidature->offre->load(['entreprise.user:id,email', 'auteur:id,email', 'auteur.profile:id,user_id,prenom,nom']);
        $profil = $user->profile;
        $nom = trim(($profil?->prenom ?? '') . ' ' . ($profil?->nom ?? '')) ?: 'Une personne retenue';
        $this->emailPublieur($offre, "Désistement pour « {$offre->titre} »", 'Une personne retenue se retire', [
            "{$nom} ne pourra pas faire la mission « {$offre->titre} ».",
            "Motif : {$motif}",
            'Une place est libérée : vous pouvez retenir une autre personne parmi les réponses.',
        ]);

        return response()->json(['message' => 'Vous vous êtes retiré ou retirée de la mission. La personne qui l\'a publiée est prévenue.',
            'candidature' => $candidature->fresh()]);
    }

    // ------------------------------------------------------------------
    // Personne (ou entreprise) qui a publié
    // ------------------------------------------------------------------

    /** GET petits-boulots/{id}/reponses */
    public function reponses(Request $request, string $id)
    {
        $offre = $this->maMission($request->user(), $id);
        if (!$offre) {
            return response()->json(['message' => "Ce petit boulot n'existe pas ou ne vous appartient pas."], 404);
        }

        // Ouvrir la liste = réponses « vues » (le candidat le voit dans son suivi)
        $offre->candidatures()->where('status', Candidature::STATUS_EN_ATTENTE)
            ->update(['status' => Candidature::STATUS_VUE, 'vue_le' => now()]);

        $reponses = $offre->candidatures()
            ->with(['user:id,email', 'user.profile:id,user_id,prenom,nom,ville,telephone,type_profil,competences'])
            ->oldest()->get();

        return response()->json([
            'petit_boulot' => [
                'id' => $offre->id,
                'titre' => $offre->titre,
                'nombre_personnes' => $offre->nombre_personnes,
                'debut_le' => $offre->debut_le?->toIso8601String(),
                'fin_le' => $offre->fin_le?->toIso8601String(),
                'commence' => $offre->debut_le && $offre->debut_le->lte(now()),
            ],
            'retenues' => $reponses->whereIn('status', self::PARTAGE)->count(),
            'reponses' => $reponses->map(fn (Candidature $c) => $this->resume($c))->values(),
        ]);
    }

    /** PUT petits-boulots/reponses/{id}/retenir */
    public function retenir(Request $request, string $id)
    {
        $candidature = $this->maReponse($request->user(), $id);
        if (!$candidature) {
            return response()->json(['message' => 'Réponse introuvable.'], 404);
        }
        $offre = $candidature->offre;

        if (!in_array($candidature->status, [Candidature::STATUS_EN_ATTENTE, Candidature::STATUS_VUE, Candidature::STATUS_REFUSEE], true)) {
            return response()->json(['message' => 'Cette personne ne peut plus être retenue.'], 422);
        }
        if (!$offre->debut_le || $offre->debut_le->lte(now())) {
            return response()->json(['message' => 'La mission a commencé : vous ne pouvez plus retenir de nouvelle personne.'], 422);
        }
        if ($candidature->user?->estBloque()) {
            return response()->json(['message' => "Le compte de cette personne est bloqué : elle ne peut pas être retenue."], 422);
        }

        // Verrou sur la mission : deux clics simultanés ne dépassent pas le nombre de places
        $refus = DB::transaction(function () use ($offre, $candidature) {
            Offre::whereKey($offre->id)->lockForUpdate()->first();
            $retenues = $offre->candidatures()->whereIn('status', self::PARTAGE)->count();
            $places = max(1, (int) $offre->nombre_personnes);
            if ($retenues >= $places) {
                return response()->json(['message' => $places === 1
                    ? 'Vous avez déjà retenu la personne recherchée. Annulez-la (avec un motif) pour en choisir une autre.'
                    : "Vous avez déjà retenu {$places} personnes : c'est le nombre recherché. Annulez une personne retenue pour en choisir une autre."], 422);
            }
            $candidature->update(['status' => Candidature::STATUS_RETENUE, 'retenue_le' => now(),
                'vue_le' => $candidature->vue_le ?? now(), 'message_entreprise' => null]);
            return null;
        });
        if ($refus) return $refus;

        $offre->load(['entreprise', 'auteur.profile']);
        $contact = self::contactPublieur($offre);
        $candidat = $candidature->user;
        $this->email($candidat?->email, $candidat?->profile?->prenom, "Vous êtes retenu ou retenue : {$offre->titre}",
            'Bonne nouvelle : votre aide est retenue', [
                "{$contact['nom']} vous a retenu ou retenue pour le petit boulot « {$offre->titre} ».",
                'Quand : ' . $this->quand($offre),
                'Où : ' . $this->lieu($offre),
                'Téléphone de contact : ' . ($contact['telephone'] ?: 'non renseigné'),
                'Appelez pour vous mettre d\'accord sur les détails. Si vous ne pouvez plus venir, désistez-vous depuis votre espace en indiquant le motif.',
            ], 'Voir mes candidatures', '/dashboardetudiant/candidature',
            'Rappel : on ne paie jamais pour obtenir une mission. Si on vous demande de l\'argent, signalez l\'annonce.');

        return response()->json(['message' => 'Personne retenue. Son numéro est maintenant visible, et elle a reçu le vôtre par email.',
            'reponse' => $this->resume($candidature->fresh(['user.profile']))]);
    }

    /** PUT petits-boulots/reponses/{id}/refuser (message facultatif) */
    public function refuser(Request $request, string $id)
    {
        $candidature = $this->maReponse($request->user(), $id);
        if (!$candidature) {
            return response()->json(['message' => 'Réponse introuvable.'], 404);
        }
        $donnees = $request->validate(['message' => 'nullable|string|max:500'],
            ['message.max' => 'Le message doit faire au plus 500 caractères.']);

        if (!in_array($candidature->status, [Candidature::STATUS_EN_ATTENTE, Candidature::STATUS_VUE], true)) {
            return response()->json(['message' => 'Seule une réponse pas encore retenue peut être refusée.'], 422);
        }

        $message = trim((string) ($donnees['message'] ?? '')) ?: null;
        $candidature->update(['status' => Candidature::STATUS_REFUSEE, 'vue_le' => $candidature->vue_le ?? now(),
            'message_entreprise' => $message]);

        $offre = $candidature->offre;
        $candidat = $candidature->user;
        $lignes = ["Votre réponse au petit boulot « {$offre->titre} » n'a pas été retenue."];
        if ($message) $lignes[] = "Message : {$message}";
        $lignes[] = 'D\'autres petits boulots vous attendent près de chez vous.';
        $this->email($candidat?->email, $candidat?->profile?->prenom, "Votre réponse : {$offre->titre}", 'Votre réponse n\'est pas retenue',
            $lignes, 'Voir les offres', '/dashboardetudiant/offres');

        return response()->json(['message' => 'Réponse refusée. La personne est prévenue par email.',
            'reponse' => $this->resume($candidature->fresh(['user.profile']))]);
    }

    /** PUT petits-boulots/reponses/{id}/terminer : à partir du début de la mission */
    public function terminer(Request $request, string $id)
    {
        $candidature = $this->maReponse($request->user(), $id);
        if (!$candidature) {
            return response()->json(['message' => 'Réponse introuvable.'], 404);
        }
        if ($candidature->status !== Candidature::STATUS_RETENUE) {
            return response()->json(['message' => 'Seule une personne retenue peut terminer la mission.'], 422);
        }
        $offre = $candidature->offre;
        if ($offre->debut_le && $offre->debut_le->gt(now())) {
            return response()->json(['message' => 'Vous pourrez marquer la mission terminée à partir de son début, le '
                . $offre->debut_le->timezone(config('app.timezone'))->format('d/m/Y \à H\hi') . '.'], 422);
        }

        // Lot 7.1 : compétences confirmées (3 au plus) et recommandation, facultatives
        $max = \App\Models\ExperienceVerifiee::MAX_COMPETENCES_PETIT_BOULOT;
        $confirmation = $request->validate(\App\Services\ExperiencesVerifiees::regles($max) + ['recommande' => 'sometimes|nullable|boolean'],
            \App\Services\ExperiencesVerifiees::messages($max));

        $candidature->update(['status' => Candidature::STATUS_TERMINEE, 'terminee_le' => now()]);
        $experience = \App\Services\ExperiencesVerifiees::depuisPetitBoulot($candidature->fresh(['offre.entreprise', 'user.profile']),
            $confirmation['competences'] ?? [], array_key_exists('recommande', $confirmation) && $confirmation['recommande'] !== null ? (bool) $confirmation['recommande'] : null);

        $candidat = $candidature->user;
        $this->email($candidat?->email, $candidat?->profile?->prenom, "Mission terminée : {$offre->titre}", 'Mission terminée, merci !', [
            "{$offre->nomRecruteur()} a marqué le petit boulot « {$offre->titre} » comme terminé.",
            ...($experience ? [$experience->competences
                ? 'Compétences confirmées : ' . implode(', ', $experience->competences) . '. Elles apparaissent dans votre profil avec le badge « Vérifié par NimbaJobs ».'
                : 'Cette expérience apparaît dans votre profil avec le badge « Vérifié par NimbaJobs ».'] : []),
            'Merci pour votre aide. Retrouvez d\'autres petits boulots dans votre espace.',
        ], 'Voir les offres', '/dashboardetudiant/offres');

        return response()->json(['message' => 'Mission terminée pour cette personne.',
            'reponse' => $this->resume($candidature->fresh(['user.profile']))]);
    }

    /** PUT petits-boulots/reponses/{id}/annuler : retirer une personne retenue, avec un motif */
    public function annuler(Request $request, string $id)
    {
        $candidature = $this->maReponse($request->user(), $id);
        if (!$candidature) {
            return response()->json(['message' => 'Réponse introuvable.'], 404);
        }
        $motif = $this->motif($request, "Indiquez le motif de l'annulation : il sera envoyé à la personne.");

        if ($candidature->status !== Candidature::STATUS_RETENUE) {
            return response()->json(['message' => 'Seule une personne retenue peut être annulée.'], 422);
        }

        $candidature->update(['status' => Candidature::STATUS_ANNULEE, 'annulee_le' => now(),
            'annulee_par' => Candidature::ANNULEE_PAR_PUBLIEUR, 'motif_annulation' => $motif]);

        $offre = $candidature->offre;
        $candidat = $candidature->user;
        $this->email($candidat?->email, $candidat?->profile?->prenom, "Mission annulée : {$offre->titre}", 'Votre participation est annulée', [
            "{$offre->nomRecruteur()} a annulé votre participation au petit boulot « {$offre->titre} ».",
            "Motif : {$motif}",
            'Vous pouvez répondre à d\'autres petits boulots depuis votre espace.',
        ], 'Voir les offres', '/dashboardetudiant/offres');

        return response()->json(['message' => 'Participation annulée. La personne est prévenue par email.',
            'reponse' => $this->resume($candidature->fresh(['user.profile']))]);
    }

    // ------------------------------------------------------------------

    /**
     * Nom complet et téléphone de la personne (ou de l'entreprise) qui publie :
     * montrés au candidat seulement quand il est retenu.
     */
    public static function contactPublieur(Offre $offre): array
    {
        if ($offre->entreprise_id) {
            return ['nom' => (string) $offre->entreprise?->nom_entreprise,
                    'telephone' => $offre->entreprise?->contact ?: $offre->entreprise?->resp_telephone];
        }
        $profil = $offre->auteur?->profile ?? Profile::where('user_id', $offre->user_id)->first();

        return ['nom' => trim(($profil?->prenom ?? '') . ' ' . ($profil?->nom ?? '')) ?: 'Particulier',
                'telephone' => $profil?->telephone ?: null];
    }

    /** Les numéros sont-ils partagés pour ce statut ? */
    public static function numerosPartages(string $status): bool
    {
        return in_array($status, self::PARTAGE, true);
    }

    private function maMission(User $user, string $id): ?Offre
    {
        $offre = Offre::where('type', Offre::TYPE_PETIT_BOULOT)->find($id);

        return $offre && $this->estPublieur($user, $offre) ? $offre : null;
    }

    private function maReponse(User $user, string $id): ?Candidature
    {
        $candidature = Candidature::with(['offre', 'user.profile'])->find($id);
        if (!$candidature || !$candidature->offre?->estPetitBoulot()) {
            return null;
        }

        return $this->estPublieur($user, $candidature->offre) ? $candidature : null;
    }

    private function estPublieur(User $user, Offre $offre): bool
    {
        if ($offre->user_id) {
            return (int) $offre->user_id === (int) $user->id;
        }

        return $user->role === 'entreprise' && $user->entreprise
            && (int) $offre->entreprise_id === (int) $user->entreprise->id;
    }

    private function motif(Request $request, string $obligatoire): string
    {
        $donnees = $request->validate(['motif' => 'required|string|min:10|max:1000'], [
            'motif.required' => $obligatoire,
            'motif.min' => 'Le motif doit faire au moins 10 caractères.',
            'motif.max' => 'Le motif doit faire au plus 1000 caractères.',
        ]);

        return trim($donnees['motif']);
    }

    /** Ce que la personne qui publie voit d'une réponse */
    private function resume(Candidature $c): array
    {
        $profil = $c->user?->profile;
        $partage = self::numerosPartages($c->status);

        return [
            'id' => $c->id,
            'status' => $c->status,
            'message' => $c->lettre_motivation,
            'a_cv' => $c->cv_est_fichier,
            // Avant « Retenir » : prénom + initiale du nom seulement
            'nom' => $partage
                ? (trim(($profil?->prenom ?? '') . ' ' . ($profil?->nom ?? '')) ?: 'Candidat')
                : Offre::nomCourt($profil?->prenom, $profil?->nom),
            'ville' => $profil?->ville ?: null,
            'telephone' => $partage ? ($profil?->telephone ?: null) : null,
            'message_publieur' => $c->message_entreprise,
            'retenue_le' => $c->retenue_le?->toIso8601String(),
            'terminee_le' => $c->terminee_le?->toIso8601String(),
            // Lot 7.1 : compétences à cocher au moment de « Terminé »
            'competences_proposees' => $c->status === Candidature::STATUS_RETENUE ? \App\Services\ExperiencesVerifiees::proposees($c->user) : [],
            'annulee_le' => $c->annulee_le?->toIso8601String(),
            'annulee_par' => $c->annulee_par,
            'motif_annulation' => $c->motif_annulation,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }

    private function quand(Offre $o): string
    {
        $tz = config('app.timezone');
        $debut = $o->debut_le?->timezone($tz);
        $fin = $o->fin_le?->timezone($tz);
        if (!$debut) return 'à convenir';
        if ($fin && $debut->isSameDay($fin)) {
            return 'le ' . $debut->format('d/m/Y') . ' de ' . $debut->format('H\hi') . ' à ' . $fin->format('H\hi');
        }

        return 'du ' . $debut->format('d/m/Y \à H\hi') . ($fin ? ' au ' . $fin->format('d/m/Y \à H\hi') : '');
    }

    private function lieu(Offre $o): string
    {
        if ($o->mode_travail === 'teletravail') return 'à distance';

        return implode(', ', array_filter([$o->quartier, $o->location, $o->pays])) ?: 'à préciser';
    }

    /** Email à la personne (ou à l'entreprise) qui a publié le petit boulot */
    private function emailPublieur(Offre $offre, string $objet, string $titre, array $lignes): void
    {
        if ($offre->entreprise_id) {
            $this->email($offre->entreprise?->user?->email, $offre->entreprise?->nom_entreprise, $objet, $titre, $lignes,
                'Voir les réponses', '/entreprisedashboard/petits-boulots');
            return;
        }
        $this->email($offre->auteur?->email, $offre->auteur?->profile?->prenom, $objet, $titre, $lignes,
            'Voir les réponses', '/dashboardetudiant/petits-boulots');
    }

    public static function email(?string $a, ?string $prenom, string $objet, string $titre, array $lignes,
                           string $bouton, string $chemin, ?string $encadre = null): void
    {
        if (!$a) return;
        $prenom = trim((string) $prenom);
        try {
            Mail::to($a)->send(new EmailSimple(
                $objet, $prenom !== '' ? "Bonjour {$prenom}" : 'Bonjour', $titre, $lignes,
                ParametresSite::tous()['nom_plateforme'] ?? config('app.name'), 'Petits boulots',
                $bouton, config('app.front_url') . $chemin, $encadre,
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
