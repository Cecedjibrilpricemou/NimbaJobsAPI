<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alertes email : nouvelles offres qui correspondent au profil (une fois par
 * jour au plus). Activées par défaut, désactivables depuis le profil ou par
 * le lien présent dans chaque email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->boolean('alertes_email')->default(true);
            $table->timestamp('alertes_envoyees_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn(['alertes_email', 'alertes_envoyees_le']);
        });
    }
};
