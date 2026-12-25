<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lot 3.1 : crédits achetés, offerts ou inclus dans un pass (valables jusqu'à expire_le) */
class LotCredit extends Model
{
    protected $table = 'lots_credits';

    protected $fillable = ['entreprise_id', 'quantite', 'restant', 'expire_le', 'origine', 'demande_id', 'abonnement_id', 'cree_par', 'motif'];

    protected function casts(): array
    {
        return ['quantite' => 'integer', 'restant' => 'integer', 'expire_le' => 'datetime'];
    }

    /** Crédits encore utilisables */
    public function scopeUtilisables($q)
    {
        return $q->where('restant', '>', 0)->where('expire_le', '>', now());
    }
}
