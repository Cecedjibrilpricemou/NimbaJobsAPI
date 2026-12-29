<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Collecte automatique (I2.1) : pages web lues par l'IA, par envoi groupé
 * (lots), avec le journal des lectures pour les limites de coût.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sources_offres', function (Blueprint $table) {
            // Empreinte du texte de la page : page inchangée = pas d'appel à l'IA
            $table->char('empreinte_page', 64)->nullable();
        });

        Schema::table('offres_importees', function (Blueprint $table) {
            $table->json('couverture')->nullable();
        });

        Schema::create('collecte_lots_ia', function (Blueprint $table) {
            $table->id();
            $table->string('lot', 120)->unique();
            $table->string('etape', 10); // liste | detail
            $table->string('statut', 10)->default('en_cours'); // en_cours | termine | erreur
            $table->string('modele', 40);
            // Ce qu'il faut savoir pour traiter chaque réponse (source, liens de la page…)
            $table->json('demandes');
            $table->timestamp('termine_le')->nullable();
            $table->timestamps();
        });

        Schema::create('collecte_lectures_ia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lot_id')->constrained('collecte_lots_ia')->cascadeOnDelete();
            $table->foreignId('source_offre_id')->nullable()->constrained('sources_offres')->nullOnDelete();
            $table->string('demande', 60);
            $table->string('modele', 40);
            $table->unsignedInteger('jetons_entree')->default(0);
            $table->unsignedInteger('jetons_sortie')->default(0);
            // Coût réservé à l'envoi (maximum possible), remplacé par le coût réel à la réponse
            $table->decimal('cout', 10, 6)->default(0);
            $table->string('resultat', 12)->default('en_attente');
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collecte_lectures_ia');
        Schema::dropIfExists('collecte_lots_ia');
        Schema::table('offres_importees', fn (Blueprint $table) => $table->dropColumn('couverture'));
        Schema::table('sources_offres', fn (Blueprint $table) => $table->dropColumn('empreinte_page'));
    }
};
