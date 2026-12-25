<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lot 11.1 : nombre de vues de la page publique d'une offre, pour un jour */
class OffreVue extends Model
{
    public $timestamps = false;

    protected $fillable = ['offre_id', 'jour', 'vues'];

    protected function casts(): array
    {
        return ['jour' => 'date:Y-m-d', 'vues' => 'integer'];
    }
}
