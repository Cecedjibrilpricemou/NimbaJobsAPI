<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Point 5 bis — le dossier couvre aussi l'emploi (confirmation d'embauche,
 * certificat de travail) et le freelance (fiche de mission, attestation).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stages', function (Blueprint $table) {
            $table->string('nature', 10)->default('stage')->index()->after('etudiant_id');
            $table->string('type_contrat', 20)->nullable()->after('nature');
        });
    }

    public function down(): void
    {
        Schema::table('stages', function (Blueprint $table) {
            $table->dropColumn(['nature', 'type_contrat']);
        });
    }
};
