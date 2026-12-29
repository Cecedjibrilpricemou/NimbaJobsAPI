<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Collecte automatique (I1) : sites officiels suivis par l'admin, annonces lues
 * chaque nuit et mises « à valider » avant publication.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sources_offres', function (Blueprint $table) {
            $table->id();
            $table->string('nom', 120);
            $table->string('format', 10)->default('rss');
            $table->string('url', 500)->unique();
            $table->string('type_offre', 20)->default('emploi');
            $table->string('pays', 80)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('collectee_le')->nullable();
            $table->unsignedInteger('dernieres_nouvelles')->default(0);
            $table->string('derniere_erreur', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('offres_importees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_offre_id')->constrained('sources_offres')->cascadeOnDelete();
            // Empreinte du lien d'origine : la même annonce n'est jamais importée deux fois
            $table->char('cle', 64)->unique();
            $table->string('lien', 500);
            $table->string('titre', 255);
            $table->string('organisme', 150)->nullable();
            $table->string('type', 20);
            $table->string('pays', 80)->nullable();
            $table->string('location', 255)->nullable();
            $table->date('date_limite')->nullable();
            $table->text('resume')->nullable();
            $table->string('statut', 12)->default('a_valider');
            $table->json('signaux')->nullable();
            $table->foreignId('offre_id')->nullable()->constrained('offres')->nullOnDelete();
            $table->timestamp('decide_le')->nullable();
            $table->timestamps();
            $table->index(['statut', 'created_at']);
        });

        Schema::table('offres', function (Blueprint $table) {
            $table->foreignId('source_offre_id')->nullable()->constrained('sources_offres')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_offre_id');
        });
        Schema::dropIfExists('offres_importees');
        Schema::dropIfExists('sources_offres');
    }
};
