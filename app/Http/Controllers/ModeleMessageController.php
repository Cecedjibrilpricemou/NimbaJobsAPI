<?php

namespace App\Http\Controllers;

use App\Models\ModeleMessage;
use App\Services\Historique;
use App\Services\Premium;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Lot 6.1 : modèles de messages (entretien, acceptation, refus).
 * Gratuit : 3 modèles, avec un pass : 20. À la fin d'un pass, rien n'est
 * supprimé : les modèles restent utilisables, seule la création est bloquée.
 */
class ModeleMessageController extends Controller
{
    public function index()
    {
        $entreprise = Auth::user()->entreprise;
        return response()->json([
            'modeles' => ModeleMessage::where('entreprise_id', $entreprise->id)->orderBy('statut')->orderBy('nom')
                ->get(['id', 'nom', 'statut', 'texte']),
            'limite' => self::limite($entreprise),
            'variables' => ModeleMessage::VARIABLES,
            // Valeur de {entreprise}, remplacée dans le navigateur
            'entreprise' => $entreprise->nom_entreprise,
        ]);
    }

    public function store(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $donnees = $this->valider($request, $entreprise->id);
        $limite = self::limite($entreprise);
        if (ModeleMessage::where('entreprise_id', $entreprise->id)->count() >= $limite) {
            return response()->json(['message' => "Vous avez atteint {$limite} modèles. "
                . (Premium::formule($entreprise) === 'gratuit' ? 'Prenez un pass pour en créer jusqu\'à ' . ModeleMessage::LIMITES['pro'] . '.' : 'Supprimez un modèle pour en créer un autre.'),
                'code' => 'limite_modeles'], 422);
        }
        $modele = ModeleMessage::create([...$donnees, 'entreprise_id' => $entreprise->id]);
        Historique::noter($entreprise, 'modele_cree', $modele->nom);
        return response()->json(['message' => 'Modèle enregistré.', 'modele' => $modele->only(['id', 'nom', 'statut', 'texte'])], 201);
    }

    public function update(Request $request, int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $modele = ModeleMessage::where('entreprise_id', $entreprise->id)->find($id);
        if (!$modele) {
            return response()->json(['message' => 'Modèle introuvable.'], 404);
        }
        $ancien = $modele->nom;
        $modele->update($this->valider($request, $entreprise->id, $modele->id));
        Historique::noter($entreprise, 'modele_modifie', $modele->nom, $ancien !== $modele->nom ? ['ancien_nom' => $ancien] : []);
        return response()->json(['message' => 'Modèle modifié.', 'modele' => $modele->only(['id', 'nom', 'statut', 'texte'])]);
    }

    public function destroy(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $modele = ModeleMessage::where('entreprise_id', $entreprise->id)->find($id);
        if (!$modele) {
            return response()->json(['message' => 'Modèle introuvable.'], 404);
        }
        $modele->delete();
        Historique::noter($entreprise, 'modele_supprime', $modele->nom);
        return response()->json(['message' => 'Modèle supprimé.']);
    }

    public static function limite($entreprise): int
    {
        return ModeleMessage::LIMITES[Premium::formule($entreprise)] ?? ModeleMessage::LIMITES['gratuit'];
    }

    private function valider(Request $request, int $entrepriseId, ?int $ignorer = null): array
    {
        $request->merge(['nom' => trim(preg_replace('/\s+/', ' ', (string) $request->input('nom')))]);
        $v = $request->validate([
            'nom' => ['required', 'string', 'max:80',
                Rule::unique('modeles_messages', 'nom')->where('entreprise_id', $entrepriseId)->ignore($ignorer)],
            'statut' => ['required', Rule::in(ModeleMessage::STATUTS)],
            'texte' => 'required|string|max:2000',
        ], [
            'nom.required' => 'Donnez un nom au modèle.',
            'nom.unique' => 'Un modèle porte déjà ce nom.',
            'texte.required' => 'Écrivez le texte du modèle.',
            'texte.max' => 'Un modèle fait au plus 2000 caractères.',
        ]);
        // Seules les variables connues sont acceptées : {prenom}, {offre}, {entreprise}
        preg_match_all('/\{([^{}]*)\}/u', $v['texte'], $m);
        $inconnues = array_values(array_diff(array_unique($m[1]), ModeleMessage::VARIABLES));
        if ($inconnues) {
            $message = 'Variable inconnue : {' . $inconnues[0] . '}. Variables possibles : {prenom}, {offre}, {entreprise}.';
            abort(response()->json(['message' => $message, 'errors' => ['texte' => [$message]]], 422));
        }
        $v['texte'] = trim($v['texte']);
        return $v;
    }
}
