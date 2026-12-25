<?php

namespace App\Http\Controllers;

use App\Models\AbonnementPlus;
use App\Models\Parrainage;
use App\Models\User;
use App\Services\Plus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Lot 11.2 : écran admin « Plus » : paiements à vérifier, personnes Plus, parrainages */
class PlusAdminController extends Controller
{
    public const ONGLETS = ['demandes', 'actifs', 'parrainages'];

    public function index(Request $request)
    {
        $onglet = in_array($request->query('onglet'), self::ONGLETS, true) ? $request->query('onglet') : 'demandes';
        $compteurs = [
            'demandes' => AbonnementPlus::where('statut', AbonnementPlus::A_VERIFIER)->count(),
            'actifs' => AbonnementPlus::enCours()->distinct('user_id')->count('user_id'),
            'parrainages' => Parrainage::where('actif', true)->count(),
        ];
        $avecPersonne = fn ($q) => $q->with(['user:id,email', 'user.profile:id,user_id,prenom,nom', 'parrainage:id,nom_organisation']);

        $lignes = match ($onglet) {
            'demandes' => $avecPersonne(AbonnementPlus::where('statut', AbonnementPlus::A_VERIFIER))->orderBy('created_at')->limit(200)->get(),
            'actifs' => $avecPersonne(AbonnementPlus::enCours())->orderBy('fin_le')->limit(200)->get(),
            'parrainages' => Parrainage::withCount('abonnements as utilisees')->latest('id')->limit(200)->get()
                ->each(fn ($p) => $p->makeVisible('jeton_suivi')),
        };

        return response()->json(['onglet' => $onglet, 'compteurs' => $compteurs, 'lignes' => $lignes, 'tarifs' => Plus::tarifs()]);
    }

    public function valider(string $id)
    {
        $a = AbonnementPlus::where('statut', AbonnementPlus::A_VERIFIER)->where('origine', 'paiement')->find($id);
        if (!$a) {
            return response()->json(['message' => 'Ce paiement est déjà traité.'], 422);
        }
        Plus::valider($a, Auth::user());
        return response()->json(['message' => 'Paiement validé : Plus est activé. La personne est prévenue par email.']);
    }

    public function refuser(Request $request, string $id)
    {
        $a = AbonnementPlus::where('statut', AbonnementPlus::A_VERIFIER)->where('origine', 'paiement')->find($id);
        if (!$a) {
            return response()->json(['message' => 'Ce paiement est déjà traité.'], 422);
        }
        Plus::refuser($a, Auth::user(), $this->motif($request));
        return response()->json(['message' => 'Paiement refusé. La personne est prévenue par email.']);
    }

    public function offrir(Request $request, string $userId)
    {
        $user = User::where('role', 'etudiant')->findOrFail($userId);
        $donnees = $request->validate(['mois' => ['required', 'integer', 'min:1', 'max:24']]);
        $a = Plus::offrir($user, (int) $donnees['mois'], Auth::user(), $this->motif($request));
        return response()->json(['message' => "Plus offert jusqu'au " . \App\Services\Premium::jour($a->fin_le) . '.'], 201);
    }

    public function creerParrainage(Request $request)
    {
        $donnees = $request->validate($this->regles(true));
        $p = Parrainage::create([...$donnees, 'code' => Plus::nouveauCode(), 'jeton_suivi' => Plus::nouveauJeton(),
            'actif' => true, 'cree_par' => Auth::id()]);
        return response()->json(['message' => "Parrainage créé. Code à donner aux jeunes : {$p->code}.",
            'parrainage' => $p->makeVisible('jeton_suivi')], 201);
    }

    public function modifierParrainage(Request $request, string $id)
    {
        $p = Parrainage::findOrFail($id);
        $donnees = $request->validate($this->regles(false));
        if (isset($donnees['places']) && $donnees['places'] < $p->abonnements()->count()) {
            return response()->json(['message' => 'Il y a déjà plus de places utilisées que ce nombre.'], 422);
        }
        $p->update($donnees);
        return response()->json(['message' => 'Parrainage modifié.', 'parrainage' => $p->makeVisible('jeton_suivi')]);
    }

    private function regles(bool $creation): array
    {
        $r = $creation ? 'required' : 'sometimes';
        return [
            'nom_organisation' => [$r, 'string', 'min:2', 'max:120'],
            'type' => [$r, Rule::in(Parrainage::TYPES)],
            'email_contact' => ['nullable', 'email', 'max:190'],
            'places' => [$r, 'integer', 'min:1', 'max:5000'],
            'mois' => [$r, 'integer', Rule::in([1, 3, 6, 12])],
            'expire_le' => ['nullable', 'date', 'after_or_equal:today'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }

    private function motif(Request $request): string
    {
        return trim($request->validate(['motif' => ['required', 'string', 'min:5', 'max:300']],
            ['motif.required' => 'Indiquez un motif.', 'motif.min' => 'Le motif doit contenir au moins 5 caractères.'])['motif']);
    }
}
