<?php

namespace App\Http\Controllers;

use App\Models\DocumentEntreprise;
use App\Models\Entreprise;
use App\Services\LienDossier;
use App\Services\NotificationEntreprise;
use App\Support\Kyc;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Dossier d'une entreprise : informations, pièces justificatives, envoi à l'admin.
 *  - espace pro (entreprise connectée, middleware "entreprise:dossier") ;
 *  - lien personnel reçu par email quand l'admin demande des compléments
 *    (middleware "dossier.jeton") : l'entreprise ne peut pas se connecter
 *    avant sa validation.
 */
class DossierEntrepriseController extends Controller
{
    public const DISQUE = 'local'; // disque privé : storage/app/private

    private function entreprise(): Entreprise
    {
        return request()->attributes->get('entreprise_dossier') ?? Auth::user()->entreprise ?? abort(404);
    }

    /** Dossier complet : informations, pièces, pièces attendues, décision, historique. */
    public function show()
    {
        return response()->json(self::presenter($this->entreprise()));
    }

    /** Mise à jour des informations (impossible pendant l'examen ou après validation). */
    public function update(Request $request)
    {
        $e = $this->entreprise();
        if (!in_array($e->statut, Kyc::STATUTS_MODIFIABLES, true)) {
            return response()->json(['message' => 'Votre dossier est en cours d\'examen ou déjà validé : il ne peut plus être modifié.'], 409);
        }

        $forme = $request->input('forme_juridique', $e->forme_juridique);
        $donnees = $request->validate([
            'nom_entreprise'   => 'sometimes|required|string|max:255',
            'forme_juridique'  => ['sometimes', 'required', Rule::in(array_keys(Kyc::FORMES))],
            'secteur_activite' => 'sometimes|required|string|max:100',
            'localisation'     => 'sometimes|required|string|max:100',
            'pays'             => ['sometimes', 'required', 'string', Rule::in(\App\Support\ProfilCandidat::PAYS)],
            'adresse_siege'    => 'sometimes|required|string|max:255',
            'site_web'         => 'sometimes|nullable|url|max:255',
            'contact'          => ['sometimes', 'required', 'string', 'max:20', 'regex:/^\+?[0-9 ]{8,20}$/', Rule::unique('entreprises', 'contact')->ignore($e->id)],
            'rccm'             => ['sometimes', 'nullable', 'string', 'max:60', Kyc::REGLE_IDENTIFIANT, Rule::unique('entreprises', 'rccm')->ignore($e->id)],
            'nif'              => ['sometimes', 'nullable', 'string', 'max:30', Kyc::REGLE_IDENTIFIANT, Rule::unique('entreprises', 'nif')->ignore($e->id)],
            'numero_agrement'  => ['sometimes', 'nullable', 'string', 'max:60', Kyc::REGLE_IDENTIFIANT, Rule::unique('entreprises', 'numero_agrement')->ignore($e->id)],
            'resp_prenom'      => 'sometimes|required|string|max:100',
            'resp_nom'         => 'sometimes|required|string|max:100',
            'resp_fonction'    => 'sometimes|required|string|max:100',
            'resp_email'       => 'sometimes|required|email|max:255',
            'resp_telephone'   => ['sometimes', 'required', 'string', 'max:20', 'regex:/^\+?[0-9 ]{8,20}$/'],
            'resp_representant_legal' => 'sometimes|required|boolean',
        ], [
            'rccm.unique' => 'Ce numéro de registre du commerce est déjà utilisé par une entreprise inscrite.',
            'nif.unique'  => 'Ce numéro fiscal est déjà utilisé par une entreprise inscrite.',
        ]);

        $e->update($donnees);
        $e->tracer('informations_modifiees');

        return response()->json(['message' => 'Informations enregistrées.', 'dossier' => self::presenter($e->fresh())]);
    }

    /** Dépôt (ou remplacement) d'une pièce : PDF, JPG ou PNG, 5 Mo max. */
    public function deposer(Request $request, string $type)
    {
        $e = $this->entreprise();
        if (!array_key_exists($type, Kyc::TYPES_DOCUMENTS)) {
            return response()->json(['message' => 'Type de pièce inconnu.'], 404);
        }
        if (!in_array($e->statut, Kyc::STATUTS_MODIFIABLES, true)) {
            return response()->json(['message' => 'Votre dossier est en cours d\'examen ou déjà validé : les pièces ne peuvent plus être modifiées.'], 409);
        }

        $request->validate(
            ['fichier' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120'],
            ['fichier.required' => 'Choisissez un fichier.', 'fichier.mimes' => 'Formats acceptés : PDF, JPG ou PNG.',
             'fichier.max' => 'Le fichier ne doit pas dépasser 5 Mo.']
        );

        $fichier = $request->file('fichier');
        $ancien = $e->documents()->where('type', $type)->first();
        $chemin = \App\Support\Fichiers::enregistrer($fichier, "kyc/{$e->id}", self::DISQUE);

        $document = DocumentEntreprise::updateOrCreate(
            ['entreprise_id' => $e->id, 'type' => $type],
            [
                'chemin' => $chemin,
                'nom_original' => mb_substr($fichier->getClientOriginalName(), 0, 200),
                'mime' => $fichier->getMimeType(),
                'taille' => $fichier->getSize(),
                // Nouvelle pièce : à revérifier par l'admin
                'statut' => 'en_attente', 'commentaire' => null, 'verifie_par' => null, 'verifie_le' => null,
            ]
        );
        if ($ancien && $ancien->chemin !== $chemin) {
            Storage::disk(self::DISQUE)->delete($ancien->chemin);
        }
        $e->tracer('document_depose', Kyc::TYPES_DOCUMENTS[$type]);

        return response()->json(['message' => 'Pièce enregistrée.', 'document' => $document], 201);
    }

    public function supprimer(string $type)
    {
        $e = $this->entreprise();
        if (!in_array($e->statut, Kyc::STATUTS_MODIFIABLES, true)) {
            return response()->json(['message' => 'Votre dossier ne peut plus être modifié.'], 409);
        }
        $document = $e->documents()->where('type', $type)->first();
        if ($document) {
            Storage::disk(self::DISQUE)->delete($document->chemin);
            $document->delete();
        }
        return response()->json(['message' => 'Pièce retirée.']);
    }

    /** L'entreprise consulte une de ses pièces. */
    public function telecharger(string $type)
    {
        return self::reponseFichier($this->entreprise(), $type);
    }

    /** Soumission à l'admin : toutes les informations et pièces obligatoires sont requises. */
    public function soumettre()
    {
        $e = $this->entreprise();
        if (!in_array($e->statut, Kyc::STATUTS_MODIFIABLES, true)) {
            return response()->json(['message' => 'Votre dossier a déjà été soumis.'], 409);
        }

        [$champs, $pieces] = self::manques($e);
        if ($champs || $pieces) {
            return response()->json([
                'message' => 'Dossier incomplet : complétez les informations et déposez les pièces obligatoires.',
                'champs_manquants' => $champs,
                'pieces_manquantes' => array_map(fn ($t) => Kyc::TYPES_DOCUMENTS[$t], $pieces),
            ], 422);
        }

        self::transmettre($e, $e->statut !== 'brouillon');

        return response()->json(['message' => 'Dossier envoyé : notre équipe va l\'examiner sous 48 h. Vous recevrez un email dès la validation.', 'dossier' => self::presenter($e->fresh())]);
    }

    /** Champs et pièces obligatoires manquants : [champs, types de pièces]. */
    public static function manques(Entreprise $e): array
    {
        $presentes = $e->documents()->pluck('type')->all();
        return [Kyc::champsManquants($e), array_values(array_diff(Kyc::piecesObligatoires($e), $presentes))];
    }

    /** Dossier complet envoyé à l'admin : statut « en cours », emails à l'entreprise et aux admins. */
    public static function transmettre(Entreprise $e, bool $complete): void
    {
        $e->update(['statut' => 'en_cours', 'soumis_le' => now()]);
        LienDossier::supprimer($e); // le lien de complément ne sert plus
        $e->tracer($complete ? 'dossier_resoumis' : 'dossier_soumis');
        NotificationEntreprise::envoyer($e, 'en_cours');
        NotificationEntreprise::prevenirAdmins($e, $complete);
    }

    // ------------------------------------------------------------------

    /** Représentation commune (espace pro et back-office). */
    public static function presenter(Entreprise $e, bool $pourAdmin = false): array
    {
        $e->loadMissing(['documents', 'historique.auteur:id,email,role', 'user:id,email,email_verified_at,created_at']);
        $obligatoires = Kyc::piecesObligatoires($e);
        $documents = $e->documents->keyBy('type');

        $pieces = collect(Kyc::TYPES_DOCUMENTS)->map(fn ($libelle, $type) => [
            'type' => $type,
            'libelle' => $libelle,
            'obligatoire' => in_array($type, $obligatoires, true),
            'document' => $documents->get($type)?->only(['id', 'nom_original', 'mime', 'taille', 'statut', 'commentaire', 'verifie_le', 'updated_at']),
        ])->filter(fn ($p) => $p['obligatoire'] || $p['document'] || in_array($p['type'], ['statuts', 'mandat'], true))->values();

        $donnees = [
            'entreprise' => $e->only([
                'id', 'nom_entreprise', 'forme_juridique', 'secteur_activite', 'localisation', 'pays', 'adresse_siege', 'site_web',
                'contact', 'rccm', 'nif', 'numero_agrement', 'resp_prenom', 'resp_nom', 'resp_fonction', 'resp_email',
                'resp_telephone', 'resp_representant_legal', 'statut', 'motif_decision', 'decide_le', 'soumis_le', 'created_at',
            ]),
            'compte' => ['email' => $e->user?->email, 'email_verifie' => (bool) $e->user?->email_verified_at, 'inscrit_le' => $e->user?->created_at],
            'formes' => Kyc::FORMES,
            'pieces' => $pieces,
            'champs_manquants' => Kyc::champsManquants($e),
            'modifiable' => in_array($e->statut, Kyc::STATUTS_MODIFIABLES, true),
            'historique' => $e->historique->take(30)->map(fn ($h) => [
                'action' => $h->action, 'details' => $h->details, 'le' => $h->created_at,
                'par' => $pourAdmin ? $h->auteur?->email : ($h->auteur?->role === 'admin' ? 'Équipe de vérification' : 'Vous'),
            ])->values(),
        ];

        if ($pourAdmin) {
            // Contrôles automatiques : de simples alertes pour aider l'admin
            $donnees['alertes'] = array_values(array_filter([
                Kyc::emailPersonnel($e->user?->email) ? "L'email de connexion est une messagerie personnelle (pas un domaine d'entreprise)." : null,
                Kyc::emailPersonnel($e->resp_email) ? "L'email du responsable est une messagerie personnelle." : null,
                !$e->user?->email_verified_at ? "L'email de connexion n'a pas encore été vérifié par code." : null,
                $e->site_web === null ? 'Aucun site web indiqué.' : null,
            ]));
            $donnees['entreprise']['decide_par'] = $e->decide_par ? \App\Models\User::find($e->decide_par)?->email : null;
        }
        return $donnees;
    }

    /** Fichier servi en ligne (aperçu), jamais interprété par le navigateur. */
    public static function reponseFichier(Entreprise $e, string $type)
    {
        $document = $e->documents()->where('type', $type)->first();
        if (!$document || !Storage::disk(self::DISQUE)->exists($document->chemin)) {
            return response()->json(['message' => 'Pièce introuvable.'], 404);
        }
        return Storage::disk(self::DISQUE)->response($document->chemin, $document->nom_original, [
            'Content-Type' => $document->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'",
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }
}
