<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Priorité 2 — coller à un usage réel.
 *
 * 1. OFFRES : type (stage / emploi / alternance / freelance), domaine,
 *    niveau requis. La plateforme ne gérait que des stages alors que le
 *    projet vise aussi les jeunes diplômés et professionnels.
 *
 * 2. CANDIDATURES : suivi réaliste
 *      en_attente (reçue) -> vue -> entretien -> acceptee | refusee
 *    + message de l'entreprise au candidat (motif de refus, consignes...)
 *    + date et lieu de l'entretien.
 *    La colonne "status" passe d'un enum figé à une chaîne : la liste des
 *    statuts autorisés est contrôlée par l'application (Candidature::STATUTS).
 *
 * 3. PROFILS : type de profil, ville, compétences, disponibilité,
 *    présentation, et un CV enregistré une fois pour toutes (réutilisable
 *    à chaque candidature).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->string('type', 20)->default('stage')->after('titre');
            $table->string('domaine', 100)->nullable()->after('type');
            $table->string('niveau_requis', 60)->nullable()->after('domaine');
        });

        // PostgreSQL : l'ancien enum a créé une contrainte CHECK qui
        // refuserait les nouveaux statuts -> on la supprime avant de changer le type.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE candidatures DROP CONSTRAINT IF EXISTS candidatures_status_check');
        }
        Schema::table('candidatures', function (Blueprint $table) {
            $table->string('status', 20)->default('en_attente')->change();
            $table->text('message_entreprise')->nullable();
            $table->dateTime('date_entretien')->nullable();
            $table->string('lieu_entretien', 255)->nullable();
            $table->timestamp('vue_le')->nullable();
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->string('type_profil', 20)->default('etudiant');
            $table->string('ville', 100)->nullable();
            $table->text('competences')->nullable();      // JSON : ["Laravel", "Angular"]
            $table->string('disponibilite', 60)->nullable(); // ex. "Immédiate", "Janvier 2027"
            $table->text('presentation')->nullable();
            $table->string('cv', 255)->nullable();        // chemin du PDF (storage/app/private/cvs-profils)
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn(['type_profil', 'ville', 'competences', 'disponibilite', 'presentation', 'cv']);
        });
        Schema::table('candidatures', function (Blueprint $table) {
            $table->dropColumn(['message_entreprise', 'date_entretien', 'lieu_entretien', 'vue_le']);
        });
        Schema::table('offres', function (Blueprint $table) {
            $table->dropColumn(['type', 'domaine', 'niveau_requis']);
        });
    }
};
