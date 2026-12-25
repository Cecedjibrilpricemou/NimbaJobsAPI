<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lot 7.1 : expérience confirmée par une entreprise vérifiée ou par une
 * personne à l'identité vérifiée. La personne ne peut que la masquer.
 */
class ExperienceVerifiee extends Model
{
    protected $table = 'experiences_verifiees';

    public const SOURCE_STAGE = 'stage';
    public const SOURCE_PETIT_BOULOT = 'petit_boulot';
    public const MAX_COMPETENCES = 5;
    public const MAX_COMPETENCES_PETIT_BOULOT = 3;

    protected $guarded = ['id'];

    protected $hidden = ['source_id', 'entreprise_id', 'user_id'];

    protected function casts(): array
    {
        return [
            'competences' => 'array', 'recommande' => 'boolean', 'masquee' => 'boolean',
            'debut' => 'date:Y-m-d', 'fin' => 'date:Y-m-d', 'confirme_le' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
