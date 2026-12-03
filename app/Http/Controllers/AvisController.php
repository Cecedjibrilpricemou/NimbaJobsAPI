<?php

namespace App\Http\Controllers;

use App\Models\AvisEntreprise;
use App\Models\Entreprise;
use App\Models\Stage;
use App\Services\DossierStage;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Point 15 — avis sur les entreprises.
 *  - le candidat note l'entreprise une fois son dossier terminé (un avis par dossier) ;
 *  - l'admin publie ou refuse (rien n'est visible avant) ;
 *  - l'entreprise répond une fois, publiquement ;
 *  - la page publique de l'entreprise affiche la moyenne et les avis publiés.
 */
class AvisController extends Controller
{
    /** Dépôt (ou correction tant qu'il n'est pas publié) de l'avis du candidat */
    public function deposer(Request $request, Stage $stage)
    {
        $user = $request->user();
        if ($user->role !== 'etudiant' || $stage->etudiant_id !== $user->id) {
            return response()->json(['message' => 'Dossier introuvable.'], 404);
        }
        if ($stage->statut !== Stage::EVALUE) {
            return response()->json(['message' => "Vous pourrez donner votre avis une fois le {$stage->libelle('periode')} terminé."], 422);
        }

        $avis = AvisEntreprise::where('stage_id', $stage->id)->first();
        if ($avis?->statut === AvisEntreprise::PUBLIE) {
            return response()->json(['message' => 'Votre avis est déjà publié : il ne peut plus être modifié.'], 422);
        }

        $regles = [
            'note' => 'required|integer|between:1,5',
            'commentaire' => 'required|string|min:20|max:2000',
        ];
        foreach (array_keys(AvisEntreprise::CRITERES) as $c) $regles["criteres.$c"] = 'required|integer|between:1,5';
        $donnees = $request->validate($regles, [
            'note.required' => 'Donnez une note globale.',
            'criteres.*.required' => 'Notez chaque critère.',
            'commentaire.required' => 'Décrivez votre expérience.',
            'commentaire.min' => 'Votre commentaire doit faire au moins 20 caractères.',
        ]);

        $criteres = [];
        foreach (array_keys(AvisEntreprise::CRITERES) as $c) $criteres[$c] = (int) $donnees['criteres'][$c];

        $avis = AvisEntreprise::updateOrCreate(['stage_id' => $stage->id], [
            'entreprise_id' => $stage->entreprise_id,
            'etudiant_id' => $user->id,
            'note' => (int) $donnees['note'],
            'criteres' => $criteres,
            'commentaire' => trim(strip_tags($donnees['commentaire'])),
            'statut' => AvisEntreprise::EN_ATTENTE,
            'motif_refus' => null,
            'modere_le' => null,
        ]);

        return response()->json([
            'message' => 'Merci ! Votre avis sera publié après vérification par notre équipe.',
            'avis' => self::pourAuteur($avis),
        ], 201);
    }

    /** Réponse publique de l'entreprise (une seule fois, sur un avis publié) */
    public function repondre(Request $request, AvisEntreprise $avis)
    {
        $entreprise = $request->user()->entreprise;
        if ($request->user()->role !== 'entreprise' || !$entreprise || $avis->entreprise_id !== $entreprise->id
            || $avis->statut !== AvisEntreprise::PUBLIE) {
            return response()->json(['message' => 'Avis introuvable.'], 404);
        }
        if ($avis->reponse) {
            return response()->json(['message' => 'Vous avez déjà répondu à cet avis.'], 422);
        }

        $donnees = $request->validate(['reponse' => 'required|string|min:5|max:1000'], [
            'reponse.required' => 'Écrivez votre réponse.',
        ]);
        $avis->update(['reponse' => trim(strip_tags($donnees['reponse'])), 'repondu_le' => now()]);

        return response()->json(['message' => 'Réponse publiée.', 'avis' => $avis->fresh('stage.offre')->publique()]);
    }

    /** Admin : avis à modérer (par défaut) ou filtrés par statut */
    public function index(Request $request)
    {
        $statut = $request->validate([
            'statut' => ['nullable', Rule::in([AvisEntreprise::EN_ATTENTE, AvisEntreprise::PUBLIE, AvisEntreprise::REFUSE])],
        ])['statut'] ?? AvisEntreprise::EN_ATTENTE;

        $avis = AvisEntreprise::with(['entreprise:id,nom_entreprise', 'stage.offre:id,titre', 'etudiant.profile'])
            ->where('statut', $statut)->latest()->limit(200)->get();

        return response()->json([
            'avis' => $avis->map(fn (AvisEntreprise $a) => [
                ...$a->publique(),
                'statut' => $a->statut,
                'motif_refus' => $a->motif_refus,
                'cree_le' => $a->created_at?->toIso8601String(),
                'entreprise' => ['id' => $a->entreprise?->id, 'nom' => $a->entreprise?->nom_entreprise],
                // L'admin voit qui a écrit (vérification) ; jamais affiché publiquement
                'ecrit_par' => trim(($a->etudiant?->profile?->prenom ?? '') . ' ' . ($a->etudiant?->profile?->nom ?? '')) ?: null,
            ])->values(),
            'en_attente' => AvisEntreprise::where('statut', AvisEntreprise::EN_ATTENTE)->count(),
            'criteres' => AvisEntreprise::CRITERES,
        ]);
    }

    /** Admin : publier ou refuser un avis */
    public function moderer(Request $request, AvisEntreprise $avis)
    {
        $donnees = $request->validate([
            'decision' => ['required', Rule::in(['publier', 'refuser'])],
            'motif' => 'required_if:decision,refuser|nullable|string|max:500',
        ], ['motif.required_if' => 'Indiquez le motif du refus : il est transmis à l’auteur.']);

        $publier = $donnees['decision'] === 'publier';
        $avis->update([
            'statut' => $publier ? AvisEntreprise::PUBLIE : AvisEntreprise::REFUSE,
            'motif_refus' => $publier ? null : $donnees['motif'],
            'modere_le' => now(),
        ]);

        $stage = $avis->stage()->with('offre', 'entreprise.user', 'etudiant.profile')->first();
        if ($stage) {
            if ($publier) {
                DossierStage::versEntreprise($stage, 'Un nouvel avis sur votre entreprise', 'Un avis a été publié sur votre page',
                    ["Un avis ({$avis->note}/5) a été publié sur la page publique de {$stage->entreprise?->nom_entreprise}.",
                     'Vous pouvez y répondre une fois, publiquement, depuis le dossier concerné.'], 'Voir et répondre');
            } else {
                DossierStage::versEtudiant($stage, 'Votre avis n’a pas été publié', 'Votre avis doit être modifié',
                    ['Notre équipe n’a pas pu publier votre avis, pour la raison suivante :', $donnees['motif'],
                     'Vous pouvez le corriger depuis votre dossier.'], 'Modifier mon avis');
            }
        }

        return response()->json(['message' => $publier ? 'Avis publié.' : 'Avis refusé.']);
    }

    // ------------------------------------------------------------------

    /** Résumé public d'une entreprise : moyenne, moyennes par critère, avis publiés */
    public static function synthese(Entreprise $entreprise): array
    {
        $avis = AvisEntreprise::with('stage.offre:id,titre')
            ->where('entreprise_id', $entreprise->id)->where('statut', AvisEntreprise::PUBLIE)
            ->latest('modere_le')->limit(50)->get();

        $moyennes = [];
        foreach (array_keys(AvisEntreprise::CRITERES) as $c) {
            $valeurs = $avis->map(fn ($a) => $a->criteres[$c] ?? null)->filter();
            $moyennes[$c] = $valeurs->isEmpty() ? null : round($valeurs->avg(), 1);
        }

        return [
            'nombre' => AvisEntreprise::where('entreprise_id', $entreprise->id)->where('statut', AvisEntreprise::PUBLIE)->count(),
            'moyenne' => $avis->isEmpty() ? null : round($avis->avg('note'), 1),
            'criteres' => AvisEntreprise::CRITERES,
            'moyennes' => $moyennes,
            'liste' => $avis->map->publique()->values(),
        ];
    }

    /** L'avis tel que son auteur le voit dans son dossier */
    public static function pourAuteur(?AvisEntreprise $avis): ?array
    {
        if (!$avis) return null;
        return $avis->only(['id', 'note', 'criteres', 'commentaire', 'statut', 'motif_refus', 'reponse']) + [
            'cree_le' => $avis->created_at?->toIso8601String(),
            'modere_le' => $avis->modere_le?->toIso8601String(),
        ];
    }
}
