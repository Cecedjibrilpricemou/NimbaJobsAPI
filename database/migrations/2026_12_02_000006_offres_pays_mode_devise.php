<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Offres panafricaines : pays, mode de travail (sur site, hybride,
 * télétravail) et devise de la rémunération (avant : GNF imposé).
 * Offres existantes (toutes publiées en Guinée) : Guinée, sur site, GNF.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->string('pays', 60)->nullable()->after('location');
            $table->string('mode_travail', 20)->default('sur_site')->after('pays');
            $table->string('devise', 3)->nullable()->after('salaire'); // seulement si un salaire est indiqué
            $table->index(['pays', 'mode_travail']);
        });
        DB::table('offres')->whereNull('pays')->update(['pays' => 'Guinée']);
        DB::table('offres')->whereNotNull('salaire')->whereNull('devise')->update(['devise' => 'GNF']);
        Schema::table('offres', function (Blueprint $table) {
            $table->string('location')->nullable()->change(); // facultatif en télétravail
        });
    }

    public function down(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->dropIndex(['pays', 'mode_travail']);
            $table->dropColumn(['pays', 'mode_travail', 'devise']);
        });
    }
};
