<?php

namespace App\Http\Controllers;

use App\Models\Candidature;
use App\Models\Profile;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OffreController extends Controller
{
    // Liste toutes les offres de l'entreprise connectée
/*     public function index()
    {
        $user = Auth::user();

        if ($user->role === 'entreprise') {
            if (!$user->entreprise) {
                return response()->json(['message' => "Entreprise non liée à ce compte."], 403);
            }

            $offres = Offre::where('entreprise_id', $user->entreprise->id)->get();
            $offres->each->dateverify();
            return response()->json($offres);
        }

        if ($user->role === 'etudiant' || $user->role === 'admin') {
            $offres = Offre::all();
            $offres->each->dateverify();
            return response()->json($offres);
        }

        return response()->json(['message' => 'Accès non autorisé'], 403);
    } */
public function index()
{
    // Lot 2 : le statut est recalculé en mémoire (rafraichirStatut) et n'est
    // plus ENREGISTRÉ à chaque lecture (avant : 1 UPDATE par offre affichée).
    // On ne charge que les champs utiles de l'entreprise (pas user_id, statut...).
    // Seulement les entreprises validées : une entreprise refusée ou suspendue
    // après l'examen KYC ne doit plus apparaître (avant : toutes les offres).
    // + les offres publiées par l'admin pour un organisme (sans compte entreprise)
    $offres = Offre::with(['entreprise:id,nom_entreprise,secteur_activite,localisation,logo', ...Offre::AVEC_AUTEUR])
        ->visibles()
        ->latest()
        ->get();

    $offres->each->rafraichirStatut();
    $offres->each->pourPublic();
    // Lot 3.2 : offres « À la une » en tête (ordre stable : les plus récentes ensuite)
    $offres = $offres->sortBy(fn ($o) => $o->estALaUne() ? 0 : 1)->values();

    $offres->transform(function ($offre) {
        return [
            ...$offre->toArray(),
            'entreprise_nom' => $offre->nomRecruteur() ?: 'Entreprise inconnue',
            // Lot A3.2 : petit boulot d'un particulier (prénom, initiale, ville)
            'publie_par' => $offre->auteurPublic(),
        ];
    });

    return response()->json($offres);
}

    // Crée une nouvelle offre
/*     public function store(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'admin' && ($user->role !== 'entreprise' || $user->entreprise->statut !== 'valider')) {
            return response()->json(['message' => "Non autorisé. Vous n'avez pas la permission de créer une offre."], 403);
        }

        $entrepriseId = $user->role === 'admin' ? $request->entreprise_id : $user->entreprise->id;

        if ($user->role === 'admin' && !Entreprise::find($entrepriseId)) {
            return response()->json(['message' => "L'ID de l'entreprise est manquant ou non valide."], 422);
        }

        $validatedData = $request->validate([
            'titre' => 'required|string|max:255',
            'description' => 'required|string',
            'duree' => 'required|string|max:10', 
            'location' => 'required|string|max:255',
            'salaire' => 'nullable|numeric|min:0|max:9999999999', // montants élevés courants (GNF, XOF…)
        // Priorité 2 : type d'offre, domaine et niveau requis
        'type' => 'sometimes|in:stage,emploi,alternance,freelance',
        'domaine' => 'nullable|string|max:100',
        'niveau_requis' => 'nullable|string|max:60',
            'date_debut' => 'required|date'
        ]);

        // Vérifie si une offre identique existe
        $exist = Offre::where('titre', $validatedData['titre'])
                      ->where('entreprise_id', $entrepriseId)
                      ->first();

        if ($exist) {
            return response()->json(['message' => 'Cette offre existe déjà.'], 409);
        }

        $offre = Offre::create([
            'titre' => $validatedData['titre'],
            'description' => $validatedData['description'],
            'location' => $validatedData['location'],
            'duree' => $validatedData['duree'],
            'salaire' => $validatedData['salaire'],
            'date_debut' => $validatedData['date_debut'],
            'entreprise_id' => $entrepriseId,
        ]);

        $offre->dateverify(); // Met à jour le statut automatiquement

        return response()->json(['message' => 'Enregistrement effectué avec succès.', 'offre' => $offre], 201);
    } */
   public function store(Request $request)
{
    $user = $request->user();

    if ($user->role !== 'admin' && ($user->role !== 'entreprise' || $user->entreprise->statut !== 'valider')) {
        return response()->json(['message' => "Non autorisé. Vous n'avez pas la permission de créer une offre."], 403);
    }

    // L'admin publie soit pour une entreprise inscrite (entreprise_id), soit
    // pour un organisme sans compte (nom libre + lien de candidature obligatoire).
    $pourOrganisme = $user->role === 'admin' && !$request->filled('entreprise_id');
    $entrepriseId = $user->role === 'admin' ? $request->entreprise_id : $user->entreprise->id;

    $entreprise = $pourOrganisme ? null : Entreprise::find($entrepriseId);
    if (!$pourOrganisme && !$entreprise) {
        return response()->json(['message' => "L'ID de l'entreprise est manquant ou non valide."], 422);
    }

    $validatedData = $request->validate([
        // Lien externe : admin et entreprises vérifiées ; obligatoire pour un organisme
        'lien_candidature' => Offre::regleLien($pourOrganisme),
        ...($pourOrganisme ? ['organisme' => 'required|string|max:150'] : []),
        ...Offre::reglesLieu($request->input('type')),
        // Lot Confiance : rémunération obligatoire (montant ou fourchette, « à négocier »…)
        ...Offre::reglesRemuneration($request->input('type', 'stage')),
        'titre' => 'required|string|max:255',
        'description' => 'required|string',
        'duree' => 'required|string|max:10',
        // Priorité 2 : type d'offre, domaine et niveau requis
        'type' => ['sometimes', \Illuminate\Validation\Rule::in(Offre::TYPES)],
        'domaine' => 'nullable|string|max:100',
        'niveau_requis' => 'nullable|string|max:60',
        'experience' => ['nullable', \Illuminate\Validation\Rule::in(Offre::EXPERIENCES)],
        'date_debut' => 'required|date',
        'date_fin' => 'required|date|after_or_equal:date_debut',
        // Lot 2.1 : dernier jour pour postuler (facultatif, à défaut la date de début)
        'date_limite_candidature' => 'nullable|date|after_or_equal:today|before_or_equal:date_fin',
        // Lot 6.1 : identité des candidats cachée jusqu'à l'entretien
        'cv_anonyme' => 'sometimes|boolean',
    ], [...Offre::MESSAGES_LIEN, ...Offre::MESSAGES_REMUNERATION, ...self::MESSAGES_LIMITE]);
    // Lot 3 : bourse -> ni rémunération ni mode de travail ; couverture seulement pour une bourse
    $validatedData = Offre::preparerSelonType($validatedData, $validatedData['type'] ?? 'stage');

    $exist = Offre::where('titre', $validatedData['titre'])
                  ->when($pourOrganisme,
                      fn ($q) => $q->whereNull('entreprise_id')->where('organisme', $validatedData['organisme']),
                      fn ($q) => $q->where('entreprise_id', $entrepriseId))
                  ->first();

    if ($exist) {
        return response()->json(['message' => 'Cette offre existe déjà.'], 409);
    }

    // Lot 3.1 : 3 offres ouvertes en même temps avec l'offre Gratuite ; au-delà, 1 crédit ou un pass
    $avecCredit = false;
    if ($user->role === 'entreprise' && \Carbon\Carbon::parse($validatedData['date_fin'])->endOfDay()->gte(now())) {
        $verdict = \App\Services\Premium::verifierOuverture($entreprise, $request->boolean('utiliser_credit'));
        if (!$verdict['ok']) {
            return response()->json(\Illuminate\Support\Arr::except($verdict, ['ok']), 422);
        }
        $avecCredit = $verdict['credit'];
    }

    // Lot C2 : offre d'un cabinet rattachée au mandat d'un client (client confidentiel possible)
    $lienMandat = \App\Services\Cabinet::lienOffre($request, $entreprise);
    if (is_string($lienMandat)) {
        return response()->json(['message' => $lienMandat, 'errors' => ['mandat_id' => [$lienMandat]]], 422);
    }

    $offre = Offre::create([
        'titre' => $validatedData['titre'],
        'description' => $validatedData['description'],
        'location' => $validatedData['location'] ?? null,
        'pays' => $validatedData['pays'],
        'mode_travail' => $validatedData['mode_travail'],
        'couverture' => $validatedData['couverture'],
        'devise' => $validatedData['devise'] ?? null,
        'duree' => $validatedData['duree'],
        // "?? null" : le salaire est facultatif (nullable) ; sans ça, une offre
        // créée sans salaire provoquait une erreur 500 "Undefined array key".
        'salaire' => $validatedData['salaire'] ?? null,
        'remuneration' => $validatedData['remuneration'] ?? null,
        'salaire_max' => $validatedData['salaire_max'] ?? null,
        'salaire_periode' => $validatedData['salaire_periode'] ?? null,
        'date_debut' => $validatedData['date_debut'],
        'entreprise_id' => $entreprise?->id,
        'organisme' => $pourOrganisme ? trim($validatedData['organisme']) : null,
        'lien_candidature' => $validatedData['lien_candidature'] ?? null,
        'date_fin' => $validatedData['date_fin'],
        'date_limite_candidature' => $validatedData['date_limite_candidature'] ?? null,
        'type' => $validatedData['type'] ?? 'stage',
        'domaine' => $validatedData['domaine'] ?? null,
        'niveau_requis' => $validatedData['niveau_requis'] ?? null,
        'experience' => $validatedData['experience'] ?? null,
        'cv_anonyme' => $entreprise !== null && $request->boolean('cv_anonyme'),
    ]);
    if ($lienMandat) {
        $offre->forceFill($lienMandat)->save();
    }

    if ($avecCredit) {
        if (!\App\Services\Premium::consommer($entreprise, \App\Services\Premium::CREDITS_OFFRE, 'offre', $offre)) {
            $offre->delete();
            return response()->json(['message' => "Vos crédits ne suffisent plus pour publier cette offre.", 'code' => 'limite_offres'], 422);
        }
        $offre->forceFill(['credit_utilise' => true])->save();
    }

    $offre->dateverify(); // Met à jour le statut automatiquement

    // Lot Confiance : un texte qui ressemble à une arnaque attend la vérification de l'admin
    $enVerification = \App\Services\Moderation::verifierTexte($offre, $user);

    return response()->json([
        'message' => $enVerification
            ? "Votre offre est enregistrée. Notre équipe la vérifie avant sa mise en ligne (sous 24 h)."
            : 'Enregistrement effectué avec succès.',
        'en_verification' => $enVerification,
        'offre' => $offre,
        'entreprise_nom' => $offre->nomRecruteur(),
        'is_admin' => $user->role === 'admin'
    ], 201);
}

    /**
     * Retourne l'offre si l'utilisateur connecté a le droit de la gérer :
     * l'admin voit tout, une entreprise uniquement ses propres offres.
     * Correction : avant, un admin (sans fiche entreprise) faisait planter
     * ces routes avec une erreur "property on null".
     */
    private function offreGerable(string $id): ?Offre
    {
        $user = Auth::user();
        $query = Offre::where('id', $id);

        if ($user->role !== 'admin') {
            $query->where('entreprise_id', $user->entreprise?->id);
        }

        return $query->first();
    }

    // Affiche une offre spécifique (utilisé par la page de modification)
    public function show(string $id)
    {
        $offre = $this->offreGerable($id);

        if (!$offre) {
            return response()->json(['message' => "Impossible de voir une offre qui ne vous appartient pas."], 404);
        }
        // Lot 6.1 : le formulaire verrouille « CV anonyme » dès la première candidature
        $offre->loadCount('candidatures');

        return response()->json($offre->rafraichirStatut(), 200);
    }

    // Afficher une offre (page détail côté entreprise)
    public function afficher(string $id)
    {
        $offre = $this->offreGerable($id);

        if (!$offre) {
            return response()->json([
                'message' => "Cette offre n'existe pas ou ne vous appartient pas."
            ], 404);
        }

        return response()->json([
            'message' => "Offre récupérée avec succès.",
            'offre' => $offre->rafraichirStatut()
        ], 200);
    }

    // Supprime une offre
    public function destroy(string $id)
    {
        $offre = Offre::find($id);
        if (!$offre) {
            return response()->json(['message' => "L'offre n'existe pas."], 404);
        }

        $user = Auth::user();

        if ($user->role === 'admin' || ($user->role === 'entreprise' && $user->entreprise && (int) $offre->entreprise_id === (int) $user->entreprise->id)) {
            // Lot 2.1 : les candidats sans réponse sont prévenus avant la suppression
            \App\Services\RespectCandidat::avantSuppression($offre);
            // Lot 2 : supprimer les CV PDF des candidatures de cette offre
            Candidature::supprimerFichiersCv($offre->candidatures);
            $offre->delete();
            return response()->json(['message' => "L'offre a été supprimée avec succès."], 200);
        }

        return response()->json(['message' => 'Accès non autorisé'], 403);
    }

    // Met à jour une offre
    public function update(Request $request, $id)
    {
        $offre = Offre::find($id);
        if (!$offre) {
            return response()->json(['message' => "L'offre n'existe pas."], 404);
        }

        $user = Auth::user();

        // Lot A3.2 : un petit boulot a son propre formulaire
        if ($offre->estPetitBoulot()) {
            return response()->json(['message' => 'Modifiez ce petit boulot depuis la page « Petits boulots ».'], 422);
        }

        if ($user->role === 'admin' || ($user->role === 'entreprise' && $user->entreprise && (int) $offre->entreprise_id === (int) $user->entreprise->id)) {

            $type = $request->input('type', $offre->type ?? 'stage');
            $validatedData = $request->validate([
                ...Offre::reglesLieu($type),
                ...Offre::reglesRemuneration($type),
                'titre' => 'required|string|max:255',
                'description' => 'required|string',
                'duree' => 'required|string|max:10',
        // Priorité 2 : type d'offre, domaine et niveau requis
        'type' => ['sometimes', \Illuminate\Validation\Rule::in(Offre::TYPES)],
        'domaine' => 'nullable|string|max:100',
        'niveau_requis' => 'nullable|string|max:60',
        'experience' => ['nullable', \Illuminate\Validation\Rule::in(Offre::EXPERIENCES)],
                'date_debut' => 'required|date',
                'date_fin' => 'required|date|after_or_equal:date_debut',
                'date_limite_candidature' => 'nullable|date|before_or_equal:date_fin',
                'cv_anonyme' => 'sometimes|boolean',
                // Offre d'organisme (sans entreprise) : nom et lien restent obligatoires
                'lien_candidature' => Offre::regleLien(!$offre->entreprise_id),
                ...(!$offre->entreprise_id ? ['organisme' => 'required|string|max:150'] : []),
            ], [...Offre::MESSAGES_LIEN, ...Offre::MESSAGES_REMUNERATION, ...self::MESSAGES_LIMITE]);
            // Champ absent = lien retiré (on postule de nouveau sur Nimba Jobs)
            $validatedData['lien_candidature'] ??= null;
            $validatedData['date_limite_candidature'] ??= null;
            $validatedData = Offre::preparerSelonType($validatedData, $type);

            // Lot 6.1 : « CV anonyme » (offres d'entreprise). L'option ne se retire plus
            // une fois des candidatures reçues : elles ont été lues sans le nom.
            if (array_key_exists('cv_anonyme', $validatedData)) {
                $validatedData['cv_anonyme'] = $offre->entreprise_id !== null && (bool) $validatedData['cv_anonyme'];
                if ($offre->cv_anonyme && !$validatedData['cv_anonyme'] && $offre->candidatures()->exists()) {
                    return response()->json(['message' => "Cette offre a déjà reçu des candidatures anonymes : l'option « CV anonyme » ne peut plus être retirée.",
                        'errors' => ['cv_anonyme' => ["L'option ne peut plus être retirée."]]], 422);
                }
            }

            // Lot C2 : mandat du client et « client confidentiel » (vérifié avant tout crédit consommé)
            $lienMandat = \App\Services\Cabinet::lienOffre($request, $offre->entreprise, $offre);
            if (is_string($lienMandat)) {
                return response()->json(['message' => $lienMandat, 'errors' => ['mandat_id' => [$lienMandat]]], 422);
            }

            // Lot 3.1 : rouvrir une offre terminée compte comme une offre ouverte de plus
            $avecCredit = false;
            $entrepriseOffre = $offre->entreprise;
            if ($user->role === 'entreprise' && $entrepriseOffre
                && \Carbon\Carbon::parse($offre->date_fin)->endOfDay()->lt(now())
                && \Carbon\Carbon::parse($validatedData['date_fin'])->endOfDay()->gte(now())) {
                $verdict = \App\Services\Premium::verifierOuverture($entrepriseOffre, $request->boolean('utiliser_credit'), $offre->id);
                if (!$verdict['ok']) {
                    return response()->json(\Illuminate\Support\Arr::except($verdict, ['ok']), 422);
                }
                $avecCredit = $verdict['credit'];
                if ($avecCredit && !\App\Services\Premium::consommer($entrepriseOffre, \App\Services\Premium::CREDITS_OFFRE, 'offre', $offre)) {
                    return response()->json(['message' => "Vos crédits ne suffisent plus pour rouvrir cette offre.", 'code' => 'limite_offres'], 422);
                }
            }

            $offre->update($validatedData);
            if ($lienMandat) {
                $offre->forceFill($lienMandat)->save();
            }
            if ($avecCredit) {
                $offre->forceFill(['credit_utilise' => true])->save();
            }
            // Lot 2.1 : date limite repoussée -> candidatures rouvertes (sauf clôture manuelle, définitive)
            if ($offre->cloture_notifiee_le && !$offre->cloturee_le && !$offre->candidaturesCloses()) {
                $offre->forceFill(['cloture_notifiee_le' => null])->save();
            }
            // Lot 2 : statut recalculé APRÈS la modification (les dates ont pu changer)
            $offre->dateverify();
            $enVerification = \App\Services\Moderation::verifierTexte($offre, $user);
            return response()->json([
                'message' => $enVerification
                    ? "Modification enregistrée. Notre équipe vérifie l'offre avant sa remise en ligne (sous 24 h)."
                    : 'Modification effectuée avec succès.',
                'en_verification' => $enVerification,
                'offre' => $offre,
            ], 200);
        }

        return response()->json(['message' => 'Accès non autorisé'], 403);
    }

    // Afficher candidatures par offre
    public function candidatoffre($id)
    {
        $user = Auth::user();

        if ($user->role !== 'entreprise' || !$user->entreprise) {
            return response()->json(['message' => 'Accès refusé.'], 403);
        }

        $offre = Offre::where('id', $id)
                      ->where('entreprise_id', $user->entreprise->id)
                      ->first();

        if (!$offre) {
            return response()->json(['message' => 'Offre introuvable ou ne vous appartient pas.'], 404);
        }

        $candidatures = Candidature::with(['user:id,email', 'user.profile', 'stage:id,candidature_id,statut'])
                                    ->withCount('notes') // lot 6.1 : notes internes de l'équipe
                                    ->where('offre_id', $offre->id)
                                    ->latest()
                                    ->get();
        $candidatures->each->setRelation('offre', $offre); // lot 6.1 : CV anonyme
        Profile::masquerPourRecruteur($candidatures); // ni genre ni âge pour le recruteur

        // « offre » reste le titre (format conservé) ; la relation n'est pas renvoyée
        $candidatures->each(fn ($c) => $c->makeHidden('offre'));
        return response()->json([
            'offre' => $offre->titre,
            'offre_id' => $offre->id,
            'cv_anonyme' => (bool) $offre->cv_anonyme,
            'type' => $offre->type,
            'candidatures' => $candidatures
        ]);
    }
    
/**
 * Page publique /offres : liste filtrée et paginée (rendue par le serveur, indexable).
 * Filtres : q (mot-clé), type, pays, ville, mode, experience, expirees=1, page, par_page (1 à 24, 4 par défaut).
 * Ordre : « À la une », puis candidatures ouvertes, puis expirées ; les plus récentes d'abord.
 */
public function toutesLesOffresPaginees(Request $request)
{
    $donnees = $request->validate([
        'q' => ['nullable', 'string', 'max:100'],
        'type' => ['nullable', 'string', \Illuminate\Validation\Rule::in([...Offre::TYPES, Offre::TYPE_PETIT_BOULOT])],
        'pays' => ['nullable', 'string', 'max:60'],
        'ville' => ['nullable', 'string', 'max:100'],
        'mode' => ['nullable', 'string', \Illuminate\Validation\Rule::in(Offre::MODES)],
        'experience' => ['nullable', 'string', \Illuminate\Validation\Rule::in(Offre::EXPERIENCES)],
        'expirees' => ['nullable', 'boolean'],
        'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        'par_page' => ['nullable', 'integer', 'min:1', 'max:24'],
    ]);
    $parPage = (int) ($donnees['par_page'] ?? 4);
    $page = (int) ($donnees['page'] ?? 1);
    $minuscule = fn (string $v) => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($v))) . '%';

    // Lot Confiance : seulement les offres visibles
    $requete = Offre::with(['entreprise:id,nom_entreprise,secteur_activite,localisation,logo', ...Offre::AVEC_AUTEUR])->visibles();
    // Pays et villes proposés dans les filtres : ceux des offres visibles (avant les filtres)
    $lieux = (clone $requete)->get(['pays', 'location', 'type']);

    if (!empty($donnees['type'])) $requete->where('type', $donnees['type']);
    if (!empty($donnees['pays'])) $requete->where('pays', $donnees['pays']);
    if (!empty($donnees['mode'])) $requete->where('mode_travail', $donnees['mode']);
    if (!empty($donnees['experience'])) $requete->where('experience', $donnees['experience']);
    if (!empty($donnees['ville'])) $requete->whereRaw('LOWER(location) LIKE ?', [$minuscule($donnees['ville'])]);
    if (!empty($donnees['q'])) {
        $terme = $minuscule($donnees['q']);
        $requete->where(fn ($r) => $r
            ->whereRaw('LOWER(titre) LIKE ?', [$terme])
            ->orWhereRaw('LOWER(description) LIKE ?', [$terme])
            ->orWhereRaw('LOWER(domaine) LIKE ?', [$terme])
            ->orWhereRaw('LOWER(location) LIKE ?', [$terme])
            ->orWhereRaw('LOWER(organisme) LIKE ?', [$terme])
            ->orWhereHas('entreprise', fn ($e) => $e->whereRaw('LOWER(nom_entreprise) LIKE ?', [$terme])));
    }

    // Le statut (ouverte / expirée) est calculé en PHP : on trie et on pagine après ce calcul
    $offres = $requete->latest()->get()->each->rafraichirStatut();
    if (empty($donnees['expirees'])) {
        $offres = $offres->filter(fn ($o) => $o->statut !== Offre::STATUT_EXPIRE);
    }
    $ordre = [Offre::STATUT_EN_COURS => 0, Offre::STATUT_EN_ATTENTE => 0, Offre::STATUT_EXPIRE => 1];
    $offres = $offres->sortBy(fn ($o) => [$o->estALaUne() ? 0 : 1, $ordre[$o->statut] ?? 1])->values();

    $total = $offres->count();
    $pageOffres = $offres->forPage($page, $parPage)->values()->map(fn ($offre) => [
        ...$offre->pourPublic()->toArray(),
        'entreprise_nom' => $offre->nomRecruteur() ?: 'Entreprise inconnue',
        'publie_par' => $offre->auteurPublic(),
    ]);
    $paginees = new \Illuminate\Pagination\LengthAwarePaginator($pageOffres, $total, $parPage, $page);

    return response()->json([
        ...$paginees->toArray(),
        'filtres_disponibles' => [
            'pays' => $lieux->pluck('pays')->filter()->unique()->sort(SORT_LOCALE_STRING)->values(),
            // Le lieu d'une bourse décrit des universités, pas une ville : il n'est pas proposé.
            // « Trondheim (NTNU), puis Finlande » donne « Trondheim » ; une même ville n'apparaît qu'une fois.
            'villes' => $lieux->where('type', '!=', 'bourse')->pluck('location')->filter()
                ->map(fn ($l) => trim(preg_split('/[,(]/u', $l)[0]))->filter()
                ->unique(fn ($v) => mb_strtolower($v))->sort(SORT_LOCALE_STRING)->values(),
        ],
    ]);
}
/**
 * Priorité 2 — page PUBLIQUE d'une offre (lien partageable sur WhatsApp,
 * LinkedIn... et indexable). Seules les informations publiques de
 * l'entreprise sont renvoyées.
 */
public function publique(string $id)
{
    $offre = Offre::with(['entreprise:id,nom_entreprise,secteur_activite,localisation,description,logo,linkedin,facebook,instagram,statut', ...Offre::AVEC_AUTEUR])
        ->find($id);

    // Offre inexistante, entreprise non validée (ou offre d'organisme incomplète) : rien à montrer
    if (!$offre || !$offre->estVisible()) {
        return response()->json(['message' => "Cette offre n'existe pas ou n'est plus disponible."], 404);
    }

    $offre->rafraichirStatut();
    $offre->pourPublic();
    $offre->entreprise?->makeHidden('statut');

    return response()->json([...$offre->toArray(), 'entreprise_nom' => $offre->nomRecruteur(), 'publie_par' => $offre->auteurPublic(),
        // Collecte automatique : nom du site officiel d'où vient l'annonce
        'source_nom' => $offre->source_offre_id ? $offre->source?->nom : null,
        // Lot 2.2 : taux et délai de réponse de l'entreprise (null sous 5 candidatures)
        'reactivite' => $offre->entreprise ? \App\Services\Reactivite::pour($offre->entreprise) : null]);
}

/**
 * Priorité 2 — page PUBLIQUE d'une entreprise validée, avec ses offres
 * (ouvertes d'abord). Renforce la confiance des candidats.
 */
public function entreprisePublique(string $id)
{
    $entreprise = Entreprise::where('id', $id)->where('statut', 'valider')
        ->first(['id', 'nom_entreprise', 'secteur_activite', 'localisation', 'pays', 'description', 'logo', 'linkedin', 'facebook', 'instagram', 'created_at']);

    if (!$entreprise) {
        return response()->json(['message' => "Cette entreprise n'existe pas."], 404);
    }

    $offres = $entreprise->offres()->where('moderation', Offre::MODERATION_PUBLIEE)
        // Lot A3.2 : un petit boulot déjà commencé n'est plus affiché
        ->where(fn ($q) => $q->where('type', '!=', Offre::TYPE_PETIT_BOULOT)->orWhere('debut_le', '>', now()))
        ->latest()->get();
    $offres->each->rafraichirStatut();
    $offres->each->pourPublic();

    return response()->json([
        'entreprise' => $entreprise,
        'offres' => $offres->sortBy(fn ($o) => $o->statut === 'expire' ? 1 : 0)->values(),
        // Point 15 : avis publiés (après modération)
        'avis' => AvisController::synthese($entreprise),
        // Lot 2.2 : taux et délai de réponse (null sous 5 candidatures)
        'reactivite' => \App\Services\Reactivite::pour($entreprise),
    ]);
}

/**
 * Lot 4 — Offres de l'entreprise connectée, les plus récentes d'abord,
 * avec le nombre de candidatures reçues par offre (et par statut).
 */
public function mesOffres()
{
    $entreprise = Auth::user()->entreprise;

    if (!$entreprise) {
        return response()->json(['message' => 'Aucune entreprise liée à ce compte.'], 403);
    }

    $offres = $entreprise->offres()
        // Lot A3.2 : les petits boulots ont leur propre page
        ->where('type', '!=', Offre::TYPE_PETIT_BOULOT)
        ->withCount([
            'candidatures',
            'candidatures as candidatures_en_attente_count' => fn ($q) => $q->where('status', Candidature::STATUS_EN_ATTENTE),
            // Lot 2.1 : candidatures sans réponse depuis plus de 10 jours
            'candidatures as candidatures_en_retard_count' => fn ($q) => self::enRetard($q),
        ])
        // Lot 11.1 : vues de la page publique
        ->withSum('vues as vues_total', 'vues')
        ->latest()
        ->get();

    $offres->each->rafraichirStatut(); // statut à jour, sans écriture en base

    return response()->json($offres);
}

/** Lot 2.1 : messages de la date limite de candidature */
private const MESSAGES_LIMITE = [
    'date_limite_candidature.after_or_equal' => "La date limite de candidature ne peut pas être dans le passé.",
    'date_limite_candidature.before_or_equal' => "La date limite de candidature doit être avant la date de fin.",
];

/** Lot 2.1 : candidatures sans réponse depuis plus de 10 jours (ni entretien, ni décision) */
private static function enRetard($q)
{
    return $q->whereIn('status', [Candidature::STATUS_EN_ATTENTE, Candidature::STATUS_VUE])
        ->where('created_at', '<=', now()->subDays(Candidature::JOURS_ALERTE));
}

/**
 * Lot 2.1 : clôture manuelle des candidatures (définitive). Les candidats sans
 * réponse recevront une réponse automatique dans 7 jours.
 */
public function cloturer(string $id)
{
    $offre = $this->offreGerable($id);
    if (!$offre) {
        return response()->json(['message' => "L'offre n'existe pas."], 404);
    }
    if ($offre->estPetitBoulot()) {
        return response()->json(['message' => 'Un petit boulot se clôt de lui-même au début de la mission.'], 422);
    }
    if ($offre->cloturee_le) {
        return response()->json(['message' => 'Les candidatures de cette offre sont déjà clôturées.'], 422);
    }
    $attente = \App\Services\RespectCandidat::cloturer($offre);
    $jours = \App\Services\RespectCandidat::JOURS_SURSIS;

    return response()->json([
        'message' => $attente
            ? ($attente === 1 ? '1 candidat attend' : "{$attente} candidats attendent") . " une réponse : vous avez {$jours} jours pour leur répondre. Ensuite, ils recevront une réponse automatique."
            : 'Candidatures clôturées.',
        'en_attente' => $attente,
        'offre' => $offre->fresh(),
    ]);
}

/** Lot 2.2 : réactivité de l'entreprise connectée (score, ou candidatures qui manquent) */
public function maReactivite()
{
    $entreprise = Auth::user()->entreprise;
    if (!$entreprise) {
        return response()->json(['message' => 'Aucune entreprise liée à ce compte.'], 403);
    }
    return response()->json(\App\Services\Reactivite::detail($entreprise));
}

/** Lot 2.1 : alerte du tableau de bord (candidatures sans réponse depuis plus de 10 jours) */
public function candidaturesEnRetard()
{
    $entreprise = Auth::user()->entreprise;
    if (!$entreprise) {
        return response()->json(['message' => 'Aucune entreprise liée à ce compte.'], 403);
    }
    $total = self::enRetard(Candidature::whereHas('offre', fn ($q) => $q->where('entreprise_id', $entreprise->id)
        ->where('type', '!=', Offre::TYPE_PETIT_BOULOT)))->count();

    return response()->json(['total' => $total, 'jours' => Candidature::JOURS_ALERTE]);
}

// les offre par entreprises 
public function countMyOffres()
{
    $user = Auth::user();

    // 🔒 Vérifie que l'utilisateur est bien une entreprise
    if ($user->role !== 'entreprise') {
        return response()->json([
            'message' => 'Seules les entreprises peuvent accéder à cette ressource.'
        ], 403);
    }

    // 🔍 Récupère l'entreprise liée à l'utilisateur connecté
    $entreprise = $user->entreprise;

    if (!$entreprise) {
        return response()->json([
            'message' => 'Entreprise introuvable pour cet utilisateur.'
        ], 404);
    }

    // 📊 Compte les offres liées à cette entreprise
    $nombreOffres = $entreprise->offres()->count();

    return response()->json([
        'entreprise_id' => $entreprise->id,
        'nom_entreprise' => $entreprise->nom_entreprise,
        'nombre_offres' => $nombreOffres
    ], 200);
}
// nombre candidature
public function countMyCandidatures()
{
    $user = Auth::user();

    //  Vérifie que l'utilisateur est une entreprise
    if ($user->role !== 'entreprise') {
        return response()->json([
            'message' => 'Seules les entreprises peuvent accéder à cette ressource.'
        ], 403);
    }

    // Récupère l'entreprise liée à l'utilisateur
    $entreprise = $user->entreprise;

    if (!$entreprise) {
        return response()->json([
            'message' => 'Entreprise introuvable.'
        ], 404);
    }

    //  Récupère tous les IDs d'offres de cette entreprise
    $offreIds = $entreprise->offres()->pluck('id');

    //  Compte toutes les candidatures liées à ces offres
    $nombreCandidatures = Candidature::whereIn('offre_id', $offreIds)->count();

    return response()->json([
        'entreprise_id' => $entreprise->id,
        'nom_entreprise' => $entreprise->nom_entreprise,
        'nombre_candidatures' => $nombreCandidatures
    ], 200);
}
// nombre de candidature valider
public function countValidatedCandidatures()
{
    $user = Auth::user();

    // 🔒 Vérifie que l'utilisateur est une entreprise
    if ($user->role !== 'entreprise') {
        return response()->json([
            'message' => 'Seules les entreprises peuvent accéder à cette ressource.'
        ], 403);
    }

    // 🔍 Récupère l'entreprise liée à l'utilisateur
    $entreprise = $user->entreprise;

    if (!$entreprise) {
        return response()->json([
            'message' => 'Entreprise introuvable.'
        ], 404);
    }

    // 📊 Récupère les IDs des offres de l'entreprise
    $offreIds = $entreprise->offres()->pluck('id');

    // 📥 Compte les candidatures validées
    $nombreValidees = Candidature::whereIn('offre_id', $offreIds)
        ->where('status', Candidature::STATUS_ACCEPTEE) // corrigé : était 'aceptee' (faute) -> toujours 0
        ->count();

    return response()->json([
        'entreprise_id' => $entreprise->id,
        'nom_entreprise' => $entreprise->nom_entreprise,
        'candidatures_validees' => $nombreValidees
    ], 200);
}
public function countRefusedCandidatures()
{
    $user = Auth::user();

    // 🔒 Vérifie que l'utilisateur est une entreprise
    if ($user->role !== 'entreprise') {
        return response()->json([
            'message' => 'Seules les entreprises peuvent accéder à cette ressource.'
        ], 403);
    }

    // 🔍 Récupère l'entreprise liée à l'utilisateur
    $entreprise = $user->entreprise;

    if (!$entreprise) {
        return response()->json([
            'message' => 'Entreprise introuvable.'
        ], 404);
    }

    // 📊 Récupère les IDs des offres de l'entreprise
    $offreIds = $entreprise->offres()->pluck('id');

    // 📥 Compte les candidatures refusées
    $nombreRefusees = Candidature::whereIn('offre_id', $offreIds)
        ->where('status', Candidature::STATUS_REFUSEE)
        ->count();

    return response()->json([
        'entreprise_id' => $entreprise->id,
        'nom_entreprise' => $entreprise->nom_entreprise,
        'candidatures_refusees' => $nombreRefusees
    ], 200);
}
}


