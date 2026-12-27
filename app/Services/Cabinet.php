<?php

namespace App\Services;

use App\Models\Entreprise;
use App\Models\Mandat;
use App\Models\Offre;
use App\Models\Presentation;
use Illuminate\Http\Request;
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
            // Lot C2 : avancement (offres publiées et candidatures reçues)
            'offres_count' => (int) ($m->offres_count ?? 0),
            'candidatures_count' => (int) ($m->candidatures_count ?? 0),
        ];
    }

    /** Jours avant la date limite à partir desquels un mandat apparaît dans « Échéances proches » */
    public const JOURS_ECHEANCE = 14;

    /** Lot C4 : tableau de bord du cabinet */
    public static function tableau(Entreprise $entreprise, Collection $equipe): array
    {
        $mandats = Mandat::where('entreprise_id', $entreprise->id);
        $enCours = (clone $mandats)->whereIn('statut', Mandat::EN_COURS);
        $presentations = Presentation::where('entreprise_id', $entreprise->id)->whereHas('mandat', fn ($r) => $r->whereIn('statut', Mandat::EN_COURS));
        $echeances = (clone $enCours)->with('client')->withCount(['offres', 'candidatures'])->whereNotNull('date_limite')
            ->where('date_limite', '<=', today()->addDays(self::JOURS_ECHEANCE))->orderBy('date_limite')->limit(10)->get();
        $avis = Presentation::with(['mandat:id,numero,poste', 'candidature.offre', 'candidature.user.profile'])->where('entreprise_id', $entreprise->id)
            ->whereNotNull('decision_le')->whereIn('statut', [Presentation::RETENU, Presentation::ECARTE])->orderByDesc('decision_le')->limit(5)->get();

        return [
            'compteurs' => [
                'mandats_en_cours' => (clone $enCours)->count(),
                'mandats_en_retard' => (clone $enCours)->whereNotNull('date_limite')->where('date_limite', '<', today())->count(),
                'mandats_pourvus_90j' => (clone $mandats)->where('statut', 'pourvu')->where('cloture_le', '>=', now()->subDays(90))->count(),
                'clients_actifs' => (clone $enCours)->distinct()->count('client_id'),
                'accords_en_attente' => (clone $presentations)->where('statut', Presentation::EN_ATTENTE_ACCORD)->count(),
                'presentes' => (clone $presentations)->where('statut', Presentation::PRESENTE)->count(),
                'a_rencontrer' => (clone $presentations)->where('statut', Presentation::RETENU)->count(),
            ],
            'echeances' => $echeances->map(fn (Mandat $m) => self::resume($m, $equipe))->values(),
            'derniers_avis' => $avis->map(fn (Presentation $p) => [
                'mandat_id' => $p->mandat_id, 'mandat' => $p->mandat ? "{$p->mandat->reference()} · {$p->mandat->poste}" : null,
                'candidat' => $p->candidature ? ListeCourte::nom($p->candidature) : null, 'statut' => $p->statut,
                'avis_client' => $p->avis_client, 'decision_le' => $p->decision_le?->toIso8601String(),
            ])->values(),
            'jours_echeance' => self::JOURS_ECHEANCE,
        ];
    }

    /** Lot C2 : offres d'un mandat (fiche du mandat) */
    public static function offres(Mandat $m): array
    {
        return $m->offres()->withCount('candidatures')->orderByDesc('id')->get()
            ->map(fn (Offre $o) => ['id' => $o->id, 'titre' => $o->titre, 'statut' => $o->statut, 'type' => $o->type,
                'client_confidentiel' => $o->client_confidentiel, 'date_fin' => $o->date_fin?->toDateString(),
                'candidatures_count' => (int) $o->candidatures_count])->all();
    }

    /**
     * Lot C2 : mandat et « client confidentiel » envoyés avec une offre.
     * Renvoie les colonnes à enregistrer ([] si rien n'est envoyé), ou un message d'erreur.
     */
    public static function lienOffre(Request $request, ?Entreprise $entreprise, ?Offre $offre = null): array|string
    {
        if (!$request->has('mandat_id') && !$request->has('client_confidentiel')) {
            return [];
        }
        $mandatId = $request->has('mandat_id') ? $request->input('mandat_id') : $offre?->mandat_id;
        $mandatId = ($mandatId === null || $mandatId === '' || (int) $mandatId === 0) ? null : $mandatId;
        if ($mandatId === null) {
            return ['mandat_id' => null, 'client_confidentiel' => false];
        }
        if (!$entreprise?->cabinet) {
            return 'Rattacher une offre à un mandat est réservé aux comptes cabinet.';
        }
        if (!is_numeric($mandatId)) {
            return 'Mandat introuvable.';
        }
        $mandat = Mandat::where('entreprise_id', $entreprise->id)->find((int) $mandatId);
        if (!$mandat) {
            return 'Mandat introuvable.';
        }
        $nouveau = (int) $offre?->mandat_id !== $mandat->id;
        if ($nouveau && !in_array($mandat->statut, Mandat::EN_COURS, true)) {
            return 'Ce mandat est clôturé : rouvrez-le pour y rattacher une offre.';
        }
        $confidentiel = $request->has('client_confidentiel') ? $request->boolean('client_confidentiel') : (bool) $offre?->client_confidentiel;
        return ['mandat_id' => $mandat->id, 'client_confidentiel' => $confidentiel];
    }
}
