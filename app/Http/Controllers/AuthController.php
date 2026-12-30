<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Entreprise;
use App\Models\Profile;
use App\Models\Offre;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\OtpConnexionService;
use App\Services\ApplicationAuthentification;
use App\Models\OtpConnexion;
use App\Services\NotificationEntreprise;
use App\Services\LienDossier;
use App\Models\DocumentEntreprise;
use Illuminate\Support\Facades\Storage;
use App\Support\Kyc;
use App\Support\ProfilCandidat;
use App\Support\Conditions;
use Illuminate\Validation\Rule;
use App\Services\ConnexionGoogle;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class AuthController extends Controller
{
    /** Portail de connexion de chaque rôle */
    public const ESPACE_PAR_ROLE = ['etudiant' => 'candidat', 'entreprise' => 'pro', 'admin' => 'admin'];

    public function __construct(private OtpConnexionService $otp, private ApplicationAuthentification $application) {}

    // nombre d'offre
    public function nombreOffresPubliees(){
         $user = Auth::user();

    // Vérifie que l'utilisateur est bien une entreprise
    if ($user->role !== 'entreprise') {
        return response()->json([
            'message' => 'Accès refusé : seul une entreprise peut accéder à cette ressource.'
        ], 403);
    }

    // Correction lot 2 : $user->offres() utilisait une table pivot inexistante
    // (erreur 500). Les offres appartiennent à la fiche entreprise.
    $nombre = $user->entreprise?->offres()->count() ?? 0;

    return response()->json([
        'entreprise_id' => $user->id,
        'nombre_offres_publiees' => $nombre
    ], 200);
    }

    /** Lot A3.2 : message affiché à un compte candidat bloqué */
    public static function messageCompteBloque(User $user): string
    {
        return 'Votre compte est bloqué.' . ($user->motif_blocage ? " Motif : {$user->motif_blocage}" : '')
            . ' Pour toute question, contactez notre équipe.';
    }

   public function listeEtudiant()
{
    // Récupère les utilisateurs avec le rôle "etudiant" et leurs profils associés
    // Lot 4 : + filière, niveau, établissement et date d'inscription (écran admin)
    $etudiants = User::where('role', 'etudiant')
        ->with(['profile:id,user_id,type_profil,pays,nom,prenom,filiere,faculte,niveau_etude,etablissement,domaine,annee_diplome,poste,experience,telephone'])
        // select() AVANT withCount() : dans l'autre ordre, select() écrase la
        // colonne "candidatures_count" ajoutée par withCount() (toujours 0).
        ->select('id', 'email', 'role', 'created_at', 'bloque_le', 'motif_blocage')
        ->withCount('candidatures')
        ->latest()
        ->get();
    return response()->json([
        'status' => 'succes',
        'liste_des_etudiants' => $etudiants
    ]);
}


   public function listentreprise()
{
    // Récupération des utilisateurs avec leurs infos entreprise liées
    // Lot 4 : + statut (en_cours / valider / annuler), localisation et date
    // d'inscription. Sans le statut, l'admin ne pouvait pas savoir quelles
    // entreprises attendaient sa validation.
    $entreprises = User::where('role', 'entreprise')
        // Lot 4.1 : les membres invités ne sont pas des entreprises
        ->whereDoesntHave('membre')
        ->with(['entreprise:id,user_id,nom_entreprise,contact,secteur_activite,localisation,pays,statut'])
        ->select('id', 'email', 'role', 'created_at')
        ->latest()
        ->get();

    // Lot 2.2 : réactivité (taux et délai de réponse) pour la colonne et le filtre « Ne répond pas »
    $scores = \App\Services\Reactivite::pourPlusieurs($entreprises->pluck('entreprise.id')->filter()->values()->all());
    $entreprises->each(function ($u) use ($scores) {
        $u->reactivite = $u->entreprise ? ($scores[$u->entreprise->id] ?? null) : null;
    });

    return response()->json([
        'status' => 'success',
        'liste_des_entreprises' => $entreprises
    ]);
}

 
    public function listeuser(){
        $liste = User::all();
        return response()->json($liste);
    }
    public function registerEtudiant(Request $request)
    {
        // Inscription avec Google : email (vérifié par Google) repris du code, pas de mot de passe à choisir
        $google = $this->inscriptionGoogleDemandee($request, 'candidat');
        if ($google instanceof \Illuminate\Http\JsonResponse) {
            return $google;
        }
        // 1. Validation des données de l'étudiant
        // Étudiant, jeune diplômé ou professionnel : chacun renseigne dès
        // l'inscription les informations propres à son profil.
        $type = in_array($request->input('type_profil'), Profile::TYPES, true) ? $request->input('type_profil') : 'etudiant';
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8',
            'type_profil' => ['required', Rule::in(Profile::TYPES)],
            'cgu' => Conditions::REGLE,
            // Offre (sur le site de l'organisme) d'où vient l'inscription : statistiques admin
            'offre_origine' => 'nullable|integer',
            ...ProfilCandidat::reglesIdentite(true),
            ...ProfilCandidat::regles($type, true),
        ], [
            'email.required' => 'L\'email est obligatoire.',
            'email.unique' => 'L\'email existe déjà.',
            'password.required' => 'Le mot de passe est obligatoire.',
            'type_profil.required' => 'Indiquez votre profil.',
            'cgu.accepted' => Conditions::MESSAGE,
            ...ProfilCandidat::messages(),
        ]);
    
        if ($validator->fails()) {
            return response()->json($validator->errors(), 400);
        }
        try {
            DB::beginTransaction();

            // 2. Création de l'utilisateur avec le rôle "etudiant"
            $user = User::create([
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'role' => 'etudiant',
            ]);
            $origine = $request->filled('offre_origine') ? Offre::find((int) $request->input('offre_origine')) : null;
            $user->forceFill([...Conditions::acceptation(), 'origine_offre_id' => $origine?->seCandidateAilleurs() ? $origine->id : null])->save();

            // 3. Profil créé avec l'identité et les informations propres au type
            // (CV, compétences, présentation sont complétés dans "Mon profil")
            Profile::create([
                ...collect($validator->validated())->except(['email', 'password', 'cgu', 'offre_origine'])->all(),
                'user_id' => $user->id,
            ]);
            
            // Valide la transaction si tout a réussi
            DB::commit();

            if ($google) {
                $this->terminerInscriptionGoogle($user, $google, (string) $request->input('google_inscription'));
                return $this->reponseJeton($user->fresh())->setStatusCode(201);
            }

            return response()->json([
                'message' => 'Enregistrement effectué', 
                'user' => $user->email 
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            // SÉCURITÉ : l'erreur technique (SQL, chemin de fichier...) est
            // écrite dans storage/logs/laravel.log, jamais renvoyée au client.
            Log::error('Inscription étudiant échouée', ['exception' => $e]);
            return response()->json([
                'message' => 'Une erreur est survenue lors de l\'enregistrement.',
            ], 500);
        }
    }

 
    public function login()
    {
        $info = request(['email', 'password']);

        // Message volontairement identique que l'email ou le mot de passe soit
        // faux : on ne révèle pas si un email existe (anti-énumération).
        if (! $token = Auth::attempt($info)) {
            return response()->json(['error' => 'Email ou mot de passe incorrect'], 401);
        }

        $user = Auth::user();

        // Trois portails distincts : chaque compte ne se connecte que depuis le sien
        //   candidat -> /connexion | pro -> /pro/connexion | admin -> /back-office/connexion
        $espace = in_array(request('espace'), ['candidat', 'pro', 'admin'], true) ? request('espace') : 'candidat';
        if ($refus = $this->refusAcces($user, $espace)) {
            Auth::logout();
            return $refus;
        }

        // Double authentification : le mot de passe est bon, mais le jeton
        // n'est délivré qu'après saisie du code envoyé par email.
        Auth::logout(); // invalide le jeton généré par Auth::attempt

        // Admin, application exigée (Paramètres > Sécurité) : pas d'email,
        // le code vient de l'application (QR code à scanner la première fois).
        if ($this->application->concerne($user)) {
            return response()->json([
                'otp_requis'            => true,
                'mode'                  => OtpConnexion::MODE_APPLICATION,
                'configuration_requise' => !ApplicationAuthentification::estConfiguree($user),
                'challenge'             => $this->otp->demarrerApplication($user),
                'email_masque'          => OtpConnexionService::masquerEmail($user->email),
                'expire_dans'           => OtpConnexionService::DUREE_MINUTES * 60,
                'renvoi_dans'           => 0,
            ], 202);
        }

        try {
            $challenge = $this->otp->demarrer($user);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['error' => "Le code de connexion n'a pas pu être envoyé. Réessayez dans un instant."], 503);
        }

        return response()->json([
            'otp_requis'   => true,
            'challenge'    => $challenge,
            'email_masque' => OtpConnexionService::masquerEmail($user->email),
            'expire_dans'  => OtpConnexionService::DUREE_MINUTES * 60,
            'renvoi_dans'  => OtpConnexionService::DELAI_RENVOI_SECONDES,
        ], 202);
    }

    /**
     * Étape 2 de la connexion : vérification du code reçu par email.
     * Réponse identique à l'ancienne connexion (jeton, rôle, email).
     */
    public function verifierOtp(Request $request)
    {
        // 6 chiffres, ou un code de secours (« ABCDE-FGHJK ») pour l'application
        $request->validate(
            ['challenge' => 'required|string', 'code' => ['required', 'string', 'regex:/^([0-9]{6}|[A-Za-z0-9]{5}[ -]?[A-Za-z0-9]{5})$/']],
            ['code.required' => 'Saisissez le code reçu par email.', 'code.regex' => 'Le code contient 6 chiffres.']
        );

        $otp = $this->otp->trouver($request->input('challenge'));
        if (!$otp || !$otp->user) {
            return response()->json(['error' => 'Cette demande de connexion n\'est plus valide. Reconnectez-vous.', 'recommencer' => true], 410);
        }
        if ($otp->estExpire()) {
            $otp->delete();
            return response()->json(['error' => 'Le code a expiré. Reconnectez-vous pour en recevoir un nouveau.', 'recommencer' => true], 410);
        }

        $codesSecours = null;
        if ($otp->mode === OtpConnexion::MODE_APPLICATION) {
            $code = (string) $request->input('code');
            if (ApplicationAuthentification::estConfiguree($otp->user)) {
                $bon = $this->application->verifier($otp->user, $code);
            } elseif (!$otp->user->totp_secret_attente) {
                return response()->json(['error' => "Scannez d'abord le QR code avec votre application."], 422);
            } else {
                // Première connexion : le premier code juste active l'application
                $codesSecours = $this->application->activer($otp->user, $code);
                $bon = $codesSecours !== null;
            }
        } else {
            $bon = preg_match('/^[0-9]{6}$/', (string) $request->input('code')) && Hash::check($request->input('code'), $otp->code_hash);
        }

        if (!$bon) {
            $otp->increment('tentatives');
            $restants = OtpConnexionService::ESSAIS_MAX - $otp->tentatives;
            if ($restants <= 0) {
                $otp->delete();
                return response()->json(['error' => 'Trop d\'essais incorrects. Reconnectez-vous pour recevoir un nouveau code.', 'recommencer' => true], 410);
            }
            return response()->json([
                'error' => "Code incorrect. Il vous reste {$restants} essai" . ($restants > 1 ? 's' : '') . '.',
                'essais_restants' => $restants,
            ], 422);
        }

        $user = $otp->user;
        $otp->delete(); // code à usage unique

        // Lot A3.2 : bloqué entre le mot de passe et le code
        if ($user->estBloque()) {
            return response()->json(['error' => self::messageCompteBloque($user), 'compte_bloque' => true], 403);
        }

        // Code reçu par email et saisi : l'adresse est vérifiée
        if (!$user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        // Entreprise pas encore validée : le code a seulement vérifié son email.
        // Son dossier part à l'admin ; aucune connexion avant la validation.
        if ($user->role === 'entreprise' && $user->entreprise && $user->entreprise->statut !== 'valider') {
            return $this->apresVerificationEntreprise($user->entreprise);
        }

        return $this->reponseJeton($user, $codesSecours);
    }

    /**
     * Première connexion avec l'application exigée : QR code à scanner
     * (et clé à taper à la main). Le premier code juste l'active.
     */
    public function configurerApplication(Request $request)
    {
        $request->validate(['challenge' => 'required|string']);

        $otp = $this->otp->trouver($request->input('challenge'));
        if (!$otp || !$otp->user || $otp->mode !== OtpConnexion::MODE_APPLICATION) {
            return response()->json(['error' => 'Cette demande de connexion n\'est plus valide. Reconnectez-vous.', 'recommencer' => true], 410);
        }
        if ($otp->estExpire()) {
            $otp->delete();
            return response()->json(['error' => 'La demande a expiré. Reconnectez-vous.', 'recommencer' => true], 410);
        }
        if (ApplicationAuthentification::estConfiguree($otp->user)) {
            return response()->json(['error' => 'Votre application est déjà configurée : tapez son code.'], 409);
        }

        return response()->json($this->application->preparer($otp->user));
    }

    /** Renvoi d'un nouveau code (après 60 s, 3 fois maximum). */
    public function renvoyerOtp(Request $request)
    {
        $request->validate(['challenge' => 'required|string']);

        $otp = $this->otp->trouver($request->input('challenge'));
        if (!$otp || !$otp->user) {
            return response()->json(['error' => 'Cette demande de connexion n\'est plus valide. Reconnectez-vous.', 'recommencer' => true], 410);
        }
        if ($otp->mode === OtpConnexion::MODE_APPLICATION) {
            return response()->json(['error' => "Aucun code n'est envoyé par email : ouvrez votre application d'authentification."], 422);
        }
        if ($otp->renvois >= OtpConnexionService::RENVOIS_MAX) {
            return response()->json(['error' => 'Nombre maximal de renvois atteint. Reconnectez-vous.', 'recommencer' => true], 429);
        }
        if (($attente = $this->otp->attenteRenvoi($otp)) > 0) {
            return response()->json(['error' => "Patientez {$attente} s avant de demander un nouveau code.", 'renvoi_dans' => $attente], 429);
        }

        try {
            $this->otp->renvoyer($otp);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['error' => "Le code n'a pas pu être envoyé. Réessayez dans un instant."], 503);
        }

        return response()->json([
            'message' => 'Un nouveau code a été envoyé.',
            'expire_dans' => OtpConnexionService::DUREE_MINUTES * 60,
            'renvoi_dans' => OtpConnexionService::DELAI_RENVOI_SECONDES,
            'renvois_restants' => OtpConnexionService::RENVOIS_MAX - $otp->renvois,
        ]);
    }

    /**
     * Get the authenticated User.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function me()
    {
        return response()->json(Auth::user());
    }

    /**
     * Log the user out (Invalidate the token).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function logout()
    {
        Auth::logout();

        return response()->json(['message' => 'Successfully logged out']);
    }

    /**
     * Refresh a token.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function refresh()
    {
        return $this->respondWithToken(Auth::refresh());
    }

    /**
     * Get the token array structure.
     *
     * @param  string $token
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function respondWithToken($token)
    {
        return response()->json([
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => Auth::factory()->getTTL() * 60
        ]);
    }
    /**
     * Inscription d'une entreprise — KYC, en une seule fois (envoi multipart) :
     *  - informations légales (forme juridique, RCCM / NIF ou agrément, siège)
     *    et responsable du compte ;
     *  - pièces justificatives obligatoires (documents[rccm], documents[identite]…) :
     *    sans elles, le compte n'est pas créé.
     * Le compte reste en "brouillon" jusqu'à la saisie du code reçu par email
     * (vérification de l'adresse) ; le dossier part alors à l'admin. L'entreprise
     * ne peut se connecter qu'après la validation de son dossier.
     */
    public function registerEntreprise(Request $request)
    {
        $google = $this->inscriptionGoogleDemandee($request, 'pro');
        if ($google instanceof \Illuminate\Http\JsonResponse) {
            return $google;
        }
        $forme = $request->input('forme_juridique');
        $sansRccmNif = in_array($forme, Kyc::SANS_RCCM_NIF, true);
        // Pièces obligatoires selon la forme juridique et le rôle du responsable
        $modele = (new Entreprise())->forceFill([
            'forme_juridique' => $forme,
            'resp_representant_legal' => filter_var($request->input('resp_representant_legal'), FILTER_VALIDATE_BOOLEAN),
        ]);
        $obligatoires = Kyc::piecesObligatoires($modele);
        $reglesPieces = ['documents' => 'required|array'];
        $messagesPieces = ['documents.required' => 'Joignez les pièces justificatives demandées.'];
        foreach (Kyc::TYPES_DOCUMENTS as $type => $libelle) {
            $reglesPieces["documents.$type"] = [in_array($type, $obligatoires, true) ? 'required' : 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'];
            $messagesPieces["documents.$type.required"] = "Pièce obligatoire : {$libelle}.";
            $messagesPieces["documents.$type.mimes"] = "{$libelle} : formats acceptés PDF, JPG ou PNG.";
            $messagesPieces["documents.$type.max"] = "{$libelle} : le fichier ne doit pas dépasser 5 Mo.";
            $messagesPieces["documents.$type.uploaded"] = "{$libelle} : l'envoi du fichier a échoué. Réessayez.";
        }

        $donnees = $request->validate([
            ...$reglesPieces,
            'nom_entreprise'   => 'required|string|max:255',
            'forme_juridique'  => ['required', Rule::in(array_keys(Kyc::FORMES))],
            'secteur_activite' => 'required|string|max:100',
            'localisation'     => 'required|string|max:100',
            'pays'             => ['required', 'string', Rule::in(\App\Support\ProfilCandidat::PAYS)],
            'adresse_siege'    => 'required|string|max:255',
            'site_web'         => 'nullable|url|max:255',
            'contact'          => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 ]{8,20}$/', 'unique:entreprises,contact'],
            'rccm'             => [Rule::requiredIf(!$sansRccmNif), 'nullable', 'string', 'max:60', Kyc::REGLE_IDENTIFIANT, 'unique:entreprises,rccm'],
            'nif'              => [Rule::requiredIf(!$sansRccmNif), 'nullable', 'string', 'max:30', Kyc::REGLE_IDENTIFIANT, 'unique:entreprises,nif'],
            'numero_agrement'  => [Rule::requiredIf($forme === 'ong'), 'nullable', 'string', 'max:60', Kyc::REGLE_IDENTIFIANT, 'unique:entreprises,numero_agrement'],
            'resp_prenom'      => 'required|string|max:100',
            'resp_nom'         => 'required|string|max:100',
            'resp_fonction'    => 'required|string|max:100',
            'resp_email'       => 'required|email|max:255',
            'resp_telephone'   => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 ]{8,20}$/'],
            'resp_representant_legal' => 'required|boolean',
            'email'            => 'required|string|email|max:255|unique:users',
            'password'         => 'required|string|min:8',
            'cgu'              => Conditions::REGLE,
        ], [
            ...$messagesPieces,
            'cgu.accepted'           => Conditions::MESSAGE,
            'pays.required'          => 'Indiquez le pays du siège de l\'entreprise.',
            'pays.in'                => 'Choisissez un pays dans la liste.',
            'rccm.unique'            => 'Ce numéro de registre du commerce est déjà utilisé par une entreprise inscrite.',
            'nif.unique'             => 'Ce numéro fiscal est déjà utilisé par une entreprise inscrite.',
            'numero_agrement.unique' => 'Ce numéro d\'agrément est déjà utilisé.',
            'contact.unique'         => 'Ce numéro de téléphone est déjà utilisé.',
            'email.unique'           => 'Cet email est déjà enregistré.',
            'rccm.required'          => 'Le numéro du registre du commerce (RCCM ou équivalent) est obligatoire pour cette forme juridique.',
            'nif.required'           => "Le numéro d'identification fiscale (NIF ou équivalent) est obligatoire pour cette forme juridique.",
            'numero_agrement.required' => 'Le numéro d\'agrément est obligatoire pour une ONG ou une association.',
            'rccm.regex'             => 'Numéro du registre du commerce invalide (lettres, chiffres, points, tirets ou barres obliques).',
            'nif.regex'              => 'Numéro fiscal invalide (lettres, chiffres, points, tirets ou barres obliques).',
        ]);

        $chemins = []; // fichiers déjà écrits, supprimés si l'inscription échoue
        try {
            DB::beginTransaction();

            $user = User::create([
                'email'    => $donnees['email'],
                'password' => Hash::make($donnees['password']),
                'role'     => 'entreprise',
            ]);
            $user->forceFill(Conditions::acceptation())->save();

            $entreprise = Entreprise::create([
                ...collect($donnees)->except(['email', 'password', 'cgu', 'documents'])->all(),
                'user_id' => $user->id,
                'statut'  => 'brouillon', // email à vérifier, puis envoi à l'admin
            ]);
            $entreprise->tracer('inscription', 'Compte créé avec ses pièces justificatives.', $user->id);

            foreach ($request->file('documents', []) as $type => $fichier) {
                if (!array_key_exists($type, Kyc::TYPES_DOCUMENTS) || !$fichier) {
                    continue;
                }
                $chemin = \App\Support\Fichiers::enregistrer($fichier, "kyc/{$entreprise->id}", DossierEntrepriseController::DISQUE);
                $chemins[] = $chemin;
                DocumentEntreprise::create([
                    'entreprise_id' => $entreprise->id,
                    'type' => $type,
                    'chemin' => $chemin,
                    'nom_original' => mb_substr($fichier->getClientOriginalName(), 0, 200),
                    'mime' => $fichier->getMimeType(),
                    'taille' => $fichier->getSize(),
                    'statut' => 'en_attente',
                ]);
                $entreprise->tracer('document_depose', Kyc::TYPES_DOCUMENTS[$type], $user->id);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            foreach ($chemins as $chemin) {
                Storage::disk(DossierEntrepriseController::DISQUE)->delete($chemin);
            }
            Log::error('Inscription entreprise échouée', ['exception' => $e]);
            if ($e instanceof \App\Exceptions\FichierNonEnregistre) {
                return $e->render();
            }
            return response()->json(['message' => "Erreur lors de l'enregistrement. Veuillez réessayer."], 500);
        }

        // Inscription avec Google : l'email est déjà vérifié, le dossier part à l'admin
        if ($google) {
            $this->terminerInscriptionGoogle($user, $google, (string) $request->input('google_inscription'));
            return $this->apresVerificationEntreprise($entreprise->fresh())->setStatusCode(201);
        }

        // Vérification de l'email : même code à 6 chiffres que la connexion
        try {
            $challenge = $this->otp->demarrer($user);
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'message' => "Dossier enregistré, mais le code n'a pas pu être envoyé. Connectez-vous depuis l'espace professionnel pour en recevoir un.",
            ], 201);
        }

        return response()->json([
            'message'      => 'Dossier enregistré. Saisissez le code envoyé par email pour confirmer votre adresse.',
            'otp_requis'   => true,
            'challenge'    => $challenge,
            'email_masque' => OtpConnexionService::masquerEmail($user->email),
            'expire_dans'  => OtpConnexionService::DUREE_MINUTES * 60,
            'renvoi_dans'  => OtpConnexionService::DELAI_RENVOI_SECONDES,
        ], 201);
    }

    /** Connexion refusée à une entreprise dont le dossier n'est pas (encore) validé. */
    private function refusEntrepriseNonValidee(Entreprise $e)
    {
        if ($e->statut === 'a_completer') {
            // Lien expiré (ou jamais reçu) : le mot de passe est bon, on en renvoie un nouveau
            $renvoye = false;
            if (!LienDossier::valable($e)) {
                $renvoye = NotificationEntreprise::envoyer($e, 'a_completer', $e->motif_decision,
                    KycAdminController::piecesACorriger($e), LienDossier::creer($e));
            }
            return response()->json([
                'error' => $renvoye
                    ? 'Votre dossier est à compléter. Nous venons de vous renvoyer par email le lien pour le compléter.'
                    : 'Votre dossier est à compléter : utilisez le lien reçu par email (valable 7 jours).',
                'statut_entreprise' => 'a_completer',
            ], 403);
        }
        if ($e->statut === 'bloque') {
            return response()->json([
                'error' => 'Votre compte entreprise est bloqué.' . ($e->motif_decision ? " Motif : {$e->motif_decision}" : '')
                    . " Si vous pensez qu'il s'agit d'une erreur, répondez à l'email reçu.",
                'statut_entreprise' => 'bloque',
            ], 403);
        }
        if ($e->statut === 'annuler') {
            return response()->json([
                'error' => "Votre demande d'inscription n'a pas été acceptée." . ($e->motif_decision ? " Motif : {$e->motif_decision}" : ''),
                'statut_entreprise' => 'annuler',
            ], 403);
        }
        return response()->json([
            'error' => "Votre compte est en cours de vérification. Vous recevrez un email dès qu'il sera validé (sous 48 h).",
            'statut_entreprise' => $e->statut,
        ], 403);
    }

    /* ------------------------------------------------------------------
     | Connexion et inscription avec Google (candidats et entreprises)
     * ------------------------------------------------------------------ */

    /** Départ vers Google depuis la page de connexion ou d'inscription. */
    public function redirectionGoogle(Request $request, ConnexionGoogle $google)
    {
        $espace = $request->query('espace');
        if (!in_array($espace, ConnexionGoogle::ESPACES, true)) {
            return response()->json(['error' => "La connexion Google n'est pas proposée ici."], 422);
        }
        $offre = filter_var($request->query('offre'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        [$etat, $nonce] = $google->etat($espace, $offre);
        $url = Socialite::driver('google')->stateless()
            ->with(['state' => $etat, 'prompt' => 'select_account'])
            ->redirect()->getTargetUrl();

        return redirect()->away($url)->withCookie(cookie(
            ConnexionGoogle::TEMOIN, $nonce, 10, '/api/auth/google', null,
            $request->isSecure() || app()->isProduction(), true, false, 'Lax'
        ));
    }

    /** Retour de Google : la page reçoit un code à usage unique (connexion) ou d'inscription. */
    public function retourGoogle(Request $request, ConnexionGoogle $google)
    {
        $etat = $google->lireEtat($request->query('state'), $request->cookie(ConnexionGoogle::TEMOIN));
        $espace = $etat['espace'] ?? 'candidat';
        $base = config('app.front_url') . ($espace === 'pro' ? '/pro' : '');
        $aller = fn (string $chemin) => redirect()->away($base . $chemin)->withoutCookie(ConnexionGoogle::TEMOIN, '/api/auth/google');

        if (!$etat) {
            return $aller('/connexion?google_erreur=echec');
        }
        if ($request->filled('error')) {
            return $aller('/connexion?google_erreur=annule');
        }
        try {
            $compte = Socialite::driver('google')->stateless()->user();
        } catch (\Throwable $e) {
            report($e);
            return $aller('/connexion?google_erreur=echec');
        }
        if (!$compte->getEmail() || !ConnexionGoogle::emailVerifie($compte)) {
            return $aller('/connexion?google_erreur=email_non_verifie');
        }
        try {
            $user = $google->compte($compte);
        } catch (\DomainException) {
            return $aller('/connexion?google_erreur=admin');
        }

        return $user
            ? $aller('/connexion?google=' . $google->codeConnexion($user))
            // Pages d'inscription du front : /InscriptionEtudiant (candidats), /pro/inscription (entreprises)
            : redirect()->away(config('app.front_url') . ($espace === 'pro' ? '/pro/inscription' : '/InscriptionEtudiant')
                . '?google_inscription=' . $google->codeInscription($compte, $espace, $etat['offre']))
                ->withoutCookie(ConnexionGoogle::TEMOIN, '/api/auth/google');
    }

    /** La page échange le code contre le jeton, avec les mêmes contrôles que le mot de passe. */
    public function connexionGoogle(Request $request, ConnexionGoogle $google)
    {
        $request->validate([
            'code' => 'required|string|max:100',
            'espace' => ['required', Rule::in(ConnexionGoogle::ESPACES)],
        ]);
        $user = $google->prendreConnexion((string) $request->input('code'));
        if (!$user) {
            return response()->json(['error' => 'Cette connexion Google a expiré. Recommencez.', 'recommencer' => true], 410);
        }
        if ($user->role === 'admin' || $this->application->concerne($user)) {
            return response()->json(['error' => "Ce compte se connecte avec son mot de passe et son application d'authentification."], 403);
        }
        if ($refus = $this->refusAcces($user, (string) $request->input('espace'))) {
            return $refus;
        }
        // Google a vérifié l'adresse : même effet que le code reçu par email
        if (!$user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
        if ($user->role === 'entreprise' && $user->entreprise && $user->entreprise->statut !== 'valider') {
            return $this->apresVerificationEntreprise($user->entreprise);
        }

        return $this->reponseJeton($user);
    }

    /** Ce que Google a donné, pour pré-remplir le formulaire d'inscription. */
    public function inscriptionGoogle(string $code, ConnexionGoogle $google)
    {
        $d = $google->inscription($code);
        if (!$d) {
            return response()->json(['error' => 'Cette inscription avec Google a expiré. Recommencez.', 'recommencer' => true], 410);
        }
        return response()->json(collect($d)->only(['email', 'prenom', 'nom', 'espace', 'offre']));
    }

    /** Mon profil : détacher Google (seulement si le titulaire a choisi un mot de passe). */
    public function detacherGoogle(Request $request)
    {
        $user = $request->user();
        if (!$user->mot_de_passe_choisi) {
            return response()->json(['message' => "Choisissez d'abord un mot de passe : sans lui, vous ne pourriez plus vous connecter."], 422);
        }
        $user->forceFill(['google_id' => null])->save();
        return response()->json(['message' => 'Votre compte Google est détaché. Connectez-vous désormais avec votre email et votre mot de passe.']);
    }

    /**
     * Inscription demandée avec un code Google : null sans Google, réponse 410 si le code
     * n'est plus valable, sinon ce que Google a donné (email repris, mot de passe aléatoire).
     */
    private function inscriptionGoogleDemandee(Request $request, string $espace): array|\Illuminate\Http\JsonResponse|null
    {
        if (!$request->filled('google_inscription')) {
            return null;
        }
        $d = app(ConnexionGoogle::class)->inscription((string) $request->input('google_inscription'));
        if (!$d || $d['espace'] !== $espace) {
            return response()->json(['error' => 'Cette inscription avec Google a expiré. Recommencez.', 'recommencer' => true], 410);
        }
        $request->merge([
            'email' => $d['email'],
            'password' => Str::random(40),
            ...($d['offre'] && !$request->filled('offre_origine') ? ['offre_origine' => $d['offre']] : []),
        ]);
        return $d;
    }

    private function terminerInscriptionGoogle(User $user, array $google, string $code): void
    {
        $service = app(ConnexionGoogle::class);
        $service->relierNouveauCompte($user, $google);
        $service->oublierInscription($code);
    }

    /** Jeton de connexion et ce que la page doit savoir du compte (code saisi ou Google). */
    private function reponseJeton(User $user, ?array $codesSecours = null): \Illuminate\Http\JsonResponse
    {
        $token = Auth::login($user);
        // Lot 5.1 : connexion notée dans l'historique de l'entreprise (propriétaire ou membre)
        if ($user->role === 'entreprise') {
            \App\Services\Historique::noter($user->entreprise, 'connexion', null, [], $user);
        }

        return response()->json([
            'message' => 'Connexion réussie',
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => Auth::factory()->getTTL() * 60,
            'role' => $user->role,
            'email' => $user->email,
            // Entreprise : "valider" donne accès à l'espace pro, sinon seulement à "Mon dossier"
            'statut_entreprise' => $user->role === 'entreprise' ? $user->entreprise?->statut : null,
            // Lot 4.1 : rôle et permissions dans l'entreprise (propriétaire ou membre)
            'droits' => $user->role === 'entreprise' && $user->entreprise ? \App\Services\Membres::droits($user) : null,
            // Nouvelle version des conditions (ou compte créé avant) : à accepter
            'cgu_a_accepter' => $user->cgu_version !== Conditions::VERSION,
            // Application configurée à l'instant : codes de secours, montrés une seule fois
            'codes_secours' => $codesSecours,
        ], 200);
    }

    /**
     * Ce qui empêche ce compte de se connecter depuis cet espace (mot de passe ou Google) ;
     * null s'il peut continuer. Une entreprise « brouillon » continue : le code (ou Google)
     * vérifie son email.
     */
    private function refusAcces(User $user, string $espace): ?\Illuminate\Http\JsonResponse
    {
        // Trois portails distincts : chaque compte ne se connecte que depuis le sien
        //   candidat -> /connexion | pro -> /pro/connexion | admin -> /back-office/connexion
        $espaceDuCompte = self::ESPACE_PAR_ROLE[$user->role] ?? null;
        if ($espaceDuCompte !== $espace) {
            // Admin (ou portail admin) : réponse neutre, on ne révèle rien du back-office
            if ($user->role === 'admin' || $espace === 'admin' || !$espaceDuCompte) {
                return response()->json(['error' => 'Email ou mot de passe incorrect'], 401);
            }
            $message = $espaceDuCompte === 'pro'
                ? "Ce compte est un compte entreprise : connectez-vous depuis l'espace professionnel."
                : "Ce compte est un compte candidat : connectez-vous depuis la page de connexion candidat.";
            return response()->json(['error' => $message, 'espace_attendu' => $espaceDuCompte], 403);
        }

        // Lot 4.1 : membre retiré (ou invitation pas encore acceptée)
        if ($user->role === 'entreprise' && !$user->getRelationValue('entreprise') && $user->membre && !$user->membreActif()) {
            return response()->json(['error' => "Votre accès à l'espace de cette entreprise a été retiré.", 'acces_retire' => true], 403);
        }

        if ($user->role === 'entreprise' && !$user->entreprise) {
            return response()->json(['error' => 'Compte entreprise incomplet. Contactez l\'administrateur.'], 403);
        }

        // Lot A3.2 : compte candidat bloqué par l'admin
        if ($user->estBloque()) {
            return response()->json(['error' => self::messageCompteBloque($user), 'compte_bloque' => true], 403);
        }

        // Une entreprise ne se connecte qu'APRÈS la validation de son dossier par l'admin.
        // (Le mot de passe est vérifié avant : rien n'est révélé à un inconnu.)
        // Seule exception : "brouillon" = email pas encore vérifié, le code sert à le vérifier.
        if ($user->role === 'entreprise' && !in_array($user->entreprise->statut, ['valider', 'brouillon'], true)) {
            return $this->refusEntrepriseNonValidee($user->entreprise);
        }

        return null;
    }

    /** Code saisi par une entreprise non validée : son email est vérifié, son dossier part à l'admin. */
    private function apresVerificationEntreprise(Entreprise $e)
    {
        if ($e->statut === 'brouillon') {
            [$champs, $pieces] = DossierEntrepriseController::manques($e);
            if ($champs || $pieces) {
                // Ne devrait pas arriver (pièces obligatoires à l'inscription) : lien pour compléter
                $e->update(['statut' => 'a_completer']);
                $e->tracer('complements_demandes', 'Dossier incomplet à l\'inscription.');
                NotificationEntreprise::envoyer($e, 'a_completer', null, KycAdminController::piecesACorriger($e), LienDossier::creer($e));
                return response()->json([
                    'message' => 'Email vérifié. Il manque des éléments à votre dossier : un lien pour le compléter vous a été envoyé par email.',
                    'verification_entreprise' => true,
                    'statut_entreprise' => 'a_completer',
                ], 200);
            }
            DossierEntrepriseController::transmettre($e, false);
        }

        return response()->json([
            'message' => "Email vérifié. Votre compte est en cours de vérification : vous recevrez un email dès qu'il sera validé (sous 48 h).",
            'verification_entreprise' => true,
            'statut_entreprise' => $e->fresh()->statut,
        ], 200);
    }
}
