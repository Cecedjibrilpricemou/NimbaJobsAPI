<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot 4.1 : membre d'un compte entreprise (invité par email, avec un rôle) */
class Membre extends Model
{
    public const INVITE = 'invite';
    public const ACTIF = 'actif';
    public const RETIRE = 'retire';
    public const ANNULE = 'annule';

    protected $fillable = ['entreprise_id', 'user_id', 'email', 'prenom', 'nom', 'role', 'statut', 'jeton_hash', 'jeton_expire_le',
        'invite_par', 'accepte_le', 'retire_le', 'retire_par', 'motif_retrait', 'lecture_seule', 'dernier_acces_le'];

    protected $hidden = ['jeton_hash'];

    protected function casts(): array
    {
        return ['jeton_expire_le' => 'datetime', 'accepte_le' => 'datetime', 'retire_le' => 'datetime',
            'dernier_acces_le' => 'datetime', 'lecture_seule' => 'boolean'];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Invitation encore valable */
    public function invitationValable(): bool
    {
        return $this->statut === self::INVITE && $this->jeton_expire_le?->isFuture();
    }
}
