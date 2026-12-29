<?php

namespace App\Http\Controllers;

use App\Models\CandidatureExterne;
use App\Models\Offre;
use App\Services\OffresExternes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * Offres où l'on postule sur le site de l'organisme.
 *  - Public : le navigateur signale le clic vers ce site.
 *  - Candidat : « J'ai postulé », suivi dans Mes candidatures.
 *  - Admin : clics, comptes créés et candidatures déclarées (nombres seulement).
 */
class OffresExternesController extends Controller
{
    public const PERIODES = ['30', '90', '365', 'tout'];

    public function clic(Request $request, int $id)
    {
        $offre = Offre::find($id);
        if (!$offre || !$offre->estVisible() || !$offre->seCandidateAilleurs()) {
            return response()->json(['message' => "Cette offre n'existe pas ou n'est plus disponible."], 404);
        }
        OffresExternes::compterClic($offre, $request);
        return response()->noContent();
    }

    public function mesCandidatures()
    {
        $liste = CandidatureExterne::with('offre.entreprise:id,nom_entreprise')->where('user_id', Auth::id())->latest()->limit(200)->get();
        return response()->json($liste->map(fn ($c) => OffresExternes::fiche($c))->values());
    }

    public function declarer(int $id)
    {
        $offre = Offre::find($id);
        if (!$offre || !$offre->estVisible() || !$offre->seCandidateAilleurs()) {
            return response()->json(['message' => "Cette offre n'existe pas ou ne se postule pas sur le site de l'organisme."], 404);
        }
        $c = CandidatureExterne::firstOrCreate(['user_id' => Auth::id(), 'offre_id' => $offre->id]);
        return response()->json([
            'message' => 'Ajoutée à vos candidatures.',
            'candidature' => OffresExternes::fiche($c->load('offre.entreprise:id,nom_entreprise')),
        ], $c->wasRecentlyCreated ? 201 : 200);
    }

    public function retirer(int $id)
    {
        CandidatureExterne::where('user_id', Auth::id())->where('offre_id', $id)->delete();
        return response()->json(['message' => 'Retirée de vos candidatures.']);
    }

    public function statistiques(Request $request)
    {
        $periode = $request->validate(['periode' => ['nullable', Rule::in(self::PERIODES)]])['periode'] ?? '30';
        $depuis = $periode === 'tout' ? null : now()->subDays((int) $periode)->startOfDay();
        return response()->json(['periode' => $periode,
            ...Cache::remember("offres-externes:{$periode}", 600, fn () => OffresExternes::statistiques($depuis))]);
    }
}
