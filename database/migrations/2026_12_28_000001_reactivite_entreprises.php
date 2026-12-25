<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2.2 — Réactivité des entreprises.
 *  - entreprises.rappel_reponses_le : dernier rappel « des candidats attendent »
 *    (au plus un tous les 3 jours) ;
 *  - parametres.reactivite_depuis : date de mise en ligne du lot. Le score ne
 *    compte que les candidatures reçues depuis (les dates de réponse plus
 *    anciennes ne sont qu'approximatives).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entreprises', function (Blueprint $table) {
            $table->timestamp('rappel_reponses_le')->nullable();
        });

        DB::table('parametres')->updateOrInsert(
            ['cle' => 'reactivite_depuis'],
            ['valeur' => now()->toIso8601String(), 'created_at' => now(), 'updated_at' => now()],
        );
        Cache::forget('reactivite_depuis');
    }

    public function down(): void
    {
        DB::table('parametres')->where('cle', 'reactivite_depuis')->delete();
        Cache::forget('reactivite_depuis');
        Schema::table('entreprises', function (Blueprint $table) {
            $table->dropColumn('rappel_reponses_le');
        });
    }
};
