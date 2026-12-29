<?php

namespace App\Services;

use App\Models\CandidatureExterne;
use App\Models\Offre;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Offres où l'on postule sur le site de l'organisme : clics vers ce site,
 * candidatures déclarées par les candidats, comptes créés depuis ces offres.
 * Uniquement des nombres côté admin.
 */
class OffresExternes
{
    /** Un clic par visiteur, par offre et par jour ; les robots ne sont pas comptés */
    public static function compterClic(Offre $offre, Request $request): bool
    {
        $agent = (string) $request->userAgent();
        if ($agent === '' || StatistiquesOffre::estRobot($agent)) {
            return false;
        }
        $jour = today()->toDateString();
        $empreinte = 'clic-externe:' . hash('sha256', $offre->id . '|' . $jour . '|' . $request->ip() . '|' . $agent . '|' . config('app.key'));
        if (!Cache::add($empreinte, 1, now()->endOfDay())) {
            return false;
        }
        DB::table('offre_clics_externes')->upsert(
            [['offre_id' => $offre->id, 'jour' => $jour, 'clics' => 1]],
            ['offre_id', 'jour'],
            ['clics' => DB::raw('offre_clics_externes.clics + 1')]
        );
        return true;
    }

    /** Fiche d'une candidature déclarée, pour Mes candidatures */
    public static function fiche(CandidatureExterne $c): array
    {
        $o = $c->offre;
        return [
            'id' => $c->id,
            'le' => $c->created_at->toIso8601String(),
            'offre' => $o ? [
                'id' => $o->id,
                'titre' => $o->titre,
                'type' => $o->type,
                'organisme' => $o->organisme ?: $o->entreprise?->nom_entreprise,
                'lien_candidature' => $o->lien_candidature,
                'date_limite' => ($o->date_limite_candidature ?? $o->date_debut)?->toDateString(),
                'visible' => $o->estVisible(),
            ] : null,
        ];
    }

    /** Totaux et offres les plus cliquées sur la période */
    public static function statistiques(?Carbon $depuis): array
    {
        $clics = DB::table('offre_clics_externes')->when($depuis, fn ($q) => $q->where('jour', '>=', $depuis->toDateString()));
        $comptes = DB::table('users')->whereNotNull('origine_offre_id')->when($depuis, fn ($q) => $q->where('created_at', '>=', $depuis));
        $declarees = DB::table('candidatures_externes')->when($depuis, fn ($q) => $q->where('created_at', '>=', $depuis));

        $parOffreClics = (clone $clics)->selectRaw('offre_id, sum(clics) as total')->groupBy('offre_id')->pluck('total', 'offre_id');
        $parOffreComptes = (clone $comptes)->selectRaw('origine_offre_id as offre_id, count(*) as total')->groupBy('origine_offre_id')->pluck('total', 'offre_id');
        $parOffreDeclarees = (clone $declarees)->selectRaw('offre_id, count(*) as total')->groupBy('offre_id')->pluck('total', 'offre_id');

        $ids = collect($parOffreClics->keys())->merge($parOffreComptes->keys())->merge($parOffreDeclarees->keys())->unique()
            ->sortByDesc(fn ($id) => [(int) ($parOffreClics[$id] ?? 0), (int) ($parOffreComptes[$id] ?? 0)])->take(20)->values();
        $offres = Offre::with('entreprise:id,nom_entreprise')->whereIn('id', $ids)->get(['id', 'titre', 'type', 'organisme', 'entreprise_id'])->keyBy('id');

        return [
            'clics' => (int) (clone $clics)->sum('clics'),
            'comptes_crees' => (clone $comptes)->count(),
            'candidatures_declarees' => (clone $declarees)->count(),
            'offres' => $ids->filter(fn ($id) => isset($offres[$id]))->map(fn ($id) => [
                'id' => (int) $id,
                'titre' => $offres[$id]->titre,
                'type' => $offres[$id]->type,
                'organisme' => $offres[$id]->organisme ?: $offres[$id]->entreprise?->nom_entreprise,
                'clics' => (int) ($parOffreClics[$id] ?? 0),
                'comptes_crees' => (int) ($parOffreComptes[$id] ?? 0),
                'candidatures_declarees' => (int) ($parOffreDeclarees[$id] ?? 0),
            ])->values()->all(),
        ];
    }
}
