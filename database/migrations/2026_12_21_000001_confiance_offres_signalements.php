<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot Confiance.
 *
 * Offres :
 *  - rémunération détaillée : "montant" (salaire = montant ou minimum,
 *    salaire_max = maximum d'une fourchette, période), "a_negocier" ou
 *    "non_remunere" (stages). Vide = ancienne offre, affichée « Non précisé » ;
 *  - vérification : "publiee" (visible), "en_verification" (cachée en attendant
 *    l'admin : 3 signalements ou signal d'arnaque détecté) ou "retiree".
 *
 * Signalements : une personne connectée signale une offre une seule fois.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->string('remuneration', 15)->nullable()->after('salaire');
            $table->decimal('salaire_max', 12, 2)->nullable()->after('remuneration');
            $table->string('salaire_periode', 10)->nullable()->after('salaire_max');
            $table->string('moderation', 20)->default('publiee')->index()->after('statut');
            $table->string('moderation_motif', 500)->nullable()->after('moderation');
            // Signaux d'arnaque acceptés par l'admin (ex. « aucun frais de dossier ») :
            // ils ne bloquent plus l'offre lors d'une modification
            $table->json('signaux_acceptes')->nullable()->after('moderation_motif');
            $table->string('moderation_decision', 20)->nullable()->after('signaux_acceptes');
            $table->foreignId('moderation_decide_par')->nullable()->after('moderation_decision')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('moderation_decide_le')->nullable()->after('moderation_decide_par');
        });

        // Les offres qui ont déjà un salaire sont des offres « avec montant »
        DB::table('offres')->whereNotNull('salaire')->update(['remuneration' => 'montant']);

        Schema::create('signalements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offre_id')->constrained('offres')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('motif', 30);
            $table->text('precision')->nullable();
            $table->string('statut', 12)->default('en_attente')->index(); // en_attente, traite
            $table->timestamps();
            $table->unique(['offre_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signalements');

        Schema::table('offres', function (Blueprint $table) {
            $table->dropConstrainedForeignId('moderation_decide_par');
            $table->dropIndex(['moderation']);
            $table->dropColumn(['remuneration', 'salaire_max', 'salaire_periode', 'moderation', 'moderation_motif',
                                'signaux_acceptes', 'moderation_decision', 'moderation_decide_le']);
        });
    }
};
