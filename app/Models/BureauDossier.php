<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot 8.1 : dossier de l'entreprise (lié à un client, ou interne) */
class BureauDossier extends Model
{
    public const OUVERT = 'ouvert';
    public const EN_ATTENTE = 'en_attente';
    public const TERMINE = 'termine';
    public const ARCHIVE = 'archive';

    public const STATUTS = [
        self::OUVERT => 'Ouvert',
        self::EN_ATTENTE => 'En attente',
        self::TERMINE => 'Terminé',
        self::ARCHIVE => 'Archivé',
    ];

    /** Statuts qui comptent dans la limite de la formule Gratuite */
    public const EN_COURS = [self::OUVERT, self::EN_ATTENTE];

    protected $table = 'bureau_dossiers';

    protected $guarded = ['id', 'entreprise_id', 'numero', 'cree_par'];

    protected $hidden = ['entreprise_id'];

    protected function casts(): array
    {
        return ['echeance' => 'date:Y-m-d', 'termine_le' => 'datetime'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(BureauClient::class, 'client_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function libelle(): string
    {
        return "#{$this->numero} {$this->titre}";
    }
}
