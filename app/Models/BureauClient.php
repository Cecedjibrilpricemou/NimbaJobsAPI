<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Lot 8.1 : client de l'entreprise (il n'a pas de compte et ne se connecte pas) */
class BureauClient extends Model
{
    public const TYPES = ['personne', 'entreprise'];

    protected $table = 'bureau_clients';

    protected $guarded = ['id', 'entreprise_id', 'cree_par'];

    protected $hidden = ['entreprise_id'];

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function dossiers(): HasMany
    {
        return $this->hasMany(BureauDossier::class, 'client_id');
    }

    /** Lot C1 : besoins de recrutement confiés au cabinet */
    public function mandats(): HasMany
    {
        return $this->hasMany(Mandat::class, 'client_id');
    }
}
