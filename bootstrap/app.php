<?php

use App\Http\Middleware\AdminEntrepriseMiddleware;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\DossierParJeton;
use App\Http\Middleware\EntrepriseMiddleware;
use App\Http\Middleware\EtudiantMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // API sans pages web : un visiteur sans session n'est jamais redirigé (pas de route « login »), il reçoit 401
        $middleware->redirectGuestsTo(fn () => null);

        // Derrière le proxy de Dokploy (Traefik) : on lui fait confiance pour la
        // vraie IP du visiteur (limites de tentatives par IP) et le HTTPS.
        // Réseaux privés uniquement : le conteneur n'est jamais exposé directement.
        $middleware->trustProxies(at: array_filter(array_map('trim', explode(',',
            getenv('TRUSTED_PROXIES') ?: '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16'))));

        $middleware->alias([
            'entreprise'=>EntrepriseMiddleware::class,
            'etudiant'=>EtudiantMiddleware::class,
            'admin'=>AdminMiddleware::class,
            'adminentreprise'=>AdminEntrepriseMiddleware::class,
            'dossier.jeton'=>DossierParJeton::class,
            'compte.actif'=>\App\Http\Middleware\CompteActif::class,
            'droits.membre'=>\App\Http\Middleware\DroitsMembre::class,
            'historique'=>\App\Http\Middleware\EnregistrerHistorique::class
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // L'API répond toujours en JSON (avant : sans en-tête « Accept: application/json »,
        // une route protégée sans session cherchait une page de connexion et renvoyait 500)
        $exceptions->shouldRenderJsonWhen(fn (\Illuminate\Http\Request $request) => $request->is('api/*') || $request->expectsJson());

        // Surveillance des erreurs (Sentry) : rien n'est envoyé tant que
        // SENTRY_LARAVEL_DSN est vide (voir config/sentry.php).
        if (class_exists(\Sentry\Laravel\Integration::class)) {
            \Sentry\Laravel\Integration::handles($exceptions);
        }
    })->create();


    