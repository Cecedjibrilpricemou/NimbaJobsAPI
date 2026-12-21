<?php

namespace App\Services;

use App\Models\Entreprise;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Lien personnel pour compléter un dossier d'entreprise.
 * Une entreprise ne peut pas se connecter avant sa validation : quand l'admin
 * demande des compléments, elle reçoit ce lien (valable 7 jours) qui n'ouvre
 * que son dossier. Seule l'empreinte du lien est enregistrée.
 */
class LienDossier
{
    public const DUREE_JOURS = 7;

    /** Crée un nouveau lien (l'ancien ne fonctionne plus) et renvoie son adresse complète. */
    public static function creer(Entreprise $e): string
    {
        $jeton = Str::random(48);
        $e->forceFill([
            'lien_dossier_hash' => hash('sha256', $jeton),
            'lien_dossier_expire_le' => now()->addDays(self::DUREE_JOURS),
        ])->save();

        // Développement uniquement (emails écrits dans le journal) : pour les tests
        if (app()->environment('local') && config('mail.default') === 'log') {
            Log::info("[LIEN-DOSSIER-DEV] {$e->user?->email} : {$jeton}");
        }

        return config('app.front_url') . '/pro/completer/' . $jeton;
    }

    /** Entreprise à qui appartient ce lien, s'il est encore valable. */
    public static function trouver(string $jeton): ?Entreprise
    {
        if (strlen($jeton) < 40 || strlen($jeton) > 64) {
            return null;
        }
        $e = Entreprise::where('lien_dossier_hash', hash('sha256', $jeton))->first();
        if (!$e || $e->statut !== 'a_completer' || !$e->lien_dossier_expire_le || $e->lien_dossier_expire_le->isPast()) {
            return null;
        }
        return $e;
    }

    public static function valable(Entreprise $e): bool
    {
        return $e->lien_dossier_hash && $e->lien_dossier_expire_le && $e->lien_dossier_expire_le->isFuture();
    }

    public static function supprimer(Entreprise $e): void
    {
        $e->forceFill(['lien_dossier_hash' => null, 'lien_dossier_expire_le' => null])->save();
    }
}
