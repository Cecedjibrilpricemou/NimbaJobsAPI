<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Lot 8.2 : document privé d'un dossier (ses fichiers sont dans les versions) */
class BureauDocument extends Model
{
    protected $table = 'bureau_documents';

    protected $guarded = ['id'];

    protected $hidden = ['entreprise_id', 'nom_cle'];

    protected function casts(): array
    {
        return ['corbeille_le' => 'datetime'];
    }

    public function dossier(): BelongsTo
    {
        return $this->belongsTo(BureauDossier::class, 'dossier_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(BureauDocumentVersion::class, 'document_id')->orderByDesc('numero');
    }

    public function derniere(): HasOne
    {
        return $this->hasOne(BureauDocumentVersion::class, 'document_id')->latestOfMany('numero');
    }

    /** Clé qui reconnaît un même nom dans un dossier (casse ignorée) */
    public static function cle(string $nom): string
    {
        return mb_strtolower(trim($nom));
    }
}
