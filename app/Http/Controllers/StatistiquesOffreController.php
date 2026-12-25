<?php

namespace App\Http\Controllers;

use App\Models\Offre;
use App\Services\Premium;
use App\Services\StatistiquesOffre;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Lot 11.1 : vues des offres et statistiques pour l'entreprise */
class StatistiquesOffreController extends Controller
{
    /** Public : le navigateur signale qu'il a ouvert l'offre (les robots ne sont pas comptés) */
    public function vue(Request $request, int $id)
    {
        $offre = Offre::find($id);
        if (!$offre || !$offre->estVisible()) {
            return response()->json(['message' => "Cette offre n'existe pas ou n'est plus disponible."], 404);
        }
        StatistiquesOffre::compter($offre, $request);
        return response()->noContent();
    }

    public function show(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $offre = Offre::where('entreprise_id', $entreprise->id)->find($id);
        if (!$offre) {
            return response()->json(['message' => 'Offre introuvable.'], 404);
        }
        $pass = Premium::formule($entreprise) !== 'gratuit';
        return response()->json(['offre' => ['id' => $offre->id, 'titre' => $offre->titre], ...StatistiquesOffre::pour($offre, $pass)]);
    }
}
