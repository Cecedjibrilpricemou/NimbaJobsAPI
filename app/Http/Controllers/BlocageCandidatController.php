<?php

namespace App\Http\Controllers;

use App\Mail\EmailSimple;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;

/**
 * Lot A3.2 : l'admin bloque puis débloque un compte candidat (comme une entreprise en A2).
 *  - bloqué   : plus de connexion, session coupée, petits boulots masqués, motif envoyé par email ;
 *  - débloqué : le compte et ses petits boulots encore valables reviennent, email envoyé.
 * {id} = id du compte.
 */
class BlocageCandidatController extends Controller
{
    public function bloquer(Request $request, $id)
    {
        $user = User::with('profile')->where('role', 'etudiant')->find($id);
        if (!$user) {
            return response()->json(['message' => 'Compte candidat introuvable.'], 404);
        }

        $donnees = $request->validate(['motif' => 'required|string|min:10|max:1000'], [
            'motif.required' => 'Indiquez le motif du blocage : il sera envoyé à la personne.',
            'motif.min'      => 'Le motif doit faire au moins 10 caractères.',
        ]);
        if ($user->estBloque()) {
            return response()->json(['message' => 'Ce compte est déjà bloqué.'], 409);
        }

        $motif = trim($donnees['motif']);
        $user->forceFill(['bloque_le' => now(), 'motif_blocage' => $motif, 'bloque_par' => Auth::id()])->save();

        $envoye = $this->prevenir($user, 'Votre compte est bloqué', 'Votre compte est bloqué', [
            'Notre équipe a bloqué votre compte. Vous ne pouvez plus vous connecter et vos petits boulots ne sont plus visibles.',
            "Motif : {$motif}",
            'Si vous pensez qu\'il s\'agit d\'une erreur, répondez à cet email pour nous expliquer votre situation.',
        ]);

        return response()->json([
            'message' => $envoye ? 'Compte bloqué. La personne en est informée par email.' : "Compte bloqué, mais l'email n'a pas pu être envoyé (voir le journal).",
            'email_envoye' => $envoye,
            'bloque_le' => $user->bloque_le,
            'motif_blocage' => $motif,
        ]);
    }

    public function debloquer($id)
    {
        $user = User::with('profile')->where('role', 'etudiant')->find($id);
        if (!$user) {
            return response()->json(['message' => 'Compte candidat introuvable.'], 404);
        }
        if (!$user->estBloque()) {
            return response()->json(['message' => "Ce compte n'est pas bloqué."], 422);
        }

        $user->forceFill(['bloque_le' => null, 'motif_blocage' => null, 'bloque_par' => null])->save();

        $envoye = $this->prevenir($user, 'Votre compte est débloqué', 'Votre compte est de nouveau actif', [
            'Notre équipe a débloqué votre compte. Vous pouvez de nouveau vous connecter.',
            'Vos petits boulots encore valables sont de nouveau visibles.',
        ], 'Me connecter', config('app.front_url') . '/connexion');

        return response()->json([
            'message' => $envoye ? 'Compte débloqué. La personne en est informée par email.' : "Compte débloqué, mais l'email n'a pas pu être envoyé (voir le journal).",
            'email_envoye' => $envoye,
        ]);
    }

    private function prevenir(User $user, string $objet, string $titre, array $lignes, ?string $bouton = null, ?string $lien = null): bool
    {
        $prenom = trim((string) $user->profile?->prenom);
        try {
            Mail::to($user->email)->send(new EmailSimple(
                $objet, $prenom !== '' ? "Bonjour {$prenom}" : 'Bonjour', $titre, $lignes,
                ParametresSite::tous()['nom_plateforme'] ?? config('app.name'), 'Espace candidat', $bouton, $lien,
            ));
            return true;
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }
}
