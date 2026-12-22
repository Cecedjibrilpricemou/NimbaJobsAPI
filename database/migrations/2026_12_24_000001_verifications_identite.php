<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot A3.1 : avant son premier petit boulot, un particulier fait vérifier
 * une fois sa pièce d'identité par l'admin. Les fichiers sont privés
 * (storage/app/private/identites) et supprimés 90 jours après un refus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verifications_identite', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('type_piece', 20);          // cni, passeport, carte_consulaire, permis
            $table->string('recto')->nullable();       // chemin du fichier (null après la purge)
            $table->string('verso')->nullable();
            $table->string('statut', 20)->default('en_attente'); // en_attente, verifiee, refusee
            $table->text('motif')->nullable();         // motif du refus, envoyé à la personne
            $table->foreignId('decide_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decide_le')->nullable();
            $table->timestamp('soumis_le')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verifications_identite');
    }
};
