<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inscription entreprise vérifiée :
 *  - lien personnel (7 jours) pour compléter un dossier sans pouvoir se connecter ;
 *  - comptes entreprise créés AVANT ce changement : considérés comme validés
 *    (décision de l'admin du 21/12/2026). Les demandes refusées restent refusées.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entreprises', function (Blueprint $table) {
            $table->string('lien_dossier_hash', 64)->nullable()->index();
            $table->timestamp('lien_dossier_expire_le')->nullable();
        });

        $ids = DB::table('entreprises')->whereIn('statut', ['brouillon', 'en_cours', 'a_completer'])->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        $maintenant = now();
        DB::table('entreprises')->whereIn('id', $ids)->update([
            'statut' => 'valider', 'decide_le' => $maintenant, 'motif_decision' => null, 'updated_at' => $maintenant,
        ]);
        DB::table('historique_kyc')->insert($ids->map(fn ($id) => [
            'entreprise_id' => $id,
            'user_id' => null,
            'action' => 'validee',
            'details' => 'Validation automatique : compte créé avant la vérification à l\'inscription.',
            'created_at' => $maintenant,
        ])->all());
    }

    public function down(): void
    {
        // Les validations automatiques ne sont pas annulées (elles restent tracées dans l'historique).
        Schema::table('entreprises', function (Blueprint $table) {
            $table->dropIndex(['lien_dossier_hash']);
            $table->dropColumn(['lien_dossier_hash', 'lien_dossier_expire_le']);
        });
    }
};
