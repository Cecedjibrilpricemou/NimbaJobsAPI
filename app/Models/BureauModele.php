<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lot 8.3 : modèle de dossier créé par l'entreprise (avec un pass) */
class BureauModele extends Model
{
    protected $table = 'bureau_modeles';

    protected $guarded = ['id', 'entreprise_id', 'cree_par'];

    protected $hidden = ['entreprise_id'];

    protected function casts(): array
    {
        return ['taches' => 'array'];
    }
}
