<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Candidature par lien externe et offres publiées par l'admin.
 *  - lien_candidature : page (https) où les candidats postulent, hors Nimba Jobs ;
 *  - organisme        : nom de l'organisme quand l'admin publie une offre
 *                       sans compte entreprise (entreprise_id devient facultatif).
 * Les offres existantes ne changent pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->string('organisme', 150)->nullable()->after('entreprise_id');
            $table->string('lien_candidature', 500)->nullable()->after('experience');
            $table->unsignedBigInteger('entreprise_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->dropColumn(['organisme', 'lien_candidature']);
        });

        // On ne supprime aucune offre : entreprise_id ne redevient obligatoire
        // que si toutes les offres ont une entreprise.
        if (!DB::table('offres')->whereNull('entreprise_id')->exists()) {
            Schema::table('offres', function (Blueprint $table) {
                $table->unsignedBigInteger('entreprise_id')->nullable(false)->change();
            });
        }
    }
};
