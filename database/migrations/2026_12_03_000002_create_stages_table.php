<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Point 5 — suivi des stages.
 * Un dossier de stage naît quand une entreprise accepte une candidature à
 * un stage ou une alternance : convention (validée par l'entreprise et le
 * stagiaire), points de suivi, évaluation de fin de stage, attestation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('candidature_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('offre_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entreprise_id')->constrained()->cascadeOnDelete();
            $table->foreignId('etudiant_id')->constrained('users')->cascadeOnDelete();
            $table->string('statut', 20)->default('convention')->index();

            // Convention (renseignée par l'entreprise)
            $table->date('date_debut')->nullable();
            $table->date('date_fin')->nullable();
            $table->string('lieu', 150)->nullable();
            $table->string('horaires', 150)->nullable();
            $table->decimal('gratification', 14, 2)->nullable();
            $table->string('devise', 3)->nullable();
            $table->text('missions')->nullable();
            $table->string('tuteur_nom', 150)->nullable();
            $table->string('tuteur_fonction', 150)->nullable();
            $table->string('tuteur_email', 150)->nullable();
            $table->string('tuteur_telephone', 30)->nullable();
            $table->timestamp('valide_entreprise_le')->nullable();
            $table->string('valide_entreprise_par', 150)->nullable();
            $table->timestamp('valide_etudiant_le')->nullable();

            // Fin de stage
            $table->date('date_fin_effective')->nullable();
            $table->json('evaluation')->nullable();
            $table->timestamp('evalue_le')->nullable();
            $table->string('attestation_code', 12)->nullable()->unique();

            $table->timestamp('annule_le')->nullable();
            $table->string('motif_annulation', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('suivis_stage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stage_id')->constrained()->cascadeOnDelete();
            $table->string('titre', 100);
            $table->text('contenu');
            $table->text('commentaire')->nullable();
            $table->timestamp('commente_le')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suivis_stage');
        Schema::dropIfExists('stages');
    }
};
