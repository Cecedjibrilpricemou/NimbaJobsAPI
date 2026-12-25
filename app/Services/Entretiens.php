<?php

namespace App\Services;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Support\Calendrier;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\Mail;

/**
 * Lot 6.2 : entretiens sur place, par téléphone ou en ligne (lien externe),
 * fichier calendrier, rappel de la veille et réponse de la personne candidate.
 */
class Entretiens
{
    public const SUR_PLACE = 'sur_place';
    public const TELEPHONE = 'telephone';
    public const LIEN = 'lien';
    /** Lot 6.3 : visio sur NimbaJobs (pas de lieu ni de lien à saisir) */
    public const VISIO = 'visio';
    public const MODES = [self::SUR_PLACE, self::TELEPHONE, self::LIEN, self::VISIO];
    public const DUREES = [30, 45, 60];
    public const DUREE_PAR_DEFAUT = 30;

    public const CONFIRME = 'confirme';
    public const AUTRE_CRENEAU = 'autre_creneau';

    /** Numéro de téléphone lisible : chiffres, espaces, +, points, tirets, parenthèses */
    public const MOTIF_TELEPHONE = '/^\+?[0-9][0-9 ().-]{5,24}$/';

    public static function mode(Candidature $c): string
    {
        return in_array($c->mode_entretien, self::MODES, true) ? $c->mode_entretien : self::SUR_PLACE;
    }

    public static function duree(Candidature $c): int
    {
        return in_array((int) $c->duree_entretien, self::DUREES, true) ? (int) $c->duree_entretien : self::DUREE_PAR_DEFAUT;
    }

    /** « Lieu : … », « Par téléphone : … » ou « En ligne : … » */
    public static function ouLigne(Candidature $c): string
    {
        return match (self::mode($c)) {
            self::TELEPHONE => "Par téléphone : {$c->lieu_entretien}",
            self::LIEN => "En ligne : {$c->lien_entretien}",
            self::VISIO => 'En visio sur NimbaJobs : ' . Visio::lien($c),
            default => "Lieu : {$c->lieu_entretien}",
        };
    }

    public static function dateLisible(Candidature $c): string
    {
        return (string) $c->date_entretien?->timezone(config('app.timezone'))->format('d/m/Y \à H\hi');
    }

    /** Fichier calendrier de l'entretien (la séquence change à chaque déplacement) */
    public static function ics(Candidature $c): ?string
    {
        if (!$c->date_entretien) return null;
        $c->loadMissing('offre');
        $recruteur = $c->offre?->nomRecruteur() ?? 'Entreprise';
        $mode = self::mode($c);
        return Calendrier::evenement([
            'uid' => "entretien-{$c->id}@" . (parse_url((string) config('app.front_url'), PHP_URL_HOST) ?: 'nimbajobs'),
            'debut' => $c->date_entretien,
            'minutes' => self::duree($c),
            'titre' => "Entretien : {$c->offre?->titre} ({$recruteur})",
            'lieu' => match ($mode) {
                self::TELEPHONE => "Par téléphone : {$c->lieu_entretien}",
                self::LIEN => $c->lien_entretien,
                self::VISIO => 'Visio NimbaJobs',
                default => $c->lieu_entretien,
            },
            'url' => match ($mode) { self::LIEN => $c->lien_entretien, self::VISIO => Visio::lien($c), default => null },
            'description' => trim(self::ouLigne($c) . ($c->message_entreprise ? "\n\n{$c->message_entreprise}" : '')),
            'sequence' => (int) ($c->updated_at?->timestamp ?? 0) % 100000,
        ]);
    }

    /** Lignes de l'email d'invitation (ou de déplacement) envoyé à la personne candidate */
    public static function lignesInvitation(Candidature $c): array
    {
        return [
            'Date : ' . self::dateLisible($c) . ' (' . self::duree($c) . ' minutes)',
            self::ouLigne($c),
            'Confirmez votre présence ou proposez un autre créneau depuis votre espace candidat.',
            'Le fichier joint ajoute l\'entretien à votre agenda.',
        ];
    }

    /**
     * Rappel la veille (entre 1 h et 24 h avant), une seule fois, à la personne
     * candidate et à l'entreprise. Pas de rappel si un autre créneau est demandé.
     */
    public static function rappeler(): int
    {
        $n = 0;
        Candidature::with(['offre.entreprise.user', 'user.profile'])
            ->where('status', Candidature::STATUS_ENTRETIEN)
            ->whereNull('entretien_rappel_le')
            ->whereBetween('date_entretien', [now()->addHour(), now()->addDay()])
            ->where(fn ($q) => $q->whereNull('entretien_reponse')->orWhere('entretien_reponse', '!=', self::AUTRE_CRENEAU))
            ->orderBy('id')
            ->chunkById(100, function ($liste) use (&$n) {
                foreach ($liste as $c) {
                    $c->forceFill(['entretien_rappel_le' => now()])->saveQuietly();
                    $offre = $c->offre;
                    $plateforme = self::plateforme();
                    $prenom = $c->user?->profile?->prenom;
                    self::envoyer($c->user?->email, new EmailSimple(
                        "Rappel : entretien demain pour « {$offre?->titre} »",
                        $prenom ? "Bonjour {$prenom}" : 'Bonjour',
                        'Votre entretien approche',
                        ["Votre entretien avec {$offre?->nomRecruteur()} pour « {$offre?->titre} » approche.", ...array_slice(self::lignesInvitation($c), 0, 2)],
                        $plateforme, 'Candidature', 'Voir mes candidatures', config('app.front_url') . '/dashboardetudiant/candidature',
                        null, self::ics($c),
                    ));
                    $entreprise = $offre?->entreprise;
                    self::envoyer($entreprise?->user?->email, new EmailSimple(
                        "Rappel : entretien avec {$c->nomPourEntreprise()}",
                        'Bonjour ' . ($entreprise?->nom_entreprise ?? ''),
                        'Un entretien approche',
                        ["Entretien pour « {$offre?->titre} » avec {$c->nomPourEntreprise()}.", ...array_slice(self::lignesInvitation($c), 0, 2),
                            $c->entretien_reponse === self::CONFIRME ? 'La personne candidate a confirmé sa présence.' : 'La personne candidate n\'a pas encore confirmé.'],
                        $plateforme, 'Espace professionnel', 'Voir la candidature', config('app.front_url') . "/entreprisedashboard/afficher/{$offre?->id}",
                        null, self::ics($c),
                    ));
                    $n++;
                }
            });
        return $n;
    }

    /** L'entreprise est prévenue de la réponse de la personne candidate */
    public static function prevenirEntreprise(Candidature $c): void
    {
        $offre = $c->offre;
        $entreprise = $offre?->entreprise;
        $confirme = $c->entretien_reponse === self::CONFIRME;
        $nom = $c->nomPourEntreprise();
        self::envoyer($entreprise?->user?->email, new EmailSimple(
            $confirme ? "Entretien confirmé : {$nom}" : "Autre créneau demandé : {$nom}",
            'Bonjour ' . ($entreprise?->nom_entreprise ?? ''),
            $confirme ? 'Entretien confirmé' : 'Un autre créneau est demandé',
            [
                $confirme
                    ? "{$nom} a confirmé sa présence à l'entretien du " . self::dateLisible($c) . " pour « {$offre?->titre} »."
                    : "{$nom} ne peut pas venir à l'entretien du " . self::dateLisible($c) . " pour « {$offre?->titre} » et propose un autre créneau.",
                ...($confirme ? [] : ['Modifiez l\'entretien depuis la candidature pour proposer une nouvelle date.']),
            ],
            self::plateforme(), 'Espace professionnel', 'Voir la candidature', config('app.front_url') . "/entreprisedashboard/afficher/{$offre?->id}",
            $c->entretien_reponse_message ? "Message : {$c->entretien_reponse_message}" : null,
        ));
    }

    private static function envoyer(?string $email, EmailSimple $mail): void
    {
        if (!$email) return;
        try {
            Mail::to($email)->send($mail);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function plateforme(): string
    {
        return ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
    }
}
