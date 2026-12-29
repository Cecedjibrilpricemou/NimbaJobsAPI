<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Site officiel suivi par la collecte automatique (flux RSS en I1) */
class SourceOffre extends Model
{
    protected $table = 'sources_offres';

    /** rss : flux lu sans IA ; page : page web lue par l'IA (I2) */
    public const FORMATS = ['rss', 'page'];

    protected $fillable = ['nom', 'format', 'url', 'type_offre', 'pays', 'active', 'traduire', 'publier_auto'];

    protected $hidden = ['empreinte_page'];

    /** Mêmes valeurs par défaut que la base, dès la création */
    protected $attributes = ['format' => 'rss', 'active' => true, 'traduire' => true, 'publier_auto' => false];

    protected $casts = [
        'active' => 'boolean',
        'traduire' => 'boolean',
        'publier_auto' => 'boolean',
        'collectee_le' => 'datetime',
    ];

    public function importees(): HasMany
    {
        return $this->hasMany(OffreImportee::class);
    }
}
