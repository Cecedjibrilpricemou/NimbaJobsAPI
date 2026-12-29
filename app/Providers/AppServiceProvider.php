<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Services\Ia\LecteurIa::class, \App\Services\Ia\AnthropicLecteurIa::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Point 10 — préproduction : chaque email est redirigé vers l'équipe (MAIL_ALWAYS_TO)
        if ($destinataire = config('mail.always_to')) {
            \Illuminate\Support\Facades\Mail::alwaysTo($destinataire);
        }

        /*
         * Limiteurs de requêtes NOMMÉS (utilisés dans routes/api.php via
         * "throttle:login", "throttle:inscription", "throttle:contact").
         *
         * Pourquoi nommés ? Avec "throttle:5,1", toutes les routes partagent
         * le même compteur par IP : 2 inscriptions + 3 connexions suffisaient
         * à bloquer l'utilisateur. Chaque limiteur a ici son propre compteur.
         */

        // Connexion : 5 essais / minute pour un même email depuis une même IP
        // (anti force brute) + 20 / minute par IP tous emails confondus.
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by('login:' . $email . '|' . $request->ip()),
                Limit::perMinute(20)->by('login-ip:' . $request->ip()),
            ];
        });

        // Inscription : 10 comptes / minute par IP (anti création massive)
        // Code de connexion : 30 requêtes / minute par IP ; la vraie limite est de 5 essais par code
        RateLimiter::for('otp', fn (Request $request) =>
            Limit::perMinute(30)->by('otp:' . $request->ip()));

        // Mot de passe oublié : 20 requêtes / minute par IP, et 3 demandes de code / minute par email
        RateLimiter::for('mot-de-passe', function (Request $request) {
            $limites = [Limit::perMinute(20)->by('mdp-ip:' . $request->ip())];
            if ($request->is('api/mot-de-passe/oublie')) {
                $limites[] = Limit::perMinute(3)->by('mdp-email:' . strtolower((string) $request->input('email')));
            }
            return $limites;
        });

        RateLimiter::for('inscription', fn (Request $request) =>
            Limit::perMinute(10)->by('inscription:' . $request->ip()));

        // Lien personnel « compléter mon dossier » (entreprise sans connexion) : compteur à part
        RateLimiter::for('dossier-lien', fn (Request $request) =>
            Limit::perMinute(30)->by('dossier-lien:' . $request->ip()));

        // Lot A3.1 : envoi de la pièce d'identité (fichiers lourds) : 5 par heure et par compte
        RateLimiter::for('identite', fn (Request $request) =>
            Limit::perHour(5)->by('identite:' . ($request->user()?->id ?? $request->ip())));

        // Point 15 : avis (dépôt, réponse) — compteur propre à chaque action et à chaque compte,
        // indépendant des autres routes limitées
        // Point 18 : tableau de bord d'impact (calcul coûteux, mis en cache) — 30 / minute par compte
        RateLimiter::for('statistiques', fn (Request $request) =>
            Limit::perMinute(30)->by('statistiques:' . ($request->user()?->id ?? $request->ip())));

        RateLimiter::for('avis', fn (Request $request) =>
            Limit::perMinute(10)->by('avis:' . ($request->user()?->id ?? $request->ip()) . ':' . $request->route()?->getName()));

        // Données personnelles (export, suppression du compte) : 5 / minute par compte
        RateLimiter::for('compte', fn (Request $request) =>
            Limit::perMinute(5)->by('compte:' . ($request->user()?->id ?? $request->ip())));

        // Point 4 : aperçu du CV (pendant la saisie) et fabrication du PDF (plus coûteuse)
        RateLimiter::for('cv-apercu', fn (Request $request) =>
            Limit::perMinute(40)->by('cv-apercu:' . ($request->user()?->id ?? $request->ip())));
        RateLimiter::for('cv-pdf', fn (Request $request) =>
            Limit::perMinute(10)->by('cv-pdf:' . ($request->user()?->id ?? $request->ip())));

        // Lot Confiance : signalement d'offres, 10 / minute par compte
        RateLimiter::for('signalement', fn (Request $request) =>
            Limit::perMinute(10)->by('signalement:' . ($request->user()?->id ?? $request->ip())));

        // Formulaire de contact de l'accueil : 5 messages / minute par IP
        RateLimiter::for('contact', fn (Request $request) =>
            Limit::perMinute(5)->by('contact:' . $request->ip()));
    }
}
