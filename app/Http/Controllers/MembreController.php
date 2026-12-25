<?php

namespace App\Http\Controllers;

use App\Models\Membre;
use App\Models\RoleEntreprise;
use App\Services\Membres;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Lot 4.1 — membres d'un compte entreprise : page « Membres », invitation, droits. Lot 4.2 — rôles personnalisés */
class MembreController extends Controller
{
    /** Droits de la personne connectée (menu et boutons du front) */
    public function droits()
    {
        return response()->json(Membres::droits(Auth::user()));
    }

    public function index()
    {
        return response()->json(Membres::liste(Auth::user()->entreprise));
    }

    public function inviter(Request $request)
    {
        $donnees = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'prenom' => ['required', 'string', 'max:80'],
            'nom' => ['required', 'string', 'max:80'],
            'role' => ['required', 'string', 'max:30'],
        ], ['email.required' => "Indiquez l'email de la personne.", 'email.email' => "Cet email n'est pas valide.",
            'prenom.required' => 'Indiquez le prénom.', 'nom.required' => 'Indiquez le nom.', 'role.required' => 'Choisissez un rôle.']);
        $entreprise = Auth::user()->entreprise;
        if ($refus = $this->refusRole($entreprise, $donnees['role'])) {
            return $refus;
        }
        $resultat = Membres::inviter($entreprise, Auth::user(), $donnees);
        if ($resultat === 'limite') {
            $limite = Membres::limite($entreprise);
            return response()->json(['code' => 'limite_membres', 'limite' => $limite,
                'message' => "Votre formule permet {$limite} membre" . ($limite > 1 ? 's' : '') . ' en plus de vous. Prenez un pass pour inviter plus de personnes.'], 422);
        }
        if (is_string($resultat)) {
            return response()->json(['message' => $resultat, 'errors' => ['email' => [$resultat]]], 422);
        }
        return response()->json(['message' => "Invitation envoyée à {$resultat->email}.", ...Membres::liste($entreprise)], 201);
    }

    public function renvoyer(string $id)
    {
        $membre = $this->membre($id);
        if ($membre->statut !== Membre::INVITE) {
            return response()->json(['message' => "Cette personne n'a pas d'invitation en cours."], 422);
        }
        Membres::renvoyer($membre);
        return response()->json(['message' => "Invitation renvoyée à {$membre->email}.", ...Membres::liste($membre->entreprise)]);
    }

    public function modifier(Request $request, string $id)
    {
        $membre = $this->membre($id);
        $role = $request->validate(['role' => ['required', 'string', 'max:30']], ['role.required' => 'Choisissez un rôle.'])['role'];
        if ($refus = $this->refusRole($membre->entreprise, $role)) {
            return $refus;
        }
        if ($membre->user_id === Auth::id()) {
            return response()->json(['message' => 'Vous ne pouvez pas changer votre propre rôle.'], 422);
        }
        if (!in_array($membre->statut, [Membre::INVITE, Membre::ACTIF], true)) {
            return response()->json(['message' => "Cette personne n'est plus membre."], 422);
        }
        $membre->update(['role' => $role]);
        return response()->json(['message' => "Rôle de {$membre->prenom} {$membre->nom} : " . Membres::libelleRole($membre) . '.', ...Membres::liste($membre->entreprise)]);
    }

    /* ----- Lot 4.2 : rôles personnalisés ----- */

    public function creerRole(Request $request)
    {
        $donnees = $this->validerRole($request);
        $entreprise = Auth::user()->entreprise;
        $resultat = Membres::enregistrerRole($entreprise, Auth::user(), $donnees['nom'], $donnees['permissions']);
        if (is_string($resultat)) {
            return response()->json(['message' => $resultat], 422);
        }
        return response()->json(['message' => "Rôle « {$resultat->nom} » créé.", ...Membres::liste($entreprise)], 201);
    }

    public function modifierRole(Request $request, string $id)
    {
        $role = $this->roleEntreprise($id);
        $donnees = $this->validerRole($request);
        $resultat = Membres::enregistrerRole($role->entreprise, Auth::user(), $donnees['nom'], $donnees['permissions'], $role);
        if (is_string($resultat)) {
            return response()->json(['message' => $resultat], 422);
        }
        return response()->json(['message' => "Rôle « {$resultat->nom} » enregistré : les membres qui l'ont reçoivent ces droits tout de suite.",
            ...Membres::liste($role->entreprise)]);
    }

    public function supprimerRole(string $id)
    {
        $role = $this->roleEntreprise($id);
        $entreprise = $role->entreprise;
        if ($refus = Membres::supprimerRole($role, Auth::user())) {
            return response()->json(['message' => $refus], 422);
        }
        return response()->json(['message' => "Rôle « {$role->nom} » supprimé.", ...Membres::liste($entreprise)]);
    }

    private function validerRole(Request $request): array
    {
        return $request->validate([
            'nom' => ['required', 'string', 'min:2', 'max:40'],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(Membres::PERMISSIONS))],
        ], ['nom.required' => 'Donnez un nom au rôle.', 'nom.min' => 'Le nom doit contenir au moins 2 caractères.',
            'nom.max' => 'Le nom ne doit pas dépasser 40 caractères.', 'permissions.*.in' => 'Permission inconnue.']);
    }

    private function roleEntreprise(string $id): RoleEntreprise
    {
        return RoleEntreprise::where('entreprise_id', Auth::user()->entreprise->id)->findOrFail($id);
    }

    /** Rôle inconnu, ou plus de droits que ceux de l'auteur : réponse 422 */
    private function refusRole(\App\Models\Entreprise $entreprise, string $valeur)
    {
        $role = Membres::role($entreprise, $valeur);
        if (!$role) {
            return response()->json(['message' => 'Choisissez un rôle.', 'errors' => ['role' => ['Choisissez un rôle.']]], 422);
        }
        $refus = Membres::refusDonner(Auth::user(), $role['permissions']);
        return $refus ? response()->json(['message' => $refus, 'errors' => ['role' => [$refus]]], 422) : null;
    }

    /** Lot 9 : ce qu'une personne a encore en charge (avant son retrait) */
    public function passation(string $id)
    {
        $membre = $this->membre($id);
        $entreprise = $membre->entreprise;
        return response()->json([
            'a_reprendre' => $membre->user_id ? \App\Services\Passation::aReprendre($entreprise, $membre->user_id) : ['dossiers' => 0, 'taches' => 0],
            'equipe' => array_values(array_filter(\App\Services\Bureau::equipe($entreprise), fn ($p) => $p['id'] !== $membre->user_id)),
        ]);
    }

    public function retirer(Request $request, string $id)
    {
        $membre = $this->membre($id);
        if ($membre->user_id === Auth::id()) {
            return response()->json(['message' => 'Vous ne pouvez pas vous retirer vous-même : demandez au propriétaire.'], 422);
        }
        if (!in_array($membre->statut, [Membre::INVITE, Membre::ACTIF], true)) {
            return response()->json(['message' => "Cette personne n'est plus membre."], 422);
        }
        $invitation = $membre->statut === Membre::INVITE;
        // Lot 9 : passation obligatoire des dossiers en cours et des tâches à faire
        $entreprise = $membre->entreprise;
        if (!$invitation && $membre->user_id) {
            $aReprendre = \App\Services\Passation::aReprendre($entreprise, $membre->user_id);
            if (!\App\Services\Passation::vide($aReprendre)) {
                $par = $request->input('reprendre_par');
                if (!is_numeric($par) || (int) $par === $membre->user_id || !\App\Services\Bureau::estDeLEquipe($entreprise, (int) $par)) {
                    return response()->json(['code' => 'passation_requise', 'a_reprendre' => $aReprendre,
                        'message' => 'Choisissez qui reprend ses dossiers en cours et ses tâches avant de retirer cette personne.'], 422);
                }
                $faits = \App\Services\Passation::transferer($entreprise, $membre->user_id, (int) $par);
                $nom = collect(\App\Services\Bureau::equipe($entreprise))->firstWhere('id', (int) $par)['nom'] ?? '';
                \App\Services\Historique::noter($entreprise, 'passation', trim("{$membre->prenom} {$membre->nom}"),
                    ['repris_par' => $nom, 'dossiers' => $faits['dossiers'], 'taches' => $faits['taches']]);
            }
        }
        Membres::retirer($membre, Auth::user());
        return response()->json(['message' => $invitation ? 'Invitation annulée.' : "{$membre->prenom} {$membre->nom} n'a plus accès à votre espace.",
            ...Membres::liste($membre->entreprise)]);
    }

    /** Le propriétaire choisit qui garde ses droits quand la formule ne suffit plus */
    public function lectureSeule(Request $request, string $id)
    {
        $membre = $this->membre($id);
        $lecture = $request->validate(['lecture_seule' => ['required', 'boolean']])['lecture_seule'];
        if ($membre->statut !== Membre::ACTIF || $membre->user_id === Auth::id()) {
            return response()->json(['message' => 'Action impossible pour ce membre.'], 422);
        }
        $entreprise = $membre->entreprise;
        // Rendre les droits : seulement s'il reste une place dans la formule
        if (!$lecture && Membres::enLectureSeule($membre)
            && (!$membre->lecture_seule || Membres::placesUtilisees($entreprise) >= Membres::limite($entreprise))) {
            return response()->json(['code' => 'limite_membres', 'message' => 'Toutes les places de votre formule sont prises : passez d\'abord un autre membre en lecture seule.'], 422);
        }
        $membre->update(['lecture_seule' => (bool) $lecture]);
        return response()->json(['message' => $lecture ? "{$membre->prenom} {$membre->nom} est en lecture seule." : "{$membre->prenom} {$membre->nom} retrouve les droits de son rôle.",
            ...Membres::liste($entreprise)]);
    }

    /* ----- Invitation (lien reçu par email, sans connexion) ----- */

    public function invitation(string $jeton)
    {
        $membre = Membres::trouverInvitation($jeton);
        if (!$membre || !$membre->invitationValable()) {
            return response()->json(['message' => "Cette invitation n'est plus valable. Demandez à l'entreprise de vous en renvoyer une."], 410);
        }
        return response()->json(['entreprise' => $membre->entreprise->nom_entreprise, 'email' => $membre->email, 'prenom' => $membre->prenom,
            'nom' => $membre->nom, 'libelle_role' => Membres::libelleRole($membre),
            'expire_le' => $membre->jeton_expire_le, 'compte_existant' => $membre->user_id !== null]);
    }

    public function accepter(Request $request, string $jeton)
    {
        $membre = Membres::trouverInvitation($jeton);
        if (!$membre || !$membre->invitationValable()) {
            return response()->json(['message' => "Cette invitation n'est plus valable. Demandez à l'entreprise de vous en renvoyer une."], 410);
        }
        if (!$membre->user_id) {
            $request->validate([
                'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
                'cgu' => \App\Support\Conditions::REGLE,
            ], ['password.required' => 'Choisissez un mot de passe.', 'password.min' => 'Le mot de passe doit contenir au moins 8 caractères.',
                'password.confirmed' => 'Les deux mots de passe ne sont pas identiques.']);
        }
        Membres::accepter($membre, $request->input('password'));
        return response()->json(['message' => "Bienvenue dans l'équipe de {$membre->entreprise->nom_entreprise} ! Connectez-vous depuis l'espace professionnel.",
            'email' => $membre->email]);
    }

    /* ----- Admin (back-office) ----- */

    public function adminListe(string $userId)
    {
        $entreprise = \App\Models\Entreprise::where('user_id', $userId)->firstOrFail();
        return response()->json(Membres::liste($entreprise));
    }

    public function adminRetirer(Request $request, string $id)
    {
        $motif = trim($request->validate(['motif' => ['required', 'string', 'min:5', 'max:500']],
            ['motif.required' => 'Indiquez un motif (il est envoyé à la personne).', 'motif.min' => 'Le motif doit contenir au moins 5 caractères.'])['motif']);
        $membre = Membre::findOrFail($id);
        if ($membre->statut !== Membre::ACTIF) {
            return response()->json(['message' => "Cette personne n'a pas d'accès actif."], 422);
        }
        // Lot 9 : retrait par l'équipe de la plateforme, ce qui restait revient au propriétaire
        if ($membre->user_id && !\App\Services\Passation::vide(\App\Services\Passation::aReprendre($membre->entreprise, $membre->user_id))) {
            $faits = \App\Services\Passation::transferer($membre->entreprise, $membre->user_id, $membre->entreprise->user_id);
            \App\Services\Historique::noter($membre->entreprise, 'passation', trim("{$membre->prenom} {$membre->nom}"),
                ['repris_par' => 'Propriétaire', 'dossiers' => $faits['dossiers'], 'taches' => $faits['taches']], Auth::user());
        }
        Membres::retirer($membre, Auth::user(), $motif);
        \App\Services\Historique::noter($membre->entreprise, 'membre_retire', trim("{$membre->prenom} {$membre->nom}"), ['motif' => $motif], Auth::user());
        return response()->json(['message' => "Accès de {$membre->prenom} {$membre->nom} coupé.", ...Membres::liste($membre->entreprise)]);
    }

    private function membre(string $id): Membre
    {
        return Membre::where('entreprise_id', Auth::user()->entreprise->id)->findOrFail($id);
    }
}
