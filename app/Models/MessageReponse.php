<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Réponse dans une conversation de contact : de l'équipe ou du visiteur */
class MessageReponse extends Model
{
    public const EQUIPE = 'equipe';
    public const VISITEUR = 'visiteur';

    protected $fillable = ['message_id', 'auteur', 'admin_id', 'contenu'];

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
