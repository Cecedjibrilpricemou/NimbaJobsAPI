<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expérience demandée sur une offre (débutant, 2 à 5 ans, confirmé, cadre).
 * Vide = non précisé : les offres existantes ne changent pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->string('experience', 20)->nullable()->after('niveau_requis');
        });
    }

    public function down(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->dropColumn('experience');
        });
    }
};
