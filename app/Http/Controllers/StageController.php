<?php

namespace App\Http\Controllers;

use App\Models\Offre;
use App\Models\Stage;
use App\Models\SuiviStage;
use App\Services\DossierStage;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Points 5 et 5 bis — dossiers ouverts à l'acceptation d'une candidature,
 * pour le candidat et pour l'entreprise (mêmes adresses ; chacun ne voit
 * que ses propres dossiers). Nature : stage, emploi ou mission (freelance).
 *  convention : l'entreprise complète le document, les deux parties valident
 *  en_cours   : stage -> points d'étape commentés par le tuteur
 *  evalue     : terminé (évaluation, fin de contrat), attestation disponible
 */
class StageController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $requete = Stage::with(['offre:id,titre,type', 'entreprise:id,nom_entreprise', 'etudiant.profile'])->latest();

        if ($user->role === 'etudiant') {
            $requete->where('etudiant_id', $user->id);
        } elseif ($user->role === 'entreprise' && $user->entreprise) {
            $requete->where('entreprise_id', $user->entreprise->id);
        } else {
            return response()->json(['message' => 'Non autorisé.'], 403);
        }

        $role = $user->role;
        return response()->json($requete->get()->map(fn (Stage $s) => $this->resume($s, $role)));
    }

    public function show(Request $request, Stage $stage)
    {
        if (!$role = $this->role($request, $stage)) return $this->introuvable();
        return response()->json($this->detail($stage, $role));
    }

    /** Entreprise : complète la convention. Toute modification annule les validations déjà données. */
    public function convention(Request $request, Stage $stage)
    {
        if ($this->role($request, $stage) !== 'entreprise') return $this->introuvable();
        if ($stage->statut !== Stage::CONVENTION) return $this->refus('Le document est déjà validé par les deux parties.');

        $nature = $stage->natureOuStage();
        $donnees = $request->validate([
            'type_contrat' => [$nature === 'emploi' ? 'required' : 'prohibited', 'nullable', Rule::in(Stage::CONTRATS)],
            'date_debut' => 'required|date',
            // Emploi : date de fin seulement pour un CDD
            'date_fin' => $nature === 'emploi'
                ? ['nullable', 'required_if:type_contrat,CDD', 'date', 'after_or_equal:date_debut']
                : ['required', 'date', 'after_or_equal:date_debut'],
            'lieu' => [$nature === 'mission' ? 'nullable' : 'required', 'string', 'max:150'],
            'horaires' => 'nullable|string|max:150',
            'gratification' => 'nullable|numeric|min:0|max:999999999999',
            'devise' => ['nullable', 'required_with:gratification', Rule::in(Offre::DEVISES)],
            'missions' => 'required|string|max:3000',
            'tuteur_nom' => 'required|string|max:150',
            'tuteur_fonction' => 'nullable|string|max:150',
            'tuteur_email' => 'required|email|max:150',
            'tuteur_telephone' => 'nullable|string|max:30',
        ], [
            'date_fin.after_or_equal' => 'La date de fin doit suivre la date de début.',
            'date_fin.required_if' => 'Indiquez la date de fin du CDD.',
            'type_contrat.required' => 'Choisissez le type de contrat.',
            'type_contrat.prohibited' => 'Le type de contrat ne concerne que les emplois.',
            'devise.required_with' => 'Indiquez la devise de la gratification.',
            'tuteur_nom.required' => "Indiquez le nom du {$stage->libelle('responsable')}.",
            'tuteur_email.required' => "Indiquez l'email du {$stage->libelle('responsable')}.",
            'missions.required' => $nature === 'mission' ? 'Décrivez la mission et les livrables attendus.' : 'Décrivez les missions.',
            'lieu.required' => 'Indiquez le lieu de travail.',
        ]);
        if ($nature !== 'emploi') unset($donnees['type_contrat']);
        if ($nature === 'emploi' && ($donnees['type_contrat'] ?? null) !== 'CDD' && empty($donnees['date_fin'])) $donnees['date_fin'] = null;

        $stage->fill($donnees);
        if ($stage->isDirty()) {
            $stage->fill(['valide_entreprise_le' => null, 'valide_entreprise_par' => null, 'valide_etudiant_le' => null])->save();
        }

        return response()->json(['message' => ucfirst($stage->libelle('document')) . ' enregistrée.', 'stage' => $this->detail($stage->fresh(), 'entreprise')]);
    }

    /** Validation électronique (date et heure enregistrées) ; les deux validations ouvrent le stage. */
    public function valider(Request $request, Stage $stage)
    {
        if (!$role = $this->role($request, $stage)) return $this->introuvable();
        $document = $stage->libelle('document');
        if ($stage->statut !== Stage::CONVENTION) return $this->refus("Cette {$document} ne peut plus être validée.");
        if ($stage->champsManquants()) return $this->refus("La {$document} n'est pas complète : l'entreprise doit d'abord la remplir.");

        if ($role === 'entreprise') {
            $request->validate(['signataire' => 'required|string|max:150'], ['signataire.required' => 'Indiquez le nom de la personne qui valide.']);
            $stage->update(['valide_entreprise_le' => now(), 'valide_entreprise_par' => trim((string) $request->input('signataire'))]);
        } else {
            $stage->update(['valide_etudiant_le' => now()]);
        }

        $stage->load('offre', 'entreprise.user', 'etudiant.profile');
        $entreprise = $stage->entreprise->nom_entreprise;
        $stagiaire = DossierStage::nomStagiaire($stage);

        $Document = ucfirst($document);
        $titre = $stage->offre->titre;
        $estStage = $stage->natureOuStage() === 'stage';

        if ($stage->conventionValidee()) {
            $stage->update(['statut' => Stage::EN_COURS]);
            $lignes = ["La {$document} « {$titre} » est validée par {$entreprise} et {$stagiaire}.", 'Vous pouvez la télécharger depuis le dossier.'];
            DossierStage::versEtudiant($stage, "{$Document} validée", "Votre {$document} est validée, bon courage !",
                [...$lignes, ...($estStage ? ["Pendant le stage, écrivez vos points d'étape : votre tuteur les commentera."] : [])], 'Ouvrir mon dossier');
            DossierStage::versEntreprise($stage, "{$Document} validée : {$stagiaire}", "La {$document} est validée",
                [...$lignes, ...($estStage ? ["Le stagiaire écrira ses points d'étape ; vous pourrez les commenter."] : [])], 'Ouvrir le dossier');
        } elseif ($role === 'entreprise') {
            DossierStage::versEtudiant($stage, "Votre {$document} est prête", "Votre {$document} est prête à valider", [
                "{$entreprise} a complété et validé la {$document} « {$titre} ».",
                'Relisez-la (dates, lieu, missions, conditions) puis validez-la à votre tour.',
            ], 'Relire et valider');
        } else {
            DossierStage::versEntreprise($stage, "{$Document} validée par {$stagiaire}", "{$stagiaire} a validé la {$document}", [
                "{$stagiaire} a validé la {$document} « {$titre} ». Il ne manque plus que votre validation.",
            ], 'Valider la ' . $document);
        }

        return response()->json([
            'message' => $stage->statut === Stage::EN_COURS ? "{$Document} validée par les deux parties." : 'Validation enregistrée.',
            'stage' => $this->detail($stage->fresh(), $role),
        ]);
    }

    public function conventionPdf(Request $request, Stage $stage)
    {
        if (!$this->role($request, $stage)) return $this->introuvable();
        if ($stage->statut === Stage::ANNULE) return $this->refus('Ce dossier est annulé.');

        return match ($stage->natureOuStage()) {
            'emploi' => $this->pdf('stages.embauche', $stage, 'confirmation-d-embauche'),
            'mission' => $this->pdf('stages.mission', $stage, 'fiche-de-mission'),
            default => $this->pdf('stages.convention', $stage, 'convention-de-stage'),
        };
    }

    /** Stagiaire : point d'étape (ce qui a été fait, appris, difficultés) */
    public function ajouterSuivi(Request $request, Stage $stage)
    {
        if ($this->role($request, $stage) !== 'etudiant') return $this->introuvable();
        if ($stage->natureOuStage() !== 'stage') return $this->refus('Les points d’étape concernent les stages.');
        if ($stage->statut !== Stage::EN_COURS) return $this->refus('Les points d’étape s’écrivent pendant le stage.');

        $donnees = $request->validate(['titre' => 'required|string|max:100', 'contenu' => 'required|string|max:3000'],
            ['titre.required' => 'Donnez un titre (ex. « Semaine 2 »).', 'contenu.required' => 'Écrivez votre point d’étape.']);
        if ($stage->suivis()->count() >= 60) return $this->refus('Nombre maximal de points d’étape atteint.');

        $suivi = $stage->suivis()->create($donnees);
        $stage->load('offre', 'entreprise.user', 'etudiant.profile');
        $stagiaire = DossierStage::nomStagiaire($stage);
        DossierStage::versEntreprise($stage, "Nouveau point d'étape de {$stagiaire}", 'Nouveau point d’étape', [
            "{$stagiaire} a ajouté un point d'étape « {$suivi->titre} » pour le stage « {$stage->offre->titre} ».",
            'Un commentaire du tuteur aide le stagiaire à progresser.',
        ], 'Lire et commenter');

        return response()->json(['message' => 'Point d’étape ajouté.', 'stage' => $this->detail($stage->fresh(), 'etudiant')], 201);
    }

    /** Entreprise (tuteur) : commente un point d'étape */
    public function commenter(Request $request, Stage $stage, SuiviStage $suivi)
    {
        if ($this->role($request, $stage) !== 'entreprise' || $suivi->stage_id !== $stage->id) return $this->introuvable();
        if (!in_array($stage->statut, [Stage::EN_COURS, Stage::EVALUE], true)) return $this->refus('Ce stage n’accepte plus de commentaires.');

        $donnees = $request->validate(['commentaire' => 'required|string|max:2000'], ['commentaire.required' => 'Écrivez un commentaire.']);
        $suivi->update(['commentaire' => $donnees['commentaire'], 'commente_le' => now()]);

        $stage->load('offre', 'entreprise.user', 'etudiant.profile');
        DossierStage::versEtudiant($stage, 'Votre tuteur a commenté votre point d’étape', 'Nouveau commentaire de votre tuteur', [
            "Votre point d'étape « {$suivi->titre} » a reçu un commentaire de {$stage->entreprise->nom_entreprise}.",
        ], 'Lire le commentaire');

        return response()->json(['message' => 'Commentaire enregistré.', 'stage' => $this->detail($stage->fresh(), 'entreprise')]);
    }

    /**
     * Entreprise : clôture du dossier. Stage et mission : évaluation (grille + appréciation) ;
     * emploi : simple fin de contrat. Délivre l'attestation avec son code de vérification.
     */
    public function evaluer(Request $request, Stage $stage)
    {
        if ($this->role($request, $stage) !== 'entreprise') return $this->introuvable();
        $periode = $stage->libelle('periode');
        if ($stage->statut !== Stage::EN_COURS) return $this->refus("Seul un {$periode} en cours peut être clôturé.");
        if (!$stage->date_debut || $stage->date_debut->isFuture()) return $this->refus("Le {$periode} n'a pas encore commencé.");

        $criteres = array_keys($stage->criteres());
        $avecEvaluation = (bool) $criteres;
        $regles = ['date_fin_effective' => ['required', 'date', 'after_or_equal:' . $stage->date_debut->toDateString(), 'before_or_equal:today']]
            // Lot 7.1 : compétences confirmées (facultatif)
            + \App\Services\ExperiencesVerifiees::regles(\App\Models\ExperienceVerifiee::MAX_COMPETENCES);
        if ($avecEvaluation) {
            $regles += ['appreciation' => 'required|string|max:1500', 'recommande' => 'required|boolean'];
            foreach ($criteres as $c) $regles["notes.$c"] = 'required|integer|between:1,4';
        }

        $donnees = $request->validate($regles, [
            'date_fin_effective.before_or_equal' => "La date de fin réelle ne peut pas être dans le futur : clôturez le {$periode} une fois terminé.",
            'date_fin_effective.after_or_equal' => "La date de fin réelle doit suivre le début du {$periode}.",
            'notes.*.required' => 'Notez chaque critère.',
            'appreciation.required' => 'Écrivez une appréciation générale.',
        ] + \App\Services\ExperiencesVerifiees::messages(\App\Models\ExperienceVerifiee::MAX_COMPETENCES));

        $evaluation = null;
        if ($avecEvaluation) {
            $notes = [];
            foreach ($criteres as $c) $notes[$c] = (int) $donnees['notes'][$c];
            $evaluation = ['notes' => $notes, 'appreciation' => $donnees['appreciation'], 'recommande' => (bool) $donnees['recommande']];
        }

        $stage->update([
            'statut' => Stage::EVALUE,
            'date_fin_effective' => $donnees['date_fin_effective'],
            'evaluation' => $evaluation,
            'evalue_le' => now(),
            'attestation_code' => Stage::nouveauCode(),
        ]);

        $stage->load('offre', 'entreprise.user', 'etudiant.profile');
        $experience = \App\Services\ExperiencesVerifiees::depuisStage($stage, $donnees['competences'] ?? []);
        $attestation = $stage->libelle('attestation');
        DossierStage::versEtudiant($stage, "Votre {$attestation} est disponible", "Votre {$periode} est terminé : votre {$attestation} est prête", [
            $avecEvaluation
                ? "{$stage->entreprise->nom_entreprise} a évalué votre {$periode} « {$stage->offre->titre} »."
                : "{$stage->entreprise->nom_entreprise} a clôturé votre contrat « {$stage->offre->titre} ».",
            "Téléchargez votre {$attestation} : elle porte un code que tout recruteur peut vérifier en ligne.",
            ...($experience ? [$experience->competences
                ? 'Compétences confirmées par l\'entreprise : ' . implode(', ', $experience->competences) . '. Elles apparaissent dans votre profil avec le badge « Vérifié par NimbaJobs ».'
                : 'Cette expérience apparaît dans votre profil avec le badge « Vérifié par NimbaJobs ».'] : []),
            "Aidez les prochains candidats : donnez votre avis sur {$stage->entreprise->nom_entreprise} depuis votre dossier (il est publié sans votre nom).",
        ], 'Voir mon dossier');

        return response()->json(['message' => ucfirst($attestation) . ' délivrée.', 'stage' => $this->detail($stage->fresh(), 'entreprise')]);
    }

    public function attestation(Request $request, Stage $stage)
    {
        if (!$this->role($request, $stage)) return $this->introuvable();
        if ($stage->statut !== Stage::EVALUE) return $this->refus("L'attestation sera disponible une fois le {$stage->libelle('periode')} clôturé.");

        return $this->pdf('stages.attestation', $stage, \Illuminate\Support\Str::slug($stage->libelle('attestation')));
    }

    public function annuler(Request $request, Stage $stage)
    {
        if (!$role = $this->role($request, $stage)) return $this->introuvable();
        if (!in_array($stage->statut, [Stage::CONVENTION, Stage::EN_COURS], true)) return $this->refus('Ce dossier ne peut plus être annulé.');

        $donnees = $request->validate(['motif' => 'required|string|max:500'], ['motif.required' => "Indiquez le motif de l'annulation."]);
        $stage->update(['statut' => Stage::ANNULE, 'annule_le' => now(), 'motif_annulation' => $donnees['motif']]);

        $stage->load('offre', 'entreprise.user', 'etudiant.profile');
        $periode = $stage->libelle('periode');
        $lignes = ["Le {$periode} « {$stage->offre->titre} » a été annulé.", "Motif : {$donnees['motif']}"];
        if ($role === 'entreprise') {
            DossierStage::versEtudiant($stage, "Votre {$periode} a été annulé", ucfirst($periode) . ' annulé par l’entreprise', $lignes, 'Voir le dossier');
        } else {
            $nom = DossierStage::nomStagiaire($stage);
            DossierStage::versEntreprise($stage, ucfirst($periode) . " annulé par {$nom}", ucfirst($periode) . " annulé par {$nom}", $lignes, 'Voir le dossier');
        }

        return response()->json(['message' => ucfirst($periode) . ' annulé.', 'stage' => $this->detail($stage->fresh(), $role)]);
    }

    /** Page publique /verifier/CODE : confirme qu'une attestation a bien été émise (sans l'évaluation) */
    public function verifier(string $code)
    {
        $propre = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
        $stage = strlen($propre) === 12
            ? Stage::with(['offre:id,titre,type', 'entreprise:id,nom_entreprise', 'etudiant.profile'])
                ->where('attestation_code', $propre)->where('statut', Stage::EVALUE)->first()
            : null;

        if (!$stage) {
            return response()->json(['valide' => false, 'message' => 'Aucune attestation ne correspond à ce code.'], 404);
        }

        return response()->json([
            'valide' => true,
            'code' => Stage::formaterCode($stage->attestation_code),
            'stagiaire' => DossierStage::nomStagiaire($stage),
            'entreprise' => $stage->entreprise->nom_entreprise,
            'entreprise_id' => $stage->entreprise->id,
            'intitule' => $stage->offre->titre,
            'type' => $stage->offre->type,
            'nature' => $stage->natureOuStage(),
            'document' => $stage->libelle('attestation'),
            'type_contrat' => $stage->type_contrat,
            'date_debut' => $stage->date_debut?->toDateString(),
            'date_fin' => ($stage->date_fin_effective ?? $stage->date_fin)?->toDateString(),
            'emise_le' => $stage->evalue_le?->toDateString(),
        ]);
    }

    // ------------------------------------------------------------------

    /** 'etudiant' | 'entreprise' si le dossier appartient à l'utilisateur, sinon null */
    private function role(Request $request, Stage $stage): ?string
    {
        $user = $request->user();
        if ($user->role === 'etudiant' && $stage->etudiant_id === $user->id) return 'etudiant';
        if ($user->role === 'entreprise' && $user->entreprise && $stage->entreprise_id === $user->entreprise->id) return 'entreprise';
        return null;
    }

    private function resume(Stage $s, string $role): array
    {
        $p = $s->etudiant?->profile;
        return [
            'id' => $s->id,
            'statut' => $s->statut,
            'nature' => $s->natureOuStage(),
            'type_contrat' => $s->type_contrat,
            'offre' => ['id' => $s->offre?->id, 'titre' => $s->offre?->titre, 'type' => $s->offre?->type],
            'entreprise' => ['id' => $s->entreprise?->id, 'nom' => $s->entreprise?->nom_entreprise],
            'stagiaire' => ['prenom' => $p?->prenom, 'nom' => $p?->nom],
            'date_debut' => $s->date_debut?->toDateString(),
            'date_fin' => ($s->date_fin_effective ?? $s->date_fin)?->toDateString(),
            'valide_entreprise' => $s->valide_entreprise_le !== null,
            'valide_etudiant' => $s->valide_etudiant_le !== null,
            'a_faire' => $this->aFaire($s, $role),
            'created_at' => $s->created_at?->toIso8601String(),
        ];
    }

    private function detail(Stage $s, string $role): array
    {
        $s->loadMissing(['offre:id,titre,type', 'entreprise:id,nom_entreprise,localisation', 'etudiant.profile', 'suivis']);
        $p = $s->etudiant?->profile;

        return [
            ...$this->resume($s, $role),
            'role' => $role,
            'convention' => $s->only(['type_contrat', 'lieu', 'horaires', 'gratification', 'devise', 'missions', 'tuteur_nom', 'tuteur_fonction', 'tuteur_email', 'tuteur_telephone'])
                + ['date_debut' => $s->date_debut?->toDateString(), 'date_fin' => $s->date_fin?->toDateString()],
            'champs_manquants' => $s->champsManquants(),
            'valide_entreprise_le' => $s->valide_entreprise_le?->toIso8601String(),
            'valide_entreprise_par' => $s->valide_entreprise_par,
            'valide_etudiant_le' => $s->valide_etudiant_le?->toIso8601String(),
            // Coordonnées utiles au tuteur ; jamais le genre ni la date de naissance
            'stagiaire' => [
                'prenom' => $p?->prenom, 'nom' => $p?->nom, 'email' => $s->etudiant?->email, 'telephone' => $p?->telephone,
                'etablissement' => $p?->etablissement, 'filiere' => $p?->filiere, 'niveau_etude' => $p?->niveau_etude,
            ],
            'entreprise' => ['id' => $s->entreprise?->id, 'nom' => $s->entreprise?->nom_entreprise, 'localisation' => $s->entreprise?->localisation],
            'suivis' => $s->suivis->map(fn ($x) => $x->only(['id', 'titre', 'contenu', 'commentaire']) + [
                'created_at' => $x->created_at?->toIso8601String(), 'commente_le' => $x->commente_le?->toIso8601String(),
            ])->values(),
            'peut_evaluer' => $s->statut === Stage::EN_COURS && $s->date_debut !== null && !$s->date_debut->isFuture(),
            'date_fin_effective' => $s->date_fin_effective?->toDateString(),
            'evaluation' => $s->evaluation,
            // Lot 7.1 : compétences à cocher à la clôture (celles du profil) et compétences confirmées
            'competences_proposees' => $role === 'entreprise' ? \App\Services\ExperiencesVerifiees::proposees($s->etudiant) : [],
            'competences_confirmees' => \App\Models\ExperienceVerifiee::where('source', 'stage')->where('source_id', $s->id)->value('competences') ?? [],
            'evalue_le' => $s->evalue_le?->toIso8601String(),
            'attestation_code' => Stage::formaterCode($s->attestation_code),
            'annule_le' => $s->annule_le?->toIso8601String(),
            'motif_annulation' => $s->motif_annulation,
            'criteres' => (object) $s->criteres(),
            'notes' => Stage::NOTES,
            'contrats' => Stage::CONTRATS,
            'libelles' => Stage::LIBELLES[$s->natureOuStage()],
            // Point 15 : avis sur l'entreprise. Le candidat voit le sien (quel que soit son statut) ;
            // l'entreprise ne voit que l'avis publié, pour y répondre.
            'avis' => $role === 'etudiant'
                ? AvisController::pourAuteur($s->avis)
                : ($s->avis?->statut === \App\Models\AvisEntreprise::PUBLIE ? $s->avis->load('stage.offre')->publique() : null),
            'peut_donner_avis' => $role === 'etudiant' && $s->statut === Stage::EVALUE && $s->avis?->statut !== \App\Models\AvisEntreprise::PUBLIE,
            'criteres_avis' => \App\Models\AvisEntreprise::CRITERES,
        ];
    }

    /** Prochaine action attendue de l'utilisateur (affichée dans les listes) */
    private function aFaire(Stage $s, string $role): ?string
    {
        $document = $s->libelle('document');
        return match (true) {
            $s->statut === Stage::CONVENTION && $role === 'entreprise' && (bool) $s->champsManquants() => "Compléter la {$document}",
            $s->statut === Stage::CONVENTION && $role === 'entreprise' && !$s->valide_entreprise_le => "Valider la {$document}",
            $s->statut === Stage::CONVENTION && $role === 'etudiant' && !$s->champsManquants() && !$s->valide_etudiant_le => "Valider la {$document}",
            // Fin prévue atteinte (un CDI n'a pas de fin prévue)
            $s->statut === Stage::EN_COURS && $role === 'entreprise' && $s->date_fin !== null && !$s->date_fin->isFuture() => $s->libelle('cloture'),
            $s->statut === Stage::EVALUE && $role === 'etudiant' && !$s->avis => 'Donner mon avis sur l’entreprise',
            $s->statut === Stage::EVALUE && $role === 'etudiant' && $s->avis?->statut === \App\Models\AvisEntreprise::REFUSE => 'Corriger mon avis',
            $s->statut === Stage::EVALUE && $role === 'entreprise' && $s->avis?->statut === \App\Models\AvisEntreprise::PUBLIE && !$s->avis->reponse => 'Répondre à l’avis',
            default => null,
        };
    }

    private function pdf(string $vue, Stage $stage, string $prefixe)
    {
        $stage->loadMissing(['offre', 'entreprise', 'etudiant.profile']);
        $donnees = [
            'stage' => $stage,
            'stagiaire' => DossierStage::nomStagiaire($stage),
            'profil' => $stage->etudiant?->profile,
            'urlVerification' => config('app.front_url') . '/verifier/' . Stage::formaterCode($stage->attestation_code),
        ];

        return Pdf::loadView($vue, $donnees)->setPaper('a4')
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isFontSubsettingEnabled' => true])
            ->download($prefixe . '-' . Str::slug(DossierStage::nomStagiaire($stage)) . '.pdf');
    }

    private function introuvable()
    {
        return response()->json(['message' => 'Dossier de stage introuvable.'], 404);
    }

    private function refus(string $message)
    {
        return response()->json(['message' => $message], 422);
    }
}
