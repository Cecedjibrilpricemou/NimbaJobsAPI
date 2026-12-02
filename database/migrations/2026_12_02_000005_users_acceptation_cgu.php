<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Consentement : version des conditions d'utilisation acceptée et date.
 * Comptes existants : vide -> acceptation demandée à la prochaine connexion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('cgu_version', 20)->nullable()->after('role');
            $table->timestamp('cgu_acceptees_le')->nullable()->after('cgu_version');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['cgu_version', 'cgu_acceptees_le']);
        });
    }
};
