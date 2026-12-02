<?php

namespace App\Services;

use App\Mail\CodeConnexion;
use App\Models\ReinitialisationMotDePasse;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Mot de passe oublié (mêmes règles que le code de connexion) :
 *  - code à 6 chiffres haché, valable 10 min, 5 essais, renvoi après 60 s (3 fois) ;
 *  - code correct -> jeton de réinitialisation valable 15 min, à usage unique ;
 *  - une seule demande active par utilisateur.
 */
class ReinitialisationMotDePasseService
{
    public const DUREE_MINUTES = 10;
    public const DUREE_JETON_MINUTES = 15;
    public const ESSAIS_MAX = 5;
    public const DELAI_RENVOI_SECONDES = 60;
    public const RENVOIS_MAX = 3;
    public const LONGUEUR = 6;

    /** Crée la demande, envoie le code et renvoie le challenge (en clair, une seule fois). */
    public function demarrer(User $user): string
    {
        ReinitialisationMotDePasse::where('user_id', $user->id)->delete();

        $challenge = Str::random(64);
        $code = $this->genererCode();

        ReinitialisationMotDePasse::create([
            'user_id'        => $user->id,
            'challenge_hash' => hash('sha256', $challenge),
            'code_hash'      => Hash::make($code),
            'expire_le'      => now()->addMinutes(self::DUREE_MINUTES),
            'envoye_le'      => now(),
        ]);

        $this->envoyer($user, $code);

        return $challenge;
    }

    public function trouverParChallenge(?string $challenge): ?ReinitialisationMotDePasse
    {
        if (!$challenge || strlen($challenge) !== 64) {
            return null;
        }
        return ReinitialisationMotDePasse::with('user')->where('challenge_hash', hash('sha256', $challenge))->first();
    }

    public function trouverParJeton(?string $jeton): ?ReinitialisationMotDePasse
    {
        if (!$jeton || strlen($jeton) !== 64) {
            return null;
        }
        return ReinitialisationMotDePasse::with('user')->where('jeton_hash', hash('sha256', $jeton))->first();
    }

    /** Code validé : le code ne sert plus, un jeton de 15 min le remplace. */
    public function emettreJeton(ReinitialisationMotDePasse $demande): string
    {
        $jeton = Str::random(64);
        $demande->update([
            'code_hash'       => Hash::make(Str::random(32)), // l'ancien code ne fonctionne plus
            'expire_le'       => now(),
            'jeton_hash'      => hash('sha256', $jeton),
            'jeton_expire_le' => now()->addMinutes(self::DUREE_JETON_MINUTES),
        ]);
        return $jeton;
    }

    public function renvoyer(ReinitialisationMotDePasse $demande): void
    {
        $code = $this->genererCode();
        $demande->update([
            'code_hash'  => Hash::make($code),
            'expire_le'  => now()->addMinutes(self::DUREE_MINUTES),
            'tentatives' => 0,
            'renvois'    => $demande->renvois + 1,
            'envoye_le'  => now(),
        ]);
        $this->envoyer($demande->user, $code);
    }

    public function attenteRenvoi(ReinitialisationMotDePasse $demande): int
    {
        return max(0, self::DELAI_RENVOI_SECONDES - (int) $demande->envoye_le->diffInSeconds(now()));
    }

    private function genererCode(): string
    {
        return str_pad((string) random_int(0, 10 ** self::LONGUEUR - 1), self::LONGUEUR, '0', STR_PAD_LEFT);
    }

    private function envoyer(User $user, string $code): void
    {
        $plateforme = ParametresSite::tous()['nom_plateforme'] ?? config('app.name');

        Mail::to($user->email)->send(new CodeConnexion($code, self::DUREE_MINUTES, $plateforme, 'reinitialisation'));

        // Développement uniquement (MAIL_MAILER=log) : code lisible pour les tests
        if (app()->environment('local') && config('mail.default') === 'log') {
            Log::info("[OTP-DEV] reinitialisation {$user->email} : {$code}");
        }
    }
}
