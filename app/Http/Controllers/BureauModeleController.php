<?php

namespace App\Http\Controllers;

use App\Models\BureauModele;
use App\Services\BureauTaches;
use App\Services\Historique;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lot 8.3 « NimbaJobs Bureau » : modèles de dossier. Les modèles prêts (par secteur) sont
 * pour tous ; les modèles personnalisés demandent un pass (à l'expiration : lecture seule).
 */
class BureauModeleController extends Controller
{
    public function index()
    {
        $entreprise = Auth::user()->entreprise;
        return response()->json([
            'prets' => BureauTaches::prets(),
            'perso' => BureauModele::where('entreprise_id', $entreprise->id)->orderBy('nom')->get()->map(fn ($m) => BureauTaches::perso($m))->values(),
            'secteurs' => BureauTaches::SECTEURS,
            'peut_personnaliser' => BureauTaches::peutPersonnaliser($entreprise),
            'max' => BureauTaches::MAX_MODELES,
        ]);
    }

    public function store(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = $this->refusPass()) return $refus;
        if (BureauModele::where('entreprise_id', $entreprise->id)->count() >= BureauTaches::MAX_MODELES) {
            return response()->json(['message' => 'Vous avez déjà ' . BureauTaches::MAX_MODELES . ' modèles. Supprimez-en un pour en créer un autre.'], 422);
        }
        $modele = new BureauModele($this->valider($request));
        $modele->entreprise_id = $entreprise->id;
        $modele->cree_par = Auth::id();
        $modele->save();
        Historique::noter($entreprise, 'bureau_modele_cree', $modele->nom);
        return response()->json(['message' => 'Modèle créé.', 'modele' => BureauTaches::perso($modele)], 201);
    }

    public function update(Request $request, int $id)
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = $this->refusPass()) return $refus;
        $modele = BureauModele::where('entreprise_id', $entreprise->id)->find($id);
        if (!$modele) return response()->json(['message' => 'Modèle introuvable.'], 404);
        $modele->fill($this->valider($request))->save();
        Historique::noter($entreprise, 'bureau_modele_modifie', $modele->nom);
        return response()->json(['message' => 'Modèle enregistré.', 'modele' => BureauTaches::perso($modele)]);
    }

    /** Supprimer reste possible sans pass (rien n'est perdu côté dossiers : les tâches déjà créées restent) */
    public function destroy(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $modele = BureauModele::where('entreprise_id', $entreprise->id)->find($id);
        if (!$modele) return response()->json(['message' => 'Modèle introuvable.'], 404);
        $nom = $modele->nom;
        $modele->delete();
        Historique::noter($entreprise, 'bureau_modele_supprime', $nom);
        return response()->json(['message' => 'Modèle supprimé.']);
    }

    private function refusPass()
    {
        return BureauTaches::peutPersonnaliser(Auth::user()->entreprise) ? null
            : response()->json(['message' => 'Les modèles personnalisés demandent un pass. Les modèles prêts restent disponibles.', 'pass_requis' => true], 403);
    }

    private function valider(Request $request): array
    {
        $donnees = $request->validate([
            'nom' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'taches' => ['required', 'array', 'min:1', 'max:' . BureauTaches::MAX_TACHES_MODELE],
            'taches.*.titre' => ['required', 'string', 'max:200'],
            'taches.*.jours' => ['nullable', 'integer', 'min:0', 'max:730'],
        ], [
            'nom.required' => 'Donnez un nom au modèle.',
            'taches.required' => 'Ajoutez au moins une tâche.',
            'taches.min' => 'Ajoutez au moins une tâche.',
            'taches.*.titre.required' => 'Chaque tâche doit avoir un titre.',
        ]);
        $donnees['taches'] = array_values(array_map(fn ($t) => ['titre' => trim($t['titre']), 'jours' => isset($t['jours']) ? (int) $t['jours'] : null],
            $donnees['taches']));
        return $donnees;
    }
}
