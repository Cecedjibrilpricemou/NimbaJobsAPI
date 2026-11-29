<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Point d'entrée de "php artisan db:seed".
     * Correction : l'ancien code créait un utilisateur avec une colonne
     * "name" qui n'existe pas dans la table users (erreur SQL).
     */
    public function run(): void
    {
        $this->call(AdminSeeder::class);
    }
}
