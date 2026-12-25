<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 9 : absences de l'équipe (congé, maladie, mission…), avec une personne qui
 * reprend les tâches pendant ce temps (elle reçoit leur rappel du matin).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('absences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('du');
            $table->date('au');
            $table->string('motif', 20)->default('conge');
            $table->string('note', 200)->nullable();
            $table->foreignId('remplacant_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['entreprise_id', 'au']);
            $table->index(['user_id', 'du', 'au']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('absences');
    }
};
