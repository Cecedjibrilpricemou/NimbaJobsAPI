<?php

namespace App\Services;

use App\Models\Absence;
use App\Models\BureauDossier;
use App\Models\BureauTache;
use App\Models\Entreprise;
use Illuminate\Support\Facades\DB;

/**
 * Lot 9 : départ d'un membre. Ses dossiers en cours et ses tâches à faire ne restent
 * jamais sans personne : ils sont confiés à quelqu'un de l'équipe avant le retrait.
 */
class Passation
{
    /** Ce que la personne a encore en charge */
    public static function aReprendre(Entreprise $entreprise, int $userId): array
    {
        return [
            'dossiers' => BureauDossier::where('entreprise_id', $entreprise->id)->where('responsable_id', $userId)
                ->whereIn('statut', BureauDossier::EN_COURS)->count(),
            'taches' => BureauTache::where('entreprise_id', $entreprise->id)->where('assigne_id', $userId)->whereNull('fait_le')->count(),
        ];
    }

    public static function vide(array $aReprendre): bool
    {
        return array_sum($aReprendre) === 0;
    }

    /** Confie dossiers en cours et tâches à faire à une autre personne ; retourne les nombres transférés */
    public static function transferer(Entreprise $entreprise, int $de, int $a): array
    {
        return DB::transaction(function () use ($entreprise, $de, $a) {
            $dossiers = BureauDossier::where('entreprise_id', $entreprise->id)->where('responsable_id', $de)
                ->whereIn('statut', BureauDossier::EN_COURS)->update(['responsable_id' => $a, 'updated_at' => now()]);
            $taches = BureauTache::where('entreprise_id', $entreprise->id)->where('assigne_id', $de)->whereNull('fait_le')
                ->update(['assigne_id' => $a, 'updated_at' => now()]);
            // Ses absences à venir n'ont plus de sens ; elle ne remplace plus personne
            Absence::where('entreprise_id', $entreprise->id)->where('user_id', $de)->whereDate('au', '>=', today())->delete();
            Absence::where('entreprise_id', $entreprise->id)->where('remplacant_id', $de)->whereDate('au', '>=', today())
                ->update(['remplacant_id' => null]);
            return ['dossiers' => $dossiers, 'taches' => $taches];
        });
    }
}
