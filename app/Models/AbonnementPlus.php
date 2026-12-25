<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lot 11.2 : une période « Plus » d'un candidat.
 * origine : paiement (vérifié par l'admin), parrainage (code d'une organisation) ou offert.
 */
class AbonnementPlus extends Model
{
    public const A_VERIFIER = 'a_verifier';
    public const ACTIF = 'actif';
    public const REFUSE = 'refuse';
    public const ORIGINES = ['paiement', 'parrainage', 'offert'];

    protected $table = 'abonnements_plus';

    protected $fillable = ['user_id', 'mois', 'origine', 'parrainage_id', 'reference', 'operateur', 'numero_transaction',
        'montant', 'devise', 'statut', 'motif', 'debut_le', 'fin_le', 'traitee_par', 'traitee_le'];

    protected $casts = ['debut_le' => 'datetime', 'fin_le' => 'datetime', 'traitee_le' => 'datetime',
        'mois' => 'integer', 'montant' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parrainage(): BelongsTo
    {
        return $this->belongsTo(Parrainage::class);
    }

    public function scopeEnCours(Builder $q): Builder
    {
        return $q->where('statut', self::ACTIF)->where('debut_le', '<=', now())->where('fin_le', '>', now());
    }
}
