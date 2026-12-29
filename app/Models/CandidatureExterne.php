<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Le candidat a postulé sur le site de l'organisme (déclaré par lui, pour son suivi) */
class CandidatureExterne extends Model
{
    protected $table = 'candidatures_externes';
    protected $fillable = ['user_id', 'offre_id'];

    public function offre(): BelongsTo
    {
        return $this->belongsTo(Offre::class);
    }
}
