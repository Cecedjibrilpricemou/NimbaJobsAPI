<?php

namespace App\Http\Controllers;

use App\Models\Stage;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Point 18 — tableau de bord d'impact (admin).
 * Que produit la plateforme ? Candidats placés (dossier de stage, d'emploi ou de mission
 * ouvert et non annulé), délai de recrutement, répartition par pays, filière, type d'offre
 * et genre, satisfaction (avis), évolution sur 12 mois.
 * Uniquement des agrégats : aucune donnée nominative. Mis en cache 10 minutes.
 */
class ImpactController extends Controller
{
    public const PERIODES = ['30', '90', '365', 'tout'];

    public function __invoke(Request $request)
    {
        $periode = $request->validate(['periode' => ['nullable', Rule::in(self::PERIODES)]])['periode'] ?? '365';
        $depuis = $periode === 'tout' ? null : now()->subDays((int) $periode)->startOfDay();

        return response()->json(Cache::remember("impact:{$periode}", 600, fn () => $this->calculer($periode, $depuis)));
    }

    private function calculer(string $periode, ?Carbon $depuis): array
    {
        $filtre = fn ($q, string $colonne) => $depuis ? $q->where($colonne, '>=', $depuis) : $q;

        // Placements : dossiers ouverts à l'acceptation, hors annulés
        $placements = fn () => $filtre(DB::table('stages as s')->where('s.statut', '!=', Stage::ANNULE), 's.created_at');

        $candidatures = $filtre(DB::table('candidatures'), 'created_at')->count();
        $acceptees = $filtre(DB::table('candidatures')->where('status', 'acceptee'), 'created_at')->count();
        $nbPlacements = $placements()->count();

        // Délai moyen entre la candidature et l'acceptation (ouverture du dossier), en jours
        $delai = $placements()->join('candidatures as c', 'c.id', '=', 's.candidature_id')
            ->selectRaw('avg(extract(epoch from (s.created_at - c.created_at)) / 86400) as jours')->value('jours');

        $parNature = $placements()->selectRaw('s.nature as cle, count(*) as total')->groupBy('s.nature')->pluck('total', 'cle');
        $termines = $filtre(DB::table('stages')->where('statut', Stage::EVALUE), 'evalue_le')->count();

        $parPays = $placements()->join('offres as o', 'o.id', '=', 's.offre_id')
            ->selectRaw("coalesce(nullif(o.pays, ''), 'Non précisé') as cle, count(*) as total")
            ->groupBy('cle')->orderByDesc('total')->limit(10)->pluck('total', 'cle');

        $parFiliere = $placements()->join('profiles as p', 'p.user_id', '=', 's.etudiant_id')
            ->selectRaw("coalesce(nullif(trim(coalesce(p.filiere, p.domaine)), ''), 'Non précisée') as cle, count(*) as total")
            ->groupBy('cle')->orderByDesc('total')->limit(10)->pluck('total', 'cle');

        $parProfil = $placements()->join('profiles as p', 'p.user_id', '=', 's.etudiant_id')
            ->selectRaw("coalesce(p.type_profil, 'etudiant') as cle, count(*) as total")->groupBy('cle')->pluck('total', 'cle');

        $parGenre = $placements()->join('profiles as p', 'p.user_id', '=', 's.etudiant_id')
            ->selectRaw("coalesce(nullif(p.sexe, ''), 'Non précisé') as cle, count(*) as total")->groupBy('cle')->pluck('total', 'cle');

        $offresParType = $filtre(DB::table('offres'), 'created_at')
            ->selectRaw("coalesce(type, 'stage') as cle, count(*) as total")->groupBy('cle')->pluck('total', 'cle');

        $avis = DB::table('avis_entreprises')->where('statut', 'publie');
        if ($depuis) $avis->where('modere_le', '>=', $depuis);
        $satisfaction = $avis->selectRaw('avg(note) as moyenne, count(*) as nombre')->first();

        return [
            'periode' => $periode,
            'genere_le' => now()->toIso8601String(),
            'chiffres' => [
                'candidats_inscrits' => $filtre(DB::table('users')->where('role', 'etudiant'), 'created_at')->count(),
                'entreprises_validees' => $filtre(DB::table('entreprises')->where('statut', 'valider'), 'created_at')->count(),
                'offres_publiees' => $filtre(DB::table('offres'), 'created_at')->count(),
                'candidatures' => $candidatures,
                'placements' => $nbPlacements,
                'taux_acceptation' => $candidatures ? round($acceptees / $candidatures * 100, 1) : null,
                'delai_moyen_jours' => $delai === null ? null : round((float) $delai, 1),
                'dossiers_termines' => $termines,
                'satisfaction' => $satisfaction?->nombre ? round((float) $satisfaction->moyenne, 1) : null,
                'avis_publies' => (int) ($satisfaction?->nombre ?? 0),
            ],
            'placements_par_nature' => $parNature,
            'placements_par_pays' => $parPays,
            'placements_par_filiere' => $parFiliere,
            'placements_par_profil' => $parProfil,
            'placements_par_genre' => $parGenre,
            'offres_par_type' => $offresParType,
            'evolution' => $this->evolution(),
        ];
    }

    /** 12 derniers mois : inscriptions de candidats, candidatures, placements */
    private function evolution(): array
    {
        $debut = now()->startOfMonth()->subMonths(11);
        $parMois = fn ($q, string $colonne) => $q->where($colonne, '>=', $debut)
            ->selectRaw("to_char(date_trunc('month', {$colonne}), 'YYYY-MM') as mois, count(*) as total")
            ->groupBy('mois')->pluck('total', 'mois');

        $inscrits = $parMois(DB::table('users')->where('role', 'etudiant'), 'created_at');
        $candidatures = $parMois(DB::table('candidatures'), 'created_at');
        $placements = $parMois(DB::table('stages')->where('statut', '!=', Stage::ANNULE), 'created_at');

        $mois = [];
        for ($i = 0; $i < 12; $i++) {
            $cle = $debut->copy()->addMonths($i)->format('Y-m');
            $mois[] = [
                'mois' => $cle,
                'inscrits' => (int) ($inscrits[$cle] ?? 0),
                'candidatures' => (int) ($candidatures[$cle] ?? 0),
                'placements' => (int) ($placements[$cle] ?? 0),
            ];
        }
        return $mois;
    }
}
