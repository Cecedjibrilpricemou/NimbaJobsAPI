<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot 8.2 : une version d'un document (fichier sur le disque privé, jamais d'adresse publique) */
class BureauDocumentVersion extends Model
{
    protected $table = 'bureau_document_versions';

    protected $guarded = ['id'];

    protected $hidden = ['entreprise_id', 'chemin'];

    protected function casts(): array
    {
        return ['par_client' => 'boolean', 'taille' => 'integer', 'numero' => 'integer'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(BureauDocument::class, 'document_id');
    }
}
