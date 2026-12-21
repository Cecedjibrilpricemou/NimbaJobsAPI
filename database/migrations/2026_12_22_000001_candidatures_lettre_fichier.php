<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lettre de motivation en fichier : le candidat écrit sa lettre OU la joint en PDF.
 * (La colonne lettre_motivation est déjà facultative en base.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->string('lettre_fichier')->nullable()->after('lettre_motivation');
        });
    }

    public function down(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->dropColumn('lettre_fichier');
        });
    }
};
