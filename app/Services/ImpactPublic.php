<?php

namespace App\Services;

use App\Models\Candidature;
use App\Models\Stage;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lot 12 : rapport d'impact public. Des agrégats seulement ; les petits groupes
 * sont regroupés pour que personne ne soit reconnaissable. Publié quand l'admin
 * l'active (paramètre impact_public). Mis en cache 1 heure.
 */
class ImpactPublic
{
    /** En dessous, un pays rejoint « Autres pays » */
    public const SEUIL_GROUPE = 5;
    /** Part des femmes montrée à partir de ce nombre de personnes placées */
    public const SEUIL_GENRE = 20;
    /** Une candidature compte pour le taux de réponse après ce délai */
    public const JOURS_REPONSE = 10;

    public static function publie(): bool
    {
        return (bool) (ParametresSite::tous()['impact_public'] ?? false);
    }

    public static function rapport(): array
    {
        return Cache::remember('impact:public', 3600, fn () => self::calculer());
    }

    private static function calculer(): array
    {
        $placements = fn () => DB::table('stages as s')->where('s.statut', '!=', Stage::ANNULE);
        $nbPlaces = (int) $placements()->distinct('s.etudiant_id')->count('s.etudiant_id');

        $delai = $placements()->join('candidatures as c', 'c.id', '=', 's.candidature_id')
            ->selectRaw('avg(extract(epoch from (s.created_at - c.created_at)) / 86400) as jours')->value('jours');

        // Taux de réponse : candidatures de 12 mois, vieilles d'au moins 10 jours, avec une vraie réponse de l'entreprise
        $base = fn () => DB::table('candidatures')->where('created_at', '>=', now()->subYear())
            ->where('created_at', '<=', now()->subDays(self::JOURS_REPONSE));
        $aRepondre = $base()->count();
        $repondues = $base()->whereNotNull('repondue_le')->where('reponse_auto', false)->count();

        $femmes = null;
        if ($nbPlaces >= self::SEUIL_GENRE) {
            $f = $placements()->join('profiles as p', 'p.user_id', '=', 's.etudiant_id')
                ->whereIn('p.sexe', ['Féminin', 'F'])->distinct('s.etudiant_id')->count('s.etudiant_id');
            $femmes = round($f / $nbPlaces * 100);
        }

        $pays = $placements()->join('offres as o', 'o.id', '=', 's.offre_id')
            ->selectRaw("coalesce(nullif(o.pays, ''), 'Non précisé') as cle, count(*) as total")
            ->groupBy('cle')->orderByDesc('total')->pluck('total', 'cle');

        return [
            'genere_le' => now()->toIso8601String(),
            'depuis_le' => ($d = DB::table('users')->min('created_at')) ? substr((string) $d, 0, 10) : null,
            'chiffres' => [
                'candidats_inscrits' => DB::table('users')->where('role', 'etudiant')->count(),
                'entreprises_verifiees' => DB::table('entreprises')->where('statut', 'valider')->count(),
                'offres_publiees' => DB::table('offres')->where('moderation', 'publiee')->count(),
                'candidatures' => DB::table('candidatures')->count(),
                'personnes_placees' => $nbPlaces,
                'petits_boulots_termines' => DB::table('candidatures')->where('status', Candidature::STATUS_TERMINEE)->count(),
                'experiences_verifiees' => DB::table('experiences_verifiees')->count(),
                'taux_reponse' => $aRepondre >= self::SEUIL_GROUPE ? round($repondues / $aRepondre * 100) : null,
                'delai_moyen_jours' => $delai === null ? null : (int) round((float) $delai),
                'femmes_placees_pct' => $femmes,
            ],
            'par_pays' => self::regrouper($pays, 'Autres pays'),
            'evolution' => self::evolution(),
        ];
    }

    /** Groupes de moins de SEUIL_GROUPE réunis sous une seule ligne */
    public static function regrouper($totaux, string $autres): array
    {
        $lignes = [];
        $reste = 0;
        foreach ($totaux as $cle => $total) {
            if ($total >= self::SEUIL_GROUPE) {
                $lignes[] = ['libelle' => (string) $cle, 'total' => (int) $total];
            } else {
                $reste += (int) $total;
            }
        }
        if ($reste > 0) {
            $lignes[] = ['libelle' => $autres, 'total' => $reste];
        }
        return $lignes;
    }

    /** 12 derniers mois : candidatures et personnes placées */
    private static function evolution(): array
    {
        $debut = now()->startOfMonth()->subMonths(11);
        $parMois = fn ($q) => $q->where('created_at', '>=', $debut)
            ->selectRaw("to_char(date_trunc('month', created_at), 'YYYY-MM') as mois, count(*) as total")
            ->groupBy('mois')->pluck('total', 'mois');
        $candidatures = $parMois(DB::table('candidatures'));
        $placements = $parMois(DB::table('stages')->where('statut', '!=', Stage::ANNULE));

        $mois = [];
        for ($i = 0; $i < 12; $i++) {
            $cle = $debut->copy()->addMonths($i)->format('Y-m');
            $mois[] = ['mois' => $cle, 'candidatures' => (int) ($candidatures[$cle] ?? 0), 'placements' => (int) ($placements[$cle] ?? 0)];
        }
        return $mois;
    }
}
