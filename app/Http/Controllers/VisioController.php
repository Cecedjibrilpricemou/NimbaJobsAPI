<?php

namespace App\Http\Controllers;

use App\Models\Candidature;
use App\Services\Visio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lot 6.3 : entretien en visio « Sur NimbaJobs ».
 * Accès : la personne candidate et les membres de l'entreprise qui ont le
 * droit « candidatures » (vérifié par le middleware des droits). Pas l'admin.
 */
class VisioController extends Controller
{
    /** Candidature en visio que la personne connectée peut rejoindre, sinon null */
    private function candidature($id): ?Candidature
    {
        $c = Candidature::with(['offre.entreprise', 'user.profile'])->find($id);
        $user = Auth::user();
        if (!$c || !Visio::estVisio($c)) return null;
        $autorise = match ($user->role) {
            'etudiant' => (int) $c->user_id === (int) $user->id,
            'entreprise' => $user->entreprise !== null && (int) $c->offre?->entreprise_id === (int) $user->entreprise->id,
            default => false,
        };
        return $autorise ? $c : null;
    }

    /** Informations de la page visio : horaires, interlocuteur, téléphone pour « Passer au téléphone » */
    public function show($id)
    {
        $c = $this->candidature($id);
        if (!$c) return response()->json(['message' => 'Entretien introuvable.'], 404);
        [$ouverture, $fermeture] = Visio::fenetre($c);
        $recruteur = Auth::user()->role === 'entreprise';
        return response()->json([
            'candidature_id' => $c->id,
            'role' => $recruteur ? 'recruteur' : 'candidat',
            'offre' => ['id' => $c->offre?->id, 'titre' => $c->offre?->titre],
            'entreprise' => $c->offre?->nomRecruteur(),
            'candidat' => $recruteur ? $c->nomPourEntreprise() : null,
            // Le recruteur peut appeler la personne candidate si la connexion lâche
            'telephone' => $recruteur ? $c->user?->profile?->telephone : null,
            'date_entretien' => $c->date_entretien,
            'duree_entretien' => \App\Services\Entretiens::duree($c),
            'ouvre_le' => $ouverture,
            'ferme_le' => $fermeture,
            'etat' => Visio::etat($c),
            'disponible' => Visio::configuree(),
        ]);
    }

    /** Jeton LiveKit, seulement pendant l'ouverture de la salle */
    public function jeton($id)
    {
        $c = $this->candidature($id);
        if (!$c) return response()->json(['message' => 'Entretien introuvable.'], 404);
        if (!Visio::configuree()) {
            return response()->json(['message' => "La visio n'est pas disponible pour le moment. Prévenez l'autre personne par téléphone."], 503);
        }
        $etat = Visio::etat($c);
        if ($etat !== 'ouverte') {
            return response()->json(['message' => $etat === 'trop_tot'
                ? 'La salle ouvre ' . Visio::AVANT_MINUTES . ' minutes avant l\'entretien.'
                : 'Cet entretien est terminé : la salle est fermée.', 'etat' => $etat], 422);
        }
        return response()->json(['url' => config('services.livekit.url'), 'jeton' => Visio::jeton(Auth::user(), $c), 'salle' => Visio::salle($c)]);
    }

    /** Événements du serveur LiveKit (arrivées, fin de salle), signés avec le secret */
    public function webhook(Request $request)
    {
        $evenement = Visio::lireWebhook($request->getContent(), $request->header('Authorization'));
        if (!$evenement) return response()->json(['message' => 'Signature invalide.'], 401);
        Visio::traiter($evenement);
        return response()->json(['ok' => true]);
    }
}
