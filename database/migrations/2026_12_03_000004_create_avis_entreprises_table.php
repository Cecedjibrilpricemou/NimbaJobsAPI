<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Point 15 — avis des stagiaires (et salariés, freelances) sur l'entreprise.
 * Un seul avis par dossier terminé ; publié seulement après modération.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('avis_entreprises', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stage_id')->unique()->constrained('stages')->cascadeOnDelete();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            // Compte supprimé : l'avis publié reste, sans lien vers son auteur
            $table->foreignId('etudiant_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('note');
            $table->json('criteres');
            $table->text('commentaire');
            $table->string('statut', 12)->default('en_attente')->index();
            $table->string('motif_refus', 500)->nullable();
            $table->timestamp('modere_le')->nullable();
            $table->text('reponse')->nullable();
            $table->timestamp('repondu_le')->nullable();
            $table->timestamps();
            $table->index(['entreprise_id', 'statut']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avis_entreprises');
    }
};
