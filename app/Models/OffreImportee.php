<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Annonce lue sur une source, en attente de la décision de l'admin */
class OffreImportee extends Model
{
    protected $table = 'offres_importees';

    public const A_VALIDER = 'a_valider';
    public const PUBLIEE = 'publiee';
    public const REJETEE = 'rejetee';

    /** Traduction par l'IA d'une annonce de flux qui n'est pas en français */
    public const TRADUCTION_A_FAIRE = 'a_faire';
    public const TRADUCTION_EN_COURS = 'en_cours';
    public const TRADUCTION_FAITE = 'faite';
    public const TRADUCTION_ECHEC = 'echec';

    protected $fillable = ['source_offre_id', 'cle', 'lien', 'titre', 'organisme', 'type', 'pays', 'location', 'date_limite', 'resume', 'signaux', 'couverture',
        'traduction', 'texte_source'];

    protected $hidden = ['texte_source'];

    /** Mêmes valeurs par défaut que la base, dès la création */
    protected $attributes = ['statut' => self::A_VALIDER, 'publiee_auto' => false];

    protected $casts = [
        'date_limite' => 'date:Y-m-d',
        'signaux' => 'array',
        'couverture' => 'array',
        'decide_le' => 'datetime',
        'publiee_auto' => 'boolean',
    ];

    public function source(): BelongsTo
    {
        return $this->belongsTo(SourceOffre::class, 'source_offre_id');
    }

    public function offre(): BelongsTo
    {
        return $this->belongsTo(Offre::class);
    }
}
