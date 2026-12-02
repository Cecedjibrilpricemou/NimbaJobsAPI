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
 *
 * KYC : par défaut, l'entreprise doit être VALIDÉE ("entreprise").
 * "entreprise:dossier" accepte aussi une entreprise en cours de
 * vérification : réservé aux routes de "Mon dossier".
 */
class EntrepriseMiddleware
{
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json(['message' => 'Non authentifié. Veuillez vous connecter.'], 401);
        }

        if ($user->role !== 'entreprise') {
            return response()->json(['message' => 'Accès refusé : réservé aux entreprises.'], 403);
        }

        if ($mode !== 'dossier' && $user->entreprise?->statut !== 'valider') {
            return response()->json([
                'message' => "Votre compte entreprise n'est pas encore validé : complétez votre dossier.",
                'statut_entreprise' => $user->entreprise?->statut,
            ], 403);
        }

        return $next($request);
    }
}
