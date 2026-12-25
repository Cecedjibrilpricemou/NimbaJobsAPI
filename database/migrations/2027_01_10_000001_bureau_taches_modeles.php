<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 8.3 « NimbaJobs Bureau » : tâches (liées à un dossier ou libres), rappel du matin
 * (un email au plus par personne et par jour) et modèles de dossier personnalisés (Pass).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bureau_taches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('dossier_id')->nullable()->constrained('bureau_dossiers')->cascadeOnDelete();
            $table->string('titre', 200);
            $table->text('note')->nullable();
            $table->foreignId('assigne_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('echeance')->nullable();
            $table->timestamp('fait_le')->nullable();
            $table->foreignId('fait_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['entreprise_id', 'fait_le']);
            $table->index(['assigne_id', 'fait_le']);
            $table->index('dossier_id');
        });

        Schema::create('bureau_rappels_taches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('jour');
            $table->timestamp('created_at')->nullable();
            $table->unique(['user_id', 'jour']);
        });

        Schema::create('bureau_modeles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->string('nom', 100);
            $table->string('description', 500)->nullable();
            $table->json('taches'); // [{ titre, jours }] : jours après la création du dossier (facultatif)
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('entreprise_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bureau_modeles');
        Schema::dropIfExists('bureau_rappels_taches');
        Schema::dropIfExists('bureau_taches');
    }
};
