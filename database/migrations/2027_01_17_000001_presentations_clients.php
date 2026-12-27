<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot C3 « Cabinets » : liste courte d'un mandat.
 * Une candidature n'est montrée au client qu'après l'accord de la personne candidate.
 * Le client donne son avis avec un lien sans compte (jeton gardé en empreinte).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('presentations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('mandat_id')->constrained('mandats')->cascadeOnDelete();
            $table->foreignId('candidature_id')->constrained('candidatures')->cascadeOnDelete();
            $table->string('statut', 20)->default('en_attente_accord');
            $table->text('note_cabinet')->nullable();
            $table->timestamp('accord_le')->nullable();
            $table->timestamp('decision_le')->nullable();
            $table->text('avis_client')->nullable();
            $table->unsignedBigInteger('cree_par')->nullable();
            $table->timestamps();
            $table->unique(['mandat_id', 'candidature_id']);
        });

        Schema::table('mandats', function (Blueprint $table) {
            $table->string('lien_client_hash', 64)->nullable()->unique();
            $table->timestamp('lien_client_expire_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mandats', function (Blueprint $table) {
            $table->dropUnique(['lien_client_hash']);
            $table->dropColumn(['lien_client_hash', 'lien_client_expire_le']);
        });
        Schema::dropIfExists('presentations');
    }
};
