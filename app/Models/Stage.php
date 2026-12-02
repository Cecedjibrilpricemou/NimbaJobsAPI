<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Point 5 — dossier de stage.
 * convention -> en_cours (convention validée par les deux parties)
 *            -> evalue (évaluation faite, attestation disponible)
 * annule possible tant que le stage n'est pas évalué.
 */
class Stage extends Model
{
    public const CONVENTION = 'convention';
    public const EN_COURS = 'en_cours';
    public const EVALUE = 'evalue';
    public const ANNULE = 'annule';

    /** Types d'offre qui ouvrent un dossier de stage à l'acceptation */
    public const TYPES_OFFRE = ['stage', 'alternance'];

    /** Grille d'évaluation de fin de stage (note de 1 à 4) */
    public const CRITERES = [
        'qualite_travail' => 'Qualité du travail',
        'autonomie' => 'Autonomie et initiative',
        'integration' => "Intégration dans l'équipe",
        'assiduite' => 'Assiduité et ponctualité',
        'progression' => 'Progression et apprentissage',
    ];
    public const NOTES = [1 => 'À améliorer', 2 => 'Satisfaisant', 3 => 'Bien', 4 => 'Très bien'];

    /** Champs à remplir avant de pouvoir valider la convention */
    public const CHAMPS_CONVENTION = ['date_debut', 'date_fin', 'lieu', 'missions', 'tuteur_nom', 'tuteur_email'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'date_debut' => 'date:Y-m-d', 'date_fin' => 'date:Y-m-d', 'date_fin_effective' => 'date:Y-m-d',
            'valide_entreprise_le' => 'datetime', 'valide_etudiant_le' => 'datetime',
            'evalue_le' => 'datetime', 'annule_le' => 'datetime',
            'evaluation' => 'array', 'gratification' => 'decimal:2',
        ];
    }

    public function candidature(): BelongsTo { return $this->belongsTo(Candidature::class); }
    public function offre(): BelongsTo { return $this->belongsTo(Offre::class); }
    public function entreprise(): BelongsTo { return $this->belongsTo(Entreprise::class); }
    public function etudiant(): BelongsTo { return $this->belongsTo(User::class, 'etudiant_id'); }
    public function suivis(): HasMany { return $this->hasMany(SuiviStage::class)->latest(); }

    /** Champs de convention encore vides */
    public function champsManquants(): array
    {
        return array_values(array_filter(self::CHAMPS_CONVENTION, fn ($c) => blank($this->{$c})));
    }

    public function conventionValidee(): bool
    {
        return $this->valide_entreprise_le !== null && $this->valide_etudiant_le !== null;
    }

    /** Code public de l'attestation : 12 caractères sans ambiguïté (pas de 0/O, 1/I/L) */
    public static function nouveauCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $code = '';
            for ($i = 0; $i < 12; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        } while (self::where('attestation_code', $code)->exists());
        return $code;
    }

    /** "ABCD2345EFGH" -> "ABCD-2345-EFGH" */
    public static function formaterCode(?string $code): ?string
    {
        return $code ? implode('-', str_split($code, 4)) : null;
    }
}
