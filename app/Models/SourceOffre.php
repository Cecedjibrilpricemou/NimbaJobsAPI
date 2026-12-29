<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Site officiel suivi par la collecte automatique (flux RSS en I1) */
class SourceOffre extends Model
{
    protected $table = 'sources_offres';

    public const FORMATS = ['rss'];

    protected $fillable = ['nom', 'format', 'url', 'type_offre', 'pays', 'active'];

    protected $casts = [
        'active' => 'boolean',
        'collectee_le' => 'datetime',
    ];

    public function importees(): HasMany
    {
        return $this->hasMany(OffreImportee::class);
    }
}
