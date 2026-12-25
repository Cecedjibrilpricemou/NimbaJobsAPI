<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 7.1 : expériences vérifiées (fin de stage, d'emploi, de mission ou de
 * petit boulot) avec les compétences confirmées par l'entreprise ou la
 * personne qui a publié, et profil court « métier » (sans CV).
 * Les dossiers déjà terminés deviennent des expériences vérifiées (sans compétences).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('experiences_verifiees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 20);                 // stage | petit_boulot
            $table->unsignedBigInteger('source_id');      // id du dossier ou de la candidature
            $table->string('type', 20);                   // stage, alternance, emploi, freelance, petit_boulot
            $table->string('titre', 255);
            $table->string('structure', 255);             // entreprise, ou « Mariama D. » pour un particulier
            $table->foreignId('entreprise_id')->nullable()->constrained('entreprises')->nullOnDelete();
            $table->date('debut')->nullable();
            $table->date('fin')->nullable();
            $table->json('competences')->nullable();      // confirmées : 5 au plus (3 pour un petit boulot)
            $table->boolean('recommande')->nullable();
            $table->string('attestation_code', 20)->nullable();
            $table->timestamp('confirme_le')->nullable(); // compétences cochées
            $table->boolean('masquee')->default(false);
            $table->timestamps();
            $table->unique(['source', 'source_id']);
            $table->index(['user_id', 'masquee']);
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->string('metier', 80)->nullable();
            $table->unsignedSmallInteger('annees_experience')->nullable();
            $table->string('quartier', 100)->nullable();
            $table->string('presentation_courte', 300)->nullable();
        });

        \App\Services\ExperiencesVerifiees::rattraper();
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn(['metier', 'annees_experience', 'quartier', 'presentation_courte']);
        });
        Schema::dropIfExists('experiences_verifiees');
    }
};
