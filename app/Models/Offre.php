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

        return [...$donnees, 'salaire' => null, 'salaire_max' => null, 'salaire_periode' => null, 'remuneration' => null,
                'devise' => null, 'mode_travail' => 'sur_site', 'couverture' => $couverture ?: null];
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
    protected $hidden = ['moderation_motif', 'signaux_acceptes', 'moderation_decide_par'];

    /** Valeur par défaut aussi en mémoire (sinon null juste après un create) */
    protected $attributes = ['moderation' => self::MODERATION_PUBLIEE];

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
            'salaire'    => 'decimal:2',
            'salaire_max' => 'decimal:2',
            'couverture' => 'array',
            'signaux_acceptes' => 'array',
            'moderation_decide_le' => 'datetime',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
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
            ->orWhere(fn ($o) => $o->whereNull('entreprise_id')->whereNotNull('organisme')));
    }

    /** Même règle que scopeVisibles, pour une offre déjà chargée */
    public function estVisible(): bool
    {
        if (($this->moderation ?? self::MODERATION_PUBLIEE) !== self::MODERATION_PUBLIEE) {
            return false;
        }

        return $this->entreprise_id
            ? $this->entreprise?->statut === 'valider'
            : $this->organisme !== null;
    }

    /** Nom affiché du recruteur : l'entreprise, sinon l'organisme saisi par l'admin */
    public function nomRecruteur(): string
    {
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
