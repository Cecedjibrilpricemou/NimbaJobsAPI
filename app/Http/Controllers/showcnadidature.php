<?php

namespace App\Http\Controllers;

use App\Models\Candidature;
use App\Models\Profile;
use Illuminate\Support\Facades\Auth;

/**
 * Détail d'une candidature + candidat.
 *
 * Correction lot 1 : avant, tout utilisateur connecté pouvait consulter
 * n'importe quelle candidature (et les données du candidat) via son id,
 * et la route plantait si l'id n'existait pas.
 */
class showcnadidature extends Controller
{
    public function show(string $id)
    {
        $candidature = Candidature::with(['offre', 'user.profile'])->find($id);

        if (!$candidature) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }

        $user = Auth::user();
        $autorise = match ($user->role) {
            'admin'      => true,
            'etudiant'   => (int) $candidature->user_id === (int) $user->id,
            'entreprise' => $user->entreprise !== null
                            && (int) $candidature->offre?->entreprise_id === (int) $user->entreprise->id,
            default      => false,
        };

        if (!$autorise) {
            return response()->json(['message' => 'Accès refusé à cette candidature.'], 403);
        }

        if ($user->role === 'entreprise') {
            Profile::masquerPourRecruteur([$candidature]); // ni genre ni âge pour le recruteur
        }

        // Format de réponse conservé à l'identique pour ne pas casser le front
        return response()->json(['candidature', $candidature, 'user', $candidature->user]);
    }
}
