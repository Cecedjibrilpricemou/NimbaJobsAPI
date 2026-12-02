<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autorise :
 *   - les administrateurs ;
 *   - les entreprises dont le compte a été VALIDÉ par l'admin.
 *
 * À utiliser APRÈS "auth:api".
 */
class AdminEntrepriseMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json(['message' => 'Non authentifié. Veuillez vous connecter.'], 401);
        }

        if ($user->role === 'admin') {
            return $next($request);
        }

        if ($user->role === 'entreprise') {
            // Opérateur "?->" : évite un crash si le compte entreprise n'a
            // pas de fiche entreprise liée (donnée incohérente en base).
            if ($user->entreprise?->statut === 'valider') {
                return $next($request);
            }

            return response()->json([
                'message' => "Votre compte entreprise n'est pas encore validé par l'administrateur.",
                'statut_entreprise' => $user->entreprise?->statut,
            ], 403);
        }

        return response()->json(['message' => 'Accès refusé : rôle non autorisé.'], 403);
    }
}
