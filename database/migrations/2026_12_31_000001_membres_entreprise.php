<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 4.1 : membres d'un compte entreprise (invités par email, avec un rôle).
 * Le propriétaire reste l'utilisateur lié à entreprises.user_id.
 * Un membre retiré garde sa ligne (rien n'est supprimé).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membres', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('email', 255);
            $table->string('prenom', 80);
            $table->string('nom', 80);
            $table->string('role', 30);
            $table->string('statut', 20)->default('invite'); // invite | actif | retire | annule
            $table->string('jeton_hash', 64)->nullable()->unique();
            $table->timestamp('jeton_expire_le')->nullable();
            $table->foreignId('invite_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepte_le')->nullable();
            $table->timestamp('retire_le')->nullable();
            $table->foreignId('retire_par')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motif_retrait')->nullable();
            $table->boolean('lecture_seule')->default(false);
            $table->timestamp('dernier_acces_le')->nullable();
            $table->timestamps();
            $table->index(['entreprise_id', 'statut']);
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membres');
    }
};
