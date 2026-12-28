<?php

namespace App\Http\Controllers;

use App\Mail\EmailSimple;
use App\Models\User;
use App\Services\ApplicationAuthentification;
use App\Support\ParametresSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Paramètres > Sécurité : application d'authentification des admins.
 *
 *  - un interrupteur l'exige pour tous les admins (désactivé par défaut) ;
 *  - chaque changement se confirme avec le mot de passe et le code de
 *    l'application de l'admin (qui la configure d'abord s'il ne l'a pas) ;
 *  - dès l'activation (ou la désactivation), un email part à chaque autre admin ;
 *  - téléphone perdu : un autre admin remet son application à zéro.
 *
 * Mot de passe ou code faux : 422 (pas 401, qui fermerait la session).
 */
class SecuriteAdminController extends Controller
{
    public function __construct(private ApplicationAuthentification $application) {}

    public function index(): JsonResponse
    {
        /** @var User $moi */
        $moi = Auth::user();

        return response()->json([
            'application_exigee' => $this->application->exigee(),
            'moi' => [
                'application_configuree'  => ApplicationAuthentification::estConfiguree($moi),
                'codes_secours_restants'  => ApplicationAuthentification::codesSecoursRestants($moi),
            ],
            'admins' => $this->autresAdmins($moi)->map(fn (User $a) => [
                'id'                     => $a->id,
                'email'                  => $a->email,
                'application_configuree' => ApplicationAuthentification::estConfiguree($a),
                'bloque'                 => $a->estBloque(),
            ])->values(),
        ]);
    }

    /** QR code pour configurer sa propre application (avant d'activer l'interrupteur). */
    public function preparerMonApplication(Request $request): JsonResponse
    {
        $request->validate(['mot_de_passe' => 'required|string|max:255'], ['mot_de_passe.required' => 'Saisissez votre mot de passe.']);
        /** @var User $moi */
        $moi = Auth::user();

        if (!Hash::check($request->input('mot_de_passe'), $moi->password)) {
            return $this->refus('Mot de passe incorrect.');
        }
        if (ApplicationAuthentification::estConfiguree($moi)) {
            return response()->json(['error' => 'Votre application est déjà configurée.'], 409);
        }

        return response()->json($this->application->preparer($moi));
    }

    /** Active ou désactive l'application pour tous les admins. */
    public function modifier(Request $request): JsonResponse
    {
        $donnees = $this->validerConfirmation($request, ['application_exigee' => 'required|boolean']);
        /** @var User $moi */
        $moi = Auth::user();

        $confirmation = $this->confirmer($moi, $donnees);
        if ($confirmation instanceof JsonResponse) {
            return $confirmation;
        }

        $exigee = (bool) $donnees['application_exigee'];
        $avant = $this->application->exigee();
        $this->application->definirExigee($exigee);

        $envoyes = 0;
        if ($avant !== $exigee) {
            Log::info('Sécurité : application d\'authentification ' . ($exigee ? 'exigée' : 'retirée') . ' pour les admins', ['admin_id' => $moi->id]);
            $envoyes = $this->prevenirAdmins($moi, $exigee);
        }

        return response()->json([
            'application_exigee' => $exigee,
            'emails_envoyes'     => $envoyes,
            'codes_secours'      => $confirmation ?: null,
        ]);
    }

    /** Nouveaux codes de secours (les anciens ne marchent plus). */
    public function regenererCodesSecours(Request $request): JsonResponse
    {
        $donnees = $this->validerConfirmation($request);
        /** @var User $moi */
        $moi = Auth::user();
        if (!ApplicationAuthentification::estConfiguree($moi)) {
            return response()->json(['error' => 'Configurez d\'abord votre application.'], 409);
        }
        $confirmation = $this->confirmer($moi, $donnees);
        if ($confirmation instanceof JsonResponse) {
            return $confirmation;
        }

        return response()->json(['codes_secours' => $this->application->regenererCodesSecours($moi)]);
    }

    /** Téléphone perdu : l'application d'un autre admin est remise à zéro. */
    public function reinitialiser(Request $request, int $id): JsonResponse
    {
        $donnees = $this->validerConfirmation($request);
        /** @var User $moi */
        $moi = Auth::user();

        $admin = User::where('role', 'admin')->whereKey($id)->first();
        if (!$admin) {
            return response()->json(['error' => 'Administrateur introuvable.'], 404);
        }
        if ($admin->id === $moi->id) {
            return response()->json(['error' => 'Vous ne pouvez pas remettre votre propre application à zéro.'], 422);
        }
        if (!ApplicationAuthentification::estConfiguree($moi)) {
            return response()->json(['error' => 'Configurez d\'abord votre propre application.'], 409);
        }
        $confirmation = $this->confirmer($moi, $donnees);
        if ($confirmation instanceof JsonResponse) {
            return $confirmation;
        }

        $this->application->reinitialiser($admin);
        Log::info('Sécurité : application d\'authentification remise à zéro', ['admin_id' => $moi->id, 'cible_id' => $admin->id]);

        $envoye = $this->envoyer($admin, 'Votre application d\'authentification a été remise à zéro', [
            "Un autre administrateur ({$moi->email}) a remis votre application d'authentification à zéro.",
            'À votre prochaine connexion, vous scannerez un nouveau QR code et recevrez de nouveaux codes de secours.',
            "Vous n'êtes pas à l'origine de cette demande ? Prévenez l'équipe sans attendre.",
        ]);

        return response()->json(['message' => 'Application remise à zéro.', 'email_envoye' => $envoye]);
    }

    // ---------- Outils ----------

    private function validerConfirmation(Request $request, array $regles = []): array
    {
        return $request->validate($regles + [
            'mot_de_passe' => 'required|string|max:255',
            'code'         => ['required', 'string', 'regex:/^([0-9]{6}|[A-Za-z0-9]{5}[ -]?[A-Za-z0-9]{5})$/'],
        ], [
            'mot_de_passe.required' => 'Saisissez votre mot de passe.',
            'code.required'         => 'Saisissez le code de votre application.',
            'code.regex'            => 'Le code contient 6 chiffres.',
        ]);
    }

    /**
     * Mot de passe, puis code de l'application. Pas encore configurée :
     * le premier code juste l'active (codes de secours renvoyés).
     *
     * @return JsonResponse|string[] refus, ou codes de secours (vide si déjà configurée)
     */
    private function confirmer(User $moi, array $donnees): JsonResponse|array
    {
        if (!Hash::check($donnees['mot_de_passe'], $moi->password)) {
            return $this->refus('Mot de passe incorrect.');
        }
        if (ApplicationAuthentification::estConfiguree($moi)) {
            return $this->application->verifier($moi, $donnees['code']) ? [] : $this->refus('Code incorrect ou déjà utilisé.');
        }
        if (!$moi->totp_secret_attente) {
            return response()->json(['error' => "Scannez d'abord le QR code avec votre application."], 409);
        }
        return $this->application->activer($moi, $donnees['code']) ?? $this->refus('Code incorrect. Tapez le code affiché dans votre application.');
    }

    private function refus(string $message): JsonResponse
    {
        return response()->json(['error' => $message, 'errors' => ['confirmation' => [$message]]], 422);
    }

    private function autresAdmins(User $moi)
    {
        return User::where('role', 'admin')->whereKeyNot($moi->id)->orderBy('email')->get();
    }

    /** Un email à chaque autre admin (non bloqué). Renvoie le nombre d'emails partis. */
    private function prevenirAdmins(User $moi, bool $exigee): int
    {
        $envoyes = 0;
        foreach ($this->autresAdmins($moi) as $admin) {
            if ($admin->estBloque()) {
                continue;
            }
            $lignes = $exigee
                ? [
                    "{$moi->email} a rendu l'application d'authentification obligatoire pour les administrateurs.",
                    ApplicationAuthentification::estConfiguree($admin)
                        ? "Votre application est déjà configurée : à votre prochaine connexion, vous taperez son code à la place du code reçu par email."
                        : "À votre prochaine connexion, après votre mot de passe, vous scannerez un QR code avec une application comme Google Authenticator ou Microsoft Authenticator.",
                    "Vous recevrez aussi 10 codes de secours : gardez-les en lieu sûr, ils servent si vous perdez votre téléphone.",
                ]
                : [
                    "{$moi->email} a retiré l'obligation de l'application d'authentification.",
                    'À votre prochaine connexion, vous recevrez de nouveau un code par email.',
                ];
            $titre = $exigee ? "L'application d'authentification devient obligatoire" : 'Retour au code reçu par email';
            if ($this->envoyer($admin, $titre, $lignes)) {
                $envoyes++;
            }
        }
        return $envoyes;
    }

    private function envoyer(User $admin, string $titre, array $lignes): bool
    {
        $plateforme = ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
        try {
            Mail::to($admin->email)->send(new EmailSimple(
                "{$plateforme} : {$titre}", 'Bonjour', $titre, $lignes, $plateforme, 'Back-office',
                'Me connecter', rtrim((string) config('app.front_url'), '/') . '/back-office/connexion',
            ));
            return true;
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }
}
