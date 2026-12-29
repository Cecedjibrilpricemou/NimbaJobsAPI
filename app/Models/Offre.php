<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Offre extends Model
{
    // Valeurs possibles de la colonne "statut" (enum en base)
    public const STATUT_EN_ATTENTE = 'en_attente'; // pas encore commencée
    public const STATUT_EN_COURS   = 'en_cours';   // période de stage en cours
    public const STATUT_EXPIRE     = 'expire';     // date de fin dépassée

    /** Types d'offres (priorité 2 : pas seulement des stages ; lot 3 : bourses) */
    public const TYPES = ['stage', 'emploi', 'alternance', 'freelance', 'bourse'];

    /**
     * Lot A3.2 : petite mission (1 heure à 30 jours) publiée par un particulier
     * à l'identité vérifiée, ou par une entreprise validée. Elle a son propre
     * formulaire (PetitBoulotController) : elle n'est pas dans TYPES.
     */
    public const TYPE_PETIT_BOULOT = 'petit_boulot';

    /** Catégories d'un petit boulot (code => libellé) */
    public const CATEGORIES = [
        'menage' => 'Ménage',
        'demenagement' => 'Déménagement',
        'cours' => 'Cours et soutien scolaire',
        'livraison' => 'Livraison et courses',
        'bricolage' => 'Bricolage',
        'jardinage' => 'Jardinage',
        'garde_enfants' => "Garde d'enfants",
        'evenementiel' => 'Événementiel',
        'informatique' => 'Saisie et informatique',
        'autre' => 'Autre',
    ];

    /** Période du montant d'un petit boulot */
    public const PERIODES_PETIT_BOULOT = ['heure', 'jour', 'mission'];

    /** Ce que couvre une bourse */
    public const COUVERTURES = ['scolarite', 'allocation', 'logement', 'voyage', 'assurance'];

    /**
     * Expérience demandée (vide = non précisé) :
     * debutant = 0 à 2 ans, intermediaire = 2 à 5 ans, confirme = 5 à 10 ans, cadre = plus de 10 ans.
     */
    public const EXPERIENCES = ['debutant', 'intermediaire', 'confirme', 'cadre'];

    /**
     * Lien de candidature externe : adresse complète en https uniquement
     * (pas de javascript:, http:, mailto:...). Vide = on postule sur Nimba Jobs.
     */
    public static function regleLien(bool $obligatoire = false): array
    {
        return [$obligatoire ? 'required' : 'nullable', 'string', 'max:500', 'url:https'];
    }

    /**
     * Ajuste les champs selon le type : une bourse n'a ni rémunération ni mode
     * de travail (valeur par défaut gardée en base) ; seule une bourse a une couverture.
     */
    public static function preparerSelonType(array $donnees, string $type): array
    {
        if ($type !== 'bourse') {
            $donnees = [...$donnees, 'couverture' => null];

            // Lot Confiance : sans montant, ni salaire, ni fourchette, ni devise, ni période
            if (array_key_exists('remuneration', $donnees)) {
                $donnees = $donnees['remuneration'] === 'montant'
                    ? [...$donnees, 'salaire_max' => $donnees['salaire_max'] ?? null]
                    : [...$donnees, 'salaire' => null, 'salaire_max' => null, 'devise' => null, 'salaire_periode' => null];
            }

            return $donnees;
        }

        $couverture = array_values(array_unique($donnees['couverture'] ?? []));

        // Lot 2.1 : pour une bourse, la date de fin est la date limite de candidature
        return [...$donnees, 'salaire' => null, 'salaire_max' => null, 'salaire_periode' => null, 'remuneration' => null,
                'devise' => null, 'mode_travail' => 'sur_site', 'couverture' => $couverture ?: null,
                'date_limite_candidature' => $donnees['date_fin'] ?? null];
    }

    /** Lot Confiance : rémunération affichée (montant, à négocier, non rémunéré pour un stage) */
    public const REMUNERATIONS = ['montant', 'a_negocier', 'non_remunere'];

    /** Période du montant */
    public const PERIODES = ['mois', 'jour', 'mission'];

    /** État de vérification de l'offre */
    public const MODERATION_PUBLIEE = 'publiee';
    public const MODERATION_EN_VERIFICATION = 'en_verification';
    public const MODERATION_RETIREE = 'retiree';

    /**
     * Rémunération obligatoire (sauf bourse) : un montant ou une fourchette avec
     * devise et période, ou « à négocier » ; un stage peut aussi être « non rémunéré ».
     */
    public static function reglesRemuneration(string $type): array
    {
        if ($type === 'bourse') {
            return [];
        }

        $choix = $type === 'stage' ? self::REMUNERATIONS : ['montant', 'a_negocier'];

        return [
            'remuneration' => ['required', \Illuminate\Validation\Rule::in($choix)],
            'salaire' => ['required_if:remuneration,montant', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'salaire_max' => ['nullable', 'numeric', 'max:9999999999', 'gte:salaire'],
            'salaire_periode' => ['required_if:remuneration,montant', 'nullable', \Illuminate\Validation\Rule::in(self::PERIODES)],
            'devise' => ['required_if:remuneration,montant', 'nullable', \Illuminate\Validation\Rule::in(self::DEVISES)],
        ];
    }

    /** Messages d'erreur de la rémunération */
    public const MESSAGES_REMUNERATION = [
        'remuneration.required' => 'Indiquez la rémunération : un montant ou « à négocier ».',
        'remuneration.in' => 'Choix de rémunération non valide pour ce type d\'offre.',
        'salaire.required_if' => 'Indiquez le montant de la rémunération.',
        'salaire_max.gte' => 'Le maximum doit être supérieur ou égal au minimum.',
        'salaire_periode.required_if' => 'Indiquez si le montant est par mois, par jour ou par mission.',
        'devise.required_if' => 'Choisissez la devise de la rémunération.',
    ];

    /** Messages d'erreur du lien et de l'organisme */
    public const MESSAGES_LIEN = [
        'lien_candidature.required' => 'Ajoutez le lien de la page où les candidats postulent.',
        'lien_candidature.url' => 'Le lien doit être une adresse complète qui commence par https://',
        'lien_candidature.max' => 'Le lien est trop long (500 caractères au maximum).',
        'organisme.required' => "Indiquez le nom de l'organisme qui recrute.",
    ];

    /** Mode de travail */
    public const MODES = ['sur_site', 'hybride', 'teletravail'];

    /** Devises acceptées pour la rémunération (codes ISO 4217) */
    public const DEVISES = [
        'XOF', 'XAF', 'GNF', 'NGN', 'GHS', 'KES', 'MAD', 'DZD', 'TND', 'EGP', 'ZAR', 'CDF', 'RWF', 'UGX', 'TZS',
        'ETB', 'MGA', 'MRU', 'SLE', 'LRD', 'GMD', 'CVE', 'BIF', 'DJF', 'ERN', 'SZL', 'LSL', 'NAD', 'BWP', 'MWK',
        'MZN', 'ZMW', 'AOA', 'KMF', 'MUR', 'SCR', 'SDG', 'SSP', 'SOS', 'LYD', 'STN', 'EUR', 'USD',
    ];

    /**
     * Règles communes à la création et à la modification d'une offre.
     * Bourse : pays d'études obligatoire (partout dans le monde, Support\Pays),
     * ville facultative, ni mode de travail ni rémunération, mais ce que couvre
     * la bourse. Les autres offres restent en Afrique (ProfilCandidat::PAYS).
     */
    public static function reglesLieu(?string $type = null): array
    {
        if ($type === 'bourse') {
            return [
                'pays' => ['required', \Illuminate\Validation\Rule::in(\App\Support\Pays::monde())],
                'location' => 'nullable|string|max:255',
                // Les doublons éventuels sont retirés par preparerSelonType()
                'couverture' => ['nullable', 'array', 'max:10'],
                'couverture.*' => [\Illuminate\Validation\Rule::in(self::COUVERTURES)],
            ];
        }

        return [
            'pays' => ['required', \Illuminate\Validation\Rule::in(\App\Support\ProfilCandidat::PAYS)],
            'mode_travail' => ['required', \Illuminate\Validation\Rule::in(self::MODES)],
            // En télétravail la ville est facultative
            'location' => 'required_unless:mode_travail,teletravail|nullable|string|max:255',
            // La devise est contrôlée avec la rémunération (reglesRemuneration)
        ];
    }

    /**
     * Détails internes de la vérification : visibles de l'admin seulement
     * (le motif d'une détection ne doit pas apprendre aux fraudeurs quels mots éviter).
     */
    protected $hidden = ['moderation_motif', 'signaux_acceptes', 'moderation_decide_par', 'auteur', 'mandat', 'lien_verifie_le', 'lien_mort_le', 'retrait_collecte'];

    /** Lot 2.1 : état des candidatures, calculé pour le front */
    protected $appends = ['candidatures_closes', 'limite_candidature', 'a_la_une', 'pour_client'];

    /** Valeur par défaut aussi en mémoire (sinon null juste après un create) */
    protected $attributes = ['moderation' => self::MODERATION_PUBLIEE, 'client_confidentiel' => false];

    protected $fillable = [
        'entreprise_id',
        'organisme',
        'titre',
        'type',
        'domaine',
        'niveau_requis',
        'experience',
        'lien_candidature',
        'couverture',
        'description',
        'location',
        'pays',
        'mode_travail',
        'salaire',
        'remuneration',
        'salaire_max',
        'salaire_periode',
        'devise',
        'statut',
        'duree',
        'date_fin',
        'date_debut',
        'date_limite_candidature', // lot 2.1 : facultative, à défaut la date de début
        'cv_anonyme', // lot 6.1 : identité cachée jusqu'à l'entretien
        // Lot A3.2 : petits boulots (user_id n'est jamais rempli depuis une requête)
        'categorie',
        'quartier',
        'nombre_personnes',
        'debut_le',
        'fin_le',
    ];

    /**
     * Les dates sont manipulées comme des objets Carbon, mais restent
     * sérialisées au format "AAAA-MM-JJ" en JSON (format attendu par le front).
     * (Remplace l'ancien "$dates", déprécié depuis Laravel 10.)
     */
    protected function casts(): array
    {
        return [
            'date_debut' => 'date:Y-m-d',
            'date_fin'   => 'date:Y-m-d',
            'date_limite_candidature' => 'date:Y-m-d',
            'cloturee_le' => 'datetime',
            'cv_anonyme' => 'boolean',
            'client_confidentiel' => 'boolean', // lot C2 : le nom du client n'est jamais montré
            'a_la_une_jusqu_au' => 'datetime',
            'cloture_notifiee_le' => 'datetime',
            'salaire'    => 'decimal:2',
            'salaire_max' => 'decimal:2',
            'couverture' => 'array',
            'signaux_acceptes' => 'array',
            'moderation_decide_le' => 'datetime',
            'lien_verifie_le' => 'datetime',
            'lien_mort_le' => 'date',
            'debut_le' => 'datetime',
            'fin_le' => 'datetime',
            'nombre_personnes' => 'integer',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    /** Lot C2 : mandat du cabinet (le besoin d'un client) */
    public function mandat(): BelongsTo
    {
        return $this->belongsTo(Mandat::class);
    }

    /**
     * Lot C2 : pour quel client le cabinet recrute, tel que le public le voit.
     * null sans mandat ; jamais de nom si le client est confidentiel.
     */
    public function getPourClientAttribute(): ?array
    {
        if (!$this->mandat_id) {
            return null;
        }
        if ($this->client_confidentiel) {
            return ['confidentiel' => true, 'nom' => null];
        }
        $nom = $this->mandat?->client?->nom;
        return $nom ? ['confidentiel' => false, 'nom' => $nom] : null;
    }

    /** Lot A3.2 : particulier qui a publié le petit boulot (caché dans le JSON, voir auteurPublic) */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function estPetitBoulot(): bool
    {
        return $this->type === self::TYPE_PETIT_BOULOT;
    }

    /** On postule sur le site de l'organisme (lien externe, ou offre sans entreprise inscrite) */
    public function seCandidateAilleurs(): bool
    {
        return !$this->estPetitBoulot() && (!empty($this->lien_candidature) || !$this->entreprise_id);
    }

    /**
     * Ce que le public voit de la personne qui publie : prénom, initiale du nom
     * et ville, jamais l'email ni le nom complet. Null si ce n'est pas un particulier.
     */
    public function auteurPublic(): ?array
    {
        if (!$this->user_id) {
            return null;
        }
        $profil = $this->auteur?->profile;

        return [
            'nom' => self::nomCourt($profil?->prenom, $profil?->nom),
            'ville' => $profil?->ville ?: null,
            // Un particulier ne peut publier qu'après la vérification de sa pièce
            'identite_verifiee' => true,
        ];
    }

    /** « Mariama D. » */
    public static function nomCourt(?string $prenom, ?string $nom): string
    {
        $prenom = trim((string) $prenom);
        $initiale = mb_strtoupper(mb_substr(trim((string) $nom), 0, 1));

        return trim($prenom . ($initiale !== '' ? " {$initiale}." : '')) ?: 'Particulier';
    }

    /** Relations à charger pour afficher auteurPublic() sans requête en plus */
    // Lot C2 : mandat et client chargés d'avance pour « pour_client » (sans requête par offre)
    /**
     * Champs de gestion interne retirés des réponses publiques (visiteurs,
     * candidats) : compte auteur, mandat du cabinet, décision de modération,
     * crédit utilisé, date d'envoi des clôtures.
     */
    public const CHAMPS_INTERNES = ['user_id', 'mandat_id', 'moderation', 'moderation_decision', 'moderation_decide_le', 'credit_utilise', 'cloture_notifiee_le', 'source_offre_id',
        'lien_verifie_le', 'lien_mort_le', 'retrait_collecte'];

    /** Version publique de l'offre (sans CHAMPS_INTERNES) */
    public function pourPublic(): static
    {
        return $this->makeHidden(self::CHAMPS_INTERNES);
    }

    public const AVEC_AUTEUR = ['auteur:id,bloque_le', 'auteur.profile:id,user_id,prenom,nom,ville', 'mandat:id,client_id', 'mandat.client:id,nom'];

    /** Collecte automatique : site officiel d'où vient l'annonce */
    public function source(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(SourceOffre::class, 'source_offre_id');
    }

    /** Lot 11.1 : vues de la page publique, un compteur par jour */
    public function vues(): HasMany
    {
        return $this->hasMany(OffreVue::class);
    }

    public function candidatures(): HasMany
    {
        return $this->hasMany(Candidature::class);
    }

    public function signalements(): HasMany
    {
        return $this->hasMany(Signalement::class);
    }

    /**
     * Offres visibles du public : celles d'une entreprise validée, et celles
     * publiées par l'admin pour un organisme (sans compte entreprise).
     */
    public function scopeVisibles($query)
    {
        // Lot Confiance : une offre en vérification ou retirée n'est plus visible
        return $query->where('moderation', self::MODERATION_PUBLIEE)->where(fn ($q) => $q
            ->whereHas('entreprise', fn ($e) => $e->where('statut', 'valider'))
            ->orWhere(fn ($o) => $o->whereNull('entreprise_id')->whereNotNull('organisme'))
            // Lot A3.2 : petit boulot d'un particulier dont le compte n'est pas bloqué
            ->orWhere(fn ($p) => $p->whereNull('entreprise_id')->whereNotNull('user_id')
                ->whereHas('auteur', fn ($u) => $u->whereNull('bloque_le'))))
            // Un petit boulot disparaît à l'heure de son début
            ->where(fn ($q) => $q->where('type', '!=', self::TYPE_PETIT_BOULOT)->orWhere('debut_le', '>', now()));
    }

    /** Même règle que scopeVisibles, pour une offre déjà chargée */
    public function estVisible(): bool
    {
        if (($this->moderation ?? self::MODERATION_PUBLIEE) !== self::MODERATION_PUBLIEE) {
            return false;
        }
        if ($this->estPetitBoulot() && (!$this->debut_le || $this->debut_le->lte(now()))) {
            return false;
        }

        if ($this->entreprise_id) {
            return $this->entreprise?->statut === 'valider';
        }
        if ($this->user_id) {
            return $this->auteur !== null && $this->auteur->bloque_le === null;
        }

        return $this->organisme !== null;
    }

    /** Nom affiché du recruteur : l'entreprise, sinon l'organisme saisi par l'admin */
    public function nomRecruteur(): string
    {
        if ($this->user_id && !$this->entreprise_id) {
            return $this->auteurPublic()['nom'];
        }

        return $this->entreprise?->nom_entreprise ?? $this->organisme ?? '';
    }

    /**
     * Calcule le statut de l'offre à partir des dates, SANS rien enregistrer.
     *
     * Correction lot 2 : l'ancien calcul ignorait "date_fin" et déduisait la
     * fin depuis "duree" (ex. "3 mois"). On utilise maintenant date_fin, et
     * "duree" ne sert plus qu'en secours pour les anciennes offres sans date_fin.
     */
    public function calculerStatut(): string
    {
        $aujourdhui = Carbon::today();

        // Lot A3.2 : un petit boulot est ouvert jusqu'à l'heure de son début
        if ($this->estPetitBoulot()) {
            return $this->debut_le && now()->lt($this->debut_le) ? self::STATUT_EN_ATTENTE : self::STATUT_EXPIRE;
        }

        if (!$this->date_debut) {
            return self::STATUT_EN_ATTENTE;
        }

        $debut = Carbon::parse($this->date_debut)->startOfDay();

        if ($aujourdhui->lt($debut)) {
            return self::STATUT_EN_ATTENTE;
        }

        // Fin = date_fin si renseignée, sinon date_debut + N mois (ancien comportement)
        if ($this->date_fin) {
            $fin = Carbon::parse($this->date_fin)->endOfDay();
        } else {
            preg_match('/\d+/', (string) $this->duree, $m);
            $fin = $debut->copy()->addMonths((int) ($m[0] ?? 0))->endOfDay();
        }

        return $aujourdhui->gt($fin) ? self::STATUT_EXPIRE : self::STATUT_EN_COURS;
    }

    /**
     * Lot 2.1 : dernier jour pour postuler (date limite, sinon date de début).
     * Null pour un petit boulot (ouvert jusqu'à l'heure de son début) ou sans date.
     */
    public function limiteCandidature(): ?Carbon
    {
        if ($this->estPetitBoulot()) {
            return null;
        }
        // Bourse : la date de fin est la date limite (la date de début est l'ouverture)
        $jour = $this->type === 'bourse' ? $this->date_fin : ($this->date_limite_candidature ?? $this->date_debut);
        return $jour ? Carbon::parse($jour)->endOfDay() : null;
    }

    /**
     * Lot 2.1 : moment où les candidatures ont été closes (null si elles sont ouvertes) :
     * clôture manuelle, date limite passée, début du petit boulot ou offre expirée.
     */
    public function dateCloture(): ?Carbon
    {
        $dates = [];
        if ($this->cloturee_le) {
            $dates[] = $this->cloturee_le->copy();
        }
        if ($this->estPetitBoulot()) {
            if ($this->debut_le && $this->debut_le->lte(now())) {
                $dates[] = $this->debut_le->copy();
            }
        } elseif (($limite = $this->limiteCandidature()) && $limite->lt(now())) {
            $dates[] = $limite;
        }
        if (!$dates && $this->estExpiree()) {
            $dates[] = $this->date_fin ? Carbon::parse($this->date_fin)->endOfDay() : now();
        }
        return $dates ? min($dates) : null;
    }

    public function candidaturesCloses(): bool
    {
        return $this->dateCloture() !== null;
    }

    public function getCandidaturesClosesAttribute(): bool
    {
        return $this->candidaturesCloses();
    }

    /**
     * Lot 3.2 : offre « À la une » (mise en avant payée, pas finie, candidatures
     * encore ouvertes, offre en ligne). Même règle que scopeOuvertesALaUne.
     */
    public function estALaUne(): bool
    {
        return $this->a_la_une_jusqu_au !== null && $this->a_la_une_jusqu_au->gt(now())
            && ($this->moderation ?? self::MODERATION_PUBLIEE) === self::MODERATION_PUBLIEE
            && !$this->estPetitBoulot() && !$this->candidaturesCloses();
    }

    public function getALaUneAttribute(): bool
    {
        return $this->estALaUne();
    }

    /** Lot 3.2 : offres dont les candidatures sont ouvertes (mêmes règles que dateCloture, hors petits boulots) */
    public function scopeOuvertesALaUne($q)
    {
        $jour = now()->toDateString();
        return $q->where('type', '!=', self::TYPE_PETIT_BOULOT)->whereNull('cloturee_le')->where('date_fin', '>=', $jour)
            ->where(fn ($l) => $l->where('type', 'bourse')
                ->orWhere('date_limite_candidature', '>=', $jour)
                ->orWhere(fn ($d) => $d->whereNull('date_limite_candidature')->where(fn ($x) => $x->whereNull('date_debut')->orWhere('date_debut', '>=', $jour))));
    }

    public function getLimiteCandidatureAttribute(): ?string
    {
        return $this->limiteCandidature()?->toDateString();
    }

    /** Raccourci : l'offre accepte-t-elle encore des candidatures ? */
    public function estExpiree(): bool
    {
        return $this->calculerStatut() === self::STATUT_EXPIRE;
    }

    /**
     * Met à jour l'attribut "statut" en mémoire (pour la réponse JSON).
     * N'écrit PAS en base : avant, chaque simple lecture de la liste des
     * offres déclenchait un UPDATE par offre.
     */
    public function rafraichirStatut(): static
    {
        $this->statut = $this->calculerStatut();

        return $this;
    }

    /**
     * Calcule le statut et l'enregistre en base, uniquement s'il a changé.
     * À utiliser lors d'une création / modification d'offre.
     * (Nom conservé pour compatibilité avec le code existant.)
     */
    public function dateverify(): void
    {
        $this->rafraichirStatut();

        if ($this->isDirty('statut')) {
            $this->save();
        }
    }
}
