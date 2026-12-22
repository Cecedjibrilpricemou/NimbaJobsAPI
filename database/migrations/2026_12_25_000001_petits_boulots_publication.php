<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot A3.2 — Petits boulots : publication.
 *  - offres : publiées aussi par un particulier (user_id), avec catégorie,
 *    quartier, nombre de personnes, date et heure de début et de fin ;
 *  - users : un compte candidat peut être bloqué puis débloqué par l'admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            // Particulier qui publie (null pour une entreprise ou un organisme)
            $table->foreignId('user_id')->nullable()->after('entreprise_id')->constrained('users')->cascadeOnDelete();
            $table->string('categorie', 30)->nullable()->after('type');
            $table->string('quartier', 100)->nullable()->after('location');
            $table->unsignedTinyInteger('nombre_personnes')->nullable()->after('categorie');
            $table->dateTime('debut_le')->nullable()->after('date_fin');
            $table->dateTime('fin_le')->nullable()->after('debut_le');
            $table->index(['type', 'debut_le']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('bloque_le')->nullable();
            $table->text('motif_blocage')->nullable();
            $table->foreignId('bloque_par')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bloque_par');
            $table->dropColumn(['bloque_le', 'motif_blocage']);
        });

        Schema::table('offres', function (Blueprint $table) {
            $table->dropIndex(['type', 'debut_le']);
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['categorie', 'quartier', 'nombre_personnes', 'debut_le', 'fin_le']);
        });
    }
};
