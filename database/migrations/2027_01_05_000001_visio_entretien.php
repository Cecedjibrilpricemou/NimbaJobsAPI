<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 6.3 : entretien en visio « Sur NimbaJobs ».
 * Aucun enregistrement : seules les heures d'arrivée de chaque côté, la fin
 * de la salle et la date d'écriture dans l'historique sont gardées.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->timestamp('visio_candidat_le')->nullable();
            $table->timestamp('visio_recruteur_le')->nullable();
            $table->timestamp('visio_fin_le')->nullable();
            $table->timestamp('visio_historise_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->dropColumn(['visio_candidat_le', 'visio_recruteur_le', 'visio_fin_le', 'visio_historise_le']);
        });
    }
};
