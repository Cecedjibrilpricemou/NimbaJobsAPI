<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offres de bourses (type « bourse ») : ce que couvre la bourse
 * (frais de scolarité, allocation, logement, voyage, assurance).
 * Le pays d'études, le niveau et la date limite réutilisent pays,
 * niveau_requis et date_fin. Les offres existantes ne changent pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->json('couverture')->nullable()->after('lien_candidature');
        });
    }

    public function down(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->dropColumn('couverture');
        });
    }
};
