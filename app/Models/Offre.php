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

    /** Types d'offres (priorité 2 : pas seulement des stages) */
    public const TYPES = ['stage', 'emploi', 'alternance', 'freelance'];

    protected $fillable = [
        'entreprise_id',
        'titre',
        'type',
        'domaine',
        'niveau_requis',
        'description',
        'location',
        'salaire',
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
