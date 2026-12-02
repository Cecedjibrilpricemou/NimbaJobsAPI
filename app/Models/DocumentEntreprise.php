<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pièce justificative du dossier KYC d'une entreprise (fichier sur le disque privé). */
class DocumentEntreprise extends Model
{
    protected $table = 'documents_entreprise';

    protected $fillable = ['entreprise_id', 'type', 'chemin', 'nom_original', 'mime', 'taille',
                           'statut', 'commentaire', 'verifie_par', 'verifie_le'];

    /** Le chemin interne n'est jamais exposé */
    protected $hidden = ['chemin'];

    protected function casts(): array
    {
        return ['verifie_le' => 'datetime', 'taille' => 'integer'];
    }

    public function entreprise()
    {
        return $this->belongsTo(Entreprise::class);
    }
}
