<?php

namespace App\Services;

use App\Mail\EntrepriseAVerifier;
use App\Mail\StatutCompteEntreprise;
use App\Models\Entreprise;
use App\Models\User;
use App\Support\Kyc;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\Mail;

/**
 * Envoie l'email de suivi du compte entreprise (en cours / validé / refusé).
 * Un échec d'envoi n'annule jamais l'action (inscription, validation…) :
 * il est consigné dans le journal et signalé dans la réponse de l'API.
 */
class NotificationEntreprise
{
    /** Adresse de connexion de l'espace professionnel (site Angular). */
    public static function lienConnexion(string $email): string
    {
        return config('app.front_url') . '/pro/connexion?email=' . urlencode($email);
    }

    /**
     * @param string|null $lien adresse du bouton (ex. lien personnel « compléter mon dossier »),
     *                          sinon l'adresse de connexion de l'espace professionnel
     * @return bool true si l'email a été mis en file d'envoi (envoyé en arrière-plan par le worker)
     */
    public static function envoyer(Entreprise $entreprise, string $statut, ?string $motif = null, array $aCorriger = [], ?string $lien = null): bool
    {
        $user = $entreprise->user;
        if (!$user) {
            return false;
        }
        try {
            Mail::to($user->email)->send(new StatutCompteEntreprise(
                $statut,
                $entreprise->nom_entreprise,
                ParametresSite::tous()['nom_plateforme'] ?? config('app.name'),
                $lien ?? self::lienConnexion($user->email),
                $motif,
                $aCorriger,
            ));
            return true;
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }

    /** Prévient les admins qu'un dossier attend leur vérification (nouveau ou complété). */
    public static function prevenirAdmins(Entreprise $entreprise, bool $complete = false): void
    {
        $admins = User::where('role', 'admin')->pluck('email')->filter()->all();
        if (!$admins) {
            return;
        }
        try {
            foreach ($admins as $email) {
                Mail::to($email)->send(new EntrepriseAVerifier(
                    $entreprise->nom_entreprise,
                    Kyc::FORMES[$entreprise->forme_juridique] ?? (string) $entreprise->forme_juridique,
                    (string) $entreprise->pays,
                    ParametresSite::tous()['nom_plateforme'] ?? config('app.name'),
                    config('app.front_url') . '/admin/entreprises/' . $entreprise->user_id,
                    $complete,
                ));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
