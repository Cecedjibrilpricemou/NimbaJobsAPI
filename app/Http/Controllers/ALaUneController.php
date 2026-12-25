<?php

namespace App\Http\Controllers;

use App\Models\MiseEnAvant;
use App\Models\Offre;
use App\Services\ALaUne;
use App\Services\Premium;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

/** Lot 3.2 — mise en avant « À la une » (entreprise) et retrait par l'admin */
class ALaUneController extends Controller
{
    /** Places libres, coût, durée et solde de crédits de l'entreprise */
    public function places()
    {
        return response()->json([...ALaUne::places(), 'solde_credits' => Premium::soldeCredits(Auth::user()->entreprise)]);
    }

    public function mettre(string $id)
    {
        $entreprise = Auth::user()->entreprise;
        $offre = Offre::where('entreprise_id', $entreprise->id)->findOrFail($id);
        $resultat = ALaUne::mettre($entreprise, $offre);
        if (is_array($resultat)) {
            return response()->json($resultat, 422);
        }
        return response()->json([
            'message' => "Votre offre est à la une jusqu'au " . Premium::jour($resultat->fin_le) . '.',
            'offre' => $offre->fresh(),
            ...Arr::only(ALaUne::places(), ['places_prises', 'prochaine_place_le']),
            'solde_credits' => Premium::soldeCredits($entreprise),
        ], 201);
    }

    /** Admin : retire une offre de la une (motif envoyé à l'entreprise, crédits rendus) */
    public function retirer(Request $request, string $id)
    {
        $motif = trim($request->validate(['motif' => ['required', 'string', 'min:5', 'max:500']],
            ['motif.required' => "Indiquez un motif (il est envoyé à l'entreprise).", 'motif.min' => 'Le motif doit contenir au moins 5 caractères.'])['motif']);
        $mise = MiseEnAvant::where('offre_id', $id)->where('statut', MiseEnAvant::ACTIVE)->latest('id')->first();
        if (!$mise) {
            return response()->json(['message' => "Cette offre n'est pas à la une."], 404);
        }
        ALaUne::retirer($mise, Auth::user(), $motif);
        return response()->json(['message' => "Offre retirée de la une. L'entreprise est prévenue et ses {$mise->credits} crédits sont rendus."]);
    }
}
