<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Étape du dossier KYC : inscription, dépôt, vérification d'une pièce, décision… */
class HistoriqueKyc extends Model
{
    protected $table = 'historique_kyc';

    public const UPDATED_AT = null;

    protected $fillable = ['entreprise_id', 'user_id', 'action', 'details'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function auteur()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
