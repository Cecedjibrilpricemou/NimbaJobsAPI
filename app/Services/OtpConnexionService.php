<?php

namespace App\Services;

use App\Mail\CodeConnexion;
use App\Models\OtpConnexion;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Double authentification par email (code à 6 chiffres).
 *
 * Règles de sécurité :
 *  - code aléatoire (random_int), haché en base, valable 10 minutes ;
 *  - 5 essais maximum par code, puis il faut se reconnecter ;
 *  - renvoi possible après 60 secondes, 3 renvois maximum ;
 *  - le navigateur ne reçoit qu'un "challenge" aléatoire (64 caractères),
 *    dont seule l'empreinte SHA-256 est stockée ;
 *  - un seul code actif par utilisateur (une nouvelle connexion annule l'ancien).
 */
class OtpConnexionService
{
    public const DUREE_MINUTES = 10;
    public const ESSAIS_MAX = 5;
    public const DELAI_RENVOI_SECONDES = 60;
    public const RENVOIS_MAX = 3;

    /** Crée un code pour l'utilisateur, l'envoie, et renvoie le challenge (en clair, une seule fois). */
    public function demarrer(User $user): string
    {
        OtpConnexion::where('user_id', $user->id)->delete();

        $challenge = Str::random(64);
        $code = $this->genererCode();

        OtpConnexion::create([
            'user_id'        => $user->id,
            'challenge_hash' => hash('sha256', $challenge),
            'code_hash'      => Hash::make($code),
            'expire_le'      => now()->addMinutes(self::DUREE_MINUTES),
            'envoye_le'      => now(),
        ]);

        $this->envoyer($user, $code);

        return $challenge;
    }

    /**
     * Admin avec l'application d'authentification exigée : même demande en
     * attente (challenge, 10 minutes, 5 essais), mais aucun email n'est
     * envoyé, le code vient de l'application.
     */
    public function demarrerApplication(User $user): string
    {
        OtpConnexion::where('user_id', $user->id)->delete();

        $challenge = Str::random(64);
        OtpConnexion::create([
            'user_id'        => $user->id,
            'challenge_hash' => hash('sha256', $challenge),
            // Jamais comparé en mode application : empreinte d'une valeur aléatoire
            'code_hash'      => Hash::make(Str::random(40)),
            'expire_le'      => now()->addMinutes(self::DUREE_MINUTES),
            'envoye_le'      => now(),
            'mode'           => OtpConnexion::MODE_APPLICATION,
        ]);

        return $challenge;
    }

    /** Retrouve la demande associée à un challenge (ou null). */
    public function trouver(?string $challenge): ?OtpConnexion
    {
        if (!$challenge || strlen($challenge) !== 64) {
            return null;
        }
        return OtpConnexion::with('user')->where('challenge_hash', hash('sha256', $challenge))->first();
    }

    /** Nouveau code pour la même demande (le précédent ne marche plus). */
    public function renvoyer(OtpConnexion $otp): void
    {
        $code = $this->genererCode();
        $otp->update([
            'code_hash'  => Hash::make($code),
            'expire_le'  => now()->addMinutes(self::DUREE_MINUTES),
            'tentatives' => 0,
            'renvois'    => $otp->renvois + 1,
            'envoye_le'  => now(),
        ]);
        $this->envoyer($otp->user, $code);
    }

    /** Secondes à attendre avant de pouvoir redemander un code. */
    public function attenteRenvoi(OtpConnexion $otp): int
    {
        return max(0, self::DELAI_RENVOI_SECONDES - (int) $otp->envoye_le->diffInSeconds(now()));
    }

    /** "pr****@gmail.com" : confirme l'adresse sans l'exposer entièrement. */
    public static function masquerEmail(string $email): string
    {
        [$nom, $domaine] = array_pad(explode('@', $email, 2), 2, '');
        $visible = mb_substr($nom, 0, min(2, max(1, mb_strlen($nom) - 1)));
        return $visible . str_repeat('*', max(3, mb_strlen($nom) - mb_strlen($visible))) . '@' . $domaine;
    }

    public const LONGUEUR = 6;

    private function genererCode(): string
    {
        return str_pad((string) random_int(0, 10 ** self::LONGUEUR - 1), self::LONGUEUR, '0', STR_PAD_LEFT);
    }

    private function envoyer(User $user, string $code): void
    {
        $plateforme = ParametresSite::tous()['nom_plateforme'] ?? config('app.name');

        Mail::to($user->email)->send(new CodeConnexion($code, self::DUREE_MINUTES, $plateforme));

        // Développement uniquement (emails écrits dans le journal, pas envoyés) :
        // ligne lisible pour se connecter avec les comptes de démo et pour les tests.
        if (app()->environment('local') && config('mail.default') === 'log') {
            Log::info("[OTP-DEV] {$user->email} : {$code}");
        }
    }
}
