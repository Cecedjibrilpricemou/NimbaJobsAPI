<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use App\Models\User;
use App\Services\Recommandations;
use Illuminate\Http\Request;

/** Offres recommandées (tableau de bord candidat) et désinscription des alertes. */
class RecommandationController extends Controller
{
    public function index(Request $request)
    {
        $profil = Profile::where('user_id', $request->user()->id)->first();
        if (!$profil) {
            return response()->json(['recommandations' => [], 'alertes_email' => false]);
        }

        $limite = min(max((int) $request->query('limite', 6), 1), 12);
        $recos = Recommandations::pour($profil, $limite)->map(fn ($r) => [
            'offre' => [...$r['offre']->toArray(), 'entreprise_nom' => $r['offre']->entreprise?->nom_entreprise],
            'score' => $r['score'],
            'raisons' => $r['raisons'],
        ]);

        return response()->json(['recommandations' => $recos, 'alertes_email' => (bool) $profil->alertes_email]);
    }

    /** Lien "Ne plus recevoir ces alertes" (URL signée, sans connexion). */
    public function desinscrire(User $user)
    {
        Profile::where('user_id', $user->id)->update(['alertes_email' => false]);
        return response()->json(['message' => "C'est noté : vous ne recevrez plus d'alertes d'offres. Vous pouvez les réactiver depuis votre profil."]);
    }
}
