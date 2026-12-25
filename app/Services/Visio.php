<?php

namespace App\Services;

use App\Models\Candidature;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Lot 6.3 : entretien en visio « Sur NimbaJobs » (serveur LiveKit auto-hébergé).
 *
 * - La salle n'est ouverte qu'à la personne candidate et aux membres de
 *   l'entreprise qui ont le droit « candidatures », de 15 minutes avant
 *   le début à 1 heure après la fin prévue.
 * - Les jetons LiveKit (JWT HS256) sont signés ici, sans dépendance.
 * - Aucun enregistrement : seuls le début, la fin et la durée sont gardés.
 */
class Visio
{
    public const AVANT_MINUTES = 15;
    public const APRES_MINUTES = 60;

    public static function configuree(): bool
    {
        return (bool) config('services.livekit.url') && (bool) config('services.livekit.key') && (bool) config('services.livekit.secret');
    }

    public static function estVisio(Candidature $c): bool
    {
        return $c->status === Candidature::STATUS_ENTRETIEN && $c->date_entretien && $c->mode_entretien === Entretiens::VISIO;
    }

    /** @return array{0: CarbonInterface, 1: CarbonInterface} ouverture et fermeture de la salle */
    public static function fenetre(Candidature $c): array
    {
        $debut = $c->date_entretien->copy();
        return [$debut->copy()->subMinutes(self::AVANT_MINUTES), $debut->copy()->addMinutes(Entretiens::duree($c) + self::APRES_MINUTES)];
    }

    /** trop_tot, ouverte ou terminee */
    public static function etat(Candidature $c): string
    {
        [$ouverture, $fermeture] = self::fenetre($c);
        return now()->lt($ouverture) ? 'trop_tot' : (now()->gt($fermeture) ? 'terminee' : 'ouverte');
    }

    public static function salle(Candidature $c): string
    {
        return "entretien-{$c->id}";
    }

    /** Lien de la page visio (emails et fichier calendrier) */
    public static function lien(Candidature $c): string
    {
        return rtrim((string) config('app.front_url'), '/') . "/visio/{$c->id}";
    }

    /** Nom montré dans la salle : prénom et nom, ou entreprise pour le propriétaire */
    public static function nomAffiche(User $user, Candidature $c): string
    {
        if ($user->role === 'etudiant') {
            $p = $user->profile;
            return trim(($p?->prenom ?? '') . ' ' . ($p?->nom ?? '')) ?: 'Personne candidate';
        }
        $entreprise = $c->offre?->entreprise;
        $membre = $user->membre;
        $nom = $membre && (int) $membre->entreprise_id === (int) $entreprise?->id
            ? trim("{$membre->prenom} {$membre->nom}")
            : trim(($entreprise?->resp_prenom ?? '') . ' ' . ($entreprise?->resp_nom ?? ''));
        $societe = $entreprise?->nom_entreprise ?? 'Entreprise';
        return $nom !== '' ? "{$nom} ({$societe})" : $societe;
    }

    /** Jeton d'accès à la salle, valable jusqu'à la fermeture */
    public static function jeton(User $user, Candidature $c): string
    {
        $role = $user->role === 'etudiant' ? 'candidat' : 'recruteur';
        [, $fermeture] = self::fenetre($c);
        return self::signer([
            'iss' => config('services.livekit.key'),
            'sub' => ($role === 'candidat' ? 'c-' : 'e-') . $user->id,
            'name' => self::nomAffiche($user, $c),
            'metadata' => json_encode(['role' => $role], JSON_UNESCAPED_UNICODE),
            'nbf' => now()->subSeconds(10)->timestamp,
            'exp' => $fermeture->timestamp,
            'video' => [
                'room' => self::salle($c), 'roomJoin' => true,
                'canPublish' => true, 'canSubscribe' => true, 'canPublishData' => true,
            ],
        ]);
    }

    /**
     * Événement envoyé par le serveur LiveKit : signature HS256 avec le secret,
     * émetteur = clé, et empreinte SHA-256 du corps. Renvoie l'événement ou null.
     */
    public static function lireWebhook(string $corps, ?string $autorisation): ?array
    {
        if (!self::configuree() || !$autorisation) return null;
        $jeton = preg_replace('/^Bearer\s+/i', '', trim($autorisation));
        $parties = explode('.', $jeton);
        if (count($parties) !== 3) return null;
        [$h, $p, $s] = $parties;
        $attendue = self::base64url(hash_hmac('sha256', "{$h}.{$p}", (string) config('services.livekit.secret'), true));
        if (!hash_equals($attendue, $s)) return null;
        $entete = json_decode(self::debase64url($h), true);
        $charge = json_decode(self::debase64url($p), true);
        if (($entete['alg'] ?? null) !== 'HS256' || !is_array($charge)) return null;
        if (($charge['iss'] ?? null) !== config('services.livekit.key')) return null;
        if (isset($charge['exp']) && (int) $charge['exp'] < now()->timestamp - 60) return null;
        if (!hash_equals(base64_encode(hash('sha256', $corps, true)), (string) ($charge['sha256'] ?? ''))) return null;
        $evenement = json_decode($corps, true);
        return is_array($evenement) ? $evenement : null;
    }

    /**
     * Arrivées et fin de salle : première arrivée de chaque côté, dernière fermeture.
     * Le début de l'entretien = quand les deux côtés sont là.
     */
    public static function traiter(array $evenement): void
    {
        $salle = (string) ($evenement['room']['name'] ?? '');
        if (!preg_match('/^entretien-(\d+)$/', $salle, $m)) return;
        $c = Candidature::find((int) $m[1]);
        if (!$c || $c->mode_entretien !== Entretiens::VISIO) return;

        switch ($evenement['event'] ?? '') {
            case 'participant_joined':
                $identite = (string) ($evenement['participant']['identity'] ?? '');
                $colonne = str_starts_with($identite, 'c-') ? 'visio_candidat_le' : (str_starts_with($identite, 'e-') ? 'visio_recruteur_le' : null);
                if ($colonne && !$c->{$colonne}) $c->forceFill([$colonne => now()])->saveQuietly();
                break;
            case 'room_finished':
                if ($c->visio_candidat_le && $c->visio_recruteur_le) $c->forceFill(['visio_fin_le' => now()])->saveQuietly();
                break;
        }
    }

    /**
     * Après la fermeture de la salle : l'historique garde le début, la fin
     * et la durée (une seule fois par entretien).
     */
    public static function historiser(): int
    {
        $n = 0;
        Candidature::with('offre.entreprise')
            ->where('mode_entretien', Entretiens::VISIO)
            ->whereNotNull('visio_candidat_le')->whereNotNull('visio_recruteur_le')
            ->whereNull('visio_historise_le')
            ->orderBy('id')
            ->chunkById(100, function ($liste) use (&$n) {
                foreach ($liste as $c) {
                    if (!$c->date_entretien || self::etat($c) !== 'terminee') continue;
                    $debut = $c->visio_candidat_le->max($c->visio_recruteur_le);
                    $fin = $c->visio_fin_le && $c->visio_fin_le->gt($debut) ? $c->visio_fin_le : null;
                    Historique::noter($c->offre?->entreprise, 'visio_terminee',
                        $c->nomPourEntreprise() . ($c->offre?->titre ? " — {$c->offre->titre}" : ''),
                        array_filter([
                            'debut' => $debut->timezone(config('app.timezone'))->format('Y-m-d H:i'),
                            'fin' => $fin?->timezone(config('app.timezone'))->format('Y-m-d H:i'),
                            'duree_minutes' => $fin ? (int) round($debut->diffInSeconds($fin) / 60) : null,
                        ], fn ($v) => $v !== null), null, true);
                    $c->forceFill(['visio_historise_le' => now()])->saveQuietly();
                    $n++;
                }
            });
        return $n;
    }

    private static function signer(array $charge): string
    {
        $h = self::base64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $p = self::base64url(json_encode($charge, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $s = self::base64url(hash_hmac('sha256', "{$h}.{$p}", (string) config('services.livekit.secret'), true));
        return "{$h}.{$p}.{$s}";
    }

    private static function base64url(string $octets): string
    {
        return rtrim(strtr(base64_encode($octets), '+/', '-_'), '=');
    }

    private static function debase64url(string $texte): string
    {
        return (string) base64_decode(strtr($texte, '-_', '+/') . str_repeat('=', (4 - strlen($texte) % 4) % 4));
    }
}
