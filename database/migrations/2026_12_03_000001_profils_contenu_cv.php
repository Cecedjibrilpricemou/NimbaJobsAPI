<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Point 4 — générateur de CV : sections du CV stockées dans le profil.
 * Listes en JSON (expériences, formations, langues), liens publics,
 * modèle choisi et date du dernier CV généré.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->json('experiences')->nullable();
            $table->json('formations')->nullable();
            $table->json('langues')->nullable();
            $table->json('liens')->nullable();
            $table->string('cv_modele', 20)->default('classique');
            $table->timestamp('cv_genere_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn(['experiences', 'formations', 'langues', 'liens', 'cv_modele', 'cv_genere_le']);
        });
    }
};
