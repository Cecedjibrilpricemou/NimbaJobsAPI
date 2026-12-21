<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot Confiance : signalement d'une offre par une personne connectée (une fois par offre). */
class Signalement extends Model
{
    /** Motifs proposés dans le formulaire */
    public const MOTIFS = ['demande_argent', 'fausse_entreprise', 'offre_trompeuse', 'contenu_choquant', 'autre'];

    public const LIBELLES_MOTIFS = [
        'demande_argent' => "Demande d'argent",
        'fausse_entreprise' => 'Fausse entreprise',
        'offre_trompeuse' => 'Offre trompeuse',
        'contenu_choquant' => 'Contenu choquant',
        'autre' => 'Autre',
    ];

    /** Nombre de signalements (de personnes différentes) qui cachent l'offre */
    public const SEUIL = 3;

    public const STATUT_EN_ATTENTE = 'en_attente';
    public const STATUT_TRAITE = 'traite';

    protected $fillable = ['offre_id', 'user_id', 'motif', 'precision', 'statut'];

    public function offre(): BelongsTo
    {
        return $this->belongsTo(Offre::class);
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
