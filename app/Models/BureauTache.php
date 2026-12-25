<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot 8.3 : tâche de l'équipe (liée à un dossier, ou libre) */
class BureauTache extends Model
{
    protected $table = 'bureau_taches';

    protected $guarded = ['id', 'entreprise_id', 'cree_par', 'fait_le', 'fait_par'];

    protected $hidden = ['entreprise_id'];

    protected function casts(): array
    {
        return ['echeance' => 'date:Y-m-d', 'fait_le' => 'datetime'];
    }

    public function dossier(): BelongsTo
    {
        return $this->belongsTo(BureauDossier::class, 'dossier_id');
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function enRetard(): bool
    {
        return $this->fait_le === null && $this->echeance !== null && $this->echeance->lt(today());
    }
}
