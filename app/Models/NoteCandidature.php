<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot 6.1 : note interne de l'équipe sur une candidature (jamais montrée à la personne candidate) */
class NoteCandidature extends Model
{
    protected $table = 'notes_candidature';

    /** Une note se corrige ou se retire pendant 15 minutes, puis elle est figée */
    public const MINUTES_MODIFIABLE = 15;

    protected $fillable = ['candidature_id', 'entreprise_id', 'auteur_id', 'auteur_nom', 'texte'];

    public function candidature(): BelongsTo
    {
        return $this->belongsTo(Candidature::class);
    }

    public function modifiablePar(?User $user): bool
    {
        return $user !== null && (int) $this->auteur_id === (int) $user->id
            && $this->created_at && $this->created_at->gt(now()->subMinutes(self::MINUTES_MODIFIABLE));
    }

    /** Format renvoyé au front */
    public function pourEquipe(?User $user): array
    {
        return [
            'id' => $this->id,
            'texte' => $this->texte,
            'auteur' => $this->auteur_nom,
            'cree_le' => $this->created_at?->toIso8601String(),
            'modifiee' => $this->updated_at && $this->created_at && $this->updated_at->gt($this->created_at),
            'modifiable' => $this->modifiablePar($user),
            'modifiable_jusqu_a' => $this->created_at?->copy()->addMinutes(self::MINUTES_MODIFIABLE)->toIso8601String(),
        ];
    }
}
