<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lot 3.1 : crédits utilisés (offre au-delà des 3 gratuites, mise en avant) */
class MouvementCredit extends Model
{
    protected $table = 'mouvements_credits';

    protected $fillable = ['entreprise_id', 'lot_credit_id', 'quantite', 'motif', 'offre_id'];
}
