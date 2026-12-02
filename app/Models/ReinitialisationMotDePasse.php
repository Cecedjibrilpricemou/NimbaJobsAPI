<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Demande de réinitialisation du mot de passe (voir ReinitialisationMotDePasseService). */
class ReinitialisationMotDePasse extends Model
{
    protected $table = 'reinitialisations_mot_de_passe';

    protected $fillable = ['user_id', 'challenge_hash', 'code_hash', 'expire_le', 'tentatives', 'renvois',
                           'envoye_le', 'jeton_hash', 'jeton_expire_le'];

    protected $hidden = ['challenge_hash', 'code_hash', 'jeton_hash'];

    protected function casts(): array
    {
        return ['expire_le' => 'datetime', 'envoye_le' => 'datetime', 'jeton_expire_le' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
