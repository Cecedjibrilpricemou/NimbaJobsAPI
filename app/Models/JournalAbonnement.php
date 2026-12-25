<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lot 3.1 : trace de chaque action sur les abonnements et les crédits (jamais supprimée) */
class JournalAbonnement extends Model
{
    protected $table = 'journal_abonnements';

    public const UPDATED_AT = null;

    protected $fillable = ['entreprise_id', 'nom_entreprise', 'action', 'details', 'auteur_id'];

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'datetime'];
    }

    public function auteur()
    {
        return $this->belongsTo(User::class, 'auteur_id');
    }
}
