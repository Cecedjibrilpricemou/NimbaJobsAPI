<?php

namespace App\Http\Controllers;

use App\Models\Mandat;
use App\Models\Presentation;
use App\Services\Historique;
use App\Services\ListeCourte;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Lot C3 « Cabinets » : le client du cabinet voit la liste courte avec le lien reçu (sans compte)
 * et donne son avis. Il ne voit que les personnes qui ont donné leur accord, et jamais leurs contacts.
 */
class AvisClientController extends Controller
{
    public function show(string $jeton)
    {
        $mandat = $this->mandat($jeton);
        if (!$mandat) return $this->invalide();

        return response()->json([
            'cabinet' => $mandat->entreprise->nom_entreprise,
            'client' => $mandat->client?->nom,
            'mandat' => ['reference' => $mandat->reference(), 'poste' => $mandat->poste, 'nombre_postes' => $mandat->nombre_postes,
                'lieu' => $mandat->lieu, 'type_contrat' => $mandat->type_contrat, 'date_limite' => $mandat->date_limite?->toDateString()],
            'expire_le' => $mandat->lien_client_expire_le->toIso8601String(),
            'presentations' => $this->visibles($mandat)->map(fn (Presentation $p) => ListeCourte::pourClient($p))->values(),
        ]);
    }

    public function cv(string $jeton, int $id)
    {
        $mandat = $this->mandat($jeton);
        if (!$mandat) return $this->invalide();
        $p = $this->visibles($mandat)->firstWhere('id', $id);
        $c = $p?->candidature;
        if (!$p || !ListeCourte::pourClient($p)['a_cv'] || !Storage::disk('local')->exists($c->cv)) {
            return response()->json(['message' => 'CV indisponible.'], 404);
        }
        return Storage::disk('local')->download($c->cv, 'CV-' . $mandat->reference() . "-{$p->id}.pdf");
    }

    public function avis(Request $request, string $jeton, int $id)
    {
        $mandat = $this->mandat($jeton);
        if (!$mandat) return $this->invalide();
        $donnees = $request->validate([
            'decision' => ['required', Rule::in([Presentation::RETENU, Presentation::ECARTE])],
            'avis' => ['nullable', 'string', 'max:2000'],
        ], ['decision.required' => 'Choisissez : rencontrer ou écarter.', 'decision.in' => 'Choisissez : rencontrer ou écarter.',
            'avis.max' => 'Le commentaire ne doit pas dépasser 2000 caractères.']);
        $p = $this->visibles($mandat)->firstWhere('id', $id);
        if (!$p) return response()->json(['message' => 'Personne introuvable dans la liste courte.'], 404);

        $p->forceFill(['statut' => $donnees['decision'], 'avis_client' => $donnees['avis'] ?? null, 'decision_le' => now()])->save();
        $nom = ListeCourte::nom($p->candidature);
        Historique::noter($mandat->entreprise, 'presentation_avis_client', $nom,
            ['mandat' => $mandat->reference(), 'decision' => $donnees['decision'] === Presentation::RETENU ? 'à rencontrer' : 'écartée'], null, true);
        if (Cache::add("mandat-avis-email:{$mandat->id}", 1, now()->addHour())) {
            ListeCourte::prevenirCabinet($mandat, "Avis du client sur le mandat {$mandat->reference()}", 'Votre client a donné son avis',
                [($mandat->client?->nom ?? 'Votre client') . " a donné son avis sur la liste courte « {$mandat->poste} ».",
                 'Les avis donnés dans l\'heure qui suit sont aussi dans la fiche du mandat.']);
        }

        return response()->json(['message' => 'Avis enregistré. Le cabinet est prévenu.', 'presentation' => ListeCourte::pourClient($p)]);
    }

    private function mandat(string $jeton): ?Mandat
    {
        $mandat = Mandat::with(['client', 'entreprise.user'])->where('lien_client_hash', hash('sha256', $jeton))->first();
        if (!$mandat || !$mandat->lienClientActif() || !$mandat->entreprise || !$mandat->entreprise->cabinet
            || $mandat->entreprise->statut !== 'valider') {
            return null;
        }
        return $mandat;
    }

    private function visibles(Mandat $mandat)
    {
        return Presentation::with(['candidature.offre', 'candidature.user.profile'])->where('mandat_id', $mandat->id)
            ->whereIn('statut', Presentation::VISIBLES_CLIENT)->orderBy('id')->get()
            ->filter(fn (Presentation $p) => $p->candidature !== null)->values();
    }

    private function invalide()
    {
        return response()->json(['message' => 'Ce lien n\'est plus valable. Demandez un nouveau lien au cabinet.'], 404);
    }
}
