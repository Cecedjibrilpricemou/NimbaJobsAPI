<?php

namespace App\Services;

use App\Models\Parametre;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\DB;

/**
 * Application d'authentification (Google Authenticator, Microsoft
 * Authenticator…) pour les administrateurs.
 *
 *  - interrupteur dans Paramètres > Sécurité, désactivé par défaut : tant
 *    qu'il est désactivé, les admins gardent le code reçu par email ;
 *  - codes TOTP (RFC 6238) : 6 chiffres, 30 secondes, un pas de décalage
 *    toléré, et un code ne sert qu'une fois (dernier pas retenu) ;
 *  - secret chiffré en base (APP_KEY) ;
 *  - 10 codes de secours, montrés une seule fois, seule leur empreinte
 *    SHA-256 est gardée, chacun ne sert qu'une fois.
 */
class ApplicationAuthentification
{
    /** Clé du réglage (hors des paramètres publics du site). */
    public const CLE_REGLAGE = 'securite_application_admins';

    public const PERIODE = 30;
    public const CHIFFRES = 6;
    public const NB_CODES_SECOURS = 10;

    /** Lettres et chiffres sans ambiguïté (pas de 0/O, 1/I/L). */
    private const ALPHABET_SECOURS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    // ---------- Interrupteur ----------

    public function exigee(): bool
    {
        return Parametre::where('cle', self::CLE_REGLAGE)->value('valeur') === '1';
    }

    public function definirExigee(bool $exigee): void
    {
        Parametre::updateOrCreate(['cle' => self::CLE_REGLAGE], ['valeur' => $exigee ? '1' : '0']);
    }

    /** L'application remplace-t-elle le code email pour ce compte ? */
    public function concerne(User $user): bool
    {
        return $user->role === 'admin' && $this->exigee();
    }

    public static function estConfiguree(User $user): bool
    {
        return $user->totp_active_le !== null && $user->totp_secret !== null;
    }

    public static function codesSecoursRestants(User $user): int
    {
        return count($user->codes_secours ?? []);
    }

    // ---------- Configuration ----------

    /**
     * Nouveau secret en attente (le précédent en attente ne marche plus) :
     * QR code à scanner et clé à taper à la main.
     *
     * @return array{qr: string, cle: string}
     */
    public function preparer(User $user): array
    {
        $secret = $this->genererSecret();
        $user->forceFill(['totp_secret_attente' => $secret])->save();

        $plateforme = ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
        $uri = sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode($plateforme), rawurlencode($user->email), $secret, rawurlencode($plateforme),
            self::CHIFFRES, self::PERIODE,
        );

        return [
            'qr'  => 'data:image/svg+xml;base64,' . base64_encode(Passeports::qrSvg($uri, 220)),
            'cle' => trim(chunk_split($secret, 4, ' ')),
        ];
    }

    /**
     * Premier code juste : le secret en attente devient celui du compte.
     * Renvoie les codes de secours (en clair, une seule fois) ou null.
     *
     * @return string[]|null
     */
    public function activer(User $user, string $code): ?array
    {
        $secret = $user->totp_secret_attente;
        if (!$secret || !preg_match('/^\d{6}$/', $code) || ($pas = $this->pasValide($secret, $code)) === null) {
            return null;
        }

        $codes = $this->nouveauxCodes();
        $user->forceFill([
            'totp_secret'         => $secret,
            'totp_secret_attente' => null,
            'totp_active_le'      => now(),
            'totp_dernier_pas'    => $pas,
            'codes_secours'       => array_map(fn ($c) => $this->empreinte($c), $codes),
        ])->save();

        return $codes;
    }

    /** Nouveaux codes de secours : les anciens ne marchent plus. */
    public function regenererCodesSecours(User $user): array
    {
        $codes = $this->nouveauxCodes();
        $user->forceFill(['codes_secours' => array_map(fn ($c) => $this->empreinte($c), $codes)])->save();
        return $codes;
    }

    /** Téléphone perdu : l'application est oubliée, nouveau QR code à la prochaine connexion. */
    public function reinitialiser(User $user): void
    {
        $user->forceFill([
            'totp_secret' => null, 'totp_secret_attente' => null, 'totp_active_le' => null,
            'totp_dernier_pas' => null, 'codes_secours' => null,
        ])->save();
    }

    // ---------- Vérification ----------

    /** Code de l'application (6 chiffres) ou code de secours. */
    public function verifier(User $user, string $code): bool
    {
        if (!self::estConfiguree($user)) {
            return false;
        }
        $code = trim($code);
        if (preg_match('/^\d{6}$/', $code)) {
            return $this->verifierCodeApplication($user, $code);
        }
        return $this->utiliserCodeSecours($user, $code);
    }

    private function verifierCodeApplication(User $user, string $code): bool
    {
        $pas = $this->pasValide($user->totp_secret, $code);
        if ($pas === null) {
            return false;
        }
        // Un code déjà utilisé (ou plus ancien) est refusé : mise à jour atomique
        $retenu = User::whereKey($user->id)
            ->where(fn ($q) => $q->whereNull('totp_dernier_pas')->orWhere('totp_dernier_pas', '<', $pas))
            ->update(['totp_dernier_pas' => $pas]);
        if ($retenu === 1) {
            $user->forceFill(['totp_dernier_pas' => $pas])->syncOriginalAttribute('totp_dernier_pas');
        }
        return $retenu === 1;
    }

    private function utiliserCodeSecours(User $user, string $code): bool
    {
        $normalise = strtoupper(preg_replace('/[\s-]+/', '', $code));
        if (!preg_match('/^[A-Z0-9]{10}$/', $normalise)) {
            return false;
        }
        $empreinte = $this->empreinte($normalise);

        return DB::transaction(function () use ($user, $empreinte) {
            $verrouille = User::whereKey($user->id)->lockForUpdate()->first();
            $codes = $verrouille?->codes_secours ?? [];
            $position = array_search($empreinte, $codes, true);
            if ($position === false) {
                return false;
            }
            array_splice($codes, $position, 1);
            $verrouille->forceFill(['codes_secours' => $codes])->save();
            $user->forceFill(['codes_secours' => $codes])->syncOriginalAttribute('codes_secours');
            return true;
        });
    }

    /** Pas de 30 s auquel le code correspond (heure du serveur, ±1 pas), ou null. */
    private function pasValide(string $secret, string $code): ?int
    {
        $cle = $this->decoderBase32($secret);
        $maintenant = intdiv(time(), self::PERIODE);
        foreach ([0, -1, 1] as $decalage) {
            if (hash_equals($this->codePourPas($cle, $maintenant + $decalage), $code)) {
                return $maintenant + $decalage;
            }
        }
        return null;
    }

    /** Code TOTP d'un pas donné (RFC 6238, HMAC-SHA1). */
    public function codePourPas(string $cle, int $pas): string
    {
        $hmac = hash_hmac('sha1', pack('J', $pas), $cle, true);
        $decalage = ord($hmac[19]) & 0x0F;
        $valeur = ((ord($hmac[$decalage]) & 0x7F) << 24)
            | (ord($hmac[$decalage + 1]) << 16)
            | (ord($hmac[$decalage + 2]) << 8)
            | ord($hmac[$decalage + 3]);
        return str_pad((string) ($valeur % 10 ** self::CHIFFRES), self::CHIFFRES, '0', STR_PAD_LEFT);
    }

    // ---------- Outils ----------

    /** Secret de 160 bits encodé en base32 (32 caractères). */
    private function genererSecret(): string
    {
        $octets = random_bytes(20);
        $bits = '';
        foreach (str_split($octets) as $octet) {
            $bits .= str_pad(decbin(ord($octet)), 8, '0', STR_PAD_LEFT);
        }
        $secret = '';
        foreach (str_split($bits, 5) as $morceau) {
            $secret .= self::BASE32[bindec(str_pad($morceau, 5, '0'))];
        }
        return $secret;
    }

    public function decoderBase32(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper($secret)) as $car) {
            $position = strpos(self::BASE32, $car);
            if ($position !== false) {
                $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
            }
        }
        $octets = '';
        foreach (str_split($bits, 8) as $octet) {
            if (strlen($octet) === 8) {
                $octets .= chr(bindec($octet));
            }
        }
        return $octets;
    }

    /** 10 codes de 10 caractères, affichés « ABCDE-FGHJK ». */
    private function nouveauxCodes(): array
    {
        $codes = [];
        while (count($codes) < self::NB_CODES_SECOURS) {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= self::ALPHABET_SECOURS[random_int(0, strlen(self::ALPHABET_SECOURS) - 1)];
            }
            $codes[$code] = substr($code, 0, 5) . '-' . substr($code, 5);
        }
        return array_values($codes);
    }

    private function empreinte(string $code): string
    {
        return hash('sha256', strtoupper(str_replace('-', '', $code)));
    }
}
