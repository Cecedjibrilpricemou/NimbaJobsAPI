<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Une page lue par l'IA : jetons et coût, pour les limites par jour et par mois */
class LectureIa extends Model
{
    protected $table = 'collecte_lectures_ia';

    protected $fillable = ['lot_id', 'source_offre_id', 'demande', 'modele', 'jetons_entree', 'jetons_sortie', 'cout', 'resultat'];

    protected $casts = ['cout' => 'float'];
}
