<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autorise uniquement les utilisateurs ayant le rôle "entreprise".
 *
 * À utiliser APRÈS "auth:api" : ce middleware vérifie le rôle,
 * pas l'authentification.
 *   - 401 : aucun utilisateur connecté (token absent ou invalide)
 *   - 403 : connecté mais rôle non autorisé
 */
class EntrepriseMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json(['message' => 'Non authentifié. Veuillez vous connecter.'], 401);
        }

        if ($user->role !== 'entreprise') {
            return response()->json(['message' => 'Accès refusé : réservé aux entreprises.'], 403);
        }

        return $next($request);
    }
}
