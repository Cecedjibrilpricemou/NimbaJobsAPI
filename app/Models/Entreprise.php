<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Entreprise extends Model
{
    //
    // Champs modifiables en masse (create/update).
    // NB : "statut" était listé deux fois ; "localisation" manquait.
    protected $fillable = [
        'user_id',
        'nom_entreprise',
        'secteur_activite',
        'contact',
        'localisation',
        'pays',
        'statut',
        'description',
        'facebook',
        'linkedin',
        'instagram',
        'logo',
        'favicon',
        // KYC
        'forme_juridique', 'rccm', 'nif', 'numero_agrement', 'adresse_siege', 'site_web',
        'resp_prenom', 'resp_nom', 'resp_fonction', 'resp_email', 'resp_telephone', 'resp_representant_legal',
        'decide_par', 'decide_le', 'motif_decision', 'soumis_le',
    ];

    /** Empreinte du lien « compléter mon dossier » : jamais renvoyée par l'API */
    protected $hidden = ['lien_dossier_hash', 'rappel_reponses_le'];

    protected function casts(): array
    {
        return [
            'lien_dossier_expire_le' => 'datetime',
            'resp_representant_legal' => 'boolean',
            'decide_le' => 'datetime',
            'soumis_le' => 'datetime',
            'rappel_reponses_le' => 'datetime', // lot 2.2 : dernier rappel « des candidats attendent »
            'cabinet' => 'boolean', // lot C1 : compte cabinet (recrutement pour des clients)
        ];
    }

    /** Lot 3.1 : pass Pro ou Entreprise */
    public function abonnements()
    {
        return $this->hasMany(Abonnement::class);
    }

    /** Lot 3.1 : crédits (achetés, offerts ou inclus dans un pass) */
    public function lotsCredits()
    {
        return $this->hasMany(LotCredit::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
    public function offres()
    {
        return $this->hasMany(Offre::class);
    }

    public function documents()
    {
        return $this->hasMany(DocumentEntreprise::class);
    }

    public function historique()
    {
        return $this->hasMany(HistoriqueKyc::class)->latest('created_at');
    }

    /** Trace une étape du dossier (auteur : utilisateur connecté, sinon aucun). */
    public function tracer(string $action, ?string $details = null, ?int $auteurId = null): void
    {
        $this->historique()->create([
            'action'  => $action,
            'details' => $details,
            'user_id' => $auteurId ?? auth()->id(),
        ]);
    }

}
