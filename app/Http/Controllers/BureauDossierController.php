<?php

namespace App\Http\Controllers;

use App\Models\BureauDossier;
use App\Models\Entreprise;
use App\Services\Bureau;
use App\Services\Historique;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Lot 8.1 « NimbaJobs Bureau » : dossiers (liés à un client, ou internes).
 * Un dossier s'archive, il ne se supprime pas. Formule Gratuite : 10 dossiers en cours à la fois.
 */
class BureauDossierController extends Controller
{
    public function index(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $equipe = collect(Bureau::equipe($entreprise))->keyBy('id');
        $statut = (string) $request->query('statut', '');
        $responsable = $request->query('responsable');
        $q = trim((string) $request->query('q', ''));

        $dossiers = BureauDossier::with('client:id,nom')->where('entreprise_id', $entreprise->id)
            // Par défaut : tout sauf les dossiers archivés
            ->when($statut === '', fn ($r) => $r->where('statut', '!=', BureauDossier::ARCHIVE))
            ->when($statut === 'en_cours', fn ($r) => $r->whereIn('statut', BureauDossier::EN_COURS))
            ->when(isset(BureauDossier::STATUTS[$statut]), fn ($r) => $r->where('statut', $statut))
            ->when($request->filled('client_id'), fn ($r) => $r->where('client_id', (int) $request->query('client_id')))
            ->when($responsable === 'moi', fn ($r) => $r->where('responsable_id', Auth::id()))
            ->when(is_numeric($responsable), fn ($r) => $r->where('responsable_id', (int) $responsable))
            ->when($q !== '', fn ($r) => $r->where(fn ($w) => $w
                ->whereRaw('LOWER(titre) LIKE ?', ['%' . mb_strtolower($q) . '%'])
                ->orWhere('numero', ctype_digit(ltrim($q, '#')) ? (int) ltrim($q, '#') : -1)))
            ->orderByRaw("CASE statut WHEN 'ouvert' THEN 0 WHEN 'en_attente' THEN 1 WHEN 'termine' THEN 2 ELSE 3 END")
            ->orderByRaw('echeance IS NULL')->orderBy('echeance')->orderByDesc('numero')
            ->limit(500)->get();

        return response()->json([
            'dossiers' => $dossiers->map(fn ($d) => self::resume($d, $equipe)),
        ] + self::contexte($entreprise));
    }

    public function show(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $dossier = BureauDossier::with('client')->where('entreprise_id', $entreprise->id)->find($id);
        if (!$dossier) return $this->introuvable();
        $equipe = collect(Bureau::equipe($entreprise))->keyBy('id');

        return response()->json(['dossier' => self::resume($dossier, $equipe) + [
            'description' => $dossier->description,
            'client_detail' => $dossier->client,
            'cree_le' => $dossier->created_at?->toIso8601String(),
        ]] + self::contexte($entreprise));
    }

    public function store(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $donnees = $this->valider($request, $entreprise);
        if ($refus = Bureau::refusOuverture($entreprise)) {
            return response()->json(['message' => $refus, 'limite_dossiers' => true], 422);
        }
        // Lot 8.3 : modèle facultatif (ses tâches sont créées dans le dossier)
        $modele = null;
        if ($cle = $request->validate(['modele' => ['sometimes', 'nullable', 'string', 'max:40']])['modele'] ?? null) {
            [$modele, $refusModele] = \App\Services\BureauTaches::trouver($entreprise, $cle);
            if (!$modele) {
                throw \Illuminate\Validation\ValidationException::withMessages(['modele' => $refusModele]);
            }
        }
        $dossier = DB::transaction(function () use ($entreprise, $donnees, $modele) {
            $d = new BureauDossier(array_diff_key($donnees, ['statut' => true]));
            $d->entreprise_id = $entreprise->id;
            $d->numero = Bureau::prochainNumero($entreprise);
            $d->cree_par = Auth::id();
            $d->statut = BureauDossier::OUVERT;
            $d->save();
            if ($modele) {
                \App\Services\BureauTaches::appliquer($entreprise, $d, $modele, Auth::id());
            }
            return $d;
        });
        $dossier->load('client:id,nom');
        Historique::noter($entreprise, 'bureau_dossier_cree', $dossier->libelle(),
            ($dossier->client ? ['client' => $dossier->client->nom] : []) + ($modele ? ['modele' => $modele['nom']] : []));

        return response()->json(['message' => 'Dossier créé.',
            'dossier' => self::resume($dossier, collect(Bureau::equipe($entreprise))->keyBy('id'))], 201);
    }

    public function update(Request $request, int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $dossier = BureauDossier::where('entreprise_id', $entreprise->id)->find($id);
        if (!$dossier) return $this->introuvable();
        $donnees = $this->valider($request, $entreprise, true);

        $ancienStatut = $dossier->statut;
        $nouveauStatut = $donnees['statut'] ?? $ancienStatut;
        $rouvert = in_array($nouveauStatut, BureauDossier::EN_COURS, true) && !in_array($ancienStatut, BureauDossier::EN_COURS, true);
        if ($rouvert && ($refus = Bureau::refusOuverture($entreprise, $dossier->id))) {
            return response()->json(['message' => $refus, 'limite_dossiers' => true], 422);
        }

        $dossier->fill($donnees);
        if ($nouveauStatut !== $ancienStatut) {
            $dossier->termine_le = $nouveauStatut === BureauDossier::TERMINE ? now() : ($nouveauStatut === BureauDossier::ARCHIVE ? $dossier->termine_le : null);
        }
        $modifies = array_values(array_diff(array_keys($dossier->getDirty()), ['statut', 'termine_le']));
        $dossier->save();
        $dossier->load('client:id,nom');

        if ($nouveauStatut !== $ancienStatut) {
            Historique::noter($entreprise, 'bureau_dossier_statut', $dossier->libelle(), [
                'ancien_statut' => BureauDossier::STATUTS[$ancienStatut] ?? $ancienStatut,
                'nouveau_statut' => BureauDossier::STATUTS[$nouveauStatut],
            ]);
        }
        if ($modifies) {
            Historique::noter($entreprise, 'bureau_dossier_modifie', $dossier->libelle(), ['champs' => implode(', ', $modifies)]);
        }

        return response()->json(['message' => $nouveauStatut !== $ancienStatut
            ? 'Statut du dossier : ' . mb_strtolower(BureauDossier::STATUTS[$nouveauStatut]) . '.'
            : 'Dossier modifié.',
            'dossier' => self::resume($dossier, collect(Bureau::equipe($entreprise))->keyBy('id'))]);
    }

    /** Résumé d'un dossier pour les listes */
    public static function resume(BureauDossier $d, Collection $equipe): array
    {
        return [
            'id' => $d->id,
            'numero' => $d->numero,
            'titre' => $d->titre,
            'statut' => $d->statut,
            'client' => $d->client ? ['id' => $d->client->id, 'nom' => $d->client->nom] : null,
            'responsable' => $d->responsable_id
                ? ['id' => $d->responsable_id, 'nom' => $equipe[$d->responsable_id]['nom'] ?? 'Ancien membre', 'actif' => isset($equipe[$d->responsable_id])]
                : null,
            'echeance' => $d->echeance?->toDateString(),
            'en_retard' => $d->echeance && in_array($d->statut, BureauDossier::EN_COURS, true) && $d->echeance->lt(today()),
            'termine_le' => $d->termine_le?->toIso8601String(),
            'modifie_le' => $d->updated_at?->toIso8601String(),
        ];
    }

    private static function contexte(Entreprise $entreprise): array
    {
        return [
            'statuts' => BureauDossier::STATUTS,
            'equipe' => Bureau::equipe($entreprise),
            'limite' => Bureau::limite($entreprise),
            'en_cours' => Bureau::enCours($entreprise),
            // Responsable proposé par défaut à la création
            'moi' => Auth::id(),
        ];
    }

    private function valider(Request $request, Entreprise $entreprise, bool $modification = false): array
    {
        $req = $modification ? 'sometimes' : 'required';
        $donnees = $request->validate([
            'titre' => [$req, 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'client_id' => ['sometimes', 'nullable', 'integer',
                Rule::exists('bureau_clients', 'id')->where('entreprise_id', $entreprise->id)],
            'responsable_id' => ['sometimes', 'nullable', 'integer'],
            'echeance' => ['sometimes', 'nullable', 'date'],
            'statut' => [$modification ? 'sometimes' : 'prohibited', Rule::in(array_keys(BureauDossier::STATUTS))],
        ], [
            'titre.required' => 'Donnez un titre au dossier.',
            'client_id.exists' => 'Ce client n\'existe pas.',
        ]);
        if (array_key_exists('responsable_id', $donnees) && !Bureau::estDeLEquipe($entreprise, $donnees['responsable_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['responsable_id' => 'Choisissez une personne de votre équipe.']);
        }
        return $donnees;
    }

    private function introuvable()
    {
        return response()->json(['message' => 'Dossier introuvable.'], 404);
    }
}
