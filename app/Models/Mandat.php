<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/** Lot C1 : besoin de recrutement d'un client du cabinet */
class Mandat extends Model
{
    public const STATUTS = ['ouvert', 'suspendu', 'pourvu', 'annule'];
    /** Statuts où le mandat est encore travaillé */
    public const EN_COURS = ['ouvert', 'suspendu'];
    public const CONTRATS = ['cdi', 'cdd', 'stage', 'interim', 'autre'];

    protected $table = 'mandats';
    protected $guarded = ['id', 'entreprise_id', 'numero', 'cree_par', 'cloture_le', 'lien_client_hash', 'lien_client_expire_le'];
    protected $hidden = ['entreprise_id', 'lien_client_hash'];

    protected function casts(): array
    {
        return [
            'date_limite' => 'date:Y-m-d',
            'cloture_le' => 'datetime',
            'nombre_postes' => 'integer',
            'lien_client_expire_le' => 'datetime',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(BureauClient::class, 'client_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    /** Lot C2 : offres publiées pour ce mandat */
    public function offres(): HasMany
    {
        return $this->hasMany(Offre::class);
    }

    /** Lot C2 : candidatures reçues sur les offres du mandat (avancement) */
    public function candidatures(): HasManyThrough
    {
        return $this->hasManyThrough(Candidature::class, Offre::class);
    }

    /** Lot C3 : liste courte */
    public function presentations(): HasMany
    {
        return $this->hasMany(Presentation::class);
    }

    /** Lot C3 : le lien d'avis du client est encore valable */
    public function lienClientActif(): bool
    {
        return $this->lien_client_hash !== null && $this->lien_client_expire_le?->isFuture()
            && in_array($this->statut, self::EN_COURS, true);
    }

    public function reference(): string
    {
        return 'M-' . $this->numero;
    }
}
