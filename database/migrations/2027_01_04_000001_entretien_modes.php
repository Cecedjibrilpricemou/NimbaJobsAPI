<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 6.2 : mode d'entretien (sur place, téléphone, lien externe), durée,
 * réponse de la personne candidate (confirme ou autre créneau) et rappel de la veille.
 * Les entretiens déjà programmés gardent leur lieu en texte libre (mode vide = sur place).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->string('mode_entretien', 20)->nullable();
            $table->string('lien_entretien', 500)->nullable();
            $table->unsignedSmallInteger('duree_entretien')->nullable();
            $table->string('entretien_reponse', 20)->nullable(); // confirme | autre_creneau
            $table->timestamp('entretien_reponse_le')->nullable();
            $table->text('entretien_reponse_message')->nullable();
            $table->timestamp('entretien_rappel_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->dropColumn(['mode_entretien', 'lien_entretien', 'duree_entretien', 'entretien_reponse',
                'entretien_reponse_le', 'entretien_reponse_message', 'entretien_rappel_le']);
        });
    }
};
