<?php

namespace App\Services;

use App\Mail\EmailSimple;
use App\Models\LectureIa;
use App\Models\Offre;
use App\Models\OffreImportee;
use App\Models\Parametre;
use App\Models\SourceOffre;
use App\Models\User;
use App\Support\ParametresSite;
use App\Support\Pays;
use App\Support\ProfilCandidat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Collecte automatique (I3) : liens morts, publication automatique des sources
 * de confiance, statistiques par source et résumé du matin aux admins.
 */
class QualiteCollecte
{
    public const LIENS_PAR_NUIT = 200;
    public const LIEN_MORT = 'lien_mort';
    public const RETRAIT_ADMIN = 'admin';
    /** Alerte qualité : plus de 80 % de rejets sur au moins 20 décisions */
    public const SEUIL_REJETS = 0.8;
    public const MIN_DECISIONS = 20;

    // ----- Liens morts -----

    /**
     * Vérifie le lien « Postuler » des offres reprises encore en ligne.
     * 404/410 deux nuits de suite : l'offre est retirée (jamais effacée).
     * Une panne (5xx, délai dépassé) ne retire jamais rien. Retourne le nombre retiré.
     */
    public static function verifierLiens(int $max = self::LIENS_PAR_NUIT): int
    {
        $offres = Offre::whereNotNull('source_offre_id')->where('moderation', Offre::MODERATION_PUBLIEE)
            ->whereNotNull('lien_candidature')->where('date_limite_candidature', '>=', today())
            ->where(fn ($q) => $q->whereNull('lien_verifie_le')->orWhere('lien_verifie_le', '<', today()))
            ->orderByRaw('lien_verifie_le IS NOT NULL')->orderBy('lien_verifie_le')->limit($max)->get();

        $retirees = 0;
        $dernierHote = null;
        foreach ($offres as $offre) {
            $hote = parse_url($offre->lien_candidature, PHP_URL_HOST);
            if ($hote === $dernierHote && !app()->runningUnitTests()) {
                sleep(1);
            }
            $dernierHote = $hote;

            $mort = self::lienMort($offre->lien_candidature);
            $offre->forceFill(['lien_verifie_le' => now()]);
            if ($mort === true) {
                if ($offre->lien_mort_le && $offre->lien_mort_le->lt(today())) {
                    $offre->forceFill(['moderation' => Offre::MODERATION_RETIREE, 'retrait_collecte' => self::LIEN_MORT,
                        'moderation_decide_le' => now(), 'moderation_motif' => "Lien de candidature introuvable deux jours de suite."]);
                    $retirees++;
                } elseif (!$offre->lien_mort_le) {
                    $offre->forceFill(['lien_mort_le' => today()]);
                }
            } elseif ($mort === false) {
                $offre->forceFill(['lien_mort_le' => null]);
            }
            $offre->save();
        }

        return $retirees;
    }

    /** true : 404/410 ; false : le lien répond ; null : on ne sait pas (panne, robots.txt) */
    private static function lienMort(string $lien): ?bool
    {
        try {
            if (!CollecteOffres::autoriseParRobots($lien)) {
                return null;
            }
            $client = fn () => Http::withUserAgent(CollecteOffres::AGENT)->timeout(15);
            $reponse = $client()->head($lien);
            if (in_array($reponse->status(), [403, 405, 501], true)) {
                $reponse = $client()->get($lien); // certains sites refusent HEAD
            }
        } catch (\Throwable) {
            return null;
        }
        if (in_array($reponse->status(), [404, 410], true)) {
            return true;
        }

        return $reponse->status() < 500 ? false : null;
    }

    // ----- Publication automatique -----

    /** Publie seule une annonce d'une source de confiance, si elle est complète et sûre */
    public static function publierSiConfiance(OffreImportee $annonce): bool
    {
        $annonce->loadMissing('source');
        if (!$annonce->source?->publier_auto || !self::publiable($annonce)) {
            return false;
        }
        $offre = CollecteOffres::publier($annonce, [
            'titre' => $annonce->titre, 'organisme' => $annonce->organisme, 'type' => $annonce->type, 'pays' => $annonce->pays,
            'location' => $annonce->location, 'date_limite' => $annonce->date_limite?->toDateString(), 'resume' => $annonce->resume,
        ]);
        $annonce->forceFill(['publiee_auto' => true])->save();

        return $offre->exists;
    }

    public static function publiable(OffreImportee $a): bool
    {
        $pays = $a->type === 'bourse' ? Pays::monde() : ProfilCandidat::PAYS;

        return $a->statut === OffreImportee::A_VALIDER
            && filled($a->organisme) && filled($a->resume) && in_array($a->pays, $pays, true)
            && empty($a->signaux)
            && in_array($a->traduction, [null, OffreImportee::TRADUCTION_FAITE], true)
            && (!$a->date_limite || $a->date_limite->gte(today()))
            && !Offre::whereNull('entreprise_id')->where('titre', $a->titre)->where('organisme', $a->organisme)->exists();
    }

    // ----- Retrait par l'admin, remise en ligne -----

    /** « Retirer » une annonce publiée : l'offre quitte le site, l'annonce n'est pas réimportée */
    public static function retirer(OffreImportee $annonce): void
    {
        DB::transaction(function () use ($annonce) {
            $annonce->forceFill(['statut' => OffreImportee::REJETEE, 'decide_le' => now()])->save();
            $annonce->offre?->forceFill(['moderation' => Offre::MODERATION_RETIREE, 'retrait_collecte' => self::RETRAIT_ADMIN,
                'moderation_decide_le' => now(), 'moderation_motif' => "Retirée par l'admin depuis la collecte."])->save();
        });
    }

    public static function remettreEnLigne(Offre $offre): void
    {
        DB::transaction(function () use ($offre) {
            $offre->forceFill(['moderation' => Offre::MODERATION_PUBLIEE, 'retrait_collecte' => null, 'lien_mort_le' => null,
                'lien_verifie_le' => now(), 'moderation_decide_le' => now(), 'moderation_motif' => null])->save();
            OffreImportee::where('offre_id', $offre->id)->where('statut', OffreImportee::REJETEE)
                ->update(['statut' => OffreImportee::PUBLIEE, 'decide_le' => now()]);
        });
    }

    // ----- Statistiques par source (30 jours) -----

    /** @return array<int, array> par id de source */
    public static function statistiques(): array
    {
        $depuis = now()->subDays(30);
        $jour = $depuis->toDateString();
        $stats = [];
        foreach (SourceOffre::pluck('id') as $id) {
            $offres = Offre::where('source_offre_id', $id)->pluck('id');
            $publiees = OffreImportee::where('source_offre_id', $id)->where('statut', OffreImportee::PUBLIEE)->where('decide_le', '>=', $depuis)->count();
            $rejetees = OffreImportee::where('source_offre_id', $id)->where('statut', OffreImportee::REJETEE)->where('decide_le', '>=', $depuis)->count();
            $stats[$id] = [
                'lues' => OffreImportee::where('source_offre_id', $id)->where('created_at', '>=', $depuis)->count(),
                'publiees' => $publiees,
                'rejetees' => $rejetees,
                'vues' => (int) DB::table('offre_vues')->whereIn('offre_id', $offres)->where('jour', '>=', $jour)->sum('vues'),
                'clics' => (int) DB::table('offre_clics_externes')->whereIn('offre_id', $offres)->where('jour', '>=', $jour)->sum('clics'),
                'liens_morts' => Offre::where('source_offre_id', $id)->where('retrait_collecte', self::LIEN_MORT)->where('moderation_decide_le', '>=', $depuis)->count(),
                'cout_ia' => round((float) LectureIa::where('source_offre_id', $id)->where('created_at', '>=', $depuis)->sum('cout'), 4),
                'alerte_rejets' => $publiees + $rejetees >= self::MIN_DECISIONS && $rejetees > self::SEUIL_REJETS * ($publiees + $rejetees),
            ];
        }

        return $stats;
    }

    // ----- Résumé du matin -----

    public static function resumeActif(): bool
    {
        return (Parametre::where('cle', 'collecte_resume_email')->value('valeur') ?? '1') === '1';
    }

    public static function activerResume(bool $actif): void
    {
        Parametre::updateOrCreate(['cle' => 'collecte_resume_email'], ['valeur' => $actif ? '1' : '0']);
    }

    /** Email aux admins, seulement s'il y a du nouveau depuis 24 h. Retourne true si envoyé. */
    public static function envoyerResume(): bool
    {
        if (!self::resumeActif()) {
            return false;
        }
        $depuis = now()->subDay();
        $nouvelles = OffreImportee::where('statut', OffreImportee::A_VALIDER)->where('created_at', '>=', $depuis)->count();
        $auto = OffreImportee::where('publiee_auto', true)->where('decide_le', '>=', $depuis)->count();
        $mortes = Offre::where('retrait_collecte', self::LIEN_MORT)->where('moderation_decide_le', '>=', $depuis)->count();
        if (!$nouvelles && !$auto && !$mortes) {
            return false;
        }
        $admins = User::where('role', 'admin')->pluck('email')->filter()->all();
        if (!$admins) {
            return false;
        }

        $total = OffreImportee::where('statut', OffreImportee::A_VALIDER)->count();
        $lignes = array_values(array_filter([
            "{$total} annonce(s) attendent votre validation" . ($nouvelles ? ", dont {$nouvelles} nouvelle(s) depuis hier." : '.'),
            $auto ? "{$auto} annonce(s) publiée(s) automatiquement depuis hier : vous pouvez les retirer dans l'onglet « Publiées »." : null,
            $mortes ? "{$mortes} offre(s) retirée(s) parce que le lien de candidature n'existe plus : voir l'onglet « Retirées »." : null,
        ]));
        $plateforme = ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
        try {
            Mail::to($admins)->send(new EmailSimple("Collecte d'offres : le point du matin", 'Bonjour', "Collecte d'offres", $lignes,
                $plateforme, 'Collecte', 'Ouvrir la collecte', config('app.front_url') . '/admin/collecte'));
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }
}
