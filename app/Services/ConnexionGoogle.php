<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as CompteGoogle;

/**
 * Connexion et inscription avec un compte Google (candidats et entreprises, jamais les admins).
 *
 * Départ : l'état envoyé à Google est chiffré et contient un nonce, aussi posé dans un témoin
 * du navigateur ; au retour les deux doivent correspondre (une connexion ne peut pas être
 * démarrée par un autre site). Retour : un code à usage unique est donné à la page, jamais le
 * jeton de connexion lui-même.
 */
class ConnexionGoogle
{
    public const TEMOIN = 'nj_google';
    public const ESPACES = ['candidat', 'pro'];
    /** Code de connexion (retour de Google → page) : usage unique, 2 minutes. */
    public const DUREE_CONNEXION = 120;
    /** Code d'inscription : le temps de remplir le formulaire. */
    public const DUREE_INSCRIPTION = 1800;
    private const DUREE_ETAT = 600;

    /** État chiffré (espace, offre d'origine, nonce) et nonce à poser dans le témoin. */
    public function etat(string $espace, ?int $offre): array
    {
        $nonce = Str::random(40);
        $etat = Crypt::encryptString(json_encode(['n' => $nonce, 'e' => $espace, 'o' => $offre, 't' => time()]));
        return [$etat, $nonce];
    }

    /** Lit l'état au retour ; null s'il est faux, expiré ou s'il ne vient pas de ce navigateur. */
    public function lireEtat(?string $etat, ?string $nonce): ?array
    {
        if (!$etat || !$nonce) {
            return null;
        }
        try {
            $d = json_decode(Crypt::decryptString($etat), true);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($d) || !hash_equals((string) ($d['n'] ?? ''), $nonce) || time() - (int) ($d['t'] ?? 0) > self::DUREE_ETAT
            || !in_array($d['e'] ?? null, self::ESPACES, true)) {
            return null;
        }
        return ['espace' => $d['e'], 'offre' => isset($d['o']) ? (int) $d['o'] : null];
    }

    /**
     * Compte NimbaJobs du compte Google : par identifiant Google, sinon par email (relié alors).
     * Refus (« admin ») pour un administrateur. Null : nouveau compte, à inscrire.
     *
     * @throws \DomainException
     */
    public function compte(CompteGoogle $g): ?User
    {
        $email = mb_strtolower(trim((string) $g->getEmail()));
        $user = User::where('google_id', (string) $g->getId())->first()
            ?? User::whereRaw('lower(email) = ?', [$email])->first();
        if (!$user) {
            return null;
        }
        if ($user->role === 'admin') {
            throw new \DomainException('admin');
        }
        if ($user->google_id !== (string) $g->getId()) {
            $user->forceFill(['google_id' => (string) $g->getId()])->save();
        }
        return $user;
    }

    public static function emailVerifie(CompteGoogle $g): bool
    {
        $raw = method_exists($g, 'getRaw') ? $g->getRaw() : [];
        $v = $raw['email_verified'] ?? $raw['verified_email'] ?? false;
        return $v === true || $v === 'true' || $v === 1 || $v === '1';
    }

    public function codeConnexion(User $user): string
    {
        $code = Str::random(48);
        Cache::put("google:connexion:{$code}", $user->id, self::DUREE_CONNEXION);
        return $code;
    }

    /** Utilisateur du code de connexion, qui ne sert qu'une fois. */
    public function prendreConnexion(string $code): ?User
    {
        $id = Cache::pull("google:connexion:{$code}");
        return $id ? User::find($id) : null;
    }

    public function codeInscription(CompteGoogle $g, string $espace, ?int $offre): string
    {
        $raw = method_exists($g, 'getRaw') ? $g->getRaw() : [];
        $code = Str::random(48);
        Cache::put("google:inscription:{$code}", [
            'google_id' => (string) $g->getId(),
            'email' => mb_strtolower(trim((string) $g->getEmail())),
            'prenom' => mb_substr((string) ($raw['given_name'] ?? ''), 0, 100),
            'nom' => mb_substr((string) ($raw['family_name'] ?? ''), 0, 100),
            'espace' => $espace,
            'offre' => $offre,
        ], self::DUREE_INSCRIPTION);
        return $code;
    }

    public function inscription(string $code): ?array
    {
        return Cache::get("google:inscription:{$code}");
    }

    public function oublierInscription(string $code): void
    {
        Cache::forget("google:inscription:{$code}");
    }

    /** Après l'inscription : compte relié à Google, email vérifié, mot de passe pas encore choisi. */
    public function relierNouveauCompte(User $user, array $inscription): void
    {
        $user->forceFill([
            'google_id' => $inscription['google_id'],
            'email_verified_at' => now(),
            'mot_de_passe_choisi' => false,
        ])->save();
    }
}
