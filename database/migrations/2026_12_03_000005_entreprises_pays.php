<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pays du siège de l'entreprise (KYC) : même liste que pour les candidats
 * et les offres. Les entreprises déjà inscrites l'étaient toutes en Guinée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entreprises', function (Blueprint $table) {
            $table->string('pays', 60)->nullable()->index()->after('localisation');
        });
        DB::table('entreprises')->whereNull('pays')->update(['pays' => 'Guinée']);
    }

    public function down(): void
    {
        Schema::table('entreprises', function (Blueprint $table) {
            $table->dropColumn('pays');
        });
    }
};
