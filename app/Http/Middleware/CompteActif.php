<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lot A2 : une entreprise bloquée par l'admin perd l'accès tout de suite,
 * même si sa session (jeton) était encore ouverte. Elle garde seulement la
 * déconnexion, l'export de ses données et la suppression de son compte.
 */
class CompteActif
{
    private const ROUTES_PERMISES = ['auth.logout', 'compte.export', 'compte.supprimer'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user?->role === 'entreprise' && $user->entreprise?->statut === 'bloque'
            && !in_array($request->route()?->getName(), self::ROUTES_PERMISES, true)) {
            return response()->json([
                'message' => 'Votre compte entreprise est bloqué.'
                    . ($user->entreprise->motif_decision ? " Motif : {$user->entreprise->motif_decision}" : ''),
                'statut_entreprise' => 'bloque',
            ], 403);
        }

        // Lot A3.2 : compte candidat bloqué par l'admin
        if ($user?->bloque_le !== null && $user?->role === 'etudiant'
            && !in_array($request->route()?->getName(), self::ROUTES_PERMISES, true)) {
            return response()->json([
                'message' => \App\Http\Controllers\AuthController::messageCompteBloque($user),
                'compte_bloque' => true,
            ], 403);
        }

        return $next($request);
    }
}
