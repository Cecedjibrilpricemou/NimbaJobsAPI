<?php

namespace App\Http\Controllers;

use App\Models\ExperienceVerifiee;
use Illuminate\Http\Request;

/**
 * Lot 7.1 : la personne candidate voit ses expériences vérifiées et choisit
 * celles qui sont masquées (elle ne peut pas les modifier).
 */
class ExperienceVerifieeController extends Controller
{
    public function index(Request $request)
    {
        return response()->json(['experiences' => $request->user()->experiencesVerifiees()->get()]);
    }

    public function masquer(Request $request, $id)
    {
        $experience = $request->user()->experiencesVerifiees()->whereKey($id)->first();
        if (!$experience) return response()->json(['message' => 'Expérience introuvable.'], 404);
        $donnees = $request->validate(['masquee' => 'required|boolean']);
        $experience->update(['masquee' => $donnees['masquee']]);
        return response()->json([
            'message' => $donnees['masquee'] ? 'Expérience masquée : les recruteurs ne la voient plus.' : 'Expérience visible par les recruteurs.',
            'experience' => $experience->fresh(),
        ]);
    }
}
