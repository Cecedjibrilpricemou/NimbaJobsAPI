<?php

namespace App\Services;

use App\Models\Entreprise;
use App\Models\MiseEnAvant;
use App\Models\Offre;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lot 3.2 premium : mise en avant « À la une ».
 *  - 2 crédits pour 7 jours, offre ouverte et en ligne, petits boulots exclus ;
 *  - 3 offres au plus « À la une » en même temps sur tout le site, sans file d'attente ;
 *  - fin automatique après 7 jours, ou plus tôt si l'offre expire, est clôturée ou retirée (sans remboursement) ;
 *  - l'admin peut retirer une offre de la une : les 2 crédits sont rendus.
 */
class ALaUne
{
    public const CREDITS = 2;
    public const JOURS = 7;
    public const PLACES = 3;

    /** Places prises et date de la prochaine place libre */
    public static function places(): array
    {
        $enCours = MiseEnAvant::enCours()->orderBy('fin_le')->get(['id', 'fin_le']);
        return [
            'places_max' => self::PLACES,
            'places_prises' => $enCours->count(),
            'prochaine_place_le' => $enCours->count() >= self::PLACES ? $enCours->first()->fin_le : null,
            'credits' => self::CREDITS,
            'jours' => self::JOURS,
        ];
    }

    /**
     * Met une offre à la une. Renvoie la mise en avant, ou ['code', 'message'] si c'est impossible.
     */
    public static function mettre(Entreprise $entreprise, Offre $offre): MiseEnAvant|array
    {
        if ($offre->estPetitBoulot()) {
            return ['code' => 'non_eligible', 'message' => 'Un petit boulot ne peut pas être mis à la une.'];
        }
        if ($offre->estALaUne()) {
            return ['code' => 'deja_a_la_une', 'message' => "Cette offre est déjà à la une jusqu'au " . Premium::jour($offre->a_la_une_jusqu_au) . '.'];
        }
        if (($offre->moderation ?? Offre::MODERATION_PUBLIEE) !== Offre::MODERATION_PUBLIEE || $offre->candidaturesCloses()) {
            return ['code' => 'non_eligible', 'message' => 'Seule une offre en ligne qui accepte encore des candidatures peut être mise à la une.'];
        }

        return DB::transaction(function () use ($entreprise, $offre) {
            // Une seule mise à la une à la fois sur tout le site : pas de 4e place par accident
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('SELECT pg_advisory_xact_lock(3202)');
            }
            $places = self::places();
            if ($places['places_prises'] >= self::PLACES) {
                return ['code' => 'places_pleines', 'prochaine_place_le' => $places['prochaine_place_le'],
                    'message' => 'Les ' . self::PLACES . ' places « À la une » sont prises. Prochaine place libre le ' . Premium::jour($places['prochaine_place_le']) . '.'];
            }
            if (!Premium::consommer($entreprise, self::CREDITS, 'mise_en_avant', $offre)) {
                return ['code' => 'credits_insuffisants', 'solde_credits' => Premium::soldeCredits($entreprise),
                    'message' => 'Il faut ' . self::CREDITS . ' crédits pour mettre une offre à la une. Achetez des crédits ou un pass.'];
            }
            $fin = now()->addDays(self::JOURS);
            $mise = MiseEnAvant::create(['offre_id' => $offre->id, 'entreprise_id' => $entreprise->id, 'debut_le' => now(),
                'fin_le' => $fin, 'credits' => self::CREDITS, 'statut' => MiseEnAvant::ACTIVE]);
            $offre->forceFill(['a_la_une_jusqu_au' => $fin])->save();

            Premium::journal($entreprise, 'mise_en_avant', ['offre' => $offre->titre, 'fin_le' => $fin->toDateString()]);
            Premium::emailEntreprise($entreprise, 'Votre offre est à la une', 'Votre offre est à la une', [
                "« {$offre->titre} » est à la une jusqu'au " . Premium::jour($fin) . '.',
                'Elle apparaît en tête de la liste des offres, avec le badge « À la une ».',
            ], 'Voir mes offres', '/entreprisedashboard/offre');
            return $mise;
        });
    }

    /** Admin : retire une offre de la une et rend les crédits */
    public static function retirer(MiseEnAvant $mise, User $admin, string $motif): void
    {
        DB::transaction(function () use ($mise, $admin, $motif) {
            self::clore($mise, MiseEnAvant::RETIREE, ['retiree_par' => $admin->id, 'motif_retrait' => $motif]);
            $entreprise = $mise->entreprise;
            if ($entreprise) {
                Premium::crediter($entreprise, $mise->credits, now()->addMonths(Premium::VALIDITE_CREDITS_MOIS), 'rendu', $admin, $motif);
            }
            $titre = $mise->offre?->titre ?? '—';
            Premium::journal($entreprise, 'mise_en_avant_retiree', ['offre' => $titre, 'credits' => $mise->credits, 'motif' => $motif], $admin);
            Premium::emailEntreprise($entreprise, 'Votre offre n\'est plus à la une', 'Votre offre n\'est plus à la une', [
                "Notre équipe a retiré « {$titre} » de la une.",
                "Motif : {$motif}",
                "Vos {$mise->credits} crédits vous sont rendus.",
            ], 'Voir mes offres', '/entreprisedashboard/offre');
        });
    }

    /**
     * Tâche planifiée : termine les mises en avant arrivées au bout des 7 jours,
     * ou dont l'offre n'est plus ouverte ou plus en ligne (sans remboursement).
     */
    public static function terminer(): int
    {
        $n = 0;
        $actives = MiseEnAvant::where('statut', MiseEnAvant::ACTIVE)->with(['offre', 'entreprise.user'])->get();
        foreach ($actives as $mise) {
            $offre = $mise->offre;
            $fini = $mise->fin_le->lte(now());
            if (!$fini && $offre && $offre->estALaUne() && $offre->estVisible()) {
                continue;
            }
            self::clore($mise, MiseEnAvant::TERMINEE);
            $titre = $offre?->titre ?? '—';
            Premium::journal($mise->entreprise, 'mise_en_avant_terminee', ['offre' => $titre, 'avant_terme' => !$fini]);
            Premium::emailEntreprise($mise->entreprise, 'Fin de la mise à la une', 'Votre offre n\'est plus à la une', [
                $fini
                    ? "Les " . self::JOURS . " jours à la une de « {$titre} » sont terminés."
                    : "« {$titre} » n'accepte plus de candidatures ou n'est plus en ligne : elle quitte la une.",
                'Vous pouvez remettre une offre ouverte à la une à tout moment, s\'il reste une place.',
            ], 'Voir mes offres', '/entreprisedashboard/offre');
            $n++;
        }
        return $n;
    }

    private static function clore(MiseEnAvant $mise, string $statut, array $plus = []): void
    {
        $mise->update(['statut' => $statut, 'terminee_le' => now(), ...$plus]);
        $offre = $mise->offre;
        // Ne pas effacer une mise en avant plus récente de la même offre
        if ($offre && $offre->a_la_une_jusqu_au && $offre->a_la_une_jusqu_au->equalTo($mise->fin_le)) {
            $offre->forceFill(['a_la_une_jusqu_au' => null])->save();
        }
    }
}
