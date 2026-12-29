<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Une entreprise a téléchargé le CV d'une personne de la CVthèque */
class CvthequeTelechargement extends Model
{
    protected $fillable = ['user_id', 'recherche'];

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }
}
