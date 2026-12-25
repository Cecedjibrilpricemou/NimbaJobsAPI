<?php

namespace App\Http\Controllers;

use App\Models\Etablissement;
use App\Services\Etablissements;
use App\Services\ImpactPublic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lot 12 : rapport d'impact public, rattachement du candidat à son établissement
 * et espace de l'établissement (lien secret, chiffres seulement).
 */
class EtablissementController extends Controller
{
    public function impact()
    {
        abort_unless(ImpactPublic::publie(), 404);
        return response()->json(ImpactPublic::rapport());
    }

    /** Candidat : établissement choisi */
    public function moi()
    {
        $profil = Auth::user()->profile;
        if (!$profil) {
            return response()->json(['message' => "Complétez d'abord votre profil.", 'profil_requis' => true], 404);
        }
        $e = $profil->etablissement_id ? Etablissement::find($profil->etablissement_id) : null;
        return response()->json(['etablissement' => $e ? $e->only(['nom', 'type', 'ville']) : null,
            'depuis' => $profil->etablissement_depuis?->toIso8601String()]);
    }

    public function rattacher(Request $request)
    {
        $profil = Auth::user()->profile;
        abort_unless($profil, 404);
        $code = strtoupper(str_replace(' ', '', (string) $request->validate(
            ['code' => ['required', 'string', 'min:6', 'max:12', 'regex:/^[A-Za-z0-9 ]+$/']],
            ['code.required' => 'Indiquez le code donné par votre établissement.', 'code.*' => "Ce code n'existe pas."]
        )['code']));
        $e = Etablissement::where('code', $code)->where('actif', true)->first();
        if (!$e) {
            return response()->json(['message' => "Ce code n'existe pas."], 422);
        }
        $profil->update(['etablissement_id' => $e->id, 'etablissement_depuis' => now()]);
        return response()->json(['message' => "Votre profil est rattaché à {$e->nom}. L'établissement voit des chiffres d'ensemble, jamais votre nom.",
            'etablissement' => $e->only(['nom', 'type', 'ville']), 'depuis' => now()->toIso8601String()]);
    }

    public function detacher()
    {
        $profil = Auth::user()->profile;
        abort_unless($profil, 404);
        $profil->update(['etablissement_id' => null, 'etablissement_depuis' => null]);
        return response()->json(['message' => "Votre profil n'est plus rattaché à un établissement."]);
    }

    /** Espace de l'établissement : lien secret remis par l'équipe */
    public function espace(string $jeton)
    {
        $e = Etablissement::where('jeton_espace', $jeton)->first();
        abort_unless($e && strlen($jeton) === 40, 404);
        return response()->json(Etablissements::espace($e));
    }
}
