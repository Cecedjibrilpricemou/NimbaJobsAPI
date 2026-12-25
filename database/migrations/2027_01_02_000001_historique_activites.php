<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 5.1 : historique d'activité infalsifiable d'une entreprise.
 *  - chaque ligne est scellée avec la précédente (empreinte SHA-256 en chaîne) ;
 *  - PostgreSQL refuse toute modification, et toute suppression tant que
 *    l'entreprise existe (seule la suppression du compte efface ses lignes) ;
 *  - pas de clé étrangère vers users : la personne est recopiée dans la ligne.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('historique_activites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('auteur_type', 15); // proprietaire | membre | admin | systeme
            $table->string('auteur_nom', 170)->nullable();
            $table->string('auteur_email', 255)->nullable();
            $table->string('auteur_role', 60)->nullable();
            $table->string('categorie', 20);
            $table->string('action', 40);
            $table->string('objet', 255)->nullable();
            $table->json('details')->nullable();
            $table->timestamp('cree_le', 6);
            $table->char('empreinte_precedente', 64)->nullable();
            $table->char('empreinte', 64);
            $table->index(['entreprise_id', 'id']);
            $table->index(['entreprise_id', 'cree_le']);
            $table->index(['entreprise_id', 'user_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION historique_protege() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        IF NOT EXISTS (SELECT 1 FROM entreprises WHERE id = OLD.entreprise_id) THEN
                            RETURN OLD;
                        END IF;
                    END IF;
                    RAISE EXCEPTION 'historique_activites : les lignes ne peuvent être ni modifiées ni supprimées';
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER historique_protege BEFORE UPDATE OR DELETE ON historique_activites
                    FOR EACH ROW EXECUTE FUNCTION historique_protege();
                CREATE TRIGGER historique_protege_vidage BEFORE TRUNCATE ON historique_activites
                    FOR EACH STATEMENT EXECUTE FUNCTION historique_protege();
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('historique_activites');
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS historique_protege()');
        }
    }
};
