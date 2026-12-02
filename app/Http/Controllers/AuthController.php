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
        ->with(['profile:id,user_id,nom,prenom,filiere,niveau_etude,etablissement,telephone'])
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
        ->with(['entreprise:id,user_id,nom_entreprise,contact,secteur_activite,localisation,statut'])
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
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8',
            // Priorité 2 : étudiant, jeune diplômé ou professionnel
            'type_profil' => 'sometimes|in:etudiant,diplome,professionnel',
        ], [
            // Vos messages d'erreur personnalisés
            'email.required' => 'L\'email est obligatoire.',
            'email.unique' => 'L\'email existe déjà.',
            'password.required' => 'Le mot de passe est obligatoire.',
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

            // 3. Création du profil Etudiant vide, lié à l'utilisateur
            Profile::create([
                'user_id' => $user->id,
                'type_profil' => $request->input('type_profil', 'etudiant'),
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

        // Une entreprise ne peut se connecter qu'une fois validée par l'admin.
        if ($user->role === 'entreprise') {
            $statut = $user->entreprise?->statut; // "?->" : pas de crash si la fiche manque

            if ($statut !== 'valider') {
                Auth::logout(); // invalide le token qui vient d'être généré

                $message = $statut === 'annuler'
                    ? "Votre demande d'inscription a été refusée. Contactez l'administrateur pour plus d'informations."
                    : "Votre compte est en cours de validation par l'administrateur. Vous serez informé dès son activation.";

                // "error" (et non "message") : c'est la clé lue par le front
                // pour afficher l'erreur sous le champ email.
                return response()->json(['error' => $message, 'statut' => $statut], 403);
            }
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

        // Le statut a pu changer entre les deux étapes (ex. entreprise suspendue)
        if ($user->role === 'entreprise' && $user->entreprise?->statut !== 'valider') {
            return response()->json(['error' => "Votre compte entreprise n'est pas actif.", 'recommencer' => true], 403);
        }

        $token = Auth::login($user);

        return response()->json([
            'message' => 'Connexion réussie',
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => Auth::factory()->getTTL() * 60,
            'role' => $user->role,
            'email' => $user->email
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
    public function registerEntreprise(Request $request)
    {
        
        // 1. Validation des données de l'entreprise
        $validator = Validator::make($request->all(), [
            'nom_entreprise' => 'required|string|max:255',
            'contact' => 'required|string|max:255|unique:entreprises,contact',
            'email' => 'required|string|email|max:255|unique:users',
            'secteur_activite' => 'required|string',
            'password' => 'required|string|min:8',
            'description' => 'nullable|string',
            'logo' => 'nullable|string',
            'linkedin' => 'nullable|url',
            'facebook' => 'nullable|url',
            'instagram' => 'nullable|url',
            'favicon' => 'nullable|string',
        ], [
             // Messages personnalisés pour les règles de validation
            'nom_entreprise.required' => 'Le nom complet est obligatoire.',
            'nom_entreprise.string' => 'Le nom complet doit être une chaîne de caractères.',
            'nom_entreprise.max' => 'Le nom complet ne doit pas dépasser 255 caractères.',

            'contact.unique' => 'Ce contact  est déjà utilisé.',
            'contact.string' => 'Le contact doit être une chaîne de caractères.',
            'contact.max' => 'Le contact ne doit pas dépasser 255 caractères.',

            'email.required' => 'L\'adresse email est obligatoire.',
            'email.string' => 'L\'email doit être une chaîne de caractères.',
            'email.email' => 'Veuillez saisir une adresse email valide.',
            'email.unique' => 'Cet email est déjà enregistré.',
            'email.max' => 'L\'email ne doit pas dépasser 255 caractères.',

            'password.required' => 'Le mot de passe est obligatoire.',
            'password.string' => 'Le mot de passe doit être une chaîne de caractères.',
            'password.min' => 'Le mot de passe doit contenir au moins 8 caractères.',

            'secteur_activite.required' => 'Le secteur d\'activite de l\'entreprise est obligatoire.',
            'secteur_activite.string' => 'Le secteur d\'activite doit être une chaîne de caractères.',
            'description.string'        => 'La description doit être une chaîne de caractères.',
            'logo.string'               => 'Le logo doit être une chaîne de caractères.',
            'linkedin.url'              => 'Le lien LinkedIn doit être une URL valide.',
            'facebook.url'              => 'Le lien Facebook doit être une URL valide.',
            'instagram.url'             => 'Le lien Instagram doit être une URL valide.',
            'favicon.string'            => 'Le favicon doit être une chaîne de caractères.',
        ]);
        
        if ($validator->fails()) {
            return response()->json($validator->errors(), 400);
        }
       try{
            DB::beginTransaction(); // Démarre une transaction

            // 2. Création de l'utilisateur avec le rôle "entreprise"
            $user = User::create([
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'role' => 'entreprise',
            ]);

            // 3. Création du profil spécifique Entreprise
            $entreprise = Entreprise::create([
                'user_id' => $user->id,
                'description' => $request->description,
                'contact' => $request->contact,
                'logo' => $request->logo,
                'nom_entreprise' => $request->nom_entreprise,
                'linkedin' => $request->linkedin,
                'facebook' => $request->facebook,
                'instagram' => $request->instagram,
                'favicon' => $request->favicon,
                'localisation' => $request->adresse ?? $request->localisation,
                'secteur_activite' => $request->secteur_activite,
            ]);

            DB::commit(); // Valide la transaction si tout a réussi

            // Email "inscription reçue, vérification en cours"
            NotificationEntreprise::envoyer($entreprise, 'en_cours');

            // SÉCURITÉ : on ne délivre PAS de token ici. Le compte doit d'abord
            // être validé par l'admin ; l'entreprise se connectera ensuite via /login.
            return response()->json([
                'message' => "Inscription effectuée. Votre compte sera activé après validation par l'administrateur.",
                'statut' => 'en_cours',
            ], 201);
        }
        catch (\Exception $e) {
            // Annule toutes les créations en cas d'erreur
            DB::rollBack();
            Log::error('Inscription entreprise échouée', ['exception' => $e]);
            return response()->json([
                'message' => "Erreur lors de l'enregistrement. Veuillez réessayer.",
            ], 500);
        }
    }
    
}
