<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Lot 5.1 : ligne de l'historique d'activité (jamais modifiée ni supprimée) */
class HistoriqueActivite extends Model
{
    protected $table = 'historique_activites';

    public $timestamps = false;

    /** Microsecondes gardées : l'heure fait partie de l'empreinte */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array', 'cree_le' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Garde-fou applicatif ; la base refuse aussi (déclencheur PostgreSQL)
        static::updating(fn () => throw new LogicException("Une ligne d'historique ne peut pas être modifiée."));
        static::deleting(fn () => throw new LogicException("Une ligne d'historique ne peut pas être supprimée."));
    }
}
