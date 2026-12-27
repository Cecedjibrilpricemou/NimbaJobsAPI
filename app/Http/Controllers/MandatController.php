<?php

namespace App\Http\Controllers;

use App\Models\BureauClient;
use App\Models\Mandat;
use App\Services\Bureau;
use App\Services\Cabinet;
use App\Services\Historique;
use App\Services\ListeCourte;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Lot C1 « Cabinets » : mandats de recrutement confiés par les clients.
 * Un mandat se clôture (pourvu ou annulé), il ne se supprime pas.
 */
class MandatController extends Controller
{
    /** Passer le compte en compte cabinet, ou revenir en compte entreprise (rien n'est effacé) */
    public function activer(Request $request)
    {
        $donnees = $request->validate(['actif' => ['required', 'boolean']]);
        $entreprise = Auth::user()->entreprise;
        if ($entreprise->cabinet !== (bool) $donnees['actif']) {
            $entreprise->cabinet = (bool) $donnees['actif'];
            $entreprise->save();
            Historique::noter($entreprise, $entreprise->cabinet ? 'cabinet_active' : 'cabinet_desactive', $entreprise->nom_entreprise);
        }

        return response()->json([
            'message' => $entreprise->cabinet ? 'Compte cabinet activé : les pages Mandats sont ajoutées au menu.' : 'Compte cabinet désactivé : vos mandats sont gardés.',
            'cabinet' => $entreprise->cabinet,
        ]);
    }

    public function index(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = Cabinet::refus($entreprise)) return $this->refus($refus);
        $statut = $request->query('statut');
        $clientId = $request->query('client_id');
        $q = trim((string) $request->query('q', ''));
        $equipe = collect(Bureau::equipe($entreprise))->keyBy('id');

        $mandats = Mandat::with('client')->withCount(['offres', 'candidatures'])->where('entreprise_id', $entreprise->id)
            ->when($statut === 'en_cours', fn ($r) => $r->whereIn('statut', Mandat::EN_COURS))
            ->when(in_array($statut, Mandat::STATUTS, true), fn ($r) => $r->where('statut', $statut))
            ->when(is_numeric($clientId), fn ($r) => $r->where('client_id', (int) $clientId))
            ->when($q !== '', fn ($r) => $r->whereRaw('LOWER(poste) LIKE ?', ['%' . mb_strtolower($q) . '%']))
            ->orderByRaw("CASE WHEN statut IN ('ouvert', 'suspendu') THEN 0 ELSE 1 END")
            ->orderByRaw('date_limite IS NULL')->orderBy('date_limite')->orderByDesc('numero')
            ->limit(500)->get()->map(fn (Mandat $m) => Cabinet::resume($m, $equipe));

        return response()->json([
            'mandats' => $mandats,
            'clients' => BureauClient::where('entreprise_id', $entreprise->id)->orderBy('nom')->get(['id', 'nom']),
            'equipe' => $equipe->values(),
            'statuts' => Cabinet::LIBELLES_STATUTS,
            'contrats' => Mandat::CONTRATS,
        ]);
    }

    /** Lot C4 : tableau de bord du cabinet (avancement, échéances, avis des clients) */
    public function tableau()
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = Cabinet::refus($entreprise)) return $this->refus($refus);
        return response()->json(Cabinet::tableau($entreprise, collect(Bureau::equipe($entreprise))->keyBy('id')));
    }

    public function show(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = Cabinet::refus($entreprise)) return $this->refus($refus);
        $mandat = Mandat::with('client')->withCount(['offres', 'candidatures'])->where('entreprise_id', $entreprise->id)->find($id);
        if (!$mandat) return $this->introuvable();

        return response()->json(['mandat' => Cabinet::resume($mandat, collect(Bureau::equipe($entreprise))->keyBy('id')),
            'offres' => Cabinet::offres($mandat)] + ListeCourte::fiche($mandat));
    }

    public function store(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = Cabinet::refus($entreprise)) return $this->refus($refus);
        $donnees = $this->valider($request);
        if ($erreur = $this->controlerLiens($entreprise, $donnees)) return $erreur;

        $mandat = DB::transaction(function () use ($entreprise, $donnees) {
            if (empty($donnees['client_id'])) {
                $client = BureauClient::forceCreate(['entreprise_id' => $entreprise->id, 'nom' => trim($donnees['nouveau_client']), 'type' => 'entreprise',
                    'cree_par' => Auth::id()]);
                Historique::noter($entreprise, 'bureau_client_cree', $client->nom);
                $donnees['client_id'] = $client->id;
            }
            unset($donnees['nouveau_client']);
            $mandat = new Mandat($donnees);
            $mandat->entreprise_id = $entreprise->id;
            $mandat->numero = Cabinet::prochainNumero($entreprise);
            $mandat->cree_par = Auth::id();
            $mandat->save();
            return $mandat;
        });
        $mandat->refresh()->load('client'); // valeurs par défaut de la base (statut, nombre de postes)
        Historique::noter($entreprise, 'mandat_cree', "{$mandat->reference()} · {$mandat->poste}", ['client' => $mandat->client?->nom]);

        return response()->json(['message' => 'Mandat créé.', 'mandat' => Cabinet::resume($mandat, collect(Bureau::equipe($entreprise))->keyBy('id'))], 201);
    }

    public function update(Request $request, int $id)
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = Cabinet::refus($entreprise)) return $this->refus($refus);
        $mandat = Mandat::where('entreprise_id', $entreprise->id)->find($id);
        if (!$mandat) return $this->introuvable();
        $donnees = $this->valider($request, true);
        unset($donnees['nouveau_client']);
        if ($erreur = $this->controlerLiens($entreprise, $donnees, true)) return $erreur;

        $ancienStatut = $mandat->statut;
        $mandat->fill($donnees);
        $modifies = array_keys($mandat->getDirty());
        if ($mandat->isDirty('statut')) {
            $mandat->cloture_le = in_array($mandat->statut, Mandat::EN_COURS, true) ? null : now();
        }
        $mandat->save();
        $mandat->load('client')->loadCount(['offres', 'candidatures']);
        $objet = "{$mandat->reference()} · {$mandat->poste}";
        if ($ancienStatut !== $mandat->statut) {
            Historique::noter($entreprise, 'mandat_statut', $objet,
                ['ancien' => Cabinet::LIBELLES_STATUTS[$ancienStatut] ?? $ancienStatut, 'nouveau' => Cabinet::LIBELLES_STATUTS[$mandat->statut]]);
        }
        if (array_diff($modifies, ['statut'])) {
            Historique::noter($entreprise, 'mandat_modifie', $objet, ['champs' => implode(', ', array_diff($modifies, ['statut']))]);
        }

        return response()->json(['message' => 'Mandat enregistré.', 'mandat' => Cabinet::resume($mandat, collect(Bureau::equipe($entreprise))->keyBy('id'))]);
    }

    private function valider(Request $request, bool $modification = false): array
    {
        $req = $modification ? 'sometimes' : 'required';
        return $request->validate([
            'client_id' => [$modification ? 'sometimes' : 'required_without:nouveau_client', 'nullable', 'integer'],
            'nouveau_client' => ['sometimes', 'nullable', 'string', 'max:150'],
            'poste' => [$req, 'string', 'min:2', 'max:150'],
            'nombre_postes' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'lieu' => ['sometimes', 'nullable', 'string', 'max:150'],
            'type_contrat' => ['sometimes', 'nullable', Rule::in(Mandat::CONTRATS)],
            'date_limite' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'conditions' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'statut' => ['sometimes', Rule::in(Mandat::STATUTS)],
            'responsable_id' => ['sometimes', 'nullable', 'integer'],
        ], [
            'client_id.required_without' => 'Choisissez le client, ou indiquez le nom d\'un nouveau client.',
            'poste.required' => 'Indiquez le poste à pourvoir.',
            'nombre_postes.min' => 'Il faut au moins une personne à recruter.',
            'date_limite.date_format' => 'Date limite invalide.',
        ]);
    }

    /** Le client et le responsable doivent appartenir au cabinet */
    private function controlerLiens($entreprise, array $donnees, bool $modification = false)
    {
        if (array_key_exists('client_id', $donnees)) {
            if ($donnees['client_id'] === null && $modification) {
                return response()->json(['message' => 'Un mandat garde toujours son client.'], 422);
            }
            if ($donnees['client_id'] !== null && !BureauClient::where('entreprise_id', $entreprise->id)->whereKey($donnees['client_id'])->exists()) {
                return response()->json(['message' => 'Client introuvable.'], 422);
            }
        }
        if (!$modification && empty($donnees['client_id']) && trim((string) ($donnees['nouveau_client'] ?? '')) === '') {
            return response()->json(['message' => 'Choisissez le client, ou indiquez le nom d\'un nouveau client.'], 422);
        }
        if (!empty($donnees['responsable_id']) && !Bureau::estDeLEquipe($entreprise, (int) $donnees['responsable_id'])) {
            return response()->json(['message' => 'Le responsable doit faire partie de l\'équipe.'], 422);
        }
        return null;
    }

    private function refus(string $message)
    {
        return response()->json(['message' => $message, 'cabinet_requis' => true], 403);
    }

    private function introuvable()
    {
        return response()->json(['message' => 'Mandat introuvable.'], 404);
    }
}
