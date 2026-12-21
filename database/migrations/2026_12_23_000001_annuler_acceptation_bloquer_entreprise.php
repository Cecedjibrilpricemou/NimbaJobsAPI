<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot A2 :
 *  - une candidature acceptée peut être annulée par l'entreprise (motif obligatoire,
 *    gardé avec la date dans la candidature) ;
 *  - l'admin peut bloquer puis débloquer une entreprise : nouveau statut « bloque ».
 *    Les entreprises suspendues avant ce lot (statut « annuler » après une
 *    suspension) deviennent « bloque » : l'admin pourra les débloquer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->timestamp('annulee_le')->nullable()->after('vue_le');
            $table->text('motif_annulation')->nullable()->after('annulee_le');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE entreprises DROP CONSTRAINT IF EXISTS entreprises_statut_check');
            DB::statement("ALTER TABLE entreprises ADD CONSTRAINT entreprises_statut_check CHECK (statut IN ('brouillon','en_cours','a_completer','valider','annuler','bloque'))");
        }

        // Dernière action de l'historique = suspension -> l'entreprise est bloquée (et non refusée)
        $suspendues = DB::table('entreprises')->where('statut', 'annuler')->pluck('id')->filter(function ($id) {
            $derniere = DB::table('historique_kyc')->where('entreprise_id', $id)
                ->orderByDesc('created_at')->orderByDesc('id')->value('action');
            return $derniere === 'suspendue';
        });
        if ($suspendues->isNotEmpty()) {
            DB::table('entreprises')->whereIn('id', $suspendues->all())->update(['statut' => 'bloque', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('entreprises')->where('statut', 'bloque')->update(['statut' => 'annuler']);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE entreprises DROP CONSTRAINT IF EXISTS entreprises_statut_check');
            DB::statement("ALTER TABLE entreprises ADD CONSTRAINT entreprises_statut_check CHECK (statut IN ('brouillon','en_cours','a_completer','valider','annuler'))");
        }
        DB::table('candidatures')->where('status', 'annulee')->update(['status' => 'acceptee']);

        Schema::table('candidatures', function (Blueprint $table) {
            $table->dropColumn(['annulee_le', 'motif_annulation']);
        });
    }
};
