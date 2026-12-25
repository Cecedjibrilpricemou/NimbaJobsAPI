<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lot 3.1 : pass ou pack de crédits demandé, payé hors plateforme, vérifié par l'admin */
class DemandePaiement extends Model
{
    protected $table = 'demandes_paiement';

    public const A_PAYER = 'a_payer';
    public const A_VERIFIER = 'a_verifier';
    public const VALIDEE = 'validee';
    public const REFUSEE = 'refusee';
    public const ANNULEE = 'annulee';
    /** Demandes encore ouvertes (pas encore traitées par l'admin) */
    public const EN_COURS = [self::A_PAYER, self::A_VERIFIER];

    public const OPERATEURS = ['orange', 'mtn'];

    protected $fillable = [
        'entreprise_id', 'nom_entreprise', 'objet', 'formule', 'duree_mois', 'credits', 'montant', 'devise',
        'reference', 'operateur', 'numero_transaction', 'statut', 'motif_refus', 'declaree_le', 'traitee_le', 'traitee_par',
    ];

    protected function casts(): array
    {
        return [
            'montant' => 'integer',
            'duree_mois' => 'integer',
            'credits' => 'integer',
            'declaree_le' => 'datetime',
            'traitee_le' => 'datetime',
        ];
    }

    public function entreprise()
    {
        return $this->belongsTo(Entreprise::class);
    }

    /** Libellé lisible : « Pass Pro, 12 mois » ou « 15 crédits » */
    public function libelle(): string
    {
        return $this->objet === 'pass'
            ? 'Pass ' . ucfirst($this->formule) . ", {$this->duree_mois} mois"
            : "{$this->credits} crédits";
    }
}
