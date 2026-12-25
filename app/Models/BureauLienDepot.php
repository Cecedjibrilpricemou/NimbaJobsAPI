<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot 8.2 : lien envoyé au client pour déposer des documents sans compte (7 jours) */
class BureauLienDepot extends Model
{
    public const JOURS = 7;

    /** Fichiers qu'un client peut déposer avec un même lien */
    public const MAX_DEPOTS = 20;

    protected $table = 'bureau_liens_depot';

    protected $guarded = ['id'];

    protected $hidden = ['jeton_hash', 'entreprise_id'];

    protected function casts(): array
    {
        return ['expire_le' => 'datetime', 'desactive_le' => 'datetime', 'depots' => 'integer'];
    }

    public function dossier(): BelongsTo
    {
        return $this->belongsTo(BureauDossier::class, 'dossier_id');
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function actif(): bool
    {
        return $this->desactive_le === null && $this->expire_le->isFuture();
    }
}
