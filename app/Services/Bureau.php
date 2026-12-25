<?php

namespace App\Services;

use App\Models\BureauDossier;
use App\Models\Entreprise;
use App\Models\Membre;
use Illuminate\Support\Facades\DB;

/**
 * Lot 8 « NimbaJobs Bureau » : règles communes (limite de la formule Gratuite,
 * équipe qui peut être responsable d'un dossier, numérotation).
 */
class Bureau
{
    /** Dossiers ouverts ou en attente à la fois avec la formule Gratuite */
    public const LIMITE_GRATUIT = 10;

    public static function limite(Entreprise $entreprise): ?int
    {
        return Premium::formule($entreprise) === 'gratuit' ? self::LIMITE_GRATUIT : null;
    }

    public static function enCours(Entreprise $entreprise, ?int $sauf = null): int
    {
        return BureauDossier::where('entreprise_id', $entreprise->id)->whereIn('statut', BureauDossier::EN_COURS)
            ->when($sauf, fn ($q) => $q->whereKeyNot($sauf))->count();
    }

    /** Message si un dossier de plus ne peut pas être ouvert (ou rouvert), sinon null */
    public static function refusOuverture(Entreprise $entreprise, ?int $sauf = null): ?string
    {
        $limite = self::limite($entreprise);
        if ($limite === null || self::enCours($entreprise, $sauf) < $limite) {
            return null;
        }
        return "Avec l'offre Gratuite, vous pouvez avoir {$limite} dossiers en cours en même temps. "
            . 'Terminez ou archivez un dossier, ou prenez un pass pour en avoir autant que vous voulez.';
    }

    /** Personnes qui peuvent être responsables : le propriétaire et les membres actifs */
    public static function equipe(Entreprise $entreprise): array
    {
        $equipe = [['id' => $entreprise->user_id, 'nom' => $entreprise->contact ?: 'Propriétaire', 'role' => 'Propriétaire']];
        foreach (Membre::where('entreprise_id', $entreprise->id)->where('statut', Membre::ACTIF)->whereNotNull('user_id')
            ->orderBy('prenom')->get() as $m) {
            $equipe[] = ['id' => $m->user_id, 'nom' => trim("{$m->prenom} {$m->nom}") ?: $m->email, 'role' => Membres::libelleRole($m)];
        }
        return $equipe;
    }

    public static function estDeLEquipe(Entreprise $entreprise, ?int $userId): bool
    {
        return $userId === null || collect(self::equipe($entreprise))->contains('id', $userId);
    }

    /** Prochain numéro de dossier de l'entreprise (#1, #2…), sans doublon */
    public static function prochainNumero(Entreprise $entreprise): int
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(8001, ?)', [$entreprise->id]);
        }
        return (int) BureauDossier::where('entreprise_id', $entreprise->id)->max('numero') + 1;
    }
}
