<?php

namespace App\Services;

use App\Models\Candidature;
use App\Models\MiseEnAvant;
use App\Models\Offre;
use App\Models\OffreVue;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lot 11.1 : vues et statistiques d'une offre.
 * Une vue = un navigateur qui ouvre la page de l'offre, compté une fois par jour.
 * Rien n'est gardé sur le visiteur : seulement un compteur par offre et par jour
 * (l'empreinte servant à ne pas compter deux fois disparaît à minuit).
 */
class StatistiquesOffre
{
    public const JOURS = 30;
    /** Sous ce nombre de vues, le taux de candidature ne veut rien dire */
    public const VUES_MIN_TAUX = 20;
    private const ROBOTS = '/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|telegram|curl|wget|python|headless|lighthouse/i';

    public static function estRobot(string $agent): bool
    {
        return (bool) preg_match(self::ROBOTS, $agent);
    }

    public static function compter(Offre $offre, Request $request): bool
    {
        $agent = (string) $request->userAgent();
        if ($agent === '' || self::estRobot($agent)) {
            return false;
        }
        $jour = today()->toDateString();
        $empreinte = 'vue-offre:' . hash('sha256', $offre->id . '|' . $jour . '|' . $request->ip() . '|' . $agent . '|' . config('app.key'));
        if (!Cache::add($empreinte, 1, now()->endOfDay())) {
            return false;
        }
        DB::table('offre_vues')->upsert(
            [['offre_id' => $offre->id, 'jour' => $jour, 'vues' => 1]],
            ['offre_id', 'jour'],
            ['vues' => DB::raw('offre_vues.vues + 1')]
        );
        return true;
    }

    /**
     * Gratuit : totaux (vues, candidatures, taux, statuts).
     * Pass : en plus, les 30 derniers jours et l'effet de la mise « À la une ».
     */
    public static function pour(Offre $offre, bool $detail): array
    {
        $vues = (int) OffreVue::where('offre_id', $offre->id)->sum('vues');
        $parStatut = Candidature::where('offre_id', $offre->id)->selectRaw('status, count(*) as nb')->groupBy('status')->pluck('nb', 'status')
            ->map(fn ($n) => (int) $n)->all();
        $candidatures = array_sum($parStatut);

        $resultat = [
            'vues' => $vues,
            'candidatures' => $candidatures,
            'taux' => $vues >= self::VUES_MIN_TAUX ? round($candidatures * 100 / $vues, 1) : null,
            'par_statut' => $parStatut,
            'vues_depuis' => OffreVue::where('offre_id', $offre->id)->min('jour'),
            'detail' => $detail,
            'jours' => null,
            'a_la_une' => null,
        ];
        if (!$detail) {
            return $resultat;
        }

        $debut = today()->subDays(self::JOURS - 1);
        $vuesJour = OffreVue::where('offre_id', $offre->id)->whereDate('jour', '>=', $debut)->pluck('vues', 'jour')
            ->mapWithKeys(fn ($v, $j) => [Carbon::parse($j)->toDateString() => (int) $v]);
        $candJour = Candidature::where('offre_id', $offre->id)->where('created_at', '>=', $debut)
            ->get(['created_at'])->groupBy(fn ($c) => $c->created_at->toDateString())->map->count();
        $jours = [];
        for ($j = $debut->copy(); $j->lte(today()); $j->addDay()) {
            $cle = $j->toDateString();
            $jours[] = ['jour' => $cle, 'vues' => $vuesJour[$cle] ?? 0, 'candidatures' => $candJour[$cle] ?? 0];
        }
        $resultat['jours'] = $jours;

        // Effet de la mise à la une : vues par jour pendant, et en dehors
        $periodes = MiseEnAvant::where('offre_id', $offre->id)->orderBy('debut_le')->get(['debut_le', 'fin_le', 'terminee_le']);
        if ($periodes->isNotEmpty()) {
            $toutes = OffreVue::where('offre_id', $offre->id)->get(['jour', 'vues']);
            $pendant = $toutes->filter(fn ($v) => $periodes->contains(fn ($p) =>
                $v->jour->between($p->debut_le->copy()->startOfDay(), ($p->terminee_le ?? $p->fin_le)->copy()->endOfDay())));
            $hors = $toutes->diff($pendant);
            $moyenne = fn ($l) => $l->count() ? round($l->sum('vues') / $l->count(), 1) : null;
            $resultat['a_la_une'] = [
                'periodes' => $periodes->map(fn ($p) => ['du' => $p->debut_le->toDateString(), 'au' => ($p->terminee_le ?? $p->fin_le)->toDateString()])->values(),
                'vues_jour_pendant' => $moyenne($pendant),
                'vues_jour_hors' => $moyenne($hors),
            ];
        }
        return $resultat;
    }
}
