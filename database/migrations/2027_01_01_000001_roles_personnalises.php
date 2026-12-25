<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 4.2 : rôles créés par chaque entreprise (cases à cocher).
 * Un membre qui a un de ces rôles porte la valeur « perso-{id} » dans membres.role.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles_entreprise', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->string('nom', 40);
            $table->json('permissions');
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('modifie_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('entreprise_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('roles_entreprise');
    }
};
