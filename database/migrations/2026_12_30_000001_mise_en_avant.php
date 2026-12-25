<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 3.2 premium : mise en avant « À la une » d'une offre pendant 7 jours
 * (2 crédits, 3 offres au plus en même temps sur tout le site).
 * Les lignes ne sont jamais supprimées : elles servent d'historique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mises_en_avant', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offre_id')->constrained('offres')->cascadeOnDelete();
            $table->foreignId('entreprise_id')->nullable()->constrained('entreprises')->nullOnDelete();
            $table->timestamp('debut_le');
            $table->timestamp('fin_le');
            $table->unsignedInteger('credits');
            $table->string('statut', 20)->default('active'); // active | terminee | retiree
            $table->timestamp('terminee_le')->nullable();
            $table->foreignId('retiree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motif_retrait')->nullable();
            $table->timestamps();
            $table->index(['statut', 'fin_le']);
        });

        // Copie de la date de fin sur l'offre : tri et badge sans jointure
        Schema::table('offres', function (Blueprint $table) {
            $table->timestamp('a_la_une_jusqu_au')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->dropColumn('a_la_une_jusqu_au');
        });
        Schema::dropIfExists('mises_en_avant');
    }
};
