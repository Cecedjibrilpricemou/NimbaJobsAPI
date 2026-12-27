<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lot 6.1 : modèle de message de l'entreprise (entretien, acceptation, refus).
 * Variables remplacées dans le navigateur avant l'envoi : {prenom}, {offre}, {entreprise}.
 */
class ModeleMessage extends Model
{
    protected $table = 'modeles_messages';

    public const STATUTS = ['entretien', 'acceptee', 'refusee'];
    public const VARIABLES = ['prenom', 'offre', 'entreprise'];
    /** Nombre de modèles selon la formule */
    public const LIMITES = ['gratuit' => 3, 'pro' => 20, 'entreprise' => 20, 'cabinet' => 30];

    protected $fillable = ['entreprise_id', 'nom', 'statut', 'texte'];
}
