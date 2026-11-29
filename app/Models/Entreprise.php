<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Entreprise extends Model
{
    //
    // Champs modifiables en masse (create/update).
    // NB : "statut" était listé deux fois ; "localisation" manquait.
    protected $fillable = [
        'user_id',
        'nom_entreprise',
        'secteur_activite',
        'contact',
        'localisation',
        'statut',
        'description',
        'facebook',
        'linkedin',
        'instagram',
        'logo',
        'favicon',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
    public function offres()
    {
        return $this->hasMany(Offre::class);
    }

}
