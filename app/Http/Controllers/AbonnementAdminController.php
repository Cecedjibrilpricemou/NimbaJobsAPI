<?php

namespace App\Http\Controllers;

use App\Models\Abonnement;
use App\Models\DemandePaiement;
use App\Models\Entreprise;
use App\Models\JournalAbonnement;
use App\Services\Premium;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Lot 3.1 — Écran admin « Abonnements » : demandes à vérifier, pass actifs,
 * qui expirent bientôt ou terminés ; activer, refuser, offrir, prolonger, arrêter.
 * Chaque action est inscrite dans le journal (jamais supprimé).
 */
class AbonnementAdminController extends Controller
{
    public const ONGLETS = ['demandes', 'actifs', 'bientot', 'termines'];

    public function index(Request $request)
    {
        $onglet = in_array($request->query('onglet'), self::ONGLETS, true) ? $request->query('onglet') : 'demandes';

        $compteurs = [
            'demandes' => DemandePaiement::where('statut', DemandePaiement::A_VERIFIER)->count(),
            'actifs' => Abonnement::whereNotNull('entreprise_id')->enCours()->count(),
            'bientot' => Abonnement::whereNotNull('entreprise_id')->enCours()->where('fin_le', '<=', now()->addDays(14))->count(),
        ];

        if ($onglet === 'demandes') {
            // À vérifier d'abord, puis les demandes pas encore payées
            $lignes = DemandePaiement::whereIn('statut', DemandePaiement::EN_COURS)
                ->orderByRaw("CASE statut WHEN 'a_verifier' THEN 0 ELSE 1 END")->orderBy('declaree_le')->latest('id')
                ->with('entreprise:id,user_id')->limit(200)->get();
        } else {
            $q = Abonnement::whereNotNull('entreprise_id')->with('entreprise:id,user_id,nom_entreprise');
            $lignes = (match ($onglet) {
                'actifs' => $q->enCours()->orderBy('fin_le'),
                'bientot' => $q->enCours()->where('fin_le', '<=', now()->addDays(14))->orderBy('fin_le'),
                'termines' => $q->where(fn ($w) => $w->where('fin_le', '<=', now())->orWhere('statut', '!=', Abonnement::ACTIF))->orderByDesc('fin_le'),
            })->limit(200)->get();
        }

        return response()->json(['onglet' => $onglet, 'compteurs' => $compteurs, 'lignes' => $lignes]);
    }

    public function valider(string $id)
    {
        $demande = DemandePaiement::findOrFail($id);
        if (!in_array($demande->statut, DemandePaiement::EN_COURS, true) || !$demande->entreprise) {
            return response()->json(['message' => 'Cette demande est déjà traitée.'], 422);
        }
        Premium::valider($demande, Auth::user());
        return response()->json(['message' => "Paiement validé : {$demande->libelle()} activé pour {$demande->nom_entreprise}.", 'demande' => $demande->fresh()]);
    }

    public function refuser(Request $request, string $id)
    {
        $demande = DemandePaiement::findOrFail($id);
        if (!in_array($demande->statut, DemandePaiement::EN_COURS, true)) {
            return response()->json(['message' => 'Cette demande est déjà traitée.'], 422);
        }
        $motif = $this->motif($request);
        Premium::refuser($demande, Auth::user(), $motif);
        return response()->json(['message' => "Demande refusée. L'entreprise est prévenue par email.", 'demande' => $demande->fresh()]);
    }

    /** Fiche abonnement d'une entreprise ({userId} = id du compte, comme le dossier KYC) */
    public function entreprise(string $userId)
    {
        $entreprise = $this->trouver($userId);
        $journal = JournalAbonnement::where('entreprise_id', $entreprise->id)->with('auteur:id,email')->latest('id')->limit(100)->get();
        return response()->json([...Premium::etat($entreprise), 'entreprise' => $entreprise->only(['id', 'nom_entreprise', 'statut']),
            'journal' => $journal, 'tarifs' => Premium::tarifs()]);
    }

    public function offrirPass(Request $request, string $userId)
    {
        $entreprise = $this->trouver($userId);
        $donnees = $request->validate([
            'formule' => ['required', Rule::in(Premium::FORMULES)],
            'mois' => ['required', 'integer', 'min:1', 'max:24'],
        ]);
        Premium::offrirPass($entreprise, $donnees['formule'], (int) $donnees['mois'], Auth::user(), $this->motif($request));
        return response()->json(['message' => 'Pass offert.', ...Premium::etat($entreprise)]);
    }

    public function offrirCredits(Request $request, string $userId)
    {
        $entreprise = $this->trouver($userId);
        $donnees = $request->validate(['quantite' => ['required', 'integer', 'min:1', 'max:500']]);
        Premium::offrirCredits($entreprise, (int) $donnees['quantite'], Auth::user(), $this->motif($request));
        return response()->json(['message' => 'Crédits offerts.', ...Premium::etat($entreprise)]);
    }

    public function prolonger(Request $request, string $id)
    {
        $a = Abonnement::where('statut', Abonnement::ACTIF)->where('fin_le', '>', now())->whereNotNull('entreprise_id')->findOrFail($id);
        $donnees = $request->validate(['jours' => ['required', 'integer', 'min:1', 'max:366']]);
        Premium::prolonger($a, (int) $donnees['jours'], Auth::user(), $this->motif($request));
        return response()->json(['message' => 'Pass prolongé.', 'abonnement' => $a->fresh()]);
    }

    public function arreter(Request $request, string $id)
    {
        $a = Abonnement::where('statut', Abonnement::ACTIF)->where('fin_le', '>', now())->whereNotNull('entreprise_id')->findOrFail($id);
        Premium::arreter($a, Auth::user(), $this->motif($request));
        return response()->json(['message' => "Pass arrêté. L'entreprise est prévenue par email.", 'abonnement' => $a->fresh()]);
    }

    private function trouver(string $userId): Entreprise
    {
        return Entreprise::where('user_id', $userId)->firstOrFail();
    }

    private function motif(Request $request): string
    {
        return trim($request->validate(['motif' => ['required', 'string', 'min:5', 'max:500']],
            ['motif.required' => 'Indiquez un motif (il reste dans le journal).', 'motif.min' => 'Le motif doit contenir au moins 5 caractères.'])['motif']);
    }
}
