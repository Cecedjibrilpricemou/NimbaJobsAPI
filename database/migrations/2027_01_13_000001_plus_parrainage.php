<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 11.2 : formule candidat « Plus » (payée, offerte ou parrainée par une
 * organisation) et apparitions des profils dans la CVthèque (compteur par jour).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parrainages', function (Blueprint $table) {
            $table->id();
            $table->string('nom_organisation', 120);
            $table->string('type', 10)->default('ong');
            $table->string('email_contact', 190)->nullable();
            $table->unsignedInteger('places');
            $table->unsignedSmallInteger('mois');
            $table->string('code', 8)->unique();
            $table->string('jeton_suivi', 40)->unique();
            $table->date('expire_le')->nullable();
            $table->boolean('actif')->default(true);
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('abonnements_plus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('mois');
            $table->string('origine', 12);
            $table->foreignId('parrainage_id')->nullable()->constrained('parrainages')->nullOnDelete();
            $table->string('reference', 10)->nullable()->unique();
            $table->string('operateur', 10)->nullable();
            $table->string('numero_transaction', 60)->nullable();
            $table->unsignedInteger('montant')->nullable();
            $table->string('devise', 3)->nullable();
            $table->string('statut', 12);
            $table->string('motif', 300)->nullable();
            $table->timestamp('debut_le')->nullable();
            $table->timestamp('fin_le')->nullable();
            $table->foreignId('traitee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('traitee_le')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'statut']);
            $table->index(['statut', 'fin_le']);
        });

        Schema::create('cvtheque_apparitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('jour');
            $table->unsignedInteger('nb')->default(0);
            $table->unique(['user_id', 'jour']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cvtheque_apparitions');
        Schema::dropIfExists('abonnements_plus');
        Schema::dropIfExists('parrainages');
    }
};
