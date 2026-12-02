<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Profil candidat selon son type (étudiant, jeune diplômé, professionnel) :
 * pays, faculté, domaine, année d'obtention du diplôme, poste, expérience.
 * Les colonnes existantes niveau_etude, filiere et etablissement sont réutilisées.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('pays', 60)->nullable()->after('type_profil');
            $table->string('faculte', 150)->nullable()->after('etablissement');
            $table->string('domaine', 100)->nullable()->after('faculte');
            $table->unsignedSmallInteger('annee_diplome')->nullable()->after('domaine');
            $table->string('poste', 150)->nullable()->after('annee_diplome');
            $table->string('experience', 10)->nullable()->after('poste');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn(['pays', 'faculte', 'domaine', 'annee_diplome', 'poste', 'experience']);
        });
    }
};
