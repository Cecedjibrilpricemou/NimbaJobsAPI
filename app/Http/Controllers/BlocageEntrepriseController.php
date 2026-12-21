<?php

namespace App\Http\Controllers;

use App\Mail\EmailSimple;
use App\Models\Entreprise;
use App\Services\NotificationEntreprise;
use App\Support\ParametresSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;

/**
 * Lot A2 : l'admin bloque puis débloque une entreprise validée.
 *  - bloquée  : plus de connexion, offres masquées, motif obligatoire envoyé par email ;
 *  - débloquée : le compte et les offres reviennent, l'entreprise est prévenue par email.
 * Chaque décision est gardée dans l'historique du dossier. {id} = id du compte.
 */
class BlocageEntrepriseController extends Controller
{
    public function bloquer(Request $request, $id)
    {
        $entreprise = Entreprise::with('user')->where('user_id', $id)->first();
        if (!$entreprise) {
            return response()->json(['message' => 'Entreprise introuvable pour cet utilisateur.'], 404);
        }

        $donnees = $request->validate(['motif' => 'required|string|min:10|max:1000'], [
            'motif.required' => "Indiquez le motif du blocage : il sera envoyé à l'entreprise.",
            'motif.min'      => 'Le motif doit faire au moins 10 caractères.',
        ]);
        $motif = trim($donnees['motif']);

        if ($entreprise->statut === 'bloque') {
            return response()->json(['message' => 'Cette entreprise est déjà bloquée.'], 409);
        }
        if ($entreprise->statut !== 'valider') {
            return response()->json(['message' => "Seule une entreprise validée peut être bloquée. Pour un dossier en attente, utilisez « Refuser »."], 422);
        }

        $entreprise->update(['statut' => 'bloque', 'decide_par' => Auth::id(), 'decide_le' => now(), 'motif_decision' => $motif]);
        $entreprise->tracer('bloquee', $motif);

        $emailEnvoye = $this->prevenir($entreprise, 'Votre compte entreprise est bloqué', 'Votre compte entreprise est bloqué', [
            'Notre équipe a bloqué votre compte entreprise. Vous ne pouvez plus vous connecter et vos offres ne sont plus visibles par les candidats.',
            "Motif : {$motif}",
            'Si vous pensez qu\'il s\'agit d\'une erreur, répondez à cet email pour nous expliquer votre situation.',
        ]);

        return response()->json([
            'message' => $emailEnvoye
                ? "Entreprise bloquée. Elle en a été informée par email."
                : "Entreprise bloquée, mais l'email n'a pas pu être envoyé (voir le journal).",
            'email_envoye' => $emailEnvoye,
            'entreprise' => $entreprise->fresh(),
        ]);
    }

    public function debloquer($id)
    {
        $entreprise = Entreprise::with('user')->where('user_id', $id)->first();
        if (!$entreprise) {
            return response()->json(['message' => 'Entreprise introuvable pour cet utilisateur.'], 404);
        }
        if ($entreprise->statut !== 'bloque') {
            return response()->json(['message' => "Cette entreprise n'est pas bloquée."], 422);
        }

        $entreprise->update(['statut' => 'valider', 'decide_par' => Auth::id(), 'decide_le' => now(), 'motif_decision' => null]);
        $entreprise->tracer('debloquee');

        $emailEnvoye = $this->prevenir($entreprise, 'Votre compte entreprise est débloqué', 'Votre compte entreprise est de nouveau actif', [
            'Notre équipe a débloqué votre compte entreprise. Vous pouvez de nouveau vous connecter.',
            'Vos offres encore valables sont de nouveau visibles par les candidats.',
        ], 'Me connecter', NotificationEntreprise::lienConnexion($entreprise->user?->email ?? ''));

        return response()->json([
            'message' => $emailEnvoye
                ? "Entreprise débloquée. Elle en a été informée par email."
                : "Entreprise débloquée, mais l'email n'a pas pu être envoyé (voir le journal).",
            'email_envoye' => $emailEnvoye,
            'entreprise' => $entreprise->fresh(),
        ]);
    }

    private function prevenir(Entreprise $entreprise, string $objet, string $titre, array $lignes, ?string $bouton = null, ?string $lien = null): bool
    {
        $email = $entreprise->user?->email;
        if (!$email) return false;
        try {
            Mail::to($email)->send(new EmailSimple(
                $objet, "Bonjour {$entreprise->nom_entreprise}", $titre, $lignes,
                ParametresSite::tous()['nom_plateforme'] ?? config('app.name'), 'Espace professionnel', $bouton, $lien,
            ));
            return true;
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }
}
