<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 8.1 « NimbaJobs Bureau » : clients (sans compte) et dossiers de l'entreprise.
 * Un dossier s'archive, il ne se supprime pas ; un client ne se supprime que sans dossier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bureau_clients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->string('nom', 150);
            $table->string('type', 20)->default('personne'); // personne | entreprise
            $table->string('telephone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('adresse', 255)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['entreprise_id', 'nom']);
        });

        Schema::create('bureau_dossiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->unsignedInteger('numero'); // numéro dans l'entreprise : #1, #2…
            $table->foreignId('client_id')->nullable()->constrained('bureau_clients')->restrictOnDelete();
            $table->string('titre', 150);
            $table->text('description')->nullable();
            $table->string('statut', 20)->default('ouvert'); // ouvert | en_attente | termine | archive
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('echeance')->nullable();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('termine_le')->nullable();
            $table->timestamps();
            $table->unique(['entreprise_id', 'numero']);
            $table->index(['entreprise_id', 'statut']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bureau_dossiers');
        Schema::dropIfExists('bureau_clients');
    }
};
