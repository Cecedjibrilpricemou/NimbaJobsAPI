<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lot 3.1 : Pass Pro ou Pass Entreprise (6 ou 12 mois), activé par l'admin */
class Abonnement extends Model
{
    public const ACTIF = 'actif';
    public const ARRETE = 'arrete';
    public const REMPLACE = 'remplace';

    protected $fillable = [
        'entreprise_id', 'user_id', 'formule', 'debut_le', 'fin_le', 'statut', 'origine', 'demande_id', 'cree_par', 'motif',
        'arrete_le', 'arrete_par', 'motif_arret', 'rappel_j7_le', 'rappel_j1_le', 'fin_notifiee_le',
    ];

    protected $hidden = ['rappel_j7_le', 'rappel_j1_le', 'fin_notifiee_le'];

    protected function casts(): array
    {
        return [
            'debut_le' => 'datetime',
            'fin_le' => 'datetime',
            'arrete_le' => 'datetime',
            'rappel_j7_le' => 'datetime',
            'rappel_j1_le' => 'datetime',
            'fin_notifiee_le' => 'datetime',
        ];
    }

    public function entreprise()
    {
        return $this->belongsTo(Entreprise::class);
    }

    /** Actif et en cours (commencé, pas encore terminé) */
    public function scopeEnCours($q)
    {
        return $q->where('statut', self::ACTIF)->where('debut_le', '<=', now())->where('fin_le', '>', now());
    }
}
