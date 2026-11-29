<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Crée (ou met à jour) le compte administrateur.
 *
 * SÉCURITÉ : l'email et le mot de passe ne sont plus écrits dans le code
 * (avant : "1234567890" en clair, visible par quiconque lit le dépôt).
 * Ils sont lus depuis le fichier .env :
 *     ADMIN_EMAIL=...
 *     ADMIN_PASSWORD=...   (12 caractères minimum)
 *
 * Commande : php artisan db:seed --class=AdminSeeder
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = env('ADMIN_EMAIL');
        $password = env('ADMIN_PASSWORD');

        if (!$email || !$password || strlen($password) < 12) {
            $this->command->error('ADMIN_EMAIL et ADMIN_PASSWORD (12 caractères min.) doivent être définis dans .env');
            return;
        }

        // updateOrCreate : relancer le seeder ne crée pas de doublon
        User::updateOrCreate(
            ['email' => $email],
            ['password' => Hash::make($password), 'role' => 'admin']
        );

        $this->command->info("Compte admin prêt : {$email}");
    }
}
