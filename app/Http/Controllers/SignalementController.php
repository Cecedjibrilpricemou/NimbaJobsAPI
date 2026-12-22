<?php

namespace App\Http\Controllers;

use App\Models\Offre;
use App\Models\Signalement;
use App\Services\Moderation;
use App\Support\DetectionArnaque;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lot Confiance : signaler une offre (toute personne connectée), et page
 * admin « Signalements » (offres à vérifier, décisions, liste des signaux).
 */
class SignalementController extends Controller
{
    /** POST /offres/{id}/signaler */
    public function signaler(Request $request, string $id)
    {
        $user = $request->user();
        $offre = Offre::with('entreprise')->find($id);

        if (!$offre || !$offre->estVisible()) {
            return response()->json(['message' => "Cette offre n'existe pas ou n'est plus disponible."], 404);
        }
        if ($user->role === 'admin') {
            return response()->json(['message' => "L'administrateur décide directement depuis la page Signalements."], 403);
        }
        if (($offre->entreprise_id && (int) $offre->entreprise_id === (int) $user->entreprise?->id)
            || ($offre->user_id && (int) $offre->user_id === (int) $user->id)) {
            return response()->json(['message' => 'Vous ne pouvez pas signaler votre propre offre.'], 403);
        }

        $donnees = $request->validate([
            'motif' => ['required', Rule::in(Signalement::MOTIFS)],
            'precision' => 'required_if:motif,autre|nullable|string|max:1000',
        ], [
            'motif.required' => 'Choisissez la raison du signalement.',
            'motif.in' => 'Raison du signalement non valide.',
            'precision.required_if' => 'Précisez la raison du signalement.',
            'precision.max' => 'La précision ne doit pas dépasser 1000 caractères.',
        ]);

        if ($offre->signalements()->where('user_id', $user->id)->exists()) {
            return response()->json(['message' => 'Vous avez déjà signalé cette offre. Merci, notre équipe va la vérifier.'], 409);
        }

        try {
            Moderation::signaler($offre, $user, $donnees['motif'], $donnees['precision'] ?? null);
        } catch (UniqueConstraintViolationException) {
            // Deux envois quasi simultanés : l'index unique a bloqué le doublon
            return response()->json(['message' => 'Vous avez déjà signalé cette offre. Merci, notre équipe va la vérifier.'], 409);
        }

        return response()->json(['message' => 'Merci, votre signalement a été envoyé. Notre équipe va vérifier cette offre.'], 201);
    }

    /**
     * GET /admin/signalements?vue=a_traiter|traitees
     * À traiter : offres en vérification, et offres en ligne qui ont des signalements en attente.
     * Traitées : les 50 dernières décisions.
     */
    public function index(Request $request)
    {
        $traitees = $request->query('vue') === 'traitees';

        $requete = Offre::with([
            'entreprise:id,nom_entreprise,statut,user_id',
            // Lot A3.2 : petit boulot d'un particulier
            'auteur:id,email,bloque_le', 'auteur.profile:id,user_id,prenom,nom,ville',
            'signalements' => fn ($q) => $q->with('auteur:id,email')->latest(),
        ]);

        $offres = $traitees
            ? $requete->whereNotNull('moderation_decide_le')->orderByDesc('moderation_decide_le')->limit(50)->get()
            : $requete->where(fn ($q) => $q
                    ->where('moderation', Offre::MODERATION_EN_VERIFICATION)
                    ->orWhere(fn ($p) => $p->where('moderation', Offre::MODERATION_PUBLIEE)
                        ->whereHas('signalements', fn ($s) => $s->where('statut', Signalement::STATUT_EN_ATTENTE))))
                ->latest('updated_at')->get();

        // Historique de chaque entreprise : offres déjà retirées et signalements reçus
        $entreprises = $offres->pluck('entreprise_id')->filter()->unique()->values();
        $retirees = Offre::whereIn('entreprise_id', $entreprises)->where('moderation', Offre::MODERATION_RETIREE)
            ->selectRaw('entreprise_id, count(*) as total')->groupBy('entreprise_id')->pluck('total', 'entreprise_id');
        $signalees = Signalement::join('offres', 'offres.id', '=', 'signalements.offre_id')
            ->whereIn('offres.entreprise_id', $entreprises)
            ->selectRaw('offres.entreprise_id, count(*) as total')->groupBy('offres.entreprise_id')->pluck('total', 'entreprise_id');

        return response()->json([
            'offres' => $offres->map(fn (Offre $o) => [
                'id' => $o->id,
                'titre' => $o->titre,
                'type' => $o->type,
                'description' => $o->description,
                'recruteur' => $o->nomRecruteur(),
                'entreprise' => $o->entreprise ? [
                    'id' => $o->entreprise->id,
                    'user_id' => $o->entreprise->user_id,
                    'statut' => $o->entreprise->statut,
                    'offres_retirees' => (int) ($retirees[$o->entreprise_id] ?? 0),
                    'signalements_recus' => (int) ($signalees[$o->entreprise_id] ?? 0),
                ] : null,
                'particulier' => $o->user_id && $o->auteur ? [
                    'id' => $o->auteur->id,
                    'nom' => trim(($o->auteur->profile?->prenom ?? '') . ' ' . ($o->auteur->profile?->nom ?? '')) ?: null,
                    'email' => $o->auteur->email,
                    'bloque' => $o->auteur->bloque_le !== null,
                    'premiere_mission' => !Offre::where('user_id', $o->user_id)->where('id', '!=', $o->id)
                        ->where('moderation', Offre::MODERATION_PUBLIEE)->exists(),
                ] : null,
                'moderation' => $o->moderation,
                'moderation_motif' => $o->moderation_motif,
                'moderation_decision' => $o->moderation_decision,
                'moderation_decide_le' => $o->moderation_decide_le,
                'created_at' => $o->created_at,
                'signalements' => $o->signalements->map(fn (Signalement $s) => [
                    'id' => $s->id,
                    'motif' => $s->motif,
                    'libelle' => Signalement::LIBELLES_MOTIFS[$s->motif] ?? $s->motif,
                    'precision' => $s->precision,
                    'statut' => $s->statut,
                    'auteur' => $s->auteur?->email,
                    'created_at' => $s->created_at,
                ])->values(),
            ])->values(),
        ]);
    }

    /** POST /admin/signalements/{id}/decision  { decision: retablir|retirer|suspendre, motif? } */
    public function decider(Request $request, string $id)
    {
        $offre = Offre::with(['entreprise.user', 'auteur.profile'])->find($id);
        if (!$offre) {
            return response()->json(['message' => "L'offre n'existe pas."], 404);
        }

        $donnees = $request->validate([
            'decision' => ['required', Rule::in(Moderation::DECISIONS)],
            'motif' => 'required_if:decision,suspendre|nullable|string|max:1000',
        ], [
            'decision.required' => 'Choisissez une décision.',
            'decision.in' => 'Décision non valide.',
            'motif.required_if' => "Indiquez le motif de la suspension : il est envoyé à l'entreprise.",
        ]);

        if ($donnees['decision'] === 'suspendre' && !$offre->entreprise && !$offre->user_id) {
            return response()->json(['message' => "Cette offre a été publiée par l'admin pour un organisme : il n'y a pas d'entreprise à suspendre."], 422);
        }

        Moderation::decider($offre, $donnees['decision'], $donnees['motif'] ?? null, $request->user());

        $messages = [
            'retablir' => "L'offre est de nouveau en ligne.",
            'retirer' => "L'offre est retirée.",
            'suspendre' => $offre->entreprise
                ? "L'offre est retirée et l'entreprise bloquée (vous pourrez la débloquer)."
                : "Le petit boulot est retiré et le compte de la personne bloqué (vous pourrez le débloquer).",
        ];

        return response()->json(['message' => $messages[$donnees['decision']]]);
    }

    /** GET /admin/signaux-arnaque */
    public function signaux()
    {
        return response()->json(['signaux' => DetectionArnaque::signaux(), 'defauts' => DetectionArnaque::DEFAUTS]);
    }

    /** PUT /admin/signaux-arnaque  { signaux: string[] } */
    public function enregistrerSignaux(Request $request)
    {
        $donnees = $request->validate([
            'signaux' => 'present|array|max:200',
            'signaux.*' => 'required|string|min:3|max:80',
        ], [
            'signaux.*.min' => 'Chaque signal doit contenir au moins 3 caractères.',
            'signaux.*.max' => 'Chaque signal doit contenir au plus 80 caractères.',
            'signaux.max' => '200 signaux au maximum.',
        ]);

        DetectionArnaque::enregistrer($donnees['signaux']);

        return response()->json(['message' => 'Liste des signaux enregistrée.', 'signaux' => DetectionArnaque::signaux()]);
    }
}
