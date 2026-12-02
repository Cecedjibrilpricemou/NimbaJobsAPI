<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Point 5 — point d'étape écrit par le stagiaire, commenté par le tuteur. */
class SuiviStage extends Model
{
    protected $table = 'suivis_stage';

    protected $fillable = ['stage_id', 'titre', 'contenu', 'commentaire', 'commente_le'];

    protected function casts(): array
    {
        return ['commente_le' => 'datetime'];
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class);
    }
}
