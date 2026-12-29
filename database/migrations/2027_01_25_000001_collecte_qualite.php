<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Collecte automatique (I3) : liens morts, publication automatique des
 * sources de confiance, statistiques par source.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sources_offres', function (Blueprint $table) {
            $table->boolean('publier_auto')->default(false)->after('traduire');
        });
        Schema::table('offres_importees', function (Blueprint $table) {
            $table->boolean('publiee_auto')->default(false)->after('statut');
        });
        Schema::table('offres', function (Blueprint $table) {
            // Lien « Postuler » d'une offre reprise : dernière vérification et 1re réponse 404/410
            $table->timestamp('lien_verifie_le')->nullable();
            $table->date('lien_mort_le')->nullable();
            // Offre reprise retirée : lien_mort ou admin
            $table->string('retrait_collecte', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->dropColumn(['lien_verifie_le', 'lien_mort_le', 'retrait_collecte']);
        });
        Schema::table('offres_importees', function (Blueprint $table) {
            $table->dropColumn('publiee_auto');
        });
        Schema::table('sources_offres', function (Blueprint $table) {
            $table->dropColumn('publier_auto');
        });
    }
};
