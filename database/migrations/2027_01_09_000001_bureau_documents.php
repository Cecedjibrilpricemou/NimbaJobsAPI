<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 8.2 « NimbaJobs Bureau » : documents privés des dossiers.
 * Un même nom dans un dossier = nouvelle version (les anciennes restent téléchargeables).
 * Corbeille : seul le propriétaire supprime pour de bon. Lien de dépôt client valable 7 jours.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bureau_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('dossier_id')->constrained('bureau_dossiers')->cascadeOnDelete();
            $table->string('nom', 200);
            $table->string('nom_cle', 200); // nom en minuscules : sert à reconnaître une nouvelle version
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('corbeille_le')->nullable();
            $table->foreignId('corbeille_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['dossier_id', 'nom_cle']);
            $table->index(['entreprise_id', 'corbeille_le']);
        });

        Schema::create('bureau_document_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('bureau_documents')->cascadeOnDelete();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete(); // calcul de l'espace utilisé
            $table->unsignedInteger('numero');
            $table->string('chemin', 255);
            $table->unsignedBigInteger('taille');
            $table->string('mime', 150)->nullable();
            $table->foreignId('ajoute_par')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('par_client')->default(false);
            $table->timestamps();
            $table->unique(['document_id', 'numero']);
            $table->index('entreprise_id');
        });

        Schema::create('bureau_liens_depot', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('dossier_id')->constrained('bureau_dossiers')->cascadeOnDelete();
            $table->string('jeton_hash', 64)->unique();
            $table->timestamp('expire_le');
            $table->timestamp('desactive_le')->nullable();
            $table->unsignedInteger('depots')->default(0);
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['dossier_id', 'desactive_le']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bureau_liens_depot');
        Schema::dropIfExists('bureau_document_versions');
        Schema::dropIfExists('bureau_documents');
    }
};
