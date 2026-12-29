<?php

namespace App\Http\Controllers;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Profile;
use App\Models\Offre;
use App\Models\Stage;
use App\Support\ParametresSite;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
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
    /** Lot 6.1 : CV anonyme, fichiers cachés à l'entreprise tant qu'aucun entretien n'est programmé */
    private function refusAnonyme(Candidature $candidature)
    {
        if (Auth::user()->role === 'entreprise' && \App\Services\Anonymat::estAnonyme($candidature)) {
            return response()->json(['message' => 'CV anonyme : le CV et la lettre seront visibles quand un entretien sera programmé.'], 403);
        }
        return null;
    }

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
        return \App\Support\Fichiers::enregistrer($request->file('cv'), 'cvs', self::DISQUE_CV);
    }

    /** Supprime l'ancien PDF d'une candidature, s'il y en a un. */
    private function supprimerFichierCv(Candidature $candidature): void
    {
        if ($candidature->cv_est_fichier) {
            Storage::disk(self::DISQUE_CV)->delete($candidature->cv);
        }
    }

    /** Lettre de motivation jointe : PDF de 2 Mo maximum, comme le CV. */
    private const REGLE_LETTRE = ['nullable', 'file', 'mimes:pdf', 'max:2048'];
    private const MESSAGES_LETTRE = [
        'lettre.file'  => 'La lettre de motivation doit être un fichier PDF.',
        'lettre.mimes' => 'La lettre de motivation doit être un fichier PDF.',
        'lettre.max'   => 'La lettre de motivation ne doit pas dépasser 2 Mo.',
    ];

    /** Supprime la lettre jointe d'une candidature, s'il y en a une. */
    private function supprimerFichierLettre(Candidature $candidature): void
    {
        $chemin = $candidature->getAttributes()['lettre_fichier'] ?? null;
        if ($chemin) {
            Storage::disk(self::DISQUE_CV)->delete($chemin);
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
            return response()->json($this->pourCandidat(
                Candidature::with(['offre.entreprise:id,nom_entreprise,contact,resp_telephone', ...self::AVEC_AUTEUR_OFFRE])
                    ->where('user_id', $user->id)
                    ->latest()
                    ->get()
            ));
        }

        if ($user->role === 'entreprise') {
            if (!$user->entreprise) {
                return response()->json(['message' => 'Aucune entreprise liée à ce compte.'], 403);
            }

            // On joint le profil du candidat (nom, filière...) pour que
            // l'entreprise sache QUI a postulé, pas seulement un email.
            $candidatures = Candidature::with(['user:id,email', 'user.profile', 'offre:id,titre,entreprise_id,cv_anonyme'])
                // Lot A3.3 : les réponses aux petits boulots se gèrent sur la page « Petits boulots »
                ->whereHas('offre', fn ($q) => $q->where('entreprise_id', $user->entreprise->id)
                    ->where('type', '!=', Offre::TYPE_PETIT_BOULOT))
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
            // La lettre est écrite, jointe en PDF, ou reprise du profil (l'un des trois est obligatoire)
            'lettre_motivation' => [\Illuminate\Validation\Rule::requiredIf(fn () => !$request->hasFile('lettre') && !$request->boolean('lettre_profil')),
                'nullable', 'string', 'min:20', 'max:5000'],
            'lettre'            => self::REGLE_LETTRE,
            'lettre_profil'     => 'nullable|boolean',
            // Priorité 2 : le CV est facultatif si le profil en contient déjà un
            'cv'                => $this->regleCv(false),
        ], [
            ...self::MESSAGES_LETTRE,
            'lettre_motivation.required' => 'Écrivez votre lettre de motivation ou joignez-la en PDF.',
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

        // Lot 2.1 : candidatures closes (date limite passée, clôture manuelle ou offre expirée)
        if ($offre->candidaturesCloses()) {
            return response()->json(['message' => 'Les candidatures sont closes pour cette offre.'], 422);
        }

        // Lot A3.3 : un petit boulot a son propre formulaire (court message, CV facultatif)
        if ($offre->estPetitBoulot()) {
            return response()->json(['message' => 'Pour un petit boulot, répondez depuis la page de la mission.'], 422);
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
            \App\Support\Fichiers::copier($user->profile->cv, $cv, self::DISQUE_CV);
        } else {
            return response()->json(['message' => 'Ajoutez votre CV (PDF) ou enregistrez-en un dans votre profil.'], 422);
        }

        // Lettre : fichier envoyé, sinon copie de la lettre type du profil (si demandé)
        $lettre = null;
        if ($request->hasFile('lettre')) {
            $lettre = \App\Support\Fichiers::enregistrer($request->file('lettre'), 'lettres', self::DISQUE_CV);
        } elseif ($request->boolean('lettre_profil') && empty($validated['lettre_motivation'])) {
            $source = \App\Models\Profile::where('user_id', $user->id)->value('lettre');
            if (!$source || !Storage::disk(self::DISQUE_CV)->exists($source)) {
                Storage::disk(self::DISQUE_CV)->delete($cv);
                return response()->json(['message' => 'Aucune lettre enregistrée dans votre profil. Écrivez-la ou joignez-la en PDF.'], 422);
            }
            $lettre = 'lettres/' . Str::random(40) . '.pdf';
            \App\Support\Fichiers::copier($source, $lettre, self::DISQUE_CV);
        }

        try {
            $candidature = Candidature::create([
                'user_id'           => $user->id,
                'offre_id'          => $offre->id,
                'lettre_motivation' => $validated['lettre_motivation'] ?? null,
                'lettre_fichier'    => $lettre,
                'cv'                => $cv,
                // Correction : l'ancien code écrivait "statut" (colonne inexistante)
                'status'            => Candidature::STATUS_EN_ATTENTE,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Deux envois quasi simultanés : l'index unique en base a bloqué le doublon
            Storage::disk(self::DISQUE_CV)->delete(array_filter([$cv, $lettre]));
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
        $candidatures = Candidature::with(['offre.entreprise:id,nom_entreprise,contact,resp_telephone', 'stage:id,candidature_id,statut', ...self::AVEC_AUTEUR_OFFRE])
            ->where('user_id', Auth::id())
            ->latest()
            ->get();

        return response()->json(['candidatures' => $this->pourCandidat($candidatures)]);
    }

    /** Lot A3.3 : auteur d'un petit boulot (prénom, nom, téléphone : le téléphone n'est montré qu'une fois retenu) */
    private const AVEC_AUTEUR_OFFRE = ['offre.auteur:id,bloque_le', 'offre.auteur.profile:id,user_id,prenom,nom,ville,telephone'];

    /**
     * Lot A3.3 : pour un petit boulot, le candidat voit le nom court de la personne
     * qui publie ; une fois retenu, son nom complet et son téléphone (« contact »).
     * Le téléphone de l'entreprise n'est jamais renvoyé dans l'objet « offre ».
     */
    private function pourCandidat($candidatures)
    {
        foreach ($candidatures as $c) {
            $offre = $c->offre;
            if (!$offre) continue;
            $offre->entreprise?->makeHidden(['contact', 'resp_telephone']);
            if (!$offre->estPetitBoulot()) continue;
            $offre->setAttribute('publie_par', $offre->auteurPublic());
            $c->setAttribute('contact', ReponsePetitBoulotController::numerosPartages($c->status)
                ? ReponsePetitBoulotController::contactPublieur($offre) : null);
        }

        return $candidatures;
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
                'lettre_motivation' => 'sometimes|nullable|string|min:20|max:5000',
                'lettre'            => self::REGLE_LETTRE,
                'cv'                => $this->regleCv(false),
            ], self::MESSAGES_LETTRE);
            unset($validated['lettre']);

            // Il doit toujours rester une lettre : écrite ou jointe
            $texte = array_key_exists('lettre_motivation', $validated) ? $validated['lettre_motivation'] : $candidature->lettre_motivation;
            if (!$texte && !$request->hasFile('lettre') && !$candidature->a_lettre_fichier) {
                return response()->json(['message' => 'Écrivez votre lettre de motivation ou joignez-la en PDF.',
                    'errors' => ['lettre_motivation' => ['Écrivez votre lettre de motivation ou joignez-la en PDF.']]], 422);
            }

            if ($request->hasFile('cv')) {
                $this->supprimerFichierCv($candidature); // on remplace l'ancien PDF
                $validated['cv'] = $this->enregistrerCv($request);
            }
            if ($request->hasFile('lettre')) {
                $this->supprimerFichierLettre($candidature); // on remplace l'ancienne lettre
                $validated['lettre_fichier'] = \App\Support\Fichiers::enregistrer($request->file('lettre'), 'lettres', self::DISQUE_CV);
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
        $this->supprimerFichierLettre($candidature);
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
     * Un refus peut être corrigé (acceptation après l'entretien), mais on ne
     * revient jamais à "reçue". Une acceptation ne se retire que par
     * annulerAcceptation() (motif obligatoire) ; une acceptation annulée est définitive.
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
        if ($refus = $this->refusPetitBoulot($candidature)) return $refus;

        // Lot 6.2 : sans mode précisé (ancien écran), l'entretien est « sur place »
        if ($request->input('status') === Candidature::STATUS_ENTRETIEN && !$request->filled('mode_entretien')) {
            $request->merge(['mode_entretien' => \App\Services\Entretiens::SUR_PLACE]);
        }
        $validated = $request->validate([
            'status'         => ['required', Rule::in([
                Candidature::STATUS_VUE, Candidature::STATUS_ENTRETIEN,
                Candidature::STATUS_ACCEPTEE, Candidature::STATUS_REFUSEE,
            ])],
            'message'        => 'nullable|string|max:2000',
            'date_entretien' => 'required_if:status,entretien|nullable|date|after:now',
            // Lot 6.2 : sur place (adresse), par téléphone (numéro) ou en ligne (lien https)
            'mode_entretien' => ['exclude_unless:status,entretien', 'required', Rule::in(\App\Services\Entretiens::MODES)],
            'lieu_entretien' => ['exclude_unless:status,entretien', 'exclude_if:mode_entretien,lien,visio', 'required', 'string', 'max:255'],
            'lien_entretien' => ['exclude_unless:status,entretien', 'exclude_unless:mode_entretien,lien', 'required', 'string', 'max:500', 'url:https'],
            'duree_entretien' => ['exclude_unless:status,entretien', 'nullable', 'integer', Rule::in(\App\Services\Entretiens::DUREES)],
        ], [
            'date_entretien.required_if' => "Indiquez la date et l'heure de l'entretien.",
            'date_entretien.after'       => "La date de l'entretien doit être dans le futur.",
            'lieu_entretien.required'    => $request->input('mode_entretien') === \App\Services\Entretiens::TELEPHONE
                ? "Indiquez le numéro de téléphone de l'entretien." : "Indiquez l'adresse de l'entretien.",
            'lien_entretien.required'    => 'Indiquez le lien de la réunion en ligne.',
            'lien_entretien.url'         => 'Le lien doit être une adresse complète qui commence par https://',
            'duree_entretien.in'         => "La durée de l'entretien est de 30, 45 ou 60 minutes.",
        ]);
        if (($validated['mode_entretien'] ?? null) === \App\Services\Entretiens::TELEPHONE
            && !preg_match(\App\Services\Entretiens::MOTIF_TELEPHONE, trim((string) $validated['lieu_entretien']))) {
            return response()->json(['message' => 'Le numéro de téléphone n\'est pas valide.',
                'errors' => ['lieu_entretien' => ['Le numéro de téléphone n\'est pas valide.']]], 422);
        }

        // Lot 6.3 : la visio n'est proposée que si le serveur LiveKit est configuré
        if (($validated['mode_entretien'] ?? null) === \App\Services\Entretiens::VISIO && !\App\Services\Visio::configuree()) {
            return response()->json(['message' => "La visio NimbaJobs n'est pas encore disponible. Choisissez un autre mode.",
                'errors' => ['mode_entretien' => ["La visio NimbaJobs n'est pas encore disponible."]]], 422);
        }

        $nouveau = $validated['status'];
        $ancien = $candidature->status;
        $ancienneDate = $candidature->date_entretien?->toIso8601String();
        $ancienEntretien = [$candidature->mode_entretien, $candidature->lieu_entretien, $candidature->lien_entretien, $candidature->duree_entretien];

        // Lot A2 : une acceptation ne se retire que par « Annuler l'acceptation » (motif obligatoire),
        // et une acceptation annulée est définitive
        if ($candidature->status === Candidature::STATUS_ANNULEE && $nouveau !== Candidature::STATUS_VUE) {
            return response()->json(['message' => "L'acceptation de cette candidature a été annulée : la décision est définitive."], 422);
        }
        // Lot 2.1 : le candidat a reçu la réponse automatique, la candidature est close
        if ($candidature->status === Candidature::STATUS_CLOTUREE && $nouveau !== Candidature::STATUS_VUE) {
            return response()->json(['message' => "Cette candidature est close : le candidat a reçu une réponse automatique faute de réponse à temps."], 422);
        }
        if ($candidature->status === Candidature::STATUS_ACCEPTEE && $nouveau !== Candidature::STATUS_ACCEPTEE
            && $nouveau !== Candidature::STATUS_VUE) {
            return response()->json(['message' => "Cette candidature est acceptée : utilisez « Annuler l'acceptation » et indiquez le motif."], 422);
        }

        // "vue" ne fait que marquer la lecture : sans effet si la candidature a déjà avancé
        if ($nouveau === Candidature::STATUS_VUE) {
            if ($candidature->status === Candidature::STATUS_EN_ATTENTE) {
                $candidature->update(['status' => Candidature::STATUS_VUE, 'vue_le' => now()]);
            }
            return response()->json(['message' => 'Candidature consultée.', 'candidature' => $candidature]);
        }

        // Pas d'acceptation sans entretien : un entretien doit avoir eu lieu (même règle pour l'admin)
        if ($nouveau === Candidature::STATUS_ACCEPTEE && $candidature->status !== Candidature::STATUS_ACCEPTEE
            && !$candidature->entretienPasse()) {
            $message = $candidature->date_entretien
                ? 'Vous pourrez accepter cette candidature après l\'entretien du '
                    . $candidature->date_entretien->timezone(config('app.timezone'))->format('d/m/Y \à H\hi') . '.'
                : "Programmez d'abord un entretien avec ce candidat : vous pourrez l'accepter après l'entretien.";
            return response()->json(['message' => $message, 'errors' => ['status' => [$message]]], 422);
        }

        $donnees = ['status' => $nouveau, 'vue_le' => $candidature->vue_le ?? now()];
        if (array_key_exists('message', $validated)) {
            $donnees['message_entreprise'] = $validated['message'];
        }
        if ($nouveau === Candidature::STATUS_ENTRETIEN) {
            $mode = $validated['mode_entretien'];
            $donnees['date_entretien'] = $validated['date_entretien'];
            $donnees['mode_entretien'] = $mode;
            $donnees['lieu_entretien'] = in_array($mode, [\App\Services\Entretiens::LIEN, \App\Services\Entretiens::VISIO], true) ? null : trim($validated['lieu_entretien']);
            $donnees['lien_entretien'] = $mode === \App\Services\Entretiens::LIEN ? trim($validated['lien_entretien']) : null;
            $donnees['duree_entretien'] = (int) ($validated['duree_entretien'] ?? \App\Services\Entretiens::DUREE_PAR_DEFAUT);
            // Lot 6.2 : entretien déplacé ou changé -> la personne candidate confirme de nouveau
            $change = $ancien !== Candidature::STATUS_ENTRETIEN
                || $candidature->date_entretien?->toIso8601String() !== \Carbon\Carbon::parse($donnees['date_entretien'])->toIso8601String()
                || $candidature->mode_entretien !== $mode || $candidature->lieu_entretien !== $donnees['lieu_entretien']
                || $candidature->lien_entretien !== $donnees['lien_entretien'] || (int) $candidature->duree_entretien !== $donnees['duree_entretien'];
            if ($change) {
                $donnees += ['entretien_reponse' => null, 'entretien_reponse_le' => null, 'entretien_reponse_message' => null];
                $candidature->forceFill(['entretien_rappel_le' => null, 'visio_candidat_le' => null, 'visio_recruteur_le' => null,
                    'visio_fin_le' => null, 'visio_historise_le' => null]);
            }
        }

        $candidature->update($donnees);

        // Points 5 et 5 bis : l'acceptation ouvre le dossier (stage, embauche ou mission)
        $stage = null;
        if ($nouveau === Candidature::STATUS_ACCEPTEE) {
            $stage = \App\Services\DossierStage::ouvrir($candidature);
        } elseif ($nouveau === Candidature::STATUS_REFUSEE) {
            \App\Services\DossierStage::annulerSiRefus($candidature);
        }

        // Lot 6.1 : la personne candidate est prévenue par email (avec le message de l'entreprise)
        $candidature->refresh();
        $entretienChange = $nouveau === Candidature::STATUS_ENTRETIEN && ($candidature->date_entretien?->toIso8601String() !== $ancienneDate
            || [$candidature->mode_entretien, $candidature->lieu_entretien, $candidature->lien_entretien, $candidature->duree_entretien] !== $ancienEntretien);
        if ($nouveau !== $ancien || $entretienChange) {
            $this->prevenirCandidat($candidature, $nouveau === Candidature::STATUS_ENTRETIEN && $ancien === Candidature::STATUS_ENTRETIEN, $stage !== null);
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
     * Lot 6.1 : email à la personne candidate quand sa candidature avance
     * (entretien programmé ou déplacé, refus, acceptation sans dossier ;
     * l'ouverture d'un dossier envoie déjà son propre email).
     */
    private function prevenirCandidat(Candidature $candidature, bool $deplace, bool $dossierOuvert): void
    {
        $candidat = $candidature->user()->with('profile')->first();
        $offre = $candidature->offre;
        if (!$candidat?->email || !$offre) {
            return;
        }
        $recruteur = $offre->nomRecruteur();
        $message = trim((string) $candidature->message_entreprise) ?: null;
        [$objet, $titre, $lignes] = match ($candidature->status) {
            Candidature::STATUS_ENTRETIEN => [
                ($deplace ? 'Entretien déplacé' : 'Entretien programmé') . " : « {$offre->titre} »",
                $deplace ? 'Votre entretien a changé' : 'Vous êtes invité(e) à un entretien',
                [
                    "{$recruteur} " . ($deplace ? 'a modifié votre entretien' : 'vous propose un entretien') . " pour « {$offre->titre} ».",
                    // Lot 6.2 : date, durée, lieu / téléphone / lien, et invitation calendrier jointe
                    ...\App\Services\Entretiens::lignesInvitation($candidature),
                ],
            ],
            Candidature::STATUS_REFUSEE => [
                "Réponse à votre candidature « {$offre->titre} »",
                'Votre candidature n\'est pas retenue',
                ["{$recruteur} n'a pas retenu votre candidature pour « {$offre->titre} ».", 'Merci pour votre intérêt. D\'autres offres vous attendent sur la plateforme.'],
            ],
            Candidature::STATUS_ACCEPTEE => $dossierOuvert ? [null, null, []] : [
                "Candidature acceptée : « {$offre->titre} »",
                'Votre candidature est acceptée',
                ["{$recruteur} a accepté votre candidature pour « {$offre->titre} »."],
            ],
            default => [null, null, []],
        };
        if (!$objet) {
            return;
        }
        try {
            Mail::to($candidat->email)->send(new EmailSimple(
                $objet,
                $candidat->profile?->prenom ? "Bonjour {$candidat->profile->prenom}" : 'Bonjour',
                $titre,
                $lignes,
                ParametresSite::tous()['nom_plateforme'] ?? config('app.name'),
                'Candidature',
                'Voir mes candidatures',
                config('app.front_url') . '/dashboardetudiant/candidature',
                $message ? "Message de {$recruteur} : {$message}" : null,
                $candidature->status === Candidature::STATUS_ENTRETIEN ? \App\Services\Entretiens::ics($candidature) : null,
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Lot A2 : l'entreprise (ou l'admin) revient sur une acceptation.
     * Motif obligatoire, envoyé au candidat par email et gardé dans la candidature.
     * Le dossier ouvert à l'acceptation (stage, embauche, mission) est clos même
     * s'il a commencé ; seul un dossier déjà terminé (évalué) bloque l'annulation.
     */
    public function annulerAcceptation(Request $request, $id)
    {
        $candidature = Candidature::with('offre')->find($id);
        if (!$candidature) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }
        $user = Auth::user();
        if ($user->role === 'etudiant' || !$this->peutGerer($user, $candidature)) {
            return response()->json(['message' => 'Non autorisé.'], 403);
        }
        if ($refus = $this->refusPetitBoulot($candidature)) return $refus;

        $donnees = $request->validate(['motif' => 'required|string|min:10|max:1000'], [
            'motif.required' => "Indiquez le motif de l'annulation : il sera envoyé au candidat.",
            'motif.min'      => 'Le motif doit faire au moins 10 caractères.',
        ]);
        $motif = trim($donnees['motif']);

        if ($candidature->status !== Candidature::STATUS_ACCEPTEE) {
            return response()->json(['message' => "Seule une candidature acceptée peut être annulée."], 422);
        }
        $stage = Stage::where('candidature_id', $candidature->id)->latest('id')->first();
        if ($stage?->statut === Stage::EVALUE) {
            return response()->json(['message' => 'Le ' . $stage->libelle('periode') . " est terminé et évalué : l'acceptation ne peut plus être annulée."], 422);
        }

        $stageClos = DB::transaction(function () use ($candidature, $stage, $motif) {
            $candidature->update(['status' => Candidature::STATUS_ANNULEE, 'annulee_le' => now(), 'motif_annulation' => $motif]);
            if ($stage && in_array($stage->statut, [Stage::CONVENTION, Stage::EN_COURS], true)) {
                $stage->update(['statut' => Stage::ANNULE, 'annule_le' => now(),
                                'motif_annulation' => "Acceptation annulée par l'entreprise. Motif : {$motif}"]);
                return $stage;
            }
            return null;
        });

        $this->prevenirAnnulation($candidature, $motif, $stageClos);

        return response()->json([
            'message' => "Acceptation annulée. Le candidat en est informé par email."
                . ($stageClos ? ' Le ' . $stageClos->libelle('dossier') . ' est clos.' : ''),
            'candidature' => $candidature->fresh(),
        ]);
    }

    /** Lot A3.3 : pas d'entretien ni d'acceptation pour un petit boulot (Retenir, Terminer, Annuler) */
    private function refusPetitBoulot(Candidature $candidature)
    {
        return $candidature->offre?->estPetitBoulot()
            ? response()->json(['message' => 'Les réponses aux petits boulots se gèrent depuis la page « Petits boulots ».'], 422)
            : null;
    }

    /** Email au candidat : l'entreprise a annulé l'acceptation, avec le motif */
    private function prevenirAnnulation(Candidature $candidature, string $motif, ?Stage $stage): void
    {
        $candidat = $candidature->user;
        if (!$candidat?->email) return;
        $offre = $candidature->offre;
        $prenom = $candidat->profile?->prenom;
        $lignes = [
            "{$offre->nomRecruteur()} a annulé l'acceptation de votre candidature au poste « {$offre->titre} ».",
            "Motif : {$motif}",
        ];
        if ($stage) {
            $lignes[] = 'Le ' . $stage->libelle('dossier') . ' lié à cette candidature est clos.';
        }
        $lignes[] = 'Vous pouvez continuer à postuler à d\'autres offres depuis votre espace candidat.';
        try {
            Mail::to($candidat->email)->send(new EmailSimple(
                "Votre candidature « {$offre->titre} » : acceptation annulée",
                $prenom ? "Bonjour {$prenom}" : 'Bonjour',
                "L'acceptation de votre candidature est annulée",
                $lignes,
                ParametresSite::tous()['nom_plateforme'] ?? config('app.name'),
                'Candidature',
                'Voir mes candidatures',
                config('app.front_url') . '/dashboardetudiant/candidature',
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Lot 6.2 : fichier calendrier (.ics) de l'entretien, pour la personne
     * candidate, l'entreprise de l'offre ou l'admin.
     */
    public function entretienIcs($id)
    {
        $candidature = Candidature::with('offre')->find($id);
        if (!$candidature || !$this->peutGerer(Auth::user(), $candidature)) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }
        if ($candidature->status !== Candidature::STATUS_ENTRETIEN || !$candidature->date_entretien) {
            return response()->json(['message' => "Aucun entretien programmé pour cette candidature."], 404);
        }
        return response(\App\Services\Entretiens::ics($candidature), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"entretien-{$candidature->id}.ics\"",
        ]);
    }

    /**
     * Lot 6.2 : la personne candidate confirme sa présence à l'entretien
     * ou propose un autre créneau (message obligatoire). L'entreprise est prévenue.
     */
    public function repondreEntretien(Request $request, $id)
    {
        $candidature = Candidature::with(['offre.entreprise.user', 'user.profile'])->find($id);
        if (!$candidature || (int) $candidature->user_id !== (int) Auth::id()) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }
        if ($candidature->status !== Candidature::STATUS_ENTRETIEN || !$candidature->date_entretien || $candidature->date_entretien->lte(now())) {
            return response()->json(['message' => "Il n'y a pas d'entretien à venir pour cette candidature."], 422);
        }
        $v = $request->validate([
            'reponse' => ['required', Rule::in([\App\Services\Entretiens::CONFIRME, \App\Services\Entretiens::AUTRE_CRENEAU])],
            'message' => 'exclude_unless:reponse,autre_creneau|required|string|min:5|max:1000',
        ], [
            'message.required' => 'Indiquez vos disponibilités (jours et heures).',
            'message.min' => 'Indiquez vos disponibilités (jours et heures).',
        ]);
        $candidature->update([
            'entretien_reponse' => $v['reponse'],
            'entretien_reponse_le' => now(),
            'entretien_reponse_message' => isset($v['message']) ? trim($v['message']) : null,
        ]);
        \App\Services\Entretiens::prevenirEntreprise($candidature);
        \App\Services\Historique::noter($candidature->offre?->entreprise,
            $v['reponse'] === \App\Services\Entretiens::CONFIRME ? 'entretien_confirme' : 'entretien_autre_creneau',
            $candidature->nomPourEntreprise() . ($candidature->offre?->titre ? " — {$candidature->offre->titre}" : ''),
            ['date_entretien' => $candidature->date_entretien->format('Y-m-d H:i')], null, true);

        return response()->json([
            'message' => $v['reponse'] === \App\Services\Entretiens::CONFIRME
                ? "Présence confirmée. L'entreprise est prévenue."
                : "Votre demande est envoyée. L'entreprise vous proposera une nouvelle date.",
            'candidature' => $candidature->only(['id', 'status', 'entretien_reponse', 'entretien_reponse_le', 'entretien_reponse_message']),
        ]);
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
        // Lot A3.3 : le particulier qui a publié le petit boulot lit aussi le CV joint
        $publieur = $candidature->offre?->estPetitBoulot() && $candidature->offre->user_id
            && (int) $candidature->offre->user_id === (int) Auth::id();
        if (!$publieur && !$this->peutGerer(Auth::user(), $candidature)) {
            return response()->json(['message' => 'Accès refusé à ce CV.'], 403);
        }
        if ($refus = $this->refusAnonyme($candidature)) return $refus;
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

    /**
     * Télécharger la lettre de motivation jointe (PDF).
     * Même règle d'accès que le CV : le candidat auteur, l'entreprise de l'offre, l'admin.
     */
    public function telechargerLettre($id)
    {
        $candidature = Candidature::with('offre')->find($id);

        if (!$candidature) {
            return response()->json(['message' => 'Candidature introuvable.'], 404);
        }
        if (!$this->peutGerer(Auth::user(), $candidature)) {
            return response()->json(['message' => 'Accès refusé à cette lettre.'], 403);
        }
        if ($refus = $this->refusAnonyme($candidature)) return $refus;
        $chemin = $candidature->getAttributes()['lettre_fichier'] ?? null;
        if (!$chemin || !Storage::disk(self::DISQUE_CV)->exists($chemin)) {
            return response()->json(['message' => 'Aucune lettre jointe à cette candidature.'], 404);
        }

        // Ouvrir la lettre côté entreprise = candidature "vue", comme pour le CV
        if (Auth::user()->role !== 'etudiant' && $candidature->status === Candidature::STATUS_EN_ATTENTE) {
            $candidature->update(['status' => Candidature::STATUS_VUE, 'vue_le' => now()]);
        }

        return Storage::disk(self::DISQUE_CV)->download($chemin, "Lettre-candidature-{$candidature->id}.pdf");
    }
}
