<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot A3.3 — répondre à un petit boulot.
 *  - retenue_le  : la personne qui publie a retenu le candidat (les numéros sont alors partagés) ;
 *  - terminee_le : la mission est marquée terminée ;
 *  - annulee_par : « publieur » ou « candidat » (annulation ou désistement, motif dans motif_annulation).
 * Les statuts « retenue » et « terminee » tiennent dans la colonne status (chaîne de 20 caractères).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->timestamp('retenue_le')->nullable()->after('vue_le');
            $table->timestamp('terminee_le')->nullable()->after('retenue_le');
            $table->string('annulee_par', 20)->nullable()->after('annulee_le');
        });
    }

    public function down(): void
    {
        // L'ancien code ne connaît pas ces statuts : on les rapproche de « acceptee »
        DB::table('candidatures')->whereIn('status', ['retenue', 'terminee'])->update(['status' => 'acceptee']);

        Schema::table('candidatures', function (Blueprint $table) {
            $table->dropColumn(['retenue_le', 'terminee_le', 'annulee_par']);
        });
    }
};
