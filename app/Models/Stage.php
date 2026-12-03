<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dossier ouvert à l'acceptation d'une candidature (points 5 et 5 bis).
 * Trois natures, même cycle de vie :
 *  - stage   (stage, alternance) : convention, points d'étape, évaluation, attestation de stage ;
 *  - emploi  : confirmation d'embauche, fin de contrat, certificat de travail ;
 *  - mission (freelance) : fiche de mission, évaluation, attestation de mission.
 * convention -> en_cours (validé par les deux parties) -> evalue (terminé, attestation disponible)
 * annule possible tant que le dossier n'est pas terminé.
 */
class Stage extends Model
{
    public const CONVENTION = 'convention';
    public const EN_COURS = 'en_cours';
    public const EVALUE = 'evalue';
    public const ANNULE = 'annule';

    /** Type d'offre -> nature du dossier */
    public const NATURES = ['stage' => 'stage', 'alternance' => 'stage', 'emploi' => 'emploi', 'freelance' => 'mission'];
    public const TYPES_OFFRE = ['stage', 'alternance', 'emploi', 'freelance'];

    /** Emploi : types de contrat proposés */
    public const CONTRATS = ['CDI', 'CDD', 'Intérim', 'Temps partiel', 'Autre'];

    /** Grilles d'évaluation (note de 1 à 4) ; l'emploi n'a pas de grille */
    public const CRITERES = [
        'stage' => [
            'qualite_travail' => 'Qualité du travail',
            'autonomie' => 'Autonomie et initiative',
            'integration' => "Intégration dans l'équipe",
            'assiduite' => 'Assiduité et ponctualité',
            'progression' => 'Progression et apprentissage',
        ],
        'mission' => [
            'qualite_livrables' => 'Qualité des livrables',
            'respect_delais' => 'Respect des délais',
            'communication' => 'Communication',
            'professionnalisme' => 'Professionnalisme',
        ],
        'emploi' => [],
    ];
    public const NOTES = [1 => 'À améliorer', 2 => 'Satisfaisant', 3 => 'Bien', 4 => 'Très bien'];

    /** Textes propres à chaque nature (emails, PDF, messages) */
    public const LIBELLES = [
        'stage' => [
            'dossier' => 'dossier de stage', 'document' => 'convention', 'document_titre' => 'Convention de stage',
            'personne' => 'stagiaire', 'responsable' => 'tuteur', 'periode' => 'stage',
            'attestation' => 'attestation de stage', 'cloture' => 'Évaluer le stage',
        ],
        'emploi' => [
            'dossier' => "dossier d'embauche", 'document' => "confirmation d'embauche", 'document_titre' => "Confirmation d'embauche",
            'personne' => 'salarié(e)', 'responsable' => 'responsable', 'periode' => 'contrat',
            'attestation' => 'certificat de travail', 'cloture' => 'Clore le contrat',
        ],
        'mission' => [
            'dossier' => 'fiche de mission', 'document' => 'fiche de mission', 'document_titre' => 'Fiche de mission',
            'personne' => 'prestataire', 'responsable' => 'interlocuteur', 'periode' => 'mission',
            'attestation' => 'attestation de mission', 'cloture' => 'Clore la mission',
        ],
    ];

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
    public function avis(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(AvisEntreprise::class); }

    public function natureOuStage(): string
    {
        return $this->nature ?: 'stage';
    }

    public function libelle(string $cle): string
    {
        return self::LIBELLES[$this->natureOuStage()][$cle];
    }

    public function criteres(): array
    {
        return self::CRITERES[$this->natureOuStage()];
    }

    /** Champs à remplir avant de pouvoir valider le document */
    public function champsManquants(): array
    {
        $champs = match ($this->natureOuStage()) {
            'emploi' => ['type_contrat', 'date_debut', 'lieu', 'missions', 'tuteur_nom', 'tuteur_email', ...($this->type_contrat === 'CDD' ? ['date_fin'] : [])],
            'mission' => ['date_debut', 'date_fin', 'missions', 'tuteur_nom', 'tuteur_email'],
            default => ['date_debut', 'date_fin', 'lieu', 'missions', 'tuteur_nom', 'tuteur_email'],
        };
        return array_values(array_filter($champs, fn ($c) => blank($this->{$c})));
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
