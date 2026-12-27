<?php

namespace App\Http\Controllers;

use App\Models\Candidature;
use App\Models\Mandat;
use App\Models\Presentation;
use App\Services\Cabinet;
use App\Services\Historique;
use App\Services\ListeCourte;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Lot C3 « Cabinets » : liste courte d'un mandat (côté cabinet et côté candidat).
 * Ajouter une candidature demande l'accord de la personne : sans accord, le client ne voit rien.
 */
class PresentationController extends Controller
{
    // ---- Cabinet ----

    public function ajouter(Request $request, int $id)
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = Cabinet::refus($entreprise)) return response()->json(['message' => $refus, 'cabinet_requis' => true], 403);
        $mandat = Mandat::with('client')->where('entreprise_id', $entreprise->id)->find($id);
        if (!$mandat) return response()->json(['message' => 'Mandat introuvable.'], 404);
        if (!in_array($mandat->statut, Mandat::EN_COURS, true)) {
            return response()->json(['message' => 'Ce mandat est clôturé : rouvrez-le pour compléter la liste courte.'], 422);
        }
        $donnees = $request->validate([
            'candidature_id' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['note.max' => 'La note ne doit pas dépasser 2000 caractères.']);

        $candidature = Candidature::with(['offre', 'user.profile'])->find($donnees['candidature_id']);
        if (!$candidature || (int) $candidature->offre?->mandat_id !== $mandat->id || (int) $candidature->offre?->entreprise_id !== $entreprise->id) {
            return response()->json(['message' => 'Cette candidature n\'a pas été reçue sur une offre de ce mandat.'], 422);
        }
        if (in_array($candidature->status, ListeCourte::CANDIDATURES_CLOSES, true)) {
            return response()->json(['message' => 'Cette candidature est close : elle ne peut pas être présentée.'], 422);
        }

        $presentation = Presentation::where('mandat_id', $mandat->id)->where('candidature_id', $candidature->id)->first();
        if ($presentation && $presentation->statut === Presentation::ACCORD_REFUSE) {
            return response()->json(['message' => 'La personne a refusé d\'être présentée pour ce mandat.'], 422);
        }
        if ($presentation && $presentation->statut !== Presentation::RETIRE) {
            return response()->json(['message' => 'Cette candidature est déjà dans la liste courte.'], 422);
        }
        $valeurs = ['statut' => Presentation::EN_ATTENTE_ACCORD, 'note_cabinet' => $donnees['note'] ?? null,
            'accord_le' => null, 'decision_le' => null, 'avis_client' => null, 'cree_par' => Auth::id()];
        if ($presentation) {
            $presentation->forceFill($valeurs)->save();
        } else {
            $presentation = Presentation::forceCreate($valeurs + ['entreprise_id' => $entreprise->id, 'mandat_id' => $mandat->id, 'candidature_id' => $candidature->id]);
        }
        $presentation->setRelation('candidature', $candidature)->setRelation('mandat', $mandat)->setRelation('entreprise', $entreprise);
        Historique::noter($entreprise, 'presentation_ajoutee', ListeCourte::nom($candidature), ['mandat' => $mandat->reference()]);
        ListeCourte::demanderAccord($presentation);

        return response()->json([
            'message' => 'Ajoutée à la liste courte. La personne doit donner son accord avant que le client voie son profil.',
            'presentation' => ListeCourte::pourCabinet($presentation),
        ], 201);
    }

    public function retirer(int $id, int $presentationId)
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = Cabinet::refus($entreprise)) return response()->json(['message' => $refus, 'cabinet_requis' => true], 403);
        $presentation = Presentation::with(['mandat', 'candidature.offre', 'candidature.user.profile'])
            ->where('entreprise_id', $entreprise->id)->where('mandat_id', $id)->find($presentationId);
        if (!$presentation) return response()->json(['message' => 'Introuvable dans la liste courte.'], 404);
        if ($presentation->statut !== Presentation::RETIRE) {
            $presentation->forceFill(['statut' => Presentation::RETIRE])->save();
            Historique::noter($entreprise, 'presentation_retiree', $presentation->candidature ? ListeCourte::nom($presentation->candidature) : null,
                ['mandat' => $presentation->mandat->reference()]);
        }
        return response()->json(['message' => 'Retirée de la liste courte : le client ne la voit plus.', 'presentation' => ListeCourte::pourCabinet($presentation)]);
    }

    public function creerLien(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = Cabinet::refus($entreprise)) return response()->json(['message' => $refus, 'cabinet_requis' => true], 403);
        $mandat = Mandat::where('entreprise_id', $entreprise->id)->find($id);
        if (!$mandat) return response()->json(['message' => 'Mandat introuvable.'], 404);
        if (!in_array($mandat->statut, Mandat::EN_COURS, true)) {
            return response()->json(['message' => 'Ce mandat est clôturé : rouvrez-le pour envoyer un lien au client.'], 422);
        }
        $jeton = Str::random(48);
        $mandat->forceFill(['lien_client_hash' => hash('sha256', $jeton), 'lien_client_expire_le' => now()->addDays(ListeCourte::JOURS_LIEN)])->save();
        Historique::noter($entreprise, 'lien_client_cree', $mandat->reference(), ['expire_le' => $mandat->lien_client_expire_le->format('d/m/Y')]);

        return response()->json([
            'message' => 'Lien créé. Envoyez-le à votre client : il est valable ' . ListeCourte::JOURS_LIEN . ' jours. L\'ancien lien ne marche plus.',
            'url' => rtrim((string) config('app.front_url'), '/') . '/client/mandat/' . $jeton,
            'lien_client' => ['actif' => true, 'expire_le' => $mandat->lien_client_expire_le->toIso8601String()],
        ], 201);
    }

    public function desactiverLien(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        if ($refus = Cabinet::refus($entreprise)) return response()->json(['message' => $refus, 'cabinet_requis' => true], 403);
        $mandat = Mandat::where('entreprise_id', $entreprise->id)->find($id);
        if (!$mandat) return response()->json(['message' => 'Mandat introuvable.'], 404);
        if ($mandat->lien_client_hash !== null) {
            $mandat->forceFill(['lien_client_hash' => null, 'lien_client_expire_le' => null])->save();
            Historique::noter($entreprise, 'lien_client_desactive', $mandat->reference());
        }
        return response()->json(['message' => 'Lien désactivé : le client ne peut plus voir la liste courte.', 'lien_client' => ['actif' => false, 'expire_le' => null]]);
    }

    // ---- Personne candidate ----

    public function mesPresentations()
    {
        $liste = Presentation::with(['mandat.client', 'entreprise', 'candidature.offre'])
            ->whereHas('candidature', fn ($r) => $r->where('user_id', Auth::id()))
            ->where('statut', '!=', Presentation::RETIRE)
            ->orderByDesc('id')->limit(200)->get();

        return response()->json(['presentations' => $liste->map(fn (Presentation $p) => ListeCourte::pourCandidat($p))->values()]);
    }

    public function repondre(Request $request, int $id)
    {
        $donnees = $request->validate(['accord' => ['required', 'boolean']]);
        $presentation = Presentation::with(['mandat.client', 'mandat.entreprise.user', 'entreprise', 'candidature.offre', 'candidature.user.profile'])
            ->whereHas('candidature', fn ($r) => $r->where('user_id', Auth::id()))->find($id);
        if (!$presentation || $presentation->statut === Presentation::RETIRE) {
            return response()->json(['message' => 'Demande introuvable.'], 404);
        }
        $accord = (bool) $donnees['accord'];
        if ($accord && $presentation->statut !== Presentation::EN_ATTENTE_ACCORD && $presentation->statut !== Presentation::ACCORD_REFUSE) {
            return response()->json(['message' => 'Vous avez déjà donné votre accord.', 'presentation' => ListeCourte::pourCandidat($presentation)]);
        }
        if (!$accord && $presentation->statut === Presentation::ACCORD_REFUSE) {
            return response()->json(['message' => 'Vous avez déjà refusé.', 'presentation' => ListeCourte::pourCandidat($presentation)]);
        }
        $presentation->forceFill($accord
            ? ['statut' => Presentation::PRESENTE, 'accord_le' => now()]
            : ['statut' => Presentation::ACCORD_REFUSE, 'accord_le' => null, 'decision_le' => null, 'avis_client' => null])->save();

        $nom = ListeCourte::nom($presentation->candidature);
        $mandat = $presentation->mandat;
        Historique::noter($presentation->entreprise, 'presentation_accord', $nom,
            ['mandat' => $mandat->reference(), 'reponse' => $accord ? 'accord' : 'refus'], null, true);
        ListeCourte::prevenirCabinet($mandat,
            $accord ? "Accord reçu pour le mandat {$mandat->reference()}" : "Refus pour le mandat {$mandat->reference()}",
            $accord ? 'Une personne accepte d\'être présentée' : 'Une personne ne souhaite pas être présentée',
            [$accord ? "{$nom} accepte d'être présentée au client pour « {$mandat->poste} »." : "{$nom} ne souhaite pas être présentée pour « {$mandat->poste} ». Le client ne voit pas son profil."]);

        return response()->json([
            'message' => $accord ? 'Merci : le cabinet peut maintenant présenter votre candidature au client.' : 'C\'est noté : votre profil ne sera pas montré au client.',
            'presentation' => ListeCourte::pourCandidat($presentation),
        ]);
    }
}
