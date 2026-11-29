<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paramètres du site modifiables par l'admin (nom de la plateforme,
 * contact, textes de l'accueil, FAQ, logo...).
 *
 * Stockage clé / valeur : seules les valeurs MODIFIÉES sont enregistrées.
 * Les valeurs par défaut sont définies dans App\Support\ParametresSite :
 * une clé absente de la table = valeur par défaut.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parametres', function (Blueprint $table) {
            $table->id();
            $table->string('cle', 100)->unique();
            $table->text('valeur')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parametres');
    }
};
