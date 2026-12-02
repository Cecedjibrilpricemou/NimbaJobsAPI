<?php

namespace App\Http\Controllers;

use App\Models\OtpConnexion;
use App\Models\User;
use App\Services\OtpConnexionService;
use App\Services\ReinitialisationMotDePasseService as Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Mot de passe oublié :
 *   POST mot-de-passe/oublie        { email }                        -> code par email
 *   POST mot-de-passe/verifier      { challenge, code }              -> jeton (15 min)
 *   POST mot-de-passe/renvoyer      { challenge }                    -> nouveau code
 *   POST mot-de-passe/reinitialiser { jeton, password, password_confirmation }
 *
 * Anti-énumération : la réponse de la 1re étape est la même que l'email
 * existe ou non (un challenge factice est renvoyé pour un email inconnu).
 * Sinon, n'importe qui pourrait tester si une adresse est inscrite.
 */
class MotDePasseOublieController extends Controller
{
    public function __construct(private Service $service) {}

    public function demander(Request $request)
    {
        $request->validate(
            ['email' => 'required|email|max:255'],
            ['email.required' => 'Saisissez votre adresse email.', 'email.email' => 'Adresse email invalide.']
        );

        $email = strtolower(trim($request->input('email')));
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        $challenge = Str::random(64); // factice si l'email est inconnu
        if ($user) {
            try {
                $challenge = $this->service->demarrer($user);
            } catch (\Throwable $e) {
                report($e);
                return response()->json(['error' => "Le code n'a pas pu être envoyé. Réessayez dans un instant."], 503);
            }
        }

        return response()->json([
            'message'      => 'Si un compte existe avec cette adresse, un code à 6 chiffres vient d\'y être envoyé.',
            'challenge'    => $challenge,
            'email_masque' => OtpConnexionService::masquerEmail($email),
            'expire_dans'  => Service::DUREE_MINUTES * 60,
            'renvoi_dans'  => Service::DELAI_RENVOI_SECONDES,
        ], 202);
    }

    public function verifier(Request $request)
    {
        $request->validate(
            ['challenge' => 'required|string', 'code' => ['required', 'regex:/^[0-9]{6}$/']],
            ['code.required' => 'Saisissez le code reçu par email.', 'code.regex' => 'Le code contient 6 chiffres.']
        );

        $demande = $this->service->trouverParChallenge($request->input('challenge'));

        // Email inconnu (challenge factice) : même réponse qu'un code faux
        if (!$demande) {
            return response()->json(['error' => 'Code incorrect.', 'essais_restants' => null], 422);
        }
        if ($demande->jeton_hash) {
            return response()->json(['error' => 'Ce code a déjà été utilisé. Recommencez la demande.', 'recommencer' => true], 410);
        }
        if ($demande->expire_le->isPast()) {
            $demande->delete();
            return response()->json(['error' => 'Le code a expiré. Recommencez la demande.', 'recommencer' => true], 410);
        }

        if (!Hash::check($request->input('code'), $demande->code_hash)) {
            $demande->increment('tentatives');
            $restants = Service::ESSAIS_MAX - $demande->tentatives;
            if ($restants <= 0) {
                $demande->delete();
                return response()->json(['error' => 'Trop d\'essais incorrects. Recommencez la demande.', 'recommencer' => true], 410);
            }
            return response()->json([
                'error' => "Code incorrect. Il vous reste {$restants} essai" . ($restants > 1 ? 's' : '') . '.',
                'essais_restants' => $restants,
            ], 422);
        }

        return response()->json([
            'message'     => 'Code vérifié. Choisissez votre nouveau mot de passe.',
            'jeton'       => $this->service->emettreJeton($demande),
            'expire_dans' => Service::DUREE_JETON_MINUTES * 60,
        ]);
    }

    public function renvoyer(Request $request)
    {
        $request->validate(['challenge' => 'required|string']);
        $demande = $this->service->trouverParChallenge($request->input('challenge'));

        // Email inconnu : on simule un renvoi réussi (anti-énumération)
        if (!$demande) {
            return response()->json([
                'message' => 'Un nouveau code a été envoyé.',
                'expire_dans' => Service::DUREE_MINUTES * 60,
                'renvoi_dans' => Service::DELAI_RENVOI_SECONDES,
            ]);
        }
        if ($demande->jeton_hash || $demande->renvois >= Service::RENVOIS_MAX) {
            return response()->json(['error' => 'Nombre maximal de renvois atteint. Recommencez la demande.', 'recommencer' => true], 429);
        }
        if (($attente = $this->service->attenteRenvoi($demande)) > 0) {
            return response()->json(['error' => "Patientez {$attente} s avant de demander un nouveau code.", 'renvoi_dans' => $attente], 429);
        }

        try {
            $this->service->renvoyer($demande);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['error' => "Le code n'a pas pu être envoyé. Réessayez dans un instant."], 503);
        }

        return response()->json([
            'message' => 'Un nouveau code a été envoyé.',
            'expire_dans' => Service::DUREE_MINUTES * 60,
            'renvoi_dans' => Service::DELAI_RENVOI_SECONDES,
        ]);
    }

    public function reinitialiser(Request $request)
    {
        $request->validate([
            'jeton'    => 'required|string',
            'password' => 'required|string|min:8|max:255|confirmed',
        ], [
            'password.required'  => 'Choisissez un nouveau mot de passe.',
            'password.min'       => 'Le mot de passe doit contenir au moins 8 caractères.',
            'password.confirmed' => 'Les deux mots de passe ne correspondent pas.',
        ]);

        $demande = $this->service->trouverParJeton($request->input('jeton'));
        if (!$demande || !$demande->user || $demande->jeton_expire_le?->isPast()) {
            $demande?->delete();
            return response()->json(['error' => 'Le délai pour changer le mot de passe est dépassé. Recommencez la demande.', 'recommencer' => true], 410);
        }

        $user = $demande->user;
        if (Hash::check($request->input('password'), $user->password)) {
            return response()->json(['errors' => ['password' => ['Choisissez un mot de passe différent de l\'ancien.']]], 422);
        }

        $user->update(['password' => Hash::make($request->input('password'))]);

        // Usage unique ; et on annule une éventuelle connexion en attente
        $demande->delete();
        OtpConnexion::where('user_id', $user->id)->delete();

        return response()->json([
            'message' => 'Votre mot de passe a été modifié. Vous pouvez vous connecter.',
            'email'   => $user->email,
            // Portail de connexion à rouvrir (candidat, pro ou admin)
            'espace'  => AuthController::ESPACE_PAR_ROLE[$user->role] ?? 'candidat',
        ]);
    }
}
