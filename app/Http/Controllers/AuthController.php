<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Entreprise;
use App\Models\Profile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\OtpConnexionService;
use App\Services\NotificationEntreprise;
use App\Support\Kyc;
use App\Support\ProfilCandidat;
use App\Support\Conditions;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    /** Portail de connexion de chaque rôle */
    public const ESPACE_PAR_ROLE = ['etudiant' => 'candidat', 'entreprise' => 'pro', 'admin' => 'admin'];

    public function __construct(private OtpConnexionService $otp) {}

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

   public function listeEtudiant()
{
    // Récupère les utilisateurs avec le rôle "etudiant" et leurs profils associés
    // Lot 4 : + filière, niveau, établissement et date d'inscription (écran admin)
    $etudiants = User::where('role', 'etudiant')
        ->with(['profile:id,user_id,type_profil,pays,nom,prenom,filiere,faculte,niveau_etude,etablissement,domaine,annee_diplome,poste,experience,telephone'])
        // select() AVANT withCount() : dans l'autre ordre, select() écrase la
        // colonne "candidatures_count" ajoutée par withCount() (toujours 0).
        ->select('id', 'email', 'role', 'created_at')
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
        ->with(['entreprise:id,user_id,nom_entreprise,contact,secteur_activite,localisation,pays,statut'])
        ->select('id', 'email', 'role', 'created_at')
        ->latest()
        ->get();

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
        // 1. Validation des données de l'étudiant
        // Étudiant, jeune diplômé ou professionnel : chacun renseigne dès
        // l'inscription les informations propres à son profil.
        $type = in_array($request->input('type_profil'), Profile::TYPES, true) ? $request->input('type_profil') : 'etudiant';
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8',
            'type_profil' => ['required', Rule::in(Profile::TYPES)],
            'cgu' => Conditions::REGLE,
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
            $user->forceFill(Conditions::acceptation())->save();

            // 3. Profil créé avec l'identité et les informations propres au type
            // (CV, compétences, présentation sont complétés dans "Mon profil")
            Profile::create([
                ...collect($validator->validated())->except(['email', 'password', 'cgu'])->all(),
                'user_id' => $user->id,
            ]);
            
            // Valide la transaction si tout a réussi
            DB::commit();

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
        $espaceDuCompte = self::ESPACE_PAR_ROLE[$user->role] ?? null;
        if ($espaceDuCompte !== $espace) {
            Auth::logout();
            // Admin (ou portail admin) : réponse neutre, on ne révèle rien du back-office
            if ($user->role === 'admin' || $espace === 'admin' || !$espaceDuCompte) {
                return response()->json(['error' => 'Email ou mot de passe incorrect'], 401);
            }
            $message = $espaceDuCompte === 'pro'
                ? "Ce compte est un compte entreprise : connectez-vous depuis l'espace professionnel."
                : "Ce compte est un compte candidat : connectez-vous depuis la page de connexion candidat.";
            return response()->json(['error' => $message, 'espace_attendu' => $espaceDuCompte], 403);
        }

        // KYC : une entreprise non encore validée peut se connecter, mais
        // n'accède qu'à "Mon dossier" (pièces, suivi) ; publier reste réservé
        // aux comptes validés (middleware "entreprise" / "adminentreprise").
        if ($user->role === 'entreprise' && !$user->entreprise) {
            Auth::logout();
            return response()->json(['error' => 'Compte entreprise incomplet. Contactez l\'administrateur.'], 403);
        }

        // Double authentification : le mot de passe est bon, mais le jeton
        // n'est délivré qu'après saisie du code envoyé par email.
        Auth::logout(); // invalide le jeton généré par Auth::attempt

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
        $request->validate(
            ['challenge' => 'required|string', 'code' => ['required', 'regex:/^[0-9]{6}$/']],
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

        if (!Hash::check($request->input('code'), $otp->code_hash)) {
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

        // Code reçu par email et saisi : l'adresse est vérifiée
        if (!$user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $token = Auth::login($user);

        return response()->json([
            'message' => 'Connexion réussie',
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => Auth::factory()->getTTL() * 60,
            'role' => $user->role,
            'email' => $user->email,
            // Entreprise : "valider" donne accès à l'espace pro, sinon seulement à "Mon dossier"
            'statut_entreprise' => $user->role === 'entreprise' ? $user->entreprise?->statut : null,
            // Nouvelle version des conditions (ou compte créé avant) : à accepter
            'cgu_a_accepter' => $user->cgu_version !== Conditions::VERSION,
        ], 200);
    }

    /** Renvoi d'un nouveau code (après 60 s, 3 fois maximum). */
    public function renvoyerOtp(Request $request)
    {
        $request->validate(['challenge' => 'required|string']);

        $otp = $this->otp->trouver($request->input('challenge'));
        if (!$otp || !$otp->user) {
            return response()->json(['error' => 'Cette demande de connexion n\'est plus valide. Reconnectez-vous.', 'recommencer' => true], 410);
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
     * Inscription d'une entreprise — KYC.
     *  - informations légales (forme juridique, RCCM / NIF ou agrément, siège)
     *    et responsable du compte (nom, prénom, fonction, email, téléphone) ;
     *  - le compte est créé en "brouillon" : l'entreprise vérifie son email
     *    (code à 6 chiffres), puis dépose ses pièces dans "Mon dossier" et
     *    le soumet ; l'admin l'examine avant de l'activer.
     * Réponse identique à la connexion (challenge du code) : le front enchaîne
     * sur la page de saisie du code.
     */
    public function registerEntreprise(Request $request)
    {
        $forme = $request->input('forme_juridique');
        $donnees = $request->validate([
            'nom_entreprise'   => 'required|string|max:255',
            'forme_juridique'  => ['required', Rule::in(array_keys(Kyc::FORMES))],
            'secteur_activite' => 'required|string|max:100',
            'localisation'     => 'required|string|max:100',
            'pays'             => ['required', 'string', Rule::in(\App\Support\ProfilCandidat::PAYS)],
            'adresse_siege'    => 'required|string|max:255',
            'site_web'         => 'nullable|url|max:255',
            'contact'          => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 ]{8,20}$/', 'unique:entreprises,contact'],
            'rccm'             => [Rule::requiredIf(!in_array($forme, ['ong', 'public'], true)), 'nullable', 'string', 'max:60', Kyc::REGLE_IDENTIFIANT, 'unique:entreprises,rccm'],
            'nif'              => [Rule::requiredIf(!in_array($forme, ['ong', 'public'], true)), 'nullable', 'string', 'max:30', Kyc::REGLE_IDENTIFIANT, 'unique:entreprises,nif'],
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

        try {
            DB::beginTransaction();

            $user = User::create([
                'email'    => $donnees['email'],
                'password' => Hash::make($donnees['password']),
                'role'     => 'entreprise',
            ]);
            $user->forceFill(Conditions::acceptation())->save();

            $entreprise = Entreprise::create([
                ...collect($donnees)->except(['email', 'password', 'cgu'])->all(),
                'user_id' => $user->id,
                'statut'  => 'brouillon', // dossier pas encore soumis
            ]);
            $entreprise->tracer('inscription', 'Compte créé, dossier à compléter.', $user->id);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Inscription entreprise échouée', ['exception' => $e]);
            return response()->json(['message' => "Erreur lors de l'enregistrement. Veuillez réessayer."], 500);
        }

        // Vérification de l'email : même code à 6 chiffres que la connexion
        try {
            $challenge = $this->otp->demarrer($user);
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'message' => "Compte créé, mais le code n'a pas pu être envoyé. Connectez-vous depuis l'espace professionnel pour en recevoir un.",
            ], 201);
        }

        return response()->json([
            'message'      => 'Compte créé. Saisissez le code envoyé par email pour continuer.',
            'otp_requis'   => true,
            'challenge'    => $challenge,
            'email_masque' => OtpConnexionService::masquerEmail($user->email),
            'expire_dans'  => OtpConnexionService::DUREE_MINUTES * 60,
            'renvoi_dans'  => OtpConnexionService::DELAI_RENVOI_SECONDES,
        ], 201);
    }
}
