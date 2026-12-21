<?php

namespace App\Http\Controllers;

use App\Models\Candidature;
use App\Models\Profile;
use App\Models\Offre;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Gestion des candidatures.
 *
 * Règles métier (lot 2) :
 *  - un étudiant postule une seule fois par offre, et pas à une offre expirée ;
 *  - le CV est un fichier PDF (2 Mo max) stocké hors du dossier public ;
 *  - l'étudiant ne peut modifier / retirer sa candidature que tant qu'elle
 *    est "en_attente" ;
 *  - seuls l'entreprise de l'offre et l'admin changent le statut.
 */
class CandidatureController extends Controller
{
    /** Disque de stockage des CV : storage/app/private (non accessible par URL). */
    private const DISQUE_CV = 'local';

    /**
     * Vérifie si l'utilisateur connecté a le droit d'agir sur la candidature.
     *   - admin      : toujours
     *   - étudiant   : uniquement SA candidature
     *   - entreprise : uniquement les candidatures à SES offres
     */
    private function peutGerer($user, Candidature $candidature): bool
    {
        return match ($user->role) {
            'admin'      => true,
            'etudiant'   => (int) $candidature->user_id === (int) $user->id,
            'entreprise' => $user->entreprise !== null
                            && (int) $candidature->offre?->entreprise_id === (int) $user->entreprise->id,
            default      => false,
        };
    }

    /**
     * Règle de validation du CV : fichier PDF de 2 Mo maximum, envoyé en
     * multipart/form-data.
     * Lot 3 : la tolérance temporaire du lot 2 (CV en simple texte) est
     * retirée, le formulaire Angular envoie désormais un vrai fichier.
     */
    private function regleCv(bool $obligatoire): array
    {
        return [$obligatoire ? 'required' : 'sometimes', 'file', 'mimes:pdf', 'max:2048'];
    }

    /** Enregistre le PDF reçu (nom aléatoire généré par Laravel) et renvoie son chemin. */
    private function enregistrerCv(Request $request): string
    {
        return $request->file('cv')->store('cvs', self::DISQUE_CV);
    }

    /** Supprime l'ancien PDF d'une candidature, s'il y en a un. */
    private function supprimerFichierCv(Candidature $candidature): void
    {
        if ($candidature->cv_est_fichier) {
            Storage::disk(self::DISQUE_CV)->delete($candidature->cv);
        }
    }

    /**
     * Liste des candidatures selon le rôle :
     *   étudiant = les siennes, entreprise = celles de ses offres, admin = toutes.
     */
    public function index()
    {
        $user = Auth::user();

        if ($user->role === 'etudiant') {
            return response()->json(
                Candidature::with('offre.entreprise:id,nom_entreprise')
                    ->where('user_id', $user->id)
                    ->latest()
                    ->get()
            );
        }

        if ($user->role === 'entreprise') {
            if (!$user->entreprise) {
                return response()->json(['message' => 'Aucune entreprise liée à ce compte.'], 403);
            }

            // On joint le profil du candidat (nom, filière...) pour que
            // l'entreprise sache QUI a postulé, pas seulement un email.
            $candidatures = Candidature::with(['user:id,email', 'user.profile', 'offre:id,titre,entreprise_id'])
                ->whereHas('offre', fn ($q) => $q->where('entreprise_id', $user->entreprise->id))
                ->latest()
                ->get();
            Profile::masquerPourRecruteur($candidatures); // ni genre ni âge pour le recruteur
            return response()->json($candidatures);
        }

        // Admin
        return response()->json(
            Candidature::with(['user:id,email', 'user.profile', 'offre.entreprise:id,nom_entreprise'])
                ->latest()
                ->get()
        );
    }

    /**
     * Un étudiant postule à une offre.
     * Requête multipart/form-data : offre_id, lettre_motivation, cv (PDF).
     */
    public function postuler(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'offre_id'          => 'required|integer|exists:offres,id',
            'lettre_motivation' => 'required|string|min:20|max:5000',
            // Priorité 2 : le CV est facultatif si le profil en contient déjà un
            'cv'                => $this->regleCv(false),
        ], [
            'offre_id.exists'       => "Cette offre n'existe pas.",
            'lettre_motivation.min' => 'La lettre de motivation doit contenir au moins 20 caractères.',
            'cv.required'           => 'Ajoutez votre CV au format PDF.',
            'cv.file'               => 'Le CV doit être un fichier PDF.',
            'cv.mimes'              => 'Le CV doit être un fichier PDF.',
            'cv.max'                => 'Le CV ne doit pas dépasser 2 Mo.',
        ]);

        $offre = Offre::with('entreprise')->find($validated['offre_id']);

        // Lot Confiance : pas de candidature sur une offre cachée (en vérification,
        // retirée, ou entreprise non validée)
        if (!$offre->estVisible()) {
            return response()->json(['message' => "Cette offre n'existe pas ou n'est plus disponible."], 404);
        }

        // Nouvelle règle : impossible de postuler à une offre expirée
        if ($offre->estExpiree()) {
            return response()->json(['message' => 'Cette offre est expirée, les candidatures sont closes.'], 422);
        }

        // Lot 2 : offre à lien externe (ou d'un organisme sans compte) -> on postule sur son site
        if ($offre->lien_candidature || !$offre->entreprise_id) {
            return response()->json(['message' => "Pour cette offre, la candidature se fait sur le site de l'organisme."], 422);
        }

        if (Candidature::where('user_id', $user->id)->where('offre_id', $offre->id)->exists()) {
            return response()->json(['message' => 'Vous avez déjà postulé à cette offre.'], 409);
        }

        // CV : fichier envoyé, sinon copie du CV enregistré dans le profil.
        // (On COPIE : si le candidat change son CV de profil plus tard,
        //  l'entreprise garde celui reçu avec la candidature.)
        if ($request->hasFile('cv')) {
            $cv = $this->enregistrerCv($request);
        } elseif ($user->profile?->cv && Storage::disk(self::DISQUE_CV)->exists($user->profile->cv)) {
            $cv = 'cvs/' . Str::random(40) . '.pdf';
            Storage::disk(self::DISQUE_CV)->copy($user->profile->cv, $cv);
        } else {
            return response()->json(['message' => 'Ajoutez votre CV (PDF) ou enregistrez-en un dans votre profil.'], 422);
        }

        try {
            $candidature = Candidature::create([
                'user_id'           => $user->id,
                'offre_id'          => $offre->id,
                'lettre_motivation' => $validated['lettre_motivation'],
                'cv'                => $cv,
                // Correction : l'ancien code écrivait "statut" (colonne inexistante)
                'status'            => Candidature::STATUS_EN_ATTENTE,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Deux envois quasi simultanés : l'index unique en base a bloqué le doublon
            Storage::disk(self::DISQUE_CV)->delete($cv);
            return response()->json(['message' => 'Vous avez déjà postulé à cette offre.'], 409);
        }

        // Lot Confiance : email de confirmation, avec la règle d'or
        \App\Services\Moderation::confirmerCandidature($user, $offre);

        return response()->json([
            'message'     => 'Candidature soumise avec succès.',
            'candidature' => $candidature,
        ], 201);
    }

    /**
     * Les candidatures de l'étudiant connecté, avec l'offre et l'entreprise.
     * (Avant : renvoyait un tableau mal formé ['mes candidatures', [...]].)
     */
    public function show()
    {
        // Point 5 : stage_id permet d'ouvrir le dossier de stage depuis la candidature acceptée
        $candidatures = Candidature::with(['offre.entreprise:id,nom_entreprise', 'stage:id,candidature_id,statut'])
            ->where('user_id', Auth::id())
            ->latest()
            ->get();

        return response()->json(['candidatures' => $candidatures]);
    }

    /**
     * Modification d'une candidature.
     *  - Étudiant : sa lettre et/ou son CV, tant que la candidature est en attente.
     *  - Entreprise / admin : uniquement le statut.
     * (Avant : l'entreprise devait renvoyer lettre + CV pour changer le statut,
     *  et le statut était validé sous le nom "statut" puis ignoré.)
     */
    public function update(Request $request, $id)
    {
        $user = Auth::user();
        $candidature = Candidature::with('offre')->find($id);

        if (!$candidature) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }
        if (!$this->peutGerer($user, $candidature)) {
            return response()->json(['message' => 'Non autorisé à modifier cette candidature.'], 403);
        }

        if ($user->role === 'etudiant') {
            if ($candidature->status !== Candidature::STATUS_EN_ATTENTE) {
                return response()->json(['message' => 'Cette candidature a déjà été traitée, elle ne peut plus être modifiée.'], 422);
            }

            $validated = $request->validate([
                'lettre_motivation' => 'sometimes|string|min:20|max:5000',
                'cv'                => $this->regleCv(false),
            ]);

            if ($request->hasFile('cv')) {
                $this->supprimerFichierCv($candidature); // on remplace l'ancien PDF
                $validated['cv'] = $this->enregistrerCv($request);
            }

            $candidature->update($validated);
        } else {
            // Entreprise / admin : même logique que la route dédiée au statut
            return $this->changerStatut($request, $id);
        }

        return response()->json(['message' => 'Modification effectuée avec succès.', 'candidature' => $candidature], 200);
    }

    /**
     * Suppression : l'étudiant retire sa candidature (si encore en attente) ;
     * l'admin peut tout supprimer. Le PDF est supprimé avec la candidature.
     */
    public function destroy($id)
    {
        $user = Auth::user();
        $candidature = Candidature::with('offre')->find($id);

        if (!$candidature) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }
        if (!$this->peutGerer($user, $candidature)) {
            return response()->json(['message' => 'Non autorisé à supprimer cette candidature.'], 403);
        }
        // Retrait possible tant qu'elle est reçue ou simplement consultée
        if ($user->role === 'etudiant'
            && !in_array($candidature->status, [Candidature::STATUS_EN_ATTENTE, Candidature::STATUS_VUE], true)) {
            return response()->json(['message' => 'Une candidature en entretien ou déjà traitée ne peut plus être retirée.'], 422);
        }

        $this->supprimerFichierCv($candidature);
        $candidature->delete();

        return response()->json(['message' => 'La candidature a été supprimée avec succès.'], 200);
    }

    /** Accepter (ancienne route, conservée) : message facultatif au candidat. */
    public function accepterCandidature(Request $request, $id)
    {
        $request->merge(['status' => Candidature::STATUS_ACCEPTEE]);
        return $this->changerStatut($request, $id);
    }

    /** Refuser (ancienne route, conservée) : motif facultatif au candidat. */
    public function refuserCandidature(Request $request, $id)
    {
        $request->merge(['status' => Candidature::STATUS_REFUSEE]);
        return $this->changerStatut($request, $id);
    }

    /**
     * Priorité 2 — fait avancer une candidature dans son suivi
     * (entreprise de l'offre ou admin) :
     *
     *   en_attente (reçue) -> vue -> entretien -> acceptee | refusee
     *
     * - "vue"       : posé automatiquement quand l'entreprise ouvre la candidature ;
     * - "entretien" : date (future) et lieu obligatoires ;
     * - "message"   : texte visible par le candidat (consignes, motif de refus...).
     * Une décision (acceptée / refusée) peut être corrigée, mais on ne
     * revient jamais à "reçue".
     */
    public function changerStatut(Request $request, $id)
    {
        $candidature = Candidature::with('offre')->find($id);

        if (!$candidature) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }

        $user = Auth::user();
        if ($user->role === 'etudiant' || !$this->peutGerer($user, $candidature)) {
            return response()->json(['message' => 'Non autorisé.'], 403);
        }

        $validated = $request->validate([
            'status'         => ['required', Rule::in([
                Candidature::STATUS_VUE, Candidature::STATUS_ENTRETIEN,
                Candidature::STATUS_ACCEPTEE, Candidature::STATUS_REFUSEE,
            ])],
            'message'        => 'nullable|string|max:2000',
            'date_entretien' => 'required_if:status,entretien|nullable|date|after:now',
            'lieu_entretien' => 'required_if:status,entretien|nullable|string|max:255',
        ], [
            'date_entretien.required_if' => "Indiquez la date et l'heure de l'entretien.",
            'date_entretien.after'       => "La date de l'entretien doit être dans le futur.",
            'lieu_entretien.required_if' => "Indiquez le lieu de l'entretien (adresse, lien visio ou téléphone).",
        ]);

        $nouveau = $validated['status'];

        // "vue" ne fait que marquer la lecture : sans effet si la candidature a déjà avancé
        if ($nouveau === Candidature::STATUS_VUE) {
            if ($candidature->status === Candidature::STATUS_EN_ATTENTE) {
                $candidature->update(['status' => Candidature::STATUS_VUE, 'vue_le' => now()]);
            }
            return response()->json(['message' => 'Candidature consultée.', 'candidature' => $candidature]);
        }

        $donnees = ['status' => $nouveau, 'vue_le' => $candidature->vue_le ?? now()];
        if (array_key_exists('message', $validated)) {
            $donnees['message_entreprise'] = $validated['message'];
        }
        if ($nouveau === Candidature::STATUS_ENTRETIEN) {
            $donnees['date_entretien'] = $validated['date_entretien'];
            $donnees['lieu_entretien'] = $validated['lieu_entretien'];
        }

        $candidature->update($donnees);

        // Points 5 et 5 bis : l'acceptation ouvre le dossier (stage, embauche ou mission)
        $stage = null;
        if ($nouveau === Candidature::STATUS_ACCEPTEE) {
            $stage = \App\Services\DossierStage::ouvrir($candidature);
        } elseif ($nouveau === Candidature::STATUS_REFUSEE) {
            \App\Services\DossierStage::annulerSiRefus($candidature);
        }

        $messages = [
            Candidature::STATUS_ENTRETIEN => 'Entretien programmé.',
            Candidature::STATUS_ACCEPTEE  => 'Candidature acceptée.',
            Candidature::STATUS_REFUSEE   => 'Candidature refusée.',
        ];

        return response()->json([
            'message' => $messages[$nouveau] . ($stage ? " Le {$stage->libelle('dossier')} est ouvert : complétez la {$stage->libelle('document')}." : ''),
            'candidature' => $candidature->fresh(),
            'stage_id' => $stage?->id,
        ], 200);
    }

    /**
     * Télécharger le CV PDF d'une candidature.
     * Même règle d'accès que le reste : l'étudiant auteur, l'entreprise de
     * l'offre, l'admin. Le fichier n'est jamais servi par une URL publique.
     */
    public function telechargerCv($id)
    {
        $candidature = Candidature::with('offre')->find($id);

        if (!$candidature) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }
        if (!$this->peutGerer(Auth::user(), $candidature)) {
            return response()->json(['message' => 'Accès refusé à ce CV.'], 403);
        }
        if (!$candidature->cv_est_fichier || !Storage::disk(self::DISQUE_CV)->exists($candidature->cv)) {
            return response()->json(['message' => "Aucun fichier CV pour cette candidature."], 404);
        }

        // Priorité 2 : ouvrir le CV côté entreprise = candidature "vue"
        // (le candidat sait ainsi que son dossier a été consulté)
        if (Auth::user()->role !== 'etudiant' && $candidature->status === Candidature::STATUS_EN_ATTENTE) {
            $candidature->update(['status' => Candidature::STATUS_VUE, 'vue_le' => now()]);
        }

        return Storage::disk(self::DISQUE_CV)->download($candidature->cv, "CV-candidature-{$candidature->id}.pdf");
    }
}
