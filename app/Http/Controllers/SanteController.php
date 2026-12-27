<?php

namespace App\Http\Controllers;

use App\Support\Fichiers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Point de contrôle pour la surveillance de disponibilité (Uptime Kuma…).
 * Plus complet que /up (qui vérifie seulement que PHP répond) :
 *  - la base PostgreSQL répond ;
 *  - les emails ne s'accumulent pas : un code à 6 chiffres en attente depuis
 *    plus de 2 minutes signifie que le worker est arrêté ;
 *  - le disque des fichiers envoyés (CV, pièces) accepte une écriture.
 * 200 si tout va bien, 503 sinon. Aucune donnée sensible n'est renvoyée.
 */
class SanteController extends Controller
{
    private const RETARD_MAX_SECONDES = 120;

    public function __invoke()
    {
        $controles = ['base' => 'ok', 'emails' => 'ok', 'fichiers' => 'ok'];

        try {
            DB::select('select 1');
        } catch (\Throwable $e) {
            report($e);
            $controles['base'] = 'indisponible';
        }

        if ($controles['base'] === 'ok' && config('queue.default') === 'database' && Schema::hasTable('jobs')) {
            $enRetard = DB::table('jobs')
                ->where('queue', 'urgent')
                ->where('created_at', '<', now()->subSeconds(self::RETARD_MAX_SECONDES)->getTimestamp())
                ->exists();
            if ($enRetard) {
                $controles['emails'] = 'en retard';
            }
        }

        if (!Fichiers::disqueInscriptible('local')) {
            $controles['fichiers'] = 'en erreur';
        }

        $ok = !in_array(false, array_map(fn ($v) => $v === 'ok', $controles), true);

        return response()->json(['statut' => $ok ? 'ok' : 'degrade', ...$controles], $ok ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
