<?php

namespace App\Http\Middleware;

use App\Services\LienDossier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lien personnel « compléter mon dossier » : retrouve l'entreprise à partir
 * du lien reçu par email, sans connexion. Le contrôleur du dossier l'utilise
 * à la place de l'entreprise connectée.
 */
class DossierParJeton
{
    public function handle(Request $request, Closure $next): Response
    {
        $entreprise = LienDossier::trouver((string) $request->route('jeton'));
        if (!$entreprise) {
            return response()->json([
                'message' => "Ce lien n'est plus valable. Connectez-vous avec votre email et votre mot de passe : un nouveau lien vous sera envoyé par email.",
                'lien_expire' => true,
            ], 410);
        }
        $request->attributes->set('entreprise_dossier', $entreprise);
        $request->route()->forgetParameter('jeton');

        return $next($request);
    }
}
