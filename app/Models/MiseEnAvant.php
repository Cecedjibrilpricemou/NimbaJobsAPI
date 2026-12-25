<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot 3.2 : une offre « À la une » pendant 7 jours */
class MiseEnAvant extends Model
{
    public const ACTIVE = 'active';
    public const TERMINEE = 'terminee';
    public const RETIREE = 'retiree';

    protected $table = 'mises_en_avant';

    protected $fillable = ['offre_id', 'entreprise_id', 'debut_le', 'fin_le', 'credits', 'statut', 'terminee_le', 'retiree_par', 'motif_retrait'];

    protected function casts(): array
    {
        return ['debut_le' => 'datetime', 'fin_le' => 'datetime', 'terminee_le' => 'datetime', 'credits' => 'integer'];
    }

    public function offre(): BelongsTo
    {
        return $this->belongsTo(Offre::class);
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    /** Mises en avant qui occupent une place : actives, pas finies, offre toujours ouverte et en ligne */
    public function scopeEnCours($q)
    {
        return $q->where('statut', self::ACTIVE)->where('fin_le', '>', now())
            ->whereHas('offre', fn ($o) => $o->visibles()->ouvertesALaUne());
    }
}
