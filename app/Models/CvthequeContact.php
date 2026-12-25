<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot 11.1 : une entreprise a contacté une personne trouvée dans la CVthèque */
class CvthequeContact extends Model
{
    protected $fillable = ['user_id', 'offre_id', 'message'];

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function offre(): BelongsTo
    {
        return $this->belongsTo(Offre::class);
    }
}
