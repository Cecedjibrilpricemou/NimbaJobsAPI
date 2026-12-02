<?php

namespace Database\Seeders;

use App\Services\CompteAdmin;
use Illuminate\Database\Seeder;

/**
 * Crée le compte administrateur, ou réinitialise son mot de passe.
 * Email et mot de passe lus dans l'environnement (jamais dans le code) :
 *     ADMIN_EMAIL=...
 *     ADMIN_PASSWORD=...   (12 caractères minimum)
 *
 * Commande : php artisan db:seed --class=AdminSeeder --force
 * Au démarrage de l'API, « php artisan admin:assurer » crée l'admin
 * automatiquement s'il n'existe pas (sans toucher à un admin existant).
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $r = CompteAdmin::assurer(config('app.admin_email'), config('app.admin_password'), true);
        $r['statut'] === 'erreur' ? $this->command->error($r['message']) : $this->command->info($r['message']);
    }
}
