<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 12 : établissements (écoles, universités, centres de formation).
 * Le candidat se rattache avec le code de son établissement ; l'établissement
 * voit des chiffres sur ses étudiants par un lien secret, jamais de nom.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('etablissements', function (Blueprint $table) {
            $table->id();
            $table->string('nom', 150);
            $table->string('type', 20)->default('universite');
            $table->string('ville', 80)->nullable();
            $table->string('pays', 80)->nullable();
            $table->string('email_contact', 190)->nullable();
            $table->string('code', 8)->unique();
            $table->string('jeton_espace', 40)->unique();
            $table->boolean('actif')->default(true);
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->foreignId('etablissement_id')->nullable()->constrained('etablissements')->nullOnDelete();
            $table->timestamp('etablissement_depuis')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('etablissement_id');
            $table->dropColumn('etablissement_depuis');
        });
        Schema::dropIfExists('etablissements');
    }
};
