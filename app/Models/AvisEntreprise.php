<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Point 15 — avis d'un stagiaire (ou salarié, freelance) sur l'entreprise,
 * déposé une fois le dossier terminé. Publié après validation de l'admin ;
 * l'entreprise peut y répondre une fois, publiquement.
 */
class AvisEntreprise extends Model
{
    protected $table = 'avis_entreprises';

    public const EN_ATTENTE = 'en_attente';
    public const PUBLIE = 'publie';
    public const REFUSE = 'refuse';

    /** Critères notés de 1 à 5 */
    public const CRITERES = [
        'encadrement' => 'Encadrement',
        'apprentissage' => 'Apprentissage',
        'ambiance' => 'Ambiance de travail',
        'engagements' => 'Respect des engagements',
    ];

    /** Désignation publique de l'auteur, selon la nature du dossier */
    public const AUTEURS = ['stage' => 'Stagiaire', 'emploi' => 'Salarié', 'mission' => 'Freelance'];

    protected $fillable = [
        'stage_id', 'entreprise_id', 'etudiant_id', 'note', 'criteres', 'commentaire',
        'statut', 'motif_refus', 'modere_le', 'reponse', 'repondu_le',
    ];

    protected function casts(): array
    {
        return ['criteres' => 'array', 'note' => 'integer', 'modere_le' => 'datetime', 'repondu_le' => 'datetime'];
    }

    public function stage(): BelongsTo { return $this->belongsTo(Stage::class); }
    public function entreprise(): BelongsTo { return $this->belongsTo(Entreprise::class); }
    public function etudiant(): BelongsTo { return $this->belongsTo(User::class, 'etudiant_id'); }

    /** « Stagiaire · 2026 » : jamais le nom de l'auteur */
    public function auteur(): string
    {
        $stage = $this->stage;
        $type = self::AUTEURS[$stage?->natureOuStage() ?? 'stage'] ?? 'Stagiaire';
        $annee = ($stage?->date_fin_effective ?? $stage?->evalue_le ?? $this->created_at)?->year;
        return $annee ? "{$type} · {$annee}" : $type;
    }

    /** Version publique (page entreprise) */
    public function publique(): array
    {
        return [
            'id' => $this->id,
            'note' => $this->note,
            'criteres' => $this->criteres,
            'commentaire' => $this->commentaire,
            'auteur' => $this->auteur(),
            'poste' => $this->stage?->offre?->titre,
            'publie_le' => $this->modere_le?->toIso8601String(),
            'reponse' => $this->reponse,
            'repondu_le' => $this->repondu_le?->toIso8601String(),
        ];
    }
}
