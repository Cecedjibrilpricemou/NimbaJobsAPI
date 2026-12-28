<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Code de connexion en attente de saisie (voir AuthController / OtpService). */
class OtpConnexion extends Model
{
    protected $table = 'otp_connexions';

    protected $fillable = ['user_id', 'challenge_hash', 'code_hash', 'expire_le', 'tentatives', 'renvois', 'envoye_le', 'mode'];

    /** Code reçu par email (par défaut) ou code de l'application d'authentification (admins). */
    public const MODE_EMAIL = 'email';
    public const MODE_APPLICATION = 'application';

    protected $hidden = ['code_hash', 'challenge_hash'];

    protected function casts(): array
    {
        return ['expire_le' => 'datetime', 'envoye_le' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function estExpire(): bool
    {
        return $this->expire_le->isPast();
    }
}
