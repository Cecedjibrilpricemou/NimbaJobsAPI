<?php

namespace App\Services;

use App\Mail\AlerteOffres;
use App\Models\Offre;
use App\Models\Profile;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Alertes email quotidiennes : pour chaque candidat qui les a activées, les
 * offres publiées depuis la dernière alerte (24 h au plus loin) qui
 * correspondent bien à son profil. Pas d'offre pertinente = pas d'email.
 */
class AlertesOffres
{
    public const MAX_OFFRES = 5;

    private const TYPES = ['stage' => 'Stage', 'emploi' => 'Emploi', 'alternance' => 'Alternance', 'freelance' => 'Freelance', 'bourse' => 'Bourse', 'petit_boulot' => 'Petit boulot'];

    /**
     * @param int[]|null $seulement lot 11.2 : limiter à ces candidats (Plus : alertes dans l'heure)
     * @return int nombre d'emails mis en file d'envoi
     */
    public static function envoyer(?array $seulement = null): int
    {
        if ($seulement === []) {
            return 0;
        }
        $envoyes = 0;
        $plateforme = ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
        $front = rtrim((string) config('app.front_url'), '/');

        Profile::with('user:id,email,email_verified_at,role')
            ->where('alertes_email', true)
            ->when($seulement !== null, fn ($q) => $q->whereIn('user_id', $seulement))
            ->whereHas('user', fn ($q) => $q->where('role', 'etudiant')->whereNotNull('email_verified_at'))
            ->chunkById(200, function ($profils) use (&$envoyes, $plateforme, $front) {
                foreach ($profils as $profil) {
                    $depuis = $profil->alertes_envoyees_le && $profil->alertes_envoyees_le->gt(now()->subDay())
                        ? $profil->alertes_envoyees_le : now()->subDay();
                    $recos = Recommandations::pour($profil, self::MAX_OFFRES, $depuis, Recommandations::SCORE_ALERTE);
                    $profil->forceFill(['alertes_envoyees_le' => now()])->save();
                    if ($recos->isEmpty()) {
                        continue;
                    }

                    $offres = $recos->map(fn ($r) => [
                        'titre' => $r['offre']->titre,
                        'entreprise' => $r['offre']->nomRecruteur(),
                        'lieu' => self::lieu($r['offre']),
                        'type' => self::TYPES[$r['offre']->type ?? 'stage'] ?? 'Offre',
                        'lien' => "{$front}/offres/{$r['offre']->id}",
                        'raisons' => implode(' · ', $r['raisons']),
                    ])->all();

                    Mail::to($profil->user->email)->send(new AlerteOffres(
                        $profil->prenom ?: 'à vous',
                        $offres,
                        $plateforme,
                        self::lienDesinscription($profil->user_id),
                        "{$front}/#stages",
                    ));
                    $envoyes++;
                }
            });

        return $envoyes;
    }

    /**
     * Lien de désinscription : page du site qui confirme d'un clic
     * (signature sans expiration, propre à l'utilisateur).
     */
    public static function lienDesinscription(int $userId): string
    {
        $chemin = URL::signedRoute('alertes.desinscription', ['user' => $userId], absolute: false);
        parse_str((string) parse_url($chemin, PHP_URL_QUERY), $query);
        return rtrim((string) config('app.front_url'), '/') . '/alertes/desinscription?u=' . $userId . '&signature=' . ($query['signature'] ?? '');
    }

    private static function lieu(Offre $o): string
    {
        $lieu = implode(', ', array_filter([$o->location, $o->pays]));
        return $o->mode_travail === 'teletravail' ? 'Télétravail' . ($o->pays ? " · {$o->pays}" : '') : $lieu;
    }
}
