<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lot 11.2 : une organisation (ONG, école…) offre des places « Plus » à des jeunes.
 * Elle distribue le code ; le lien de suivi ne montre que des chiffres.
 */
class Parrainage extends Model
{
    public const TYPES = ['ong', 'ecole', 'autre'];

    protected $fillable = ['nom_organisation', 'type', 'email_contact', 'places', 'mois', 'code', 'jeton_suivi',
        'expire_le', 'actif', 'cree_par'];

    protected $casts = ['expire_le' => 'date', 'actif' => 'boolean', 'places' => 'integer', 'mois' => 'integer'];

    protected $hidden = ['jeton_suivi'];

    public function abonnements(): HasMany
    {
        return $this->hasMany(AbonnementPlus::class);
    }

    public function ouvert(): bool
    {
        return $this->actif && (!$this->expire_le || $this->expire_le->endOfDay()->isFuture());
    }
}
