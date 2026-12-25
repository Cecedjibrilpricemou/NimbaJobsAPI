<?php

namespace App\Services;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\Parametre;
use App\Support\ParametresSite;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Lot 2.2 — Réactivité des entreprises : « Répond à 92 % des candidatures,
 * en 4 jours en moyenne ».
 *
 *  - Candidatures des 6 derniers mois, comptées à partir de la mise en ligne
 *    du lot (date enregistrée par la migration) ; petits boulots exclus.
 *  - Une candidature compte quand l'entreprise a répondu (entretien ou
 *    décision : repondue_le), ou quand elle aurait dû répondre : réponse
 *    automatique envoyée, ou plus de 10 jours sans réponse.
 *  - Score affiché à partir de 5 candidatures comptées.
 *  - Badge « Répond à ses candidats » : au moins 80 % et 10 jours au plus.
 *  - Rappel groupé par email : candidatures sans réponse depuis 7 jours,
 *    au plus un rappel tous les 3 jours.
 */
class Reactivite
{
    public const MOIS = 6;
    public const MINIMUM = 5;
    /** Sans réponse au-delà de ce délai : compte comme « pas de réponse » */
    public const JOURS_ATTENTE = 10;
    public const BADGE_TAUX = 80;
    public const BADGE_JOURS = 10;
    /** Filtre « Ne répond pas » du back-office : moins de 50 % */
    public const TAUX_NE_REPOND_PAS = 50;
    public const JOURS_RAPPEL = 7;
    public const ECART_RAPPELS = 3;

    public const CLE_DEPUIS = 'reactivite_depuis';

    /** Début de la période : il y a 6 mois, mais jamais avant la mise en ligne du lot */
    public static function depuis(): Carbon
    {
        $lancement = Cache::rememberForever('reactivite_depuis', fn () => Parametre::where('cle', self::CLE_DEPUIS)->value('valeur'));
        $sixMois = now()->subMonths(self::MOIS);
        if (!$lancement) {
            return $sixMois;
        }
        $lancement = Carbon::parse($lancement);
        return $lancement->gt($sixMois) ? $lancement : $sixMois;
    }

    /** Réactivité d'une entreprise (null si moins de 5 candidatures comptées) */
    public static function pour(Entreprise $entreprise): ?array
    {
        return self::pourPlusieurs([$entreprise->id])[$entreprise->id] ?? null;
    }

    /** Détail pour l'espace de l'entreprise : score, ou combien de candidatures manquent */
    public static function detail(Entreprise $entreprise): array
    {
        $stats = self::calculer([$entreprise->id])[$entreprise->id] ?? ['comptees' => 0];
        return [
            'score' => self::score($stats),
            'candidatures_comptees' => $stats['comptees'],
            'minimum' => self::MINIMUM,
            'badge_taux' => self::BADGE_TAUX,
            'badge_jours' => self::BADGE_JOURS,
            'mois' => self::MOIS,
        ];
    }

    /** @return array<int, array|null> réactivité par identifiant d'entreprise */
    public static function pourPlusieurs(array $ids): array
    {
        $scores = [];
        foreach (self::calculer($ids) as $id => $stats) {
            $scores[$id] = self::score($stats);
        }
        return $scores + array_fill_keys($ids, null);
    }

    private static function score(array $stats): ?array
    {
        if ($stats['comptees'] < self::MINIMUM) {
            return null;
        }
        $taux = (int) round(100 * $stats['repondues'] / $stats['comptees']);
        $delai = $stats['repondues'] ? round($stats['secondes'] / $stats['repondues'] / 86400, 1) : null;
        return [
            'taux' => $taux,
            'delai_jours' => $delai,
            'candidatures' => $stats['comptees'],
            'badge' => $taux >= self::BADGE_TAUX && $delai !== null && $delai <= self::BADGE_JOURS,
            'ne_repond_pas' => $taux < self::TAUX_NE_REPOND_PAS,
        ];
    }

    /** Compte, par entreprise : candidatures comptées, répondues et délai total */
    private static function calculer(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $depuis = self::depuis();
        $limiteAttente = now()->subDays(self::JOURS_ATTENTE);
        $stats = [];

        DB::table('candidatures')
            ->join('offres', 'offres.id', '=', 'candidatures.offre_id')
            ->whereIn('offres.entreprise_id', $ids)
            ->where('offres.type', '!=', Offre::TYPE_PETIT_BOULOT)
            ->where('candidatures.created_at', '>=', $depuis)
            ->where(fn ($q) => $q->whereNotNull('candidatures.repondue_le')
                ->orWhere('candidatures.status', Candidature::STATUS_CLOTUREE)
                ->orWhere('candidatures.created_at', '<=', $limiteAttente))
            ->select('offres.entreprise_id', 'candidatures.created_at', 'candidatures.repondue_le')
            ->orderBy('candidatures.id')
            ->lazy(500)
            ->each(function ($c) use (&$stats) {
                $s = $stats[$c->entreprise_id] ??= ['comptees' => 0, 'repondues' => 0, 'secondes' => 0];
                $s['comptees']++;
                if ($c->repondue_le) {
                    $s['repondues']++;
                    $s['secondes'] += max(0, Carbon::parse($c->repondue_le)->getTimestamp() - Carbon::parse($c->created_at)->getTimestamp());
                }
                $stats[$c->entreprise_id] = $s;
            });

        return $stats;
    }

    /**
     * Rappel groupé : un email par entreprise qui a des candidatures sans réponse
     * depuis 7 jours, au plus tous les 3 jours. Renvoie le nombre d'emails.
     */
    public static function envoyerRappels(): int
    {
        $limite = now()->subDays(self::JOURS_RAPPEL);
        $n = 0;

        Entreprise::where('statut', 'valider')
            ->where(fn ($q) => $q->whereNull('rappel_reponses_le')
                ->orWhereDate('rappel_reponses_le', '<=', now()->subDays(self::ECART_RAPPELS)->toDateString()))
            ->whereHas('offres', fn ($q) => $q->where('type', '!=', Offre::TYPE_PETIT_BOULOT)
                ->whereHas('candidatures', fn ($c) => self::sansReponse($c, $limite)))
            ->with('user')
            ->lazyById()->each(function (Entreprise $entreprise) use ($limite, &$n) {
                $offres = $entreprise->offres()->where('type', '!=', Offre::TYPE_PETIT_BOULOT)
                    ->withCount(['candidatures as en_attente' => fn ($c) => self::sansReponse($c, $limite)])
                    ->get()->where('en_attente', '>', 0)->sortByDesc('en_attente');
                $total = $offres->sum('en_attente');
                $email = $entreprise->user?->email;
                if (!$total || !$email) {
                    return;
                }
                $entreprise->forceFill(['rappel_reponses_le' => now()])->save();

                $lignes = [
                    ($total === 1 ? '1 candidat attend' : "{$total} candidats attendent") . ' votre réponse depuis plus de ' . self::JOURS_RAPPEL . ' jours :',
                    ...$offres->take(5)->map(fn ($o) => "« {$o->titre} » : {$o->en_attente} candidature" . ($o->en_attente > 1 ? 's' : ''))->values()->all(),
                ];
                if ($offres->count() > 5) {
                    $lignes[] = 'et ' . ($offres->count() - 5) . ' autre(s) offre(s).';
                }
                $lignes[] = "Un entretien ou un refus poli suffit : les candidats comptent sur une réponse. Votre taux de réponse est affiché sur votre page publique.";

                try {
                    Mail::to($email)->send(new EmailSimple(
                        'Des candidats attendent votre réponse',
                        "Bonjour {$entreprise->nom_entreprise}",
                        'Des candidats attendent votre réponse',
                        $lignes,
                        ParametresSite::tous()['nom_plateforme'] ?? config('app.name'),
                        'Espace professionnel',
                        'Répondre aux candidats',
                        config('app.front_url') . '/entreprisedashboard/listecandidature',
                    ));
                    $n++;
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        return $n;
    }

    /** Candidature reçue ou consultée, sans réponse depuis la limite */
    private static function sansReponse($q, Carbon $limite)
    {
        return $q->whereIn('status', [Candidature::STATUS_EN_ATTENTE, Candidature::STATUS_VUE])->where('created_at', '<=', $limite);
    }
}
