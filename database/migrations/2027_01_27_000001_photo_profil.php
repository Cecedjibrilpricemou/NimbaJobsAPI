<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Photo du profil candidat (fichier privé) et choix de la mettre sur le CV
 * (seulement pour un candidat « Professionnel », décoché par défaut).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('photo')->nullable();
            $table->boolean('photo_cv')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn(['photo', 'photo_cv']);
        });
    }
};
