<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 7.2 : passeport de compétences public (/passeport/{code}).
 * Désactivé par défaut ; la personne choisit les blocs visibles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passeports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('code', 10)->unique();
            $table->boolean('actif')->default(false);
            $table->json('blocs');
            $table->boolean('nom_complet')->default(false);
            $table->boolean('telephone')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passeports');
    }
};
