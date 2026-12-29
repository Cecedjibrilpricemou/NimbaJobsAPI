<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * KYC — minimisation des données : les pièces justificatives d'une entreprise
 * refusée sont supprimées 90 jours après la décision (la trace reste dans
 * l'historique). Planifiée chaque nuit ; en production, le cron doit lancer
 * « php artisan schedule:run » chaque minute.
 */
Artisan::command('kyc:purger {--jours=90}', function () {
    $limite = now()->subDays((int) $this->option('jours'));
    $total = 0;
    \App\Models\Entreprise::where('statut', 'annuler')
        ->where('decide_le', '<', $limite)
        ->whereHas('documents')
        ->each(function ($entreprise) use (&$total) {
            \Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory('kyc/'.$entreprise->id);
            $total += $entreprise->documents()->delete();
            $entreprise->tracer('pieces_purgees', 'Pièces supprimées après le délai de conservation');
        });
    $this->info("{$total} pièce(s) supprimée(s).");
})->purpose("Supprime les pièces KYC des entreprises refusées depuis plus de 90 jours");

\Illuminate\Support\Facades\Schedule::command('kyc:purger')->dailyAt('03:15');

// Lot A3.1 : pièces d'identité refusées supprimées après 90 jours (la décision reste en base)
Artisan::command('identites:purger {--jours=90}', function () {
    $limite = now()->subDays((int) $this->option('jours'));
    $total = 0;
    \App\Models\VerificationIdentite::where('statut', \App\Models\VerificationIdentite::REFUSEE)
        ->where('decide_le', '<', $limite)
        ->where(fn ($q) => $q->whereNotNull('recto')->orWhereNotNull('verso'))
        ->each(function ($v) use (&$total) {
            $v->supprimerFichiers();
            $total++;
        });
    $this->info("{$total} pièce(s) d'identité supprimée(s).");
})->purpose("Supprime les pièces d'identité refusées depuis plus de 90 jours");
\Illuminate\Support\Facades\Schedule::command('identites:purger')->dailyAt('03:20');

// Emails en échec définitif : conservés 7 jours pour diagnostic, puis supprimés
\Illuminate\Support\Facades\Schedule::command('queue:prune-failed --hours=168')->dailyAt('03:30');

// Lot 2.1 : clôture des candidatures, réponses automatiques aux candidats sans réponse
Artisan::command('candidatures:cloturer', function () {
    $r = \App\Services\RespectCandidat::traiter();
    $this->info("{$r['entreprises_prevenues']} entreprise(s) prévenue(s), {$r['reponses_auto']} réponse(s) automatique(s), {$r['petits_boulots']} petit(s) boulot(s) clos.");
})->purpose('Clôture des candidatures et réponses automatiques aux candidats sans réponse');
\Illuminate\Support\Facades\Schedule::command('candidatures:cloturer')->hourly()->withoutOverlapping();

// Lot 2.2 : rappel groupé aux entreprises (candidats sans réponse depuis 7 jours, au plus tous les 3 jours)
Artisan::command('candidatures:rappeler', function () {
    $n = \App\Services\Reactivite::envoyerRappels();
    $this->info("{$n} rappel(s) envoyé(s) aux entreprises.");
})->purpose('Rappelle aux entreprises les candidats qui attendent une réponse');
\Illuminate\Support\Facades\Schedule::command('candidatures:rappeler')->dailyAt('09:00')->withoutOverlapping();

// Lot 6.2 : rappel des entretiens la veille (candidat et entreprise), une seule fois
Artisan::command('entretiens:rappeler', function () {
    $n = \App\Services\Entretiens::rappeler();
    $this->info("{$n} entretien(s) rappelé(s).");
})->purpose('Rappelle les entretiens du lendemain aux candidats et aux entreprises');
\Illuminate\Support\Facades\Schedule::command('entretiens:rappeler')->hourly()->withoutOverlapping();

// Lot 6.3 : après une visio, l'historique garde le début, la fin et la durée
Artisan::command('visios:historiser', function () {
    $n = \App\Services\Visio::historiser();
    $this->info("{$n} visio(s) ajoutée(s) à l'historique.");
})->purpose('Ajoute les visios terminées à l\'historique des entreprises');
\Illuminate\Support\Facades\Schedule::command('visios:historiser')->everyFifteenMinutes()->withoutOverlapping();

// Lot 3.1 : rappels de fin de pass (7 jours, 1 jour) et retour en Gratuit
Artisan::command('abonnements:rappeler', function () {
    $n = \App\Services\Premium::envoyerRappels();
    $this->info("{$n} email(s) de fin de pass envoyé(s).");
})->purpose('Prévient les entreprises dont le pass se termine');
\Illuminate\Support\Facades\Schedule::command('abonnements:rappeler')->dailyAt('08:00')->withoutOverlapping();

// Lot 3.2 : fin des mises en avant « À la une » (7 jours, ou offre plus ouverte)
Artisan::command('a-la-une:terminer', function () {
    $n = \App\Services\ALaUne::terminer();
    $this->info("{$n} mise(s) en avant terminée(s).");
})->purpose('Termine les mises en avant « À la une » arrivées au bout ou devenues inutiles');
\Illuminate\Support\Facades\Schedule::command('a-la-une:terminer')->hourly()->withoutOverlapping();

// Alertes email : nouvelles offres correspondant au profil, une fois par jour
Artisan::command('alertes:envoyer', function () {
    $n = \App\Services\AlertesOffres::envoyer();
    $this->info("{$n} alerte(s) mise(s) en file d'envoi.");
})->purpose("Envoie aux candidats les nouvelles offres qui correspondent à leur profil");
\Illuminate\Support\Facades\Schedule::command('alertes:envoyer')->dailyAt('07:15')->withoutOverlapping();

// Lot 11.2 : Plus reçoit les nouvelles offres dans l'heure (de 8 h à 21 h, heure de Conakry)
Artisan::command('alertes:plus', function () {
    $n = \App\Services\AlertesOffres::envoyer(\App\Services\Plus::utilisateurs());
    $this->info("{$n} alerte(s) Plus mise(s) en file d'envoi.");
})->purpose("Envoie dans l'heure les nouvelles offres aux candidats Plus");
\Illuminate\Support\Facades\Schedule::command('alertes:plus')->hourlyAt(45)->between('8:00', '21:00')->timezone('Africa/Conakry')->withoutOverlapping();

// Lot 8.3 : rappel du matin des tâches du Bureau (un email groupé au plus par personne et par jour)
Artisan::command('bureau:rappeler-taches', function () {
    $n = \App\Services\BureauTaches::rappeler();
    $this->info("{$n} rappel(s) de tâches mis en file d'envoi.");
})->purpose('Envoie à chaque personne ses tâches en retard, du jour et du lendemain');
\Illuminate\Support\Facades\Schedule::command('bureau:rappeler-taches')->dailyAt('07:00')->withoutOverlapping();

/*
 * Collecte automatique : chaque nuit à 4 h (après les sauvegardes de 2 h 30 et
 * 2 h 45), lecture des flux des sites officiels ; les annonces restent « à valider ».
 */
Artisan::command('offres:collecter {--source=}', function () {
    $source = $this->option('source') ? (int) $this->option('source') : null;
    $resultats = \App\Services\CollecteOffres::toutes($source);
    $this->info(array_sum($resultats) . ' nouvelle(s) annonce(s) à valider.');
    $traductions = app(\App\Services\CollecteIa::class)->envoyerTraductions($source);
    $this->info("{$traductions} annonce(s) envoyée(s) à l'IA pour la traduction.");
    // Pages web : envoyées à l'IA (seulement celles qui ont changé), résultats suivis par offres:collecte-ia-suivre
    $pages = app(\App\Services\CollecteIa::class)->envoyerPages($source);
    $this->info("{$pages} page(s) envoyée(s) à l'IA.");
})->purpose('Lit les flux des sources officielles et met les nouvelles annonces à valider');
\Illuminate\Support\Facades\Schedule::command('offres:collecter')->dailyAt('04:00')->timezone('Africa/Conakry')->withoutOverlapping();

/* Lecture par l'IA : récupère les lots terminés (quelques minutes à quelques heures) */
Artisan::command('offres:collecte-ia-suivre', function () {
    $fiches = app(\App\Services\CollecteIa::class)->suivre();
    $this->info("{$fiches} annonce(s) lue(s) par l'IA mise(s) à valider.");
})->purpose("Récupère les réponses de l'IA et met les annonces lues à valider");
\Illuminate\Support\Facades\Schedule::command('offres:collecte-ia-suivre')->everyFiveMinutes()->withoutOverlapping();

/* Une annonce rejetée est gardée 30 jours (pour ne pas la réimporter), puis effacée */
Artisan::command('offres:purger-rejetees {--jours=30}', function () {
    // Une annonce publiée puis retirée garde sa trace (pas de réimport, « Remettre en ligne » possible)
    $total = \App\Models\OffreImportee::where('statut', \App\Models\OffreImportee::REJETEE)->whereNull('offre_id')
        ->where('decide_le', '<', now()->subDays((int) $this->option('jours')))->delete();
    $this->info("{$total} annonce(s) rejetée(s) effacée(s).");
})->purpose('Efface les annonces collectées rejetées depuis plus de 30 jours');
\Illuminate\Support\Facades\Schedule::command('offres:purger-rejetees')->dailyAt('04:30')->timezone('Africa/Conakry');

/* I3 — liens « Postuler » des offres reprises : 404/410 deux nuits de suite = offre retirée */
Artisan::command('offres:verifier-liens', function () {
    $retirees = \App\Services\QualiteCollecte::verifierLiens();
    $this->info("{$retirees} offre(s) retirée(s) pour lien mort.");
})->purpose('Vérifie les liens de candidature des offres reprises et retire les liens morts');
\Illuminate\Support\Facades\Schedule::command('offres:verifier-liens')->dailyAt('05:00')->timezone('Africa/Conakry')->withoutOverlapping();

/* I3 — le point du matin aux admins (seulement s'il y a du nouveau) */
Artisan::command('offres:resume-admin', function () {
    $this->info(\App\Services\QualiteCollecte::envoyerResume() ? 'Résumé envoyé.' : 'Rien de nouveau : pas de résumé.');
})->purpose("Envoie aux admins le point du matin sur la collecte d'offres");
\Illuminate\Support\Facades\Schedule::command('offres:resume-admin')->dailyAt('07:30')->timezone('Africa/Conakry');

/*
 * Point 10 — compte administrateur garanti : lancé au démarrage du conteneur
 * de l'API (deploy/entrypoint.d/60-admin.sh). Crée l'admin de ADMIN_EMAIL s'il
 * n'existe pas ; ne touche jamais à un admin existant (sauf --reinitialiser).
 */
Artisan::command('admin:assurer {--reinitialiser : remplace le mot de passe par ADMIN_PASSWORD}', function () {
    $r = \App\Services\CompteAdmin::assurer(config('app.admin_email'), config('app.admin_password'), (bool) $this->option('reinitialiser'));
    $r['statut'] === 'erreur' ? $this->error($r['message']) : $this->info($r['message']);
    return $r['statut'] === 'erreur' ? 1 : 0;
})->purpose("Crée le compte administrateur s'il n'existe pas (ADMIN_EMAIL, ADMIN_PASSWORD)");

// Application d'authentification : seul admin, téléphone et codes de secours perdus.
// À lancer depuis le terminal du serveur (Dokploy) : php artisan admin:reinitialiser-application <email>
Artisan::command('admin:reinitialiser-application {email}', function (string $email) {
    $admin = \App\Models\User::where('role', 'admin')->where('email', $email)->first();
    if (!$admin) {
        $this->error('Aucun administrateur avec cette adresse.');
        return 1;
    }
    app(\App\Services\ApplicationAuthentification::class)->reinitialiser($admin);
    \Illuminate\Support\Facades\Log::info('Sécurité : application remise à zéro depuis le serveur', ['cible_id' => $admin->id]);
    $this->info('Application remise à zéro : un nouveau QR code sera demandé à la prochaine connexion.');
    return 0;
})->purpose("Remet à zéro l'application d'authentification d'un administrateur");
