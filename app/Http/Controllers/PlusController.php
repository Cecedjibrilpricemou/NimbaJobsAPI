<?php

namespace App\Http\Controllers;

use App\Models\AbonnementPlus;
use App\Models\DemandePaiement;
use App\Models\Parrainage;
use App\Services\Plus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Lot 11.2 : formule candidat « Plus » (espace candidat) et lien de suivi public
 * d'un parrainage (chiffres seulement).
 */
class PlusController extends Controller
{
    public function show()
    {
        return response()->json(Plus::etat(Auth::user()));
    }

    public function code(Request $request)
    {
        $donnees = $request->validate(['code' => ['required', 'string', 'min:6', 'max:12', 'regex:/^[A-Za-z0-9 ]+$/']],
            ['code.required' => 'Indiquez le code donné par votre organisation.', 'code.*' => "Ce code n'existe pas ou n'est plus valable."]);
        [$a, $erreur] = Plus::utiliserCode(Auth::user(), str_replace(' ', '', $donnees['code']));
        if (!$a) {
            return response()->json(['message' => $erreur], 422);
        }
        return response()->json(['message' => "Plus est actif jusqu'au " . \App\Services\Premium::jour($a->fin_le) . ', offert par ' . $a->parrainage->nom_organisation . '.',
            ...Plus::etat(Auth::user())]);
    }

    public function demande(Request $request)
    {
        $user = Auth::user();
        $donnees = $request->validate([
            'mois' => ['required', 'integer', Rule::in(Plus::DUREES)],
            'operateur' => ['required', Rule::in(DemandePaiement::OPERATEURS)],
            'numero_transaction' => ['required', 'string', 'min:4', 'max:40', 'regex:/^[A-Za-z0-9.\-]+$/'],
        ], [
            'numero_transaction.required' => "Indiquez le numéro de la transaction (dans le SMS de confirmation de l'opérateur).",
            'numero_transaction.regex' => 'Le numéro de transaction ne contient que des lettres, des chiffres, des points ou des tirets.',
        ]);
        if (AbonnementPlus::where('user_id', $user->id)->where('statut', AbonnementPlus::A_VERIFIER)->exists()) {
            return response()->json(['message' => 'Un paiement est déjà en cours de vérification.'], 422);
        }
        if (AbonnementPlus::where('numero_transaction', $donnees['numero_transaction'])->where('operateur', $donnees['operateur'])
            ->where('statut', '!=', AbonnementPlus::REFUSE)->exists()) {
            return response()->json(['message' => 'Ce numéro de transaction est déjà déclaré.'], 422);
        }
        $a = Plus::demander($user, (int) $donnees['mois'], $donnees['operateur'], $donnees['numero_transaction']);
        if (!$a) {
            return response()->json(['message' => "Plus n'est pas en vente pour cette durée."], 422);
        }
        return response()->json(['message' => "Merci. Votre paiement est en cours de vérification (référence {$a->reference}). Vous recevrez un email.",
            ...Plus::etat($user)], 201);
    }

    /** Lien de suivi remis à l'organisation : aucun nom, résultats masqués sous le seuil */
    public function suivi(string $jeton)
    {
        $p = Parrainage::where('jeton_suivi', $jeton)->first();
        abort_unless($p && strlen($jeton) === 40, 404);
        return response()->json(Plus::suivi($p));
    }
}
