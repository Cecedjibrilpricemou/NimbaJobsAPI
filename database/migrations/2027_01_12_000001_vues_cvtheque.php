<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 11.1 : vues des offres (un compteur par jour, aucune donnée sur les visiteurs)
 * et CVthèque (le candidat choisit d'y figurer ; contacts envoyés par les entreprises).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offre_vues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offre_id')->constrained('offres')->cascadeOnDelete();
            $table->date('jour');
            $table->unsignedInteger('vues')->default(0);
            $table->unique(['offre_id', 'jour']);
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->boolean('cvtheque')->default(false);
            $table->timestamp('cvtheque_depuis')->nullable();
        });

        Schema::create('cvtheque_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('offre_id')->nullable()->constrained('offres')->nullOnDelete();
            $table->text('message');
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['entreprise_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cvtheque_contacts');
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn(['cvtheque', 'cvtheque_depuis']);
        });
        Schema::dropIfExists('offre_vues');
    }
};
