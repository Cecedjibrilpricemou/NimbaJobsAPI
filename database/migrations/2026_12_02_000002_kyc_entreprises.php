<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * KYC des entreprises :
 *  - informations légales (forme juridique, RCCM, NIF, agrément, siège, site) ;
 *  - responsable du compte (nom, prénom, fonction, email, téléphone, représentant légal ?) ;
 *  - statuts : brouillon (dossier non soumis) -> en_cours (à examiner) -> a_completer
 *    (compléments demandés) -> valider | annuler ;
 *  - décision tracée (par qui, quand, motif) ;
 *  - pièces justificatives (documents_entreprise) et historique (historique_kyc) ;
 *  - email vérifié (users.email_verified_at), rempli à la 1re saisie d'un code reçu par email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('email_verified_at')->nullable()->after('email');
        });

        Schema::table('entreprises', function (Blueprint $table) {
            $table->string('forme_juridique', 30)->nullable()->after('nom_entreprise');
            $table->string('rccm', 60)->nullable()->unique()->after('forme_juridique');
            $table->string('nif', 30)->nullable()->unique()->after('rccm');
            $table->string('numero_agrement', 60)->nullable()->unique()->after('nif');
            $table->string('adresse_siege')->nullable()->after('localisation');
            $table->string('site_web')->nullable()->after('adresse_siege');
            $table->string('resp_prenom', 100)->nullable();
            $table->string('resp_nom', 100)->nullable();
            $table->string('resp_fonction', 100)->nullable();
            $table->string('resp_email')->nullable();
            $table->string('resp_telephone', 20)->nullable();
            $table->boolean('resp_representant_legal')->default(true);
            $table->foreignId('decide_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decide_le')->nullable();
            $table->text('motif_decision')->nullable();
            $table->timestamp('soumis_le')->nullable();
        });
        DB::statement("ALTER TABLE entreprises ALTER COLUMN statut SET DEFAULT 'brouillon'");

        // Statut : enum PostgreSQL (contrainte CHECK) -> chaîne + nouvelle contrainte
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE entreprises DROP CONSTRAINT IF EXISTS entreprises_statut_check');
            DB::statement("ALTER TABLE entreprises ALTER COLUMN statut TYPE varchar(20)");
            DB::statement("ALTER TABLE entreprises ADD CONSTRAINT entreprises_statut_check CHECK (statut IN ('brouillon','en_cours','a_completer','valider','annuler'))");
        }
        // Entreprises en attente inscrites AVANT le KYC (aucune pièce) : elles
        // doivent d'abord compléter leur dossier. Les comptes déjà validés
        // restent validés.
        DB::table('entreprises')->where('statut', 'en_cours')->update(['statut' => 'brouillon']);

        Schema::create('documents_entreprise', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);           // rccm, nif, agrement, identite, mandat, statuts
            $table->string('chemin');             // disque privé "local"
            $table->string('nom_original');
            $table->string('mime', 100);
            $table->unsignedInteger('taille');
            $table->string('statut', 20)->default('en_attente'); // en_attente, conforme, non_conforme
            $table->text('commentaire')->nullable();
            $table->foreignId('verifie_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verifie_le')->nullable();
            $table->timestamps();
            $table->unique(['entreprise_id', 'type']); // une pièce par type (remplacée si redéposée)
        });

        Schema::create('historique_kyc', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // auteur
            $table->string('action', 40);
            $table->text('details')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('historique_kyc');
        Schema::dropIfExists('documents_entreprise');
        Schema::table('entreprises', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decide_par');
            $table->dropColumn(['forme_juridique', 'rccm', 'nif', 'numero_agrement', 'adresse_siege', 'site_web',
                'resp_prenom', 'resp_nom', 'resp_fonction', 'resp_email', 'resp_telephone', 'resp_representant_legal',
                'decide_le', 'motif_decision', 'soumis_le']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('email_verified_at'));
    }
};
