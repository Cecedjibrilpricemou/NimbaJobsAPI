<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connexion avec Google : identifiant Google du compte relié, et si le titulaire
 * a choisi son mot de passe (un compte créé avec Google reçoit un mot de passe
 * aléatoire que personne ne connaît).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('google_id', 64)->nullable()->unique();
            $table->boolean('mot_de_passe_choisi')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['google_id']);
            $table->dropColumn(['google_id', 'mot_de_passe_choisi']);
        });
    }
};
