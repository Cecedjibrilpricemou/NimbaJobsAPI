<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 6.1 : recrutement en équipe.
 *  - notes internes sur une candidature (jamais visibles par la personne candidate) ;
 *  - modèles de messages de l'entreprise ;
 *  - option « CV anonyme » d'une offre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->boolean('cv_anonyme')->default(false);
        });

        Schema::create('notes_candidature', function (Blueprint $table) {
            $table->id();
            $table->foreignId('candidature_id')->constrained('candidatures')->cascadeOnDelete();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('auteur_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('auteur_nom', 150)->nullable();
            $table->text('texte');
            $table->timestamps();
            $table->index('candidature_id');
        });

        Schema::create('modeles_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->string('nom', 80);
            $table->string('statut', 20); // entretien | acceptee | refusee
            $table->text('texte');
            $table->timestamps();
            $table->unique(['entreprise_id', 'nom']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modeles_messages');
        Schema::dropIfExists('notes_candidature');
        Schema::table('offres', function (Blueprint $table) {
            $table->dropColumn('cv_anonyme');
        });
    }
};
