<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offres où l'on postule sur le site de l'organisme :
 *  - clics vers ce site (un compteur par jour, aucune donnée sur les visiteurs) ;
 *  - « J'ai postulé » déclaré par le candidat (suivi dans Mes candidatures) ;
 *  - offre d'où vient une inscription (statistiques admin).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offre_clics_externes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offre_id')->constrained('offres')->cascadeOnDelete();
            $table->date('jour');
            $table->unsignedInteger('clics')->default(0);
            $table->unique(['offre_id', 'jour']);
        });

        Schema::create('candidatures_externes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('offre_id')->constrained('offres')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'offre_id']);
            $table->index(['offre_id', 'created_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('origine_offre_id')->nullable()->constrained('offres')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('origine_offre_id');
        });
        Schema::dropIfExists('candidatures_externes');
        Schema::dropIfExists('offre_clics_externes');
    }
};
