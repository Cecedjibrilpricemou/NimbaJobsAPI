<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Services\NotificationEntreprise;
use App\Http\Controllers\KycAdminController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class UserController extends Controller
{
    /*
     * NB (lot 1) : show / update / destroy sont désormais réservées à l'ADMIN
     * (middleware "admin" dans routes/api.php). Avant, n'importe quel
     * utilisateur connecté pouvait lire, modifier ou supprimer n'importe quel
     * compte en changeant l'id dans l'URL (faille IDOR).
     */

    /**
     * Affiche un utilisateur et sa fiche liée (profil étudiant ou entreprise).
     */
    public function show($id)
    {
        // Correction : la relation "etudiant" n'existe pas sur User
        // (elle faisait planter la route). La fiche étudiant = "profile".
        $user = User::with(['profile', 'entreprise'])->find($id);

        if (!$user) {
            return response()->json(['message' => 'Utilisateur non trouvé'], 404);
        }

        return response()->json($user);
    }

    /**
     * Met à jour l'email / le mot de passe d'un utilisateur (admin).
     * Pour une entreprise, permet aussi de modifier description, contact et logo.
     */
    public function update(Request $request, $id)
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json(['message' => 'Utilisateur non trouvé'], 404);
        }

        // Correction : les colonnes "nomcomplet" et "telephone" n'existent pas
        // dans la table users -> la validation "unique:users,telephone"
        // provoquait une erreur SQL. On ne valide que les vraies colonnes.
        $validator = Validator::make($request->all(), [
            'email'       => 'sometimes|string|email|max:255|unique:users,email,' . $user->id,
            'password'    => 'nullable|string|min:8',
            'description' => 'nullable|string|max:1000',
            'contact'     => 'sometimes|string|max:255|unique:entreprises,contact,' . ($user->entreprise?->id ?? 'NULL'),
            'logo'        => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 400);
        }

        if ($request->filled('email')) {
            $user->email = $request->email;
        }
        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }
        $user->save();

        if ($user->role === 'entreprise' && $user->entreprise) {
            $user->entreprise->update($request->only(['description', 'contact', 'logo']));
        }

        return response()->json([
            'message' => 'Utilisateur mis à jour avec succès',
            'user' => $user->load(['profile', 'entreprise']),
        ], 200);
    }

    /**
     * Supprime un utilisateur (admin).
     * Le profil, la fiche entreprise, ses offres et ses candidatures sont
     * supprimés automatiquement grâce aux clés étrangères "onDelete('cascade')".
     */
    public function destroy($id)
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json(['message' => 'Utilisateur non trouvé'], 404);
        }

        // Garde-fou : un admin ne peut pas supprimer son propre compte
        // (sinon plus personne ne peut administrer la plateforme).
        if ((int) $user->id === (int) Auth::id()) {
            return response()->json(['message' => 'Vous ne pouvez pas supprimer votre propre compte.'], 422);
        }

        // Lot 2 : supprimer aussi les CV PDF concernés (candidatures de
        // l'étudiant, ou candidatures reçues sur les offres de l'entreprise),
        // que la cascade en base ne supprime pas du disque.
        $offreIds = $user->entreprise?->offres()->pluck('id') ?? collect();
        Candidature::supprimerFichiersCv(
            Candidature::where('user_id', $user->id)->orWhereIn('offre_id', $offreIds)->get()
        );

        // Priorité 2 : CV enregistré dans le profil
        $cvProfil = \App\Models\Profile::where('user_id', $user->id)->value('cv');
        if ($cvProfil) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($cvProfil);
        }

        // KYC : pièces justificatives de l'entreprise (fichiers privés)
        if ($user->entreprise) {
            \Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory('kyc/'.$user->entreprise->id);
        }

        $user->delete();

        return response()->json(['message' => 'Utilisateur supprimé avec succès'], 200);
    }

public function validerentreprise($id)
{
    $user = Auth::user(); //  Récupère l'utilisateur connecté

    // 🔒 Vérifie que l'utilisateur est admin
    if ($user->role !== 'admin') {
        return response()->json([
            'message' => 'Seuls les admins peuvent valider un compte entreprise.'
        ], 403);
    }

    // 🔍 Recherche de l'entreprise liée à ce user
    $entreprise = Entreprise::where('user_id', $id)->first();

    if (!$entreprise) {
        return response()->json([
            'message' => 'Entreprise introuvable pour cet utilisateur.'
        ], 404);
    }

    // 🔁 Vérifie si déjà validée
    if ($entreprise->statut === 'valider') {
        return response()->json([
            'message' => 'Cette entreprise est déjà validée.'
        ], 409);
    }

    // KYC : seul un dossier soumis, dont toutes les pièces obligatoires sont
    // conformes, peut être validé.
    if (!in_array($entreprise->statut, ['en_cours', 'a_completer'], true)) {
        return response()->json(['message' => "Le dossier de cette entreprise n'a pas encore été soumis."], 409);
    }
    if (!KycAdminController::piecesValidees($entreprise)) {
        return response()->json(['message' => 'Toutes les pièces obligatoires doivent être marquées « conformes » avant la validation.'], 422);
    }

    // ✅ Mise à jour du statut
    $entreprise->update(['statut' => 'valider', 'decide_par' => Auth::id(), 'decide_le' => now(), 'motif_decision' => null]);
    $entreprise->tracer('validee');

    // Email à l'entreprise avec le lien de connexion de l'espace professionnel
    $emailEnvoye = NotificationEntreprise::envoyer($entreprise, 'valider');

    return response()->json([
        'message' => $emailEnvoye
            ? "Entreprise validée. Un email avec son lien de connexion lui a été envoyé."
            : "Entreprise validée, mais l'email n'a pas pu être envoyé (voir le journal).",
        'email_envoye' => $emailEnvoye,
        'entreprise' => $entreprise
    ], 200);
}
    
public function refuserentreprise(Request $request, $id)
{
    $user = Auth::user(); //  Récupère l'utilisateur connecté

    // 🔒 Vérifie que l'utilisateur est admin
    if ($user->role !== 'admin') {
        return response()->json([
            'message' => 'Seuls les admins peuvent annuler un compte entreprise.'
        ], 403);
    }

    // 🔍 Recherche de l'entreprise liée à ce user
    $entreprise = Entreprise::where('user_id', $id)->first();

    if (!$entreprise) {
        return response()->json([
            'message' => 'Entreprise introuvable pour cet utilisateur.'
        ], 404);
    }

    // 🔁 Vérifie si déjà annulée
    if ($entreprise->statut === 'annuler') {
        return response()->json([
            'message' => 'Cette entreprise est déjà annulée.'
        ], 409);
    }

    // Motif facultatif, repris dans l'email envoyé à l'entreprise
    $donnees = $request->validate(['motif' => 'nullable|string|max:1000']);

    // Mise à jour du statut (décision tracée)
    $entreprise->update(['statut' => 'annuler', 'decide_par' => Auth::id(), 'decide_le' => now(),
                         'motif_decision' => $donnees['motif'] ?? null]);
    $entreprise->tracer('refusee', $donnees['motif'] ?? null);

    $emailEnvoye = NotificationEntreprise::envoyer($entreprise, 'annuler', $donnees['motif'] ?? null);

    return response()->json([
        'message' => $emailEnvoye
            ? "Demande refusée. L'entreprise en a été informée par email."
            : "Demande refusée, mais l'email n'a pas pu être envoyé (voir le journal).",
        'email_envoye' => $emailEnvoye,
        'entreprise' => $entreprise
    ], 200);
}
    public function nombreEntreprises()
    {
    $nombreEntreprises =Entreprise::count();

    return response()->json([
        'nombre_entreprises' => $nombreEntreprises
    ], 200);
    }
   public function nombreEtudiants()
{
    // Compter les utilisateurs ayant le rôle "etudiant"
    $nombreEtudiants =User::where('role', 'etudiant')->count();

    return response()->json([
        'nombre_etudiants' => $nombreEtudiants
    ], 200);
}
// modification de mot de passe
public function changerMotDePasse(Request $request)
{
    $request->validate([
        'ancien_mot_de_passe' => 'required',
        'nouveau_mot_de_passe' => 'required|min:8',
    ]);

    $user = Auth::user();

    if (!Hash::check($request->ancien_mot_de_passe, $user->password)) {
        return response()->json(['message' => 'Ancien mot de passe incorrect.'], 422);
    }

    $user->password = Hash::make($request->nouveau_mot_de_passe);
    $user->save();

    return response()->json(['message' => 'Mot de passe mis à jour avec succès.']);
}

    
}