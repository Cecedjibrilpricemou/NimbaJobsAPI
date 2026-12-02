<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mot de passe oublié en 3 étapes :
 *   1. email -> code à 6 chiffres envoyé par email (challenge remis au navigateur) ;
 *   2. code correct -> jeton de réinitialisation (15 min, usage unique) ;
 *   3. jeton + nouveau mot de passe -> mot de passe modifié.
 * Rien n'est stocké en clair : empreintes SHA-256 (challenge, jeton) et code haché.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reinitialisations_mot_de_passe', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('challenge_hash', 64)->unique();
            $table->string('code_hash');
            $table->timestamp('expire_le');
            $table->unsignedTinyInteger('tentatives')->default(0);
            $table->unsignedTinyInteger('renvois')->default(0);
            $table->timestamp('envoye_le');
            // Rempli une fois le code validé (étape 3)
            $table->string('jeton_hash', 64)->nullable()->unique();
            $table->timestamp('jeton_expire_le')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reinitialisations_mot_de_passe');
    }
};
