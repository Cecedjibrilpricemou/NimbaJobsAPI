<?php

namespace App\Http\Controllers;

use App\Models\DemandePaiement;
use App\Services\Premium;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Lot 3.1 — « Mon abonnement » (espace entreprise) : offre actuelle, crédits,
 * tarifs, demande de pass ou de crédits, déclaration du paiement Mobile Money.
 */
class AbonnementController extends Controller
{
    public function show()
    {
        $entreprise = Auth::user()->entreprise;
        return response()->json([...Premium::etat($entreprise), 'tarifs' => Premium::tarifsPour($entreprise)]);
    }

    public function demander(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $choix = $request->validate([
            'objet' => ['required', Rule::in(['pass', 'credits'])],
            'formule' => ['required_if:objet,pass', 'nullable', Rule::in(Premium::FORMULES)],
            'duree_mois' => ['required_if:objet,pass', 'nullable', 'integer', Rule::in(Premium::DUREES)],
            'credits' => ['required_if:objet,credits', 'nullable', 'integer', 'min:1'],
        ]);
        if (($choix['formule'] ?? null) === 'cabinet' && $choix['objet'] === 'pass' && !$entreprise->cabinet) {
            return response()->json(['message' => 'Le Pass Cabinet est réservé aux comptes cabinet. Activez le compte cabinet dans les paramètres.'], 422);
        }
        $enCours = DemandePaiement::where('entreprise_id', $entreprise->id)->whereIn('statut', DemandePaiement::EN_COURS)->count();
        if ($enCours >= Premium::DEMANDES_MAX) {
            return response()->json(['message' => 'Vous avez déjà ' . Premium::DEMANDES_MAX . ' demandes en cours. Payez-les ou annulez-en une avant d\'en créer une autre.'], 422);
        }
        $demande = Premium::creerDemande($entreprise, $choix);
        if (!$demande) {
            return response()->json(['message' => "Ce tarif n'est pas disponible pour le moment."], 422);
        }
        return response()->json(['message' => 'Demande créée. Payez le montant indiqué avec la référence ' . $demande->reference . ', puis cliquez sur « J\'ai payé ».',
            'demande' => $demande, 'paiement' => Premium::tarifs()['paiement']], 201);
    }

    public function declarer(Request $request, string $id)
    {
        $demande = $this->demande($id);
        if (!in_array($demande->statut, DemandePaiement::EN_COURS, true)) {
            return response()->json(['message' => 'Cette demande est déjà traitée.'], 422);
        }
        $donnees = $request->validate([
            'operateur' => ['required', Rule::in(DemandePaiement::OPERATEURS)],
            'numero_transaction' => ['required', 'string', 'min:4', 'max:40', 'regex:/^[A-Za-z0-9.\-]+$/'],
        ], [
            'numero_transaction.required' => "Indiquez le numéro de la transaction (dans le SMS de confirmation de l'opérateur).",
            'numero_transaction.regex' => 'Le numéro de transaction ne contient que des lettres, des chiffres, des points ou des tirets.',
        ]);
        Premium::declarerPaiement($demande, $donnees['operateur'], $donnees['numero_transaction']);
        return response()->json(['message' => 'Merci ! Notre équipe vérifie votre paiement et active votre achat, en général dans la journée.', 'demande' => $demande->fresh()]);
    }

    public function annuler(string $id)
    {
        $demande = $this->demande($id);
        if (!in_array($demande->statut, DemandePaiement::EN_COURS, true)) {
            return response()->json(['message' => 'Cette demande est déjà traitée.'], 422);
        }
        $demande->update(['statut' => DemandePaiement::ANNULEE]);
        Premium::journal(Auth::user()->entreprise, 'demande_annulee', ['demande' => $demande->reference], Auth::user());
        return response()->json(['message' => 'Demande annulée.', 'demande' => $demande]);
    }

    private function demande(string $id): DemandePaiement
    {
        return DemandePaiement::where('id', $id)->where('entreprise_id', Auth::user()->entreprise->id)->firstOrFail();
    }
}
