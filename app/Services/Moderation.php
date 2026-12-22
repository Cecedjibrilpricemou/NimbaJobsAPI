<?php

namespace App\Services;

use App\Mail\EmailSimple;
use App\Models\Offre;
use App\Models\Signalement;
use App\Models\User;
use App\Support\DetectionArnaque;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Lot Confiance : vérification des offres (signalements, détection des
 * arnaques, décisions de l'admin) et emails qui vont avec.
 * Un email qui ne part pas n'annule jamais l'action : il est consigné dans le journal.
 */
class Moderation
{
    public const DECISIONS = ['retablir', 'retirer', 'suspendre'];

    /**
     * Après une publication ou une modification par une entreprise : si le texte
     * contient un signal d'arnaque (non accepté par l'admin), l'offre passe en
     * vérification. Retourne true si l'offre vient d'être mise en vérification.
     */
    public static function verifierTexte(Offre $offre, User $auteur): bool
    {
        if ($auteur->role === 'admin' || $offre->moderation !== Offre::MODERATION_PUBLIEE) {
            return false;
        }

        $signaux = array_values(array_diff(
            DetectionArnaque::trouver($offre->titre . "\n" . $offre->description),
            $offre->signaux_acceptes ?? []
        ));

        if (!$signaux) {
            return false;
        }

        // forceFill : ces champs ne sont jamais remplis depuis une requête ($fillable)
        $offre->forceFill([
            'moderation' => Offre::MODERATION_EN_VERIFICATION,
            'moderation_motif' => mb_substr('Détection automatique : « ' . implode(' », « ', $signaux) . ' »', 0, 500),
        ])->save();

        self::emailAdmins(
            "Offre à vérifier : « {$offre->titre} »",
            "Une offre attend votre vérification",
            [
                "L'offre « {$offre->titre} » de {$offre->nomRecruteur()} contient des mots souvent utilisés dans les arnaques.",
                "Elle n'est pas publiée tant que vous n'avez pas décidé.",
            ],
        );

        return true;
    }

    /**
     * Lot A3.2 : la toute première mission d'un particulier attend toujours la
     * vérification de l'admin, même sans mot suspect. Retourne true.
     */
    public static function premiereMission(Offre $offre): bool
    {
        $signaux = DetectionArnaque::trouver($offre->titre . "\n" . $offre->description);
        $motif = 'Première mission de cette personne : vérification systématique.'
            . ($signaux ? ' Détection automatique : « ' . implode(' », « ', $signaux) . ' »' : '');

        $offre->forceFill([
            'moderation' => Offre::MODERATION_EN_VERIFICATION,
            'moderation_motif' => mb_substr($motif, 0, 500),
        ])->save();

        self::emailAdmins(
            "Petit boulot à vérifier : « {$offre->titre} »",
            'Une première mission attend votre vérification',
            [
                "{$offre->nomRecruteur()} publie son premier petit boulot : « {$offre->titre} ».",
                "Il n'est pas en ligne tant que vous n'avez pas décidé.",
            ],
        );

        return true;
    }

    /**
     * Enregistre un signalement. Au 1er, l'admin est prévenu ; au SEUIL-ième
     * (personnes différentes), l'offre est cachée et l'entreprise prévenue.
     */
    public static function signaler(Offre $offre, User $auteur, string $motif, ?string $precision): Signalement
    {
        $signalement = Signalement::create([
            'offre_id' => $offre->id,
            'user_id' => $auteur->id,
            'motif' => $motif,
            'precision' => $precision,
        ]);

        $enAttente = $offre->signalements()->where('statut', Signalement::STATUT_EN_ATTENTE)->count();

        if ($enAttente === 1) {
            self::emailAdmins(
                "Offre signalée : « {$offre->titre} »",
                'Une offre vient d\'être signalée',
                [
                    "Motif : " . (Signalement::LIBELLES_MOTIFS[$motif] ?? $motif) . '.',
                    "Offre « {$offre->titre} » de {$offre->nomRecruteur()}. Elle reste en ligne jusqu'à " . Signalement::SEUIL . ' signalements.',
                ],
            );
        }

        if ($enAttente >= Signalement::SEUIL && $offre->moderation === Offre::MODERATION_PUBLIEE) {
            $offre->forceFill([
                'moderation' => Offre::MODERATION_EN_VERIFICATION,
                'moderation_motif' => "{$enAttente} signalements",
            ])->save();

            self::emailAdmins(
                "Offre cachée après {$enAttente} signalements",
                'Une offre a été cachée automatiquement',
                ["L'offre « {$offre->titre} » de {$offre->nomRecruteur()} a reçu {$enAttente} signalements. Elle est cachée en attendant votre décision."],
            );
            self::emailEntreprise(
                $offre,
                "Votre offre « {$offre->titre} » est suspendue",
                'Votre offre est suspendue le temps d\'une vérification',
                [
                    "Plusieurs personnes ont signalé votre offre « {$offre->titre} ». Elle n'est plus visible le temps que notre équipe la vérifie.",
                    'Vous recevrez un email dès que la vérification sera terminée.',
                ],
            );
        }

        return $signalement;
    }

    /**
     * Décision de l'admin sur une offre en vérification ou signalée :
     *  - retablir  : l'offre revient en ligne (les mots détectés sont acceptés) ;
     *  - retirer   : l'offre n'est plus visible ;
     *  - suspendre : l'offre est retirée et l'entreprise bloquée (toutes ses offres disparaissent ;
     *                l'admin peut la débloquer, lot A2).
     */
    public static function decider(Offre $offre, string $decision, ?string $motif, User $admin): void
    {
        $signalants = DB::transaction(function () use ($offre, $decision, $motif, $admin) {
            $changements = [
                'moderation_decision' => $decision,
                'moderation_decide_par' => $admin->id,
                'moderation_decide_le' => now(),
            ];

            if ($decision === 'retablir') {
                $changements['moderation'] = Offre::MODERATION_PUBLIEE;
                $changements['signaux_acceptes'] = array_values(array_unique([
                    ...($offre->signaux_acceptes ?? []),
                    ...DetectionArnaque::trouver($offre->titre . "\n" . $offre->description),
                ]));
            } else {
                $changements['moderation'] = Offre::MODERATION_RETIREE;
            }

            $offre->forceFill($changements)->save();

            if ($decision === 'suspendre' && $offre->entreprise) {
                // Lot A2 : l'entreprise est bloquée (et non refusée) : l'admin peut la débloquer
                $offre->entreprise->update(['statut' => 'bloque', 'decide_par' => $admin->id, 'decide_le' => now(),
                                            'motif_decision' => $motif]);
                $offre->entreprise->tracer('bloquee', $motif, $admin->id);
            } elseif ($decision === 'suspendre' && $offre->user_id && $offre->auteur) {
                // Lot A3.2 : particulier -> son compte est bloqué (l'admin peut le débloquer)
                $offre->auteur->forceFill(['bloque_le' => now(), 'motif_blocage' => $motif, 'bloque_par' => $admin->id])->save();
            }

            $enAttente = $offre->signalements()->where('statut', Signalement::STATUT_EN_ATTENTE);
            $ids = $enAttente->pluck('user_id')->all();
            $enAttente->update(['statut' => Signalement::STATUT_TRAITE]);

            return User::whereIn('id', $ids)->pluck('email')->all();
        });

        self::emailDecisionEntreprise($offre, $decision, $motif);

        foreach ($signalants as $email) {
            self::envoyer($email, new EmailSimple(
                'Votre signalement a été traité',
                'Bonjour',
                'Merci, votre signalement a été traité',
                [
                    "Notre équipe a vérifié l'offre « {$offre->titre} » que vous avez signalée et a pris une décision.",
                    'Merci de nous aider à garder la plateforme sûre pour tous.',
                ],
                self::plateforme(),
                'Sécurité',
            ));
        }
    }

    private static function emailDecisionEntreprise(Offre $offre, string $decision, ?string $motif): void
    {
        [$objet, $titre, $lignes] = match ($decision) {
            'retablir' => [
                "Votre offre « {$offre->titre} » est en ligne",
                'Votre offre est de nouveau visible',
                ["Notre équipe a vérifié votre offre « {$offre->titre} ». Elle est de nouveau visible par les candidats."],
            ],
            'retirer' => [
                "Votre offre « {$offre->titre} » a été retirée",
                'Votre offre a été retirée',
                ["Après vérification, votre offre « {$offre->titre} » ne respecte pas les règles de la plateforme. Elle n'est plus visible.",
                 'Rappel : sur notre plateforme, une offre ne peut jamais demander de l\'argent aux candidats.'],
            ],
            default => $offre->entreprise_id ? [
                'Votre compte entreprise est bloqué',
                'Votre compte entreprise est bloqué',
                ["Après vérification de votre offre « {$offre->titre} », votre compte entreprise est bloqué et vos offres ne sont plus visibles.",
                 'Pour toute question, répondez à cet email ou contactez notre équipe.'],
            ] : [
                'Votre compte est bloqué',
                'Votre compte est bloqué',
                ["Après vérification de votre petit boulot « {$offre->titre} », votre compte est bloqué et vos petits boulots ne sont plus visibles.",
                 'Pour toute question, répondez à cet email ou contactez notre équipe.'],
            ],
        };

        self::emailEntreprise($offre, $objet, $titre, $lignes, $motif);
    }

    /** Email de confirmation au candidat, avec la règle d'or */
    public static function confirmerCandidature(User $candidat, Offre $offre): void
    {
        self::envoyer($candidat->email, new EmailSimple(
            "Candidature envoyée : {$offre->titre}",
            'Bonjour',
            'Votre candidature est bien envoyée',
            [
                "Votre candidature au poste « {$offre->titre} » chez {$offre->nomRecruteur()} a bien été transmise.",
                'Vous pouvez suivre son avancement depuis votre espace candidat.',
            ],
            self::plateforme(),
            'Candidature',
            'Suivre mes candidatures',
            config('app.front_url') . '/dashboardetudiant/candidature',
            'Rappel : on ne paie jamais pour postuler. Si une entreprise vous demande de l\'argent, signalez son offre.',
        ));
    }

    private static function emailAdmins(string $objet, string $titre, array $lignes): void
    {
        $emails = User::where('role', 'admin')->pluck('email')->all();
        if (!$emails) {
            return;
        }

        self::envoyer($emails, new EmailSimple(
            $objet, 'Bonjour', $titre, $lignes, self::plateforme(), 'Signalements',
            'Voir les signalements', config('app.front_url') . '/admin/signalements',
        ));
    }

    private static function emailEntreprise(Offre $offre, string $objet, string $titre, array $lignes, ?string $motif = null): void
    {
        // Lot A3.2 : un petit boulot d'un particulier -> le particulier est prévenu
        if (!$offre->entreprise_id && $offre->user_id) {
            $auteur = $offre->auteur;
            if (!$auteur?->email) {
                return;
            }
            $prenom = trim((string) $auteur->profile?->prenom);
            self::envoyer($auteur->email, new EmailSimple(
                $objet, $prenom !== '' ? "Bonjour {$prenom}" : 'Bonjour', $titre, $lignes, self::plateforme(), 'Petits boulots',
                'Voir mes petits boulots', config('app.front_url') . '/dashboardetudiant/petits-boulots', $motif ? "Motif : {$motif}" : null,
            ));
            return;
        }

        $email = $offre->entreprise?->user?->email;
        if (!$email) {
            return; // offre d'organisme publiée par l'admin : personne à prévenir
        }

        $petitBoulot = $offre->estPetitBoulot();
        self::envoyer($email, new EmailSimple(
            $objet, "Bonjour {$offre->entreprise->nom_entreprise}", $titre, $lignes, self::plateforme(), 'Espace professionnel',
            $petitBoulot ? 'Voir mes petits boulots' : 'Voir mes offres',
            config('app.front_url') . ($petitBoulot ? '/entreprisedashboard/petits-boulots' : '/entreprisedashboard/offre'),
            $motif ? "Motif : {$motif}" : null,
        ));
    }

    /** @param string|string[] $destinataires */
    private static function envoyer(string|array $destinataires, EmailSimple $email): void
    {
        try {
            Mail::to($destinataires)->send($email);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function plateforme(): string
    {
        return ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
    }
}
