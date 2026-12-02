<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Date de naissance à la place de l'âge (un âge enregistré devient faux au
 * bout d'un an). Les âges existants deviennent une date approximative :
 * 1er janvier de (année en cours - âge).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->date('date_naissance')->nullable()->after('sexe');
        });

        $annee = (int) date('Y');
        DB::table('profiles')->whereNotNull('age')->orderBy('id')->each(function ($p) use ($annee) {
            if ($p->age >= 14 && $p->age <= 100) {
                DB::table('profiles')->where('id', $p->id)->update(['date_naissance' => sprintf('%d-01-01', $annee - $p->age)]);
            }
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('age');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->integer('age')->nullable()->after('sexe');
        });
        DB::table('profiles')->whereNotNull('date_naissance')->orderBy('id')->each(function ($p) {
            DB::table('profiles')->where('id', $p->id)->update(['age' => (int) date('Y') - (int) substr($p->date_naissance, 0, 4)]);
        });
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('date_naissance');
        });
    }
};
