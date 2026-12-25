<?php

namespace App\Http\Controllers;

use App\Models\BureauDossier;
use App\Models\BureauTache;
use App\Models\Entreprise;
use App\Services\Bureau;
use App\Services\BureauTaches;
use App\Services\Historique;
use App\Services\Membres;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Lot 8.3 « NimbaJobs Bureau » : tâches de l'équipe.
 * « Bureau : gérer » crée, modifie et supprime ; la personne à qui la tâche est confiée peut toujours la cocher.
 */
class BureauTacheController extends Controller
{
    /** Filtres : dossier_id, assigne=moi|id, etat=a_faire (défaut) | fait | toutes */
    public function index(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $assigne = $request->query('assigne');
        $etat = (string) $request->query('etat', 'a_faire');

        $taches = BureauTache::with('dossier:id,numero,titre,statut')->where('entreprise_id', $entreprise->id)
            ->when($request->filled('dossier_id'), fn ($q) => $q->where('dossier_id', (int) $request->query('dossier_id')))
            ->when($assigne === 'moi', fn ($q) => $q->where('assigne_id', Auth::id()))
            ->when(is_numeric($assigne), fn ($q) => $q->where('assigne_id', (int) $assigne))
            ->when($etat === 'a_faire', fn ($q) => $q->whereNull('fait_le'))
            ->when($etat === 'fait', fn ($q) => $q->whereNotNull('fait_le'))
            // À faire d'abord, par échéance (sans échéance à la fin) ; faites : les plus récentes d'abord
            ->orderByRaw('fait_le IS NOT NULL')->orderByRaw('echeance IS NULL')->orderBy('echeance')->orderByDesc('fait_le')->orderBy('id')
            ->limit(500)->get();

        $noms = $this->noms($entreprise);
        return response()->json([
            'taches' => $taches->map(fn ($t) => BureauTaches::resume($t, $noms))->values(),
            'equipe' => Bureau::equipe($entreprise),
            'moi' => Auth::id(),
        ]);
    }

    public function store(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $donnees = $this->valider($request, $entreprise);
        $tache = new BureauTache($donnees);
        $tache->entreprise_id = $entreprise->id;
        $tache->cree_par = Auth::id();
        $tache->save();
        $tache->load('dossier:id,numero,titre,statut');
        Historique::noter($entreprise, 'bureau_tache_creee', $tache->titre, $tache->dossier ? ['dossier' => $tache->dossier->libelle()] : []);

        return response()->json(['message' => 'Tâche ajoutée.', 'tache' => BureauTaches::resume($tache, $this->noms($entreprise))], 201);
    }

    public function update(Request $request, int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $tache = BureauTache::where('entreprise_id', $entreprise->id)->find($id);
        if (!$tache) return $this->introuvable();
        $tache->fill($this->valider($request, $entreprise, true))->save();
        $tache->load('dossier:id,numero,titre,statut');
        return response()->json(['message' => 'Tâche modifiée.', 'tache' => BureauTaches::resume($tache, $this->noms($entreprise))]);
    }

    /** Cocher / décocher : « gérer », ou la personne à qui la tâche est confiée */
    public function cocher(Request $request, int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $tache = BureauTache::with('dossier:id,numero,titre,statut')->where('entreprise_id', $entreprise->id)->find($id);
        if (!$tache) return $this->introuvable();
        $droits = Membres::droits(Auth::user());
        if (!in_array('bureau_gerer', $droits['permissions'], true) && $tache->assigne_id !== Auth::id()) {
            return response()->json(['message' => 'Seule la personne à qui la tâche est confiée peut la cocher.'], 403);
        }
        $fait = $request->validate(['fait' => ['required', 'boolean']])['fait'];
        if ($fait && $tache->fait_le === null) {
            $tache->forceFill(['fait_le' => now(), 'fait_par' => Auth::id()])->save();
            Historique::noter($entreprise, 'bureau_tache_faite', $tache->titre, $tache->dossier ? ['dossier' => $tache->dossier->libelle()] : []);
        } elseif (!$fait && $tache->fait_le !== null) {
            $tache->forceFill(['fait_le' => null, 'fait_par' => null])->save();
        }
        return response()->json(['message' => $fait ? 'Tâche faite.' : 'Tâche remise à faire.', 'tache' => BureauTaches::resume($tache, $this->noms($entreprise))]);
    }

    public function destroy(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $tache = BureauTache::with('dossier:id,numero,titre')->where('entreprise_id', $entreprise->id)->find($id);
        if (!$tache) return $this->introuvable();
        $titre = $tache->titre;
        $dossier = $tache->dossier?->libelle();
        $tache->delete();
        Historique::noter($entreprise, 'bureau_tache_supprimee', $titre, $dossier ? ['dossier' => $dossier] : []);
        return response()->json(['message' => 'Tâche supprimée.']);
    }

    private function valider(Request $request, Entreprise $entreprise, bool $modification = false): array
    {
        $req = $modification ? 'sometimes' : 'required';
        $donnees = $request->validate([
            'titre' => [$req, 'string', 'max:200'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'dossier_id' => [$modification ? 'prohibited' : 'sometimes', 'nullable', 'integer',
                Rule::exists('bureau_dossiers', 'id')->where('entreprise_id', $entreprise->id)],
            'assigne_id' => ['sometimes', 'nullable', 'integer'],
            'echeance' => ['sometimes', 'nullable', 'date'],
        ], [
            'titre.required' => 'Donnez un titre à la tâche.',
            'dossier_id.exists' => 'Ce dossier n\'existe pas.',
        ]);
        if (!empty($donnees['dossier_id']) && BureauDossier::whereKey($donnees['dossier_id'])->value('statut') === BureauDossier::ARCHIVE) {
            throw \Illuminate\Validation\ValidationException::withMessages(['dossier_id' => 'Ce dossier est archivé : rouvrez-le pour lui ajouter des tâches.']);
        }
        if (array_key_exists('assigne_id', $donnees) && !Bureau::estDeLEquipe($entreprise, $donnees['assigne_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['assigne_id' => 'Choisissez une personne de votre équipe.']);
        }
        return $donnees;
    }

    private function noms(Entreprise $entreprise): array
    {
        return collect(Bureau::equipe($entreprise))->pluck('nom', 'id')->all();
    }

    private function introuvable()
    {
        return response()->json(['message' => 'Tâche introuvable.'], 404);
    }
}
