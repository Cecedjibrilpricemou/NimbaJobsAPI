<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Lot 12 : école, université ou centre de formation (espace par lien secret, chiffres seulement) */
class Etablissement extends Model
{
    public const TYPES = ['universite', 'ecole', 'centre_formation', 'autre'];

    protected $fillable = ['nom', 'type', 'ville', 'pays', 'email_contact', 'code', 'jeton_espace', 'actif', 'cree_par'];

    protected $casts = ['actif' => 'boolean'];

    protected $hidden = ['jeton_espace'];

    public function profils(): HasMany
    {
        return $this->hasMany(Profile::class);
    }
}
