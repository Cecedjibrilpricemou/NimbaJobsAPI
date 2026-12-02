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

// Emails en échec définitif : conservés 7 jours pour diagnostic, puis supprimés
\Illuminate\Support\Facades\Schedule::command('queue:prune-failed --hours=168')->dailyAt('03:30');
