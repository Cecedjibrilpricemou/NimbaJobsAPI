<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Envoi groupé de pages à l'IA (collecte automatique) */
class LotIa extends Model
{
    protected $table = 'collecte_lots_ia';

    protected $fillable = ['lot', 'etape', 'statut', 'modele', 'demandes'];

    protected $casts = [
        'demandes' => 'array',
        'termine_le' => 'datetime',
    ];

    public function lectures(): HasMany
    {
        return $this->hasMany(LectureIa::class, 'lot_id');
    }
}
