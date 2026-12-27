<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Message envoyé depuis le formulaire de contact de l'accueil */
class Message extends Model
{
    public const NOUVEAU = 'nouveau';
    public const LU = 'lu';
    public const REPONDU = 'repondu';
    public const ARCHIVE = 'archive';
    public const STATUTS = [self::NOUVEAU, self::LU, self::REPONDU, self::ARCHIVE];

    public const PROFILS = ['candidat', 'entreprise', 'cabinet', 'ecole', 'autre'];

    /** Durée du lien de réponse envoyé au visiteur */
    public const JOURS_LIEN = 30;

    protected $fillable = ['user_id', 'nom', 'email', 'profil', 'sujet', 'message', 'statut', 'lu_le', 'jeton_hash', 'jeton_expire_le', 'derniere_activite_le'];

    protected $hidden = ['jeton_hash'];

    protected $casts = ['lu_le' => 'datetime', 'jeton_expire_le' => 'datetime', 'derniere_activite_le' => 'datetime'];

    protected $attributes = ['statut' => self::NOUVEAU];

    public function reponses(): HasMany
    {
        return $this->hasMany(MessageReponse::class)->orderBy('id');
    }
}
