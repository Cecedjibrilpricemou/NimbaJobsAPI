<?php

namespace App\Services;

use App\Models\Entreprise;
use App\Models\Mandat;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lots C1 à C4 « Cabinets » : un compte entreprise qui recrute pour des clients.
 * Le compte reste une entreprise (offres, membres, Bureau…) avec des pages en plus.
 */
class Cabinet
{
    public const LIBELLES_STATUTS = ['ouvert' => 'Ouvert', 'suspendu' => 'Suspendu', 'pourvu' => 'Pourvu', 'annule' => 'Annulé'];

    /** Message de refus si le compte n'est pas un cabinet, sinon null */
    public static function refus(?Entreprise $entreprise): ?string
    {
        return $entreprise?->cabinet ? null : 'Cette page est réservée aux comptes cabinet. Activez le compte cabinet dans les paramètres.';
    }

    /** Prochain numéro de mandat du cabinet (M-1, M-2…), sans doublon */
    public static function prochainNumero(Entreprise $entreprise): int
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(8101, ?)', [$entreprise->id]);
        }
        return (int) Mandat::where('entreprise_id', $entreprise->id)->max('numero') + 1;
    }

    /** Résumé d'un mandat pour les listes et la fiche */
    public static function resume(Mandat $m, Collection $equipe): array
    {
        $enCours = in_array($m->statut, Mandat::EN_COURS, true);
        return [
            'id' => $m->id,
            'numero' => $m->numero,
            'reference' => $m->reference(),
            'client' => $m->client ? ['id' => $m->client->id, 'nom' => $m->client->nom] : null,
            'poste' => $m->poste,
            'nombre_postes' => $m->nombre_postes,
            'lieu' => $m->lieu,
            'type_contrat' => $m->type_contrat,
            'date_limite' => $m->date_limite?->toDateString(),
            'conditions' => $m->conditions,
            'statut' => $m->statut,
            'en_retard' => $enCours && $m->date_limite && $m->date_limite->lt(today()),
            'jours_restants' => $enCours && $m->date_limite ? (int) today()->diffInDays($m->date_limite, false) : null,
            'responsable' => $m->responsable_id
                ? ['id' => $m->responsable_id, 'nom' => $equipe[$m->responsable_id]['nom'] ?? 'Ancien membre', 'actif' => isset($equipe[$m->responsable_id])]
                : null,
            'cree_le' => $m->created_at?->toIso8601String(),
            'cloture_le' => $m->cloture_le?->toIso8601String(),
        ];
    }
}
