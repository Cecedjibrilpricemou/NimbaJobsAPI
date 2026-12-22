<?php

namespace App\Http\Controllers;

use App\Models\Candidature;
use App\Models\Offre;
use App\Models\User;
use App\Models\VerificationIdentite;
use App\Services\Moderation;
use App\Support\ProfilCandidat;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/**
 * Lot A3.2 — Petits boulots : publier une petite mission (1 heure à 30 jours).
 *
 * Qui publie :
 *  - un compte candidat dont la pièce d'identité est vérifiée (A3.1) ;
 *  - une entreprise validée (son dossier est déjà vérifié).
 * Règles pour un particulier : 3 petits boulots en ligne au plus, 5 publications
 * par semaine, et sa toute première mission est toujours vérifiée par l'admin.
 * Pour tous : détection des arnaques (lot Confiance) ; la mission disparaît à
 * l'heure de son début.
 */
class PetitBoulotController extends Controller
{
    public const MAX_EN_LIGNE = 3;

    /** Lot A3.3 : compteurs de réponses affichés sur chaque mission */
    private static function compteursReponses(): array
    {
        return [
            'candidatures as reponses_nouvelles' => fn ($q) => $q->where('status', Candidature::STATUS_EN_ATTENTE),
            'candidatures as retenues' => fn ($q) => $q->whereIn('status', [Candidature::STATUS_RETENUE, Candidature::STATUS_TERMINEE]),
        ];
    }
    public const MAX_PAR_SEMAINE = 5;

    private const MESSAGES = [
        'titre.required' => 'Donnez un titre à la mission.',
        'titre.min' => 'Le titre doit faire au moins 5 caractères.',
        'description.required' => 'Décrivez la mission.',
        'description.min' => 'La description doit faire au moins 30 caractères : dites ce qu\'il faut faire, où et avec quel matériel.',
        'categorie.required' => 'Choisissez une catégorie.',
        'categorie.in' => 'Catégorie inconnue.',
        'pays.required' => 'Choisissez le pays.',
        'pays.in' => 'Pays non pris en charge.',
        'ville.required_unless' => 'Indiquez la ville, ou choisissez « À distance ».',
        'debut_le.required' => 'Indiquez la date et l\'heure de début.',
        'debut_le.after' => 'La date de début doit être dans le futur.',
        'fin_le.required' => 'Indiquez la date et l\'heure de fin.',
        'nombre_personnes.required' => 'Indiquez combien de personnes vous cherchez.',
        'nombre_personnes.min' => 'Au moins 1 personne.',
        'nombre_personnes.max' => '10 personnes au maximum.',
        'salaire.required' => 'Indiquez le montant : il est obligatoire pour un petit boulot.',
        'salaire.min' => 'Le montant doit être supérieur à 0.',
        'devise.required' => 'Choisissez la devise.',
        'salaire_periode.required' => 'Indiquez si le montant est par heure, par jour ou pour la mission.',
    ];

    /** GET petits-boulots/mes : mes petits boulots, et ce que je peux faire */
    public function mes(Request $request)
    {
        $user = $request->user();
        if ($refus = $this->refusRole($user)) return $refus;

        $offres = $this->miens($user)
            ->withCount(['candidatures', ...self::compteursReponses()])
            ->latest()
            ->limit(100)
            ->get();

        $particulier = $user->role === 'etudiant';

        return response()->json([
            'petits_boulots' => $offres->map(fn (Offre $o) => $this->resume($o))->values(),
            'identite_verifiee' => !$particulier || VerificationIdentite::estVerifiee($user),
            'limites' => $particulier ? [
                'en_ligne' => $this->nombreEnLigne($user),
                'max_en_ligne' => self::MAX_EN_LIGNE,
                'cette_semaine' => $this->nombreCetteSemaine($user),
                'max_par_semaine' => self::MAX_PAR_SEMAINE,
            ] : null,
            'categories' => Offre::CATEGORIES,
        ]);
    }

    /** POST petits-boulots */
    public function store(Request $request)
    {
        $user = $request->user();
        if ($refus = $this->refusRole($user)) return $refus;

        $particulier = $user->role === 'etudiant';
        if ($particulier && !VerificationIdentite::estVerifiee($user)) {
            return response()->json([
                'message' => "Faites d'abord vérifier votre identité : c'est obligatoire avant votre première publication.",
                'identite_requise' => true,
            ], 403);
        }

        $donnees = $this->valider($request);

        // Verrou par personne : deux envois simultanés ne dépassent pas les limites
        return DB::transaction(function () use ($user, $particulier, $donnees) {
            if ($particulier) {
                User::whereKey($user->id)->lockForUpdate()->first();
                if ($this->nombreEnLigne($user) >= self::MAX_EN_LIGNE) {
                    return response()->json(['message' => 'Vous avez déjà ' . self::MAX_EN_LIGNE
                        . ' petits boulots en ligne. Attendez que l\'un d\'eux commence, ou retirez-en un.'], 422);
                }
                if ($this->nombreCetteSemaine($user) >= self::MAX_PAR_SEMAINE) {
                    return response()->json(['message' => 'Vous avez publié ' . self::MAX_PAR_SEMAINE
                        . ' petits boulots en 7 jours : c\'est le maximum. Réessayez dans quelques jours.'], 422);
                }
            }
            if ($particulier) {
                // Compté à la publication : retirer une mission ne rend pas la place de la semaine
                RateLimiter::hit($this->cleSemaine($user), 7 * 24 * 3600);
            }
            $premiere = $particulier && !$user->petitsBoulots()->where('moderation', Offre::MODERATION_PUBLIEE)->exists();

            $offre = new Offre([...$this->champs($donnees), 'statut' => Offre::STATUT_EN_ATTENTE]);
            $offre->forceFill($particulier
                ? ['user_id' => $user->id, 'entreprise_id' => null]
                : ['entreprise_id' => $user->entreprise->id, 'user_id' => null]);
            $offre->type = Offre::TYPE_PETIT_BOULOT;
            $offre->save();

            // Première mission d'un particulier : toujours vérifiée par l'admin
            $enVerification = $premiere
                ? Moderation::premiereMission($offre)
                : Moderation::verifierTexte($offre, $user);

            return response()->json([
                'message' => $enVerification
                    ? 'Votre petit boulot est enregistré. Notre équipe le vérifie avant sa mise en ligne (sous 24 h).'
                    : 'Votre petit boulot est en ligne.',
                'en_verification' => $enVerification,
                'petit_boulot' => $this->resume($offre->fresh()),
            ], 201);
        });
    }

    /** PUT petits-boulots/{id} : modifier (la détection repasse sur le nouveau texte) */
    public function update(Request $request, string $id)
    {
        $user = $request->user();
        if ($refus = $this->refusRole($user)) return $refus;

        $offre = $this->miens($user)->find($id);
        if (!$offre) {
            return response()->json(['message' => "Ce petit boulot n'existe pas ou ne vous appartient pas."], 404);
        }
        if ($offre->moderation === Offre::MODERATION_RETIREE) {
            return response()->json(['message' => 'Ce petit boulot a été retiré par notre équipe : il ne peut plus être modifié.'], 422);
        }
        if ($offre->debut_le && $offre->debut_le->lte(now())) {
            return response()->json(['message' => 'Cette mission a déjà commencé : elle ne peut plus être modifiée.'], 422);
        }

        if ($offre->candidatures()->whereIn('status', [Candidature::STATUS_RETENUE, Candidature::STATUS_TERMINEE])->exists()) {
            return response()->json(['message' => 'Des personnes sont déjà retenues pour cette mission : elle ne peut plus être modifiée. '
                . 'Si la mission change, annulez les personnes retenues (avec un motif) puis publiez-en une nouvelle.'], 422);
        }

        $offre->update($this->champs($this->valider($request)));
        $enVerification = Moderation::verifierTexte($offre, $user);

        return response()->json([
            'message' => $enVerification
                ? "Modification enregistrée. Notre équipe vérifie le petit boulot avant sa remise en ligne (sous 24 h)."
                : 'Modification enregistrée.',
            'en_verification' => $enVerification || $offre->moderation === Offre::MODERATION_EN_VERIFICATION,
            'petit_boulot' => $this->resume($offre->fresh()->loadCount(['candidatures', ...self::compteursReponses()])),
        ]);
    }

    /** DELETE petits-boulots/{id} */
    public function destroy(Request $request, string $id)
    {
        $user = $request->user();
        if ($refus = $this->refusRole($user)) return $refus;

        $offre = $this->miens($user)->find($id);
        if (!$offre) {
            return response()->json(['message' => "Ce petit boulot n'existe pas ou ne vous appartient pas."], 404);
        }

        // Lot A3.3 : une personne retenue est d'abord annulée, avec un motif qu'elle reçoit
        if ($offre->candidatures()->where('status', Candidature::STATUS_RETENUE)->exists()
            && $offre->debut_le && $offre->debut_le->gt(now())) {
            return response()->json(['message' => 'Des personnes sont retenues pour cette mission : annulez-les d\'abord '
                . '(avec un motif, elles sont prévenues par email), puis retirez la mission.'], 422);
        }

        // Les personnes qui attendaient une réponse sont prévenues
        $offre->loadMissing('candidatures.user.profile');
        foreach ($offre->candidatures->whereIn('status', [Candidature::STATUS_EN_ATTENTE, Candidature::STATUS_VUE]) as $c) {
            ReponsePetitBoulotController::email($c->user?->email, $c->user?->profile?->prenom, "Mission retirée : {$offre->titre}",
                'Ce petit boulot est retiré', ["Le petit boulot « {$offre->titre} » a été retiré par la personne qui l'avait publié.",
                    'Votre réponse est supprimée. D\'autres petits boulots vous attendent dans votre espace.'],
                'Voir les offres', '/dashboardetudiant/offres');
        }

        Candidature::supprimerFichiersCv($offre->candidatures);
        $offre->delete();

        return response()->json(['message' => 'Petit boulot retiré.']);
    }

    // ------------------------------------------------------------------

    /** Un candidat, ou une entreprise validée ; jamais l'admin */
    private function refusRole(User $user)
    {
        if ($user->role === 'etudiant') return null;
        if ($user->role === 'entreprise' && $user->entreprise?->statut === 'valider') return null;

        return response()->json(['message' => "Les petits boulots sont publiés par les candidats et les entreprises validées."], 403);
    }

    private function miens(User $user)
    {
        $requete = Offre::where('type', Offre::TYPE_PETIT_BOULOT);

        return $user->role === 'etudiant'
            ? $requete->where('user_id', $user->id)
            : $requete->where('entreprise_id', $user->entreprise->id);
    }

    /** En ligne ou en vérification, et pas encore commencé */
    private function nombreEnLigne(User $user): int
    {
        return $user->petitsBoulots()
            ->whereIn('moderation', [Offre::MODERATION_PUBLIEE, Offre::MODERATION_EN_VERIFICATION])
            ->where('debut_le', '>', now())
            ->count();
    }

    private function nombreCetteSemaine(User $user): int
    {
        return RateLimiter::attempts($this->cleSemaine($user));
    }

    private function cleSemaine(User $user): string
    {
        return 'petits-boulots-semaine:' . $user->id;
    }

    private function valider(Request $request): array
    {
        $donnees = $request->validate([
            'titre' => 'required|string|min:5|max:150',
            'description' => 'required|string|min:30|max:3000',
            'categorie' => ['required', Rule::in(array_keys(Offre::CATEGORIES))],
            'pays' => ['required', Rule::in(ProfilCandidat::PAYS)],
            'a_distance' => 'sometimes|boolean',
            'ville' => 'required_unless:a_distance,true,1|nullable|string|max:100',
            'quartier' => 'nullable|string|max:100',
            'debut_le' => 'required|date|after:now',
            'fin_le' => 'required|date',
            'nombre_personnes' => 'required|integer|min:1|max:10',
            'salaire' => 'required|numeric|min:1|max:9999999999',
            'devise' => ['required', Rule::in(Offre::DEVISES)],
            'salaire_periode' => ['required', Rule::in(Offre::PERIODES_PETIT_BOULOT)],
        ], self::MESSAGES);

        $debut = Carbon::parse($donnees['debut_le']);
        $fin = Carbon::parse($donnees['fin_le']);
        if ($fin->lt($debut->copy()->addHour())) {
            abort(response()->json(['message' => 'La mission doit durer au moins 1 heure.',
                'errors' => ['fin_le' => ['La mission doit durer au moins 1 heure.']]], 422));
        }
        if ($fin->gt($debut->copy()->addDays(30))) {
            abort(response()->json(['message' => 'Une mission dure 30 jours au maximum.',
                'errors' => ['fin_le' => ['Une mission dure 30 jours au maximum.']]], 422));
        }

        return [...$donnees, 'debut_le' => $debut, 'fin_le' => $fin];
    }

    /** Champs de l'offre : les colonnes communes restent remplies pour les listes existantes */
    private function champs(array $d): array
    {
        $aDistance = filter_var($d['a_distance'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $heures = $d['debut_le']->diffInMinutes($d['fin_le']) / 60;

        return [
            'titre' => trim($d['titre']),
            'description' => trim($d['description']),
            'categorie' => $d['categorie'],
            'pays' => $d['pays'],
            'mode_travail' => $aDistance ? 'teletravail' : 'sur_site',
            'location' => $aDistance ? null : trim((string) $d['ville']),
            'quartier' => $aDistance ? null : (trim((string) ($d['quartier'] ?? '')) ?: null),
            'debut_le' => $d['debut_le'],
            'fin_le' => $d['fin_le'],
            'date_debut' => $d['debut_le']->toDateString(),
            'date_fin' => $d['fin_le']->toDateString(),
            // Durée lisible (10 caractères au plus) : « 4 h » ou « 3 j »
            'duree' => $heures < 24 ? ((int) ceil($heures)) . ' h' : ((int) ceil($heures / 24)) . ' j',
            'nombre_personnes' => (int) $d['nombre_personnes'],
            'remuneration' => 'montant',
            'salaire' => $d['salaire'],
            'salaire_max' => null,
            'devise' => $d['devise'],
            'salaire_periode' => $d['salaire_periode'],
            'lien_candidature' => null,
            'couverture' => null,
        ];
    }

    /** Ce que la personne qui publie voit de son petit boulot */
    private function resume(Offre $o): array
    {
        $etat = match (true) {
            $o->moderation === Offre::MODERATION_RETIREE => 'retire',
            $o->moderation === Offre::MODERATION_EN_VERIFICATION => 'en_verification',
            $o->debut_le && $o->debut_le->lte(now()) => 'commence',
            default => 'en_ligne',
        };

        return [
            'id' => $o->id,
            'titre' => $o->titre,
            'description' => $o->description,
            'categorie' => $o->categorie,
            'pays' => $o->pays,
            'a_distance' => $o->mode_travail === 'teletravail',
            'ville' => $o->location,
            'quartier' => $o->quartier,
            'debut_le' => $o->debut_le?->toIso8601String(),
            'fin_le' => $o->fin_le?->toIso8601String(),
            'nombre_personnes' => $o->nombre_personnes,
            'salaire' => $o->salaire,
            'devise' => $o->devise,
            'salaire_periode' => $o->salaire_periode,
            'etat' => $etat,
            'candidatures_count' => (int) ($o->candidatures_count ?? 0),
            // Lot A3.3 : réponses pas encore lues, et personnes retenues
            'reponses_nouvelles' => (int) ($o->reponses_nouvelles ?? 0),
            'retenues' => (int) ($o->retenues ?? 0),
            'created_at' => $o->created_at?->toIso8601String(),
        ];
    }
}
