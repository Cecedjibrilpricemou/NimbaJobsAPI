<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Double authentification à la connexion : un code à 6 chiffres (4 à l'origine) est envoyé
 * par email après la vérification du mot de passe.
 *
 * Rien n'est stocké en clair :
 *  - "challenge_hash" : empreinte SHA-256 de l'identifiant remis au navigateur ;
 *  - "code_hash"      : code haché (bcrypt), comme un mot de passe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otp_connexions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('challenge_hash', 64)->unique();
            $table->string('code_hash');
            $table->timestamp('expire_le');
            $table->unsignedTinyInteger('tentatives')->default(0);
            $table->unsignedTinyInteger('renvois')->default(0);
            $table->timestamp('envoye_le');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_connexions');
    }
};
