<?php

namespace App\Http\Controllers;

use App\Models\BureauClient;
use App\Models\BureauDossier;
use App\Services\Bureau;
use App\Services\Historique;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Lot 8.1 « NimbaJobs Bureau » : clients de l'entreprise (sans compte) */
class BureauClientController extends Controller
{
    public function index(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $q = trim((string) $request->query('q', ''));
        $clients = BureauClient::where('entreprise_id', $entreprise->id)
            ->when($q !== '', fn ($r) => $r->where(fn ($w) => $w
                ->whereRaw('LOWER(nom) LIKE ?', ['%' . mb_strtolower($q) . '%'])
                ->orWhere('telephone', 'like', '%' . $q . '%')
                ->orWhereRaw('LOWER(email) LIKE ?', ['%' . mb_strtolower($q) . '%'])))
            ->withCount(['dossiers', 'dossiers as dossiers_en_cours_count' => fn ($d) => $d->whereIn('statut', BureauDossier::EN_COURS)])
            ->orderBy('nom')->limit(500)->get();

        return response()->json(['clients' => $clients, 'types' => BureauClient::TYPES]);
    }

    public function show(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $client = BureauClient::where('entreprise_id', $entreprise->id)->find($id);
        if (!$client) return $this->introuvable();
        $equipe = collect(Bureau::equipe($entreprise))->keyBy('id');
        $dossiers = $client->dossiers()->orderByDesc('numero')->get()
            ->map(fn (BureauDossier $d) => BureauDossierController::resume($d, $equipe));

        return response()->json(['client' => $client, 'dossiers' => $dossiers]);
    }

    public function store(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $client = new BureauClient($this->valider($request));
        $client->entreprise_id = $entreprise->id;
        $client->cree_par = Auth::id();
        $client->save();
        Historique::noter($entreprise, 'bureau_client_cree', $client->nom);

        return response()->json(['message' => 'Client ajouté.', 'client' => $client->fresh()], 201);
    }

    public function update(Request $request, int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $client = BureauClient::where('entreprise_id', $entreprise->id)->find($id);
        if (!$client) return $this->introuvable();
        $client->fill($this->valider($request, true));
        $modifies = array_keys($client->getDirty());
        $ancien = $client->getOriginal('nom');
        $client->save();
        if ($modifies) {
            Historique::noter($entreprise, 'bureau_client_modifie', $client->nom,
                ['champs' => implode(', ', $modifies)] + ($ancien !== $client->nom ? ['ancien_nom' => $ancien] : []));
        }

        return response()->json(['message' => 'Client modifié.', 'client' => $client->fresh()]);
    }

    /** Seulement un client sans dossier (les dossiers ne se suppriment pas) */
    public function destroy(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $client = BureauClient::where('entreprise_id', $entreprise->id)->find($id);
        if (!$client) return $this->introuvable();
        if ($client->dossiers()->exists()) {
            return response()->json(['message' => 'Ce client a des dossiers : il ne peut pas être supprimé. Archivez plutôt ses dossiers.'], 422);
        }
        if ($client->mandats()->exists()) {
            return response()->json(['message' => 'Ce client a des mandats : il ne peut pas être supprimé. Clôturez plutôt ses mandats.'], 422);
        }
        $nom = $client->nom;
        $client->delete();
        Historique::noter($entreprise, 'bureau_client_supprime', $nom);

        return response()->json(['message' => 'Client supprimé.']);
    }

    private function valider(Request $request, bool $modification = false): array
    {
        $req = $modification ? 'sometimes' : 'required';
        return $request->validate([
            'nom' => [$req, 'string', 'max:150'],
            'type' => ['sometimes', Rule::in(BureauClient::TYPES)],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\+?[0-9 ]{6,30}$/'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'adresse' => ['sometimes', 'nullable', 'string', 'max:255'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ], [
            'nom.required' => 'Indiquez le nom du client.',
            'telephone.regex' => 'Numéro de téléphone invalide (chiffres, espaces et + seulement).',
        ]);
    }

    private function introuvable()
    {
        return response()->json(['message' => 'Client introuvable.'], 404);
    }
}
