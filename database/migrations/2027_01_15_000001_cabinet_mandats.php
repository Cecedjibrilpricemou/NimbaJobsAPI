<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot C1 « Cabinets » : un compte entreprise peut devenir un compte cabinet
 * (recrutement pour des clients). Un mandat = un besoin d'un client du Bureau :
 * poste, nombre de personnes, délai, conditions, responsable et avancement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entreprises', function (Blueprint $table) {
            $table->boolean('cabinet')->default(false);
        });

        Schema::create('mandats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->unsignedInteger('numero'); // numéro dans le cabinet : M-1, M-2…
            // Pas de « restrict » : la suppression du compte (cascade) doit pouvoir tout effacer ; l'API refuse de supprimer un client qui a des mandats
            $table->foreignId('client_id')->constrained('bureau_clients');
            $table->string('poste', 150);
            $table->unsignedSmallInteger('nombre_postes')->default(1);
            $table->string('lieu', 150)->nullable();
            $table->string('type_contrat', 30)->nullable(); // cdi | cdd | stage | interim | autre
            $table->date('date_limite')->nullable();
            $table->text('conditions')->nullable(); // salaire, avantages, profil attendu
            $table->string('statut', 20)->default('ouvert'); // ouvert | suspendu | pourvu | annule
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cloture_le')->nullable();
            $table->timestamps();
            $table->unique(['entreprise_id', 'numero']);
            $table->index(['entreprise_id', 'statut']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mandats');
        Schema::table('entreprises', function (Blueprint $table) {
            $table->dropColumn('cabinet');
        });
    }
};
