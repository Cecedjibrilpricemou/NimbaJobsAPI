<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 3.1 — Base premium (sans paiement en ligne).
 *
 *  - demandes_paiement : pass ou pack de crédits demandé par une entreprise,
 *    payé par Orange Money ou MTN avec une référence, vérifié par l'admin.
 *    Jamais supprimées (le nom de l'entreprise est gardé si le compte disparaît).
 *  - abonnements : Pass Pro ou Pass Entreprise de 6 ou 12 mois (user_id prévu
 *    pour l'offre candidat Plus, vendue plus tard).
 *  - lots_credits : crédits achetés, offerts ou inclus dans un pass, valables
 *    12 mois (ou jusqu'à la fin du pass) ; consommés du plus ancien au plus récent.
 *  - mouvements_credits : chaque crédit utilisé (offre en plus, mise en avant).
 *  - journal_abonnements : chaque action (activation, refus, prolongation…),
 *    avec son auteur. Jamais supprimé.
 *  - offres.credit_utilise : offre publiée au-delà des 3 offres gratuites.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demandes_paiement', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->nullable()->constrained('entreprises')->nullOnDelete();
            $table->string('nom_entreprise', 255);
            $table->string('objet', 20); // pass | credits
            $table->string('formule', 20)->nullable(); // pro | entreprise
            $table->unsignedSmallInteger('duree_mois')->nullable();
            $table->unsignedInteger('credits')->nullable();
            $table->unsignedBigInteger('montant');
            $table->string('devise', 3);
            $table->string('reference', 12)->unique();
            $table->string('operateur', 10)->nullable(); // orange | mtn
            $table->string('numero_transaction', 40)->nullable();
            $table->string('statut', 20)->default('a_payer'); // a_payer | a_verifier | validee | refusee | annulee
            $table->text('motif_refus')->nullable();
            $table->timestamp('declaree_le')->nullable();
            $table->timestamp('traitee_le')->nullable();
            $table->foreignId('traitee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['statut', 'declaree_le']);
        });

        Schema::create('abonnements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->nullable()->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete(); // offre Plus (plus tard)
            $table->string('formule', 20); // pro | entreprise | plus
            $table->timestamp('debut_le');
            $table->timestamp('fin_le');
            $table->string('statut', 20)->default('actif'); // actif | arrete | remplace
            $table->string('origine', 20); // paiement | offert
            $table->foreignId('demande_id')->nullable()->constrained('demandes_paiement')->nullOnDelete();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motif')->nullable();
            $table->timestamp('arrete_le')->nullable();
            $table->foreignId('arrete_par')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motif_arret')->nullable();
            $table->timestamp('rappel_j7_le')->nullable();
            $table->timestamp('rappel_j1_le')->nullable();
            $table->timestamp('fin_notifiee_le')->nullable();
            $table->timestamps();
            $table->index(['entreprise_id', 'statut', 'fin_le']);
        });

        Schema::create('lots_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->unsignedInteger('quantite');
            $table->unsignedInteger('restant');
            $table->timestamp('expire_le');
            $table->string('origine', 20); // achat | offert | pass
            $table->foreignId('demande_id')->nullable()->constrained('demandes_paiement')->nullOnDelete();
            $table->foreignId('abonnement_id')->nullable()->constrained('abonnements')->nullOnDelete();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motif')->nullable();
            $table->timestamps();
            $table->index(['entreprise_id', 'expire_le']);
        });

        Schema::create('mouvements_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('lot_credit_id')->constrained('lots_credits')->cascadeOnDelete();
            $table->unsignedInteger('quantite');
            $table->string('motif', 30); // offre | mise_en_avant
            $table->foreignId('offre_id')->nullable()->constrained('offres')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('journal_abonnements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->nullable()->constrained('entreprises')->nullOnDelete();
            $table->string('nom_entreprise', 255);
            $table->string('action', 30);
            $table->json('details')->nullable();
            $table->foreignId('auteur_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['entreprise_id', 'created_at']);
        });

        Schema::table('offres', function (Blueprint $table) {
            $table->boolean('credit_utilise')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('offres', fn (Blueprint $table) => $table->dropColumn('credit_utilise'));
        Schema::dropIfExists('journal_abonnements');
        Schema::dropIfExists('mouvements_credits');
        Schema::dropIfExists('lots_credits');
        Schema::dropIfExists('abonnements');
        Schema::dropIfExists('demandes_paiement');
    }
};
