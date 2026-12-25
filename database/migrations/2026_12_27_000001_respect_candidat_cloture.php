<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2.1 — Respect du candidat : clôture des candidatures et réponse automatique.
 *  - offres.date_limite_candidature : facultative ; à défaut, la date de début ;
 *  - offres.cloturee_le             : clôture manuelle par l'entreprise (définitive) ;
 *  - offres.cloture_notifiee_le     : l'entreprise a été prévenue des candidats en attente ;
 *  - candidatures.repondue_le       : première vraie réponse (entretien, acceptation, refus, retenue) ;
 *  - candidatures.reponse_auto      : réponse envoyée automatiquement par la plateforme
 *                                     (statut « cloturee »), jamais comptée comme une réponse.
 *
 * Offres déjà en ligne dont la date de début est passée : avant ce lot, on pouvait
 * postuler jusqu'à la date de fin. Pour ne pas les fermer d'un coup, leur date
 * limite est fixée à 14 jours après la mise en ligne (modifiable par l'entreprise).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offres', function (Blueprint $table) {
            $table->date('date_limite_candidature')->nullable()->after('date_fin');
            $table->timestamp('cloturee_le')->nullable()->after('date_limite_candidature');
            $table->timestamp('cloture_notifiee_le')->nullable()->after('cloturee_le');
        });
        Schema::table('candidatures', function (Blueprint $table) {
            $table->timestamp('repondue_le')->nullable()->after('vue_le');
            $table->boolean('reponse_auto')->default(false)->after('repondue_le');
        });

        $aujourdhui = now()->toDateString();
        $sursis = now()->addDays(14)->toDateString();
        // Bourse : la date de fin est déjà la date limite de candidature
        DB::table('offres')->where('type', 'bourse')->update(['date_limite_candidature' => DB::raw('date_fin')]);
        DB::table('offres')
            ->whereNotIn('type', ['petit_boulot', 'bourse'])
            ->whereNotNull('date_debut')
            ->where('date_debut', '<', $sursis)
            ->where(fn ($q) => $q->whereNull('date_fin')->orWhere('date_fin', '>=', $aujourdhui))
            ->update(['date_limite_candidature' => $sursis]);

        // Réponses déjà données avant ce lot : date approximative (dernière mise à jour)
        DB::table('candidatures')
            ->whereIn('status', ['entretien', 'acceptee', 'refusee', 'annulee', 'retenue', 'terminee'])
            ->update(['repondue_le' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        DB::table('candidatures')->where('status', 'cloturee')->update(['status' => 'refusee']);
        Schema::table('candidatures', function (Blueprint $table) {
            $table->dropColumn(['repondue_le', 'reponse_auto']);
        });
        Schema::table('offres', function (Blueprint $table) {
            $table->dropColumn(['date_limite_candidature', 'cloturee_le', 'cloture_notifiee_le']);
        });
    }
};
