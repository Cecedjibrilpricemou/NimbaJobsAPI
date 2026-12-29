<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Collecte automatique (I2.2) : les annonces des flux RSS qui ne sont pas en
 * français sont traduites et résumées par l'IA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sources_offres', function (Blueprint $table) {
            $table->boolean('traduire')->default(true)->after('active');
        });
        Schema::table('offres_importees', function (Blueprint $table) {
            // null : rien à traduire ; a_faire, en_cours, faite, echec
            $table->string('traduction', 12)->nullable()->after('couverture');
            // Texte complet lu dans le flux, gardé jusqu'à la traduction
            $table->text('texte_source')->nullable()->after('traduction');
        });
    }

    public function down(): void
    {
        Schema::table('offres_importees', function (Blueprint $table) {
            $table->dropColumn(['traduction', 'texte_source']);
        });
        Schema::table('sources_offres', function (Blueprint $table) {
            $table->dropColumn('traduire');
        });
    }
};
