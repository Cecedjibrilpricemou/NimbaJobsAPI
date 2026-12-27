<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot C2 « Cabinets » : une offre d'un cabinet peut être rattachée à un mandat
 * (le besoin d'un client). Avec « client confidentiel », le nom du client
 * n'apparaît jamais sur le site public ni pour les candidats.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->foreignId('mandat_id')->nullable()->constrained('mandats')->nullOnDelete();
            $table->boolean('client_confidentiel')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mandat_id');
            $table->dropColumn('client_confidentiel');
        });
    }
};
