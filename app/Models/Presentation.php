<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot C3 : une candidature dans la liste courte d'un mandat */
class Presentation extends Model
{
    public const EN_ATTENTE_ACCORD = 'en_attente_accord';
    public const ACCORD_REFUSE = 'accord_refuse';
    public const PRESENTE = 'presente';
    public const RETENU = 'retenu';
    public const ECARTE = 'ecarte';
    public const RETIRE = 'retire';

    public const STATUTS = [self::EN_ATTENTE_ACCORD, self::ACCORD_REFUSE, self::PRESENTE, self::RETENU, self::ECARTE, self::RETIRE];

    /** Statuts visibles par le client : la personne candidate a donné son accord */
    public const VISIBLES_CLIENT = [self::PRESENTE, self::RETENU, self::ECARTE];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['accord_le' => 'datetime', 'decision_le' => 'datetime'];
    }

    public function mandat(): BelongsTo
    {
        return $this->belongsTo(Mandat::class);
    }

    public function candidature(): BelongsTo
    {
        return $this->belongsTo(Candidature::class);
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }
}
