<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lot 9 : absence d'une personne de l'équipe (du … au …, dates comprises) */
class Absence extends Model
{
    public const MOTIFS = [
        'conge' => 'Congé',
        'maladie' => 'Maladie',
        'mission' => 'Mission',
        'formation' => 'Formation',
        'autre' => 'Autre',
    ];

    protected $guarded = ['id', 'entreprise_id', 'cree_par'];

    protected $hidden = ['entreprise_id'];

    protected function casts(): array
    {
        return ['du' => 'date:Y-m-d', 'au' => 'date:Y-m-d'];
    }

    /** Absences en cours à une date donnée (aujourd'hui par défaut) */
    public function scopeLe($query, ?string $jour = null)
    {
        $jour ??= today()->toDateString();
        return $query->whereDate('du', '<=', $jour)->whereDate('au', '>=', $jour);
    }
}
