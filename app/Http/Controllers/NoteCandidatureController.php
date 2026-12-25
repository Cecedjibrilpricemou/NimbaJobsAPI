<?php

namespace App\Http\Controllers;

use App\Models\Candidature;
use App\Models\NoteCandidature;
use App\Services\Historique;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lot 6.1 : notes internes de l'équipe sur une candidature.
 * Réservées à l'entreprise de l'offre (propriétaire et membres qui voient les
 * candidatures) ; jamais renvoyées à la personne candidate ni à l'admin.
 * Une note se corrige ou se retire par son auteur pendant 15 minutes, puis elle est figée.
 */
class NoteCandidatureController extends Controller
{
    public function index(int $id)
    {
        $candidature = $this->candidature($id);
        if (!$candidature) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }
        $user = Auth::user();
        return response()->json([
            'notes' => $candidature->notes()->orderBy('id')->get()->map(fn (NoteCandidature $n) => $n->pourEquipe($user))->values(),
        ]);
    }

    public function store(Request $request, int $id)
    {
        $candidature = $this->candidature($id);
        if (!$candidature) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }
        $texte = $this->texte($request);
        $user = Auth::user();
        $entreprise = $user->entreprise;
        $note = NoteCandidature::create([
            'candidature_id' => $candidature->id, 'entreprise_id' => $entreprise->id,
            'auteur_id' => $user->id, 'auteur_nom' => $this->auteur($user), 'texte' => $texte,
        ]);
        Historique::noter($entreprise, 'note_ajoutee', $this->objet($candidature));
        return response()->json(['message' => 'Note ajoutée.', 'note' => $note->pourEquipe($user)], 201);
    }

    public function update(Request $request, int $note)
    {
        [$n, $refus] = $this->noteModifiable($note);
        if ($refus) return $refus;
        $n->update(['texte' => $this->texte($request)]);
        Historique::noter(Auth::user()->entreprise, 'note_modifiee', $this->objet($n->candidature));
        return response()->json(['message' => 'Note modifiée.', 'note' => $n->fresh()->pourEquipe(Auth::user())]);
    }

    public function destroy(int $note)
    {
        [$n, $refus] = $this->noteModifiable($note);
        if ($refus) return $refus;
        $objet = $this->objet($n->candidature);
        $n->delete();
        Historique::noter(Auth::user()->entreprise, 'note_supprimee', $objet);
        return response()->json(['message' => 'Note retirée.']);
    }

    /** Candidature d'une offre de l'entreprise connectée, sinon null */
    private function candidature(int $id): ?Candidature
    {
        $user = Auth::user();
        $entreprise = $user?->role === 'entreprise' ? $user->entreprise : null;
        if (!$entreprise) {
            return null;
        }
        $c = Candidature::with(['offre', 'user.profile'])->find($id);
        return $c && (int) $c->offre?->entreprise_id === (int) $entreprise->id ? $c : null;
    }

    private function noteModifiable(int $id): array
    {
        $user = Auth::user();
        $entreprise = $user?->role === 'entreprise' ? $user->entreprise : null;
        $n = $entreprise ? NoteCandidature::with('candidature.offre', 'candidature.user.profile')
            ->where('entreprise_id', $entreprise->id)->find($id) : null;
        if (!$n) {
            return [null, response()->json(['message' => 'Note introuvable.'], 404)];
        }
        if ((int) $n->auteur_id !== (int) $user->id) {
            return [null, response()->json(['message' => "Seule la personne qui a écrit cette note peut la modifier."], 403)];
        }
        if (!$n->modifiablePar($user)) {
            return [null, response()->json(['message' => 'Une note se modifie pendant ' . NoteCandidature::MINUTES_MODIFIABLE
                . ' minutes. Ajoutez plutôt une nouvelle note.'], 422)];
        }
        return [$n, null];
    }

    private function texte(Request $request): string
    {
        $v = $request->validate(['texte' => 'required|string|max:2000'], [
            'texte.required' => 'Écrivez la note.', 'texte.max' => 'Une note fait au plus 2000 caractères.',
        ]);
        $texte = trim($v['texte']);
        if ($texte === '') {
            abort(response()->json(['message' => 'Écrivez la note.', 'errors' => ['texte' => ['Écrivez la note.']]], 422));
        }
        return $texte;
    }

    /** Nom de l'auteur gardé avec la note (le compte peut être retiré plus tard) */
    private function auteur($user): string
    {
        $membre = $user->membreActif();
        if ($membre && (int) $membre->entreprise_id === (int) $user->entreprise?->id) {
            return trim("{$membre->prenom} {$membre->nom}") ?: $user->email;
        }
        return trim((string) $user->entreprise?->contact) ?: 'Propriétaire du compte';
    }

    private function objet(?Candidature $c): ?string
    {
        if (!$c) return null;
        return $c->nomPourEntreprise() . ($c->offre?->titre ? " — {$c->offre->titre}" : '');
    }
}
