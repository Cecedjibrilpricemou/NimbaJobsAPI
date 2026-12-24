<?php

namespace App\Services;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Offre;
use App\Support\ParametresSite;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * Lot 2.1 — Respect du candidat : plus aucun candidat sans réponse.
 *
 *  1. Quand les candidatures d'une offre sont closes (date limite passée ou
 *     clôture manuelle), l'entreprise est prévenue : elle a 7 jours pour
 *     répondre aux candidats qui attendent.
 *  2. Passé ce délai (et 7 jours après un éventuel entretien), chaque
 *     candidature encore sans réponse passe en « cloturee » et le candidat
 *     reçoit un email poli, sans motif inventé.
 *  3. Petits boulots : au début de la mission, les personnes non retenues
 *     sont prévenues tout de suite.
 *  4. Offre supprimée : les candidats sans réponse sont prévenus avant.
 */
class RespectCandidat
{
    /** Délai laissé à l'entreprise après la clôture (et après un entretien) */
    public const JOURS_SURSIS = 7;

    /** Statuts encore « sans réponse » pour une offre classique */
    private const EN_ATTENTE = [Candidature::STATUS_EN_ATTENTE, Candidature::STATUS_VUE, Candidature::STATUS_ENTRETIEN];
    /** Petit boulot : pas d'entretien, on retient ou non */
    private const EN_ATTENTE_PETIT_BOULOT = [Candidature::STATUS_EN_ATTENTE, Candidature::STATUS_VUE];

    /** Tâche planifiée : les trois traitements, renvoie ce qui a été fait */
    public static function traiter(): array
    {
        return [
            'entreprises_prevenues' => self::prevenirEntreprises(),
            'reponses_auto' => self::repondreAutomatiquement(),
            'petits_boulots' => self::cloturerPetitsBoulots(),
        ];
    }

    /** Clôture manuelle (définitive) : renvoie le nombre de candidats qui attendent */
    public static function cloturer(Offre $offre): int
    {
        $offre->forceFill(['cloturee_le' => now(), 'cloture_notifiee_le' => now()])->save();
        return $offre->candidatures()->whereIn('status', self::EN_ATTENTE)->count();
    }

    /** 1. Candidatures closes depuis peu : l'entreprise apprend qu'elle a 7 jours */
    public static function prevenirEntreprises(): int
    {
        $n = 0;
        self::offresClassiquesCloses()->whereNull('cloture_notifiee_le')
            ->lazyById()->each(function (Offre $offre) use (&$n) {
                if (!$offre->candidaturesCloses()) {
                    return;
                }
                $attente = $offre->candidatures()->whereIn('status', self::EN_ATTENTE)->count();
                $offre->forceFill(['cloture_notifiee_le' => now()])->save();
                if ($attente === 0) {
                    return;
                }
                $limite = self::fin($offre->dateCloture());
                self::emailEntreprise($offre, "Candidatures closes : {$offre->titre}", 'Vos candidats attendent une réponse', [
                    "Les candidatures à votre offre « {$offre->titre} » sont closes.",
                    ($attente === 1 ? '1 candidat attend' : "{$attente} candidats attendent") . ' encore votre réponse.',
                    'Répondez-leur avant le ' . self::jour($limite) . " (entretien ou refus). Après cette date, " . self::plateforme() . " leur enverra une réponse automatique : la candidature sera close sans réponse de votre part, ce qui compte dans votre réactivité.",
                ]);
                $n++;
            });
        return $n;
    }

    /** 2. Délai dépassé : réponse automatique aux candidats sans réponse */
    public static function repondreAutomatiquement(): int
    {
        $n = 0;
        self::offresClassiquesCloses()
            ->whereHas('candidatures', fn ($q) => $q->whereIn('status', self::EN_ATTENTE))
            ->lazyById()->each(function (Offre $offre) use (&$n) {
                $cloture = $offre->dateCloture();
                if (!$cloture || self::fin($cloture)->gt(now())) {
                    return;
                }
                $offre->candidatures()->whereIn('status', self::EN_ATTENTE)->with('user.profile')
                    ->lazyById()->each(function (Candidature $c) use ($offre, &$n) {
                        // Entretien récent ou à venir : l'entreprise garde 7 jours après l'entretien
                        if ($c->date_entretien && self::fin($c->date_entretien)->gt(now())) {
                            return;
                        }
                        self::clore($c, $offre, [
                            "{$offre->nomRecruteur()} a clôturé l'offre « {$offre->titre} » sans donner suite à votre candidature.",
                            "Nous savons qu'attendre sans nouvelles est difficile : c'est pourquoi " . self::plateforme() . " vous prévient, même quand l'entreprise ne l'a pas fait.",
                            "Ne vous découragez pas : d'autres offres vous attendent.",
                        ], "Candidature « {$offre->titre} » : pas de suite donnée");
                        $n++;
                    });
            });
        return $n;
    }

    /** 3. Petits boulots commencés : les personnes non retenues sont prévenues */
    public static function cloturerPetitsBoulots(): int
    {
        $n = 0;
        Offre::where('type', Offre::TYPE_PETIT_BOULOT)
            ->where('debut_le', '<=', now())
            ->whereHas('candidatures', fn ($q) => $q->whereIn('status', self::EN_ATTENTE_PETIT_BOULOT))
            ->lazyById()->each(function (Offre $offre) use (&$n) {
                $offre->candidatures()->whereIn('status', self::EN_ATTENTE_PETIT_BOULOT)->with('user.profile')
                    ->lazyById()->each(function (Candidature $c) use ($offre, &$n) {
                        self::clore($c, $offre, [
                            "La mission « {$offre->titre} » a commencé et vous n'avez pas été retenu(e).",
                            "Merci d'avoir répondu. D'autres petits boulots et offres vous attendent.",
                        ], "Petit boulot « {$offre->titre} » : mission commencée");
                        $n++;
                    });
            });
        return $n;
    }

    /** 4. Avant la suppression d'une offre : les candidats sans réponse sont prévenus */
    public static function avantSuppression(Offre $offre): int
    {
        $n = 0;
        $statuts = $offre->estPetitBoulot() ? self::EN_ATTENTE_PETIT_BOULOT : self::EN_ATTENTE;
        $offre->candidatures()->whereIn('status', $statuts)->with('user.profile')
            ->lazyById()->each(function (Candidature $c) use ($offre, &$n) {
                self::clore($c, $offre, [
                    "{$offre->nomRecruteur()} a retiré l'offre « {$offre->titre} » sans donner suite à votre candidature.",
                    "Ne vous découragez pas : d'autres offres vous attendent.",
                ], "Candidature « {$offre->titre} » : offre retirée");
                $n++;
            });
        return $n;
    }

    /** Offres classiques d'entreprise dont les candidatures sont (peut-être) closes */
    private static function offresClassiquesCloses()
    {
        $aujourdhui = now()->toDateString();
        return Offre::where('type', '!=', Offre::TYPE_PETIT_BOULOT)
            ->whereNotNull('entreprise_id')
            ->where(fn ($q) => $q->whereNotNull('cloturee_le')
                ->orWhere('date_limite_candidature', '<', $aujourdhui)
                ->orWhere(fn ($q) => $q->whereNull('date_limite_candidature')->where('date_debut', '<', $aujourdhui))
                ->orWhere('date_fin', '<', $aujourdhui))
            ->with('entreprise.user');
    }

    /** Candidature close sans réponse + email au candidat */
    private static function clore(Candidature $c, Offre $offre, array $lignes, string $objet): void
    {
        $c->update(['status' => Candidature::STATUS_CLOTUREE, 'reponse_auto' => true]);
        $candidat = $c->user;
        if (!$candidat?->email) {
            return;
        }
        $prenom = trim((string) $candidat->profile?->prenom);
        self::envoyer($candidat->email, new EmailSimple(
            $objet,
            $prenom !== '' ? "Bonjour {$prenom}" : 'Bonjour',
            'Votre candidature est close',
            $lignes,
            self::plateforme(),
            'Candidature',
            'Voir les offres',
            config('app.front_url') . '/dashboardetudiant/offres',
            'Message envoyé automatiquement par ' . self::plateforme() . '.',
        ));
    }

    private static function emailEntreprise(Offre $offre, string $objet, string $titre, array $lignes): void
    {
        $email = $offre->entreprise?->user?->email;
        if (!$email) {
            return;
        }
        self::envoyer($email, new EmailSimple(
            $objet, "Bonjour {$offre->entreprise->nom_entreprise}", $titre, $lignes, self::plateforme(),
            'Espace professionnel', 'Répondre aux candidats', config('app.front_url') . '/entreprisedashboard/offre',
        ));
    }

    /** Fin du sursis : date + 7 jours */
    private static function fin(Carbon $date): Carbon
    {
        return $date->copy()->addDays(self::JOURS_SURSIS);
    }

    private static function jour(Carbon $date): string
    {
        return $date->timezone('Africa/Conakry')->format('d/m/Y');
    }

    private static function envoyer(string $destinataire, EmailSimple $email): void
    {
        try {
            Mail::to($destinataire)->send($email);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function plateforme(): string
    {
        return ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
    }
}
