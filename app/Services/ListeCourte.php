<?php

namespace App\Services;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Mandat;
use App\Models\Presentation;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\Mail;

/**
 * Lot C3 « Cabinets » : liste courte d'un mandat.
 * Règle : aucun profil n'est montré au client sans l'accord de la personne candidate.
 * Le client voit le niveau d'études, les compétences et la note du cabinet, jamais le CV ni les contacts : il passe par le cabinet.
 * Une candidature « CV anonyme » reste anonyme pour le client aussi.
 */
class ListeCourte
{
    public const JOURS_LIEN = 30;

    /** Candidatures qui ne peuvent plus être présentées */
    public const CANDIDATURES_CLOSES = [Candidature::STATUS_REFUSEE, Candidature::STATUS_ANNULEE, Candidature::STATUS_CLOTUREE];

    public const LIBELLES = [
        Presentation::EN_ATTENTE_ACCORD => 'En attente de l\'accord',
        Presentation::ACCORD_REFUSE => 'Accord refusé',
        Presentation::PRESENTE => 'Présentée au client',
        Presentation::RETENU => 'Retenue par le client',
        Presentation::ECARTE => 'Écartée par le client',
        Presentation::RETIRE => 'Retirée',
    ];

    public static function nom(Candidature $c): string
    {
        if (Anonymat::estAnonyme($c)) {
            return Anonymat::libelle($c);
        }
        $p = $c->user?->profile;
        $nom = trim(($p?->prenom ?? '') . ' ' . ($p?->nom ?? ''));
        return $nom !== '' ? $nom : "Candidature n°{$c->id}";
    }

    /** Ligne de la liste courte vue par le cabinet */
    public static function pourCabinet(Presentation $p): array
    {
        $c = $p->candidature;
        return [
            'id' => $p->id,
            'candidature_id' => $p->candidature_id,
            'candidat' => $c ? self::nom($c) : 'Candidature supprimée',
            'offre' => $c?->offre?->titre,
            'statut' => $p->statut,
            'note_cabinet' => $p->note_cabinet,
            'accord_le' => $p->accord_le?->toIso8601String(),
            'decision_le' => $p->decision_le?->toIso8601String(),
            'avis_client' => $p->avis_client,
            'cree_le' => $p->created_at?->toIso8601String(),
        ];
    }

    /** Ligne vue par le client (accord donné) : parcours, sans contacts */
    public static function pourClient(Presentation $p): array
    {
        $c = $p->candidature;
        $profil = $c?->user?->profile;
        $anonyme = $c ? Anonymat::estAnonyme($c) : true;
        return [
            'id' => $p->id,
            'candidat' => $c ? self::nom($c) : 'Candidature supprimée',
            'anonyme' => $anonyme,
            'niveau_etude' => $profil?->niveau_etude,
            'competences' => array_slice(array_values(array_filter((array) ($profil?->competences ?? []), 'is_string')), 0, 12),
            'note_cabinet' => $p->note_cabinet,
            'statut' => $p->statut,
            'avis_client' => $p->avis_client,
            'decision_le' => $p->decision_le?->toIso8601String(),
        ];
    }

    /** Ligne vue par la personne candidate */
    public static function pourCandidat(Presentation $p): array
    {
        $m = $p->mandat;
        $offre = $p->candidature?->offre;
        $confidentiel = (bool) $offre?->client_confidentiel;
        return [
            'id' => $p->id,
            'statut' => in_array($p->statut, Presentation::VISIBLES_CLIENT, true) ? Presentation::PRESENTE : $p->statut,
            'poste' => $m?->poste,
            'offre' => $offre?->titre,
            'cabinet' => $p->entreprise?->nom_entreprise,
            'client' => $confidentiel ? null : $m?->client?->nom,
            'client_confidentiel' => $confidentiel,
            'cree_le' => $p->created_at?->toIso8601String(),
            'accord_le' => $p->accord_le?->toIso8601String(),
        ];
    }

    /** Fiche du mandat : liste courte, candidatures qu'on peut ajouter, lien du client */
    public static function fiche(Mandat $m): array
    {
        $liste = Presentation::with(['candidature.offre', 'candidature.user.profile'])->where('mandat_id', $m->id)
            ->where('statut', '!=', Presentation::RETIRE)->orderBy('id')->get();
        $dejaListees = $liste->pluck('candidature_id')->all();
        $candidatures = Candidature::with(['offre', 'user.profile'])
            ->whereHas('offre', fn ($r) => $r->where('mandat_id', $m->id)->where('entreprise_id', $m->entreprise_id))
            ->whereNotIn('status', self::CANDIDATURES_CLOSES)->whereNotIn('id', $dejaListees)
            ->orderByDesc('id')->limit(300)->get()
            ->map(fn (Candidature $c) => ['id' => $c->id, 'candidat' => self::nom($c), 'offre' => $c->offre?->titre, 'status' => $c->status])->values();

        return [
            'presentations' => $liste->map(fn (Presentation $p) => self::pourCabinet($p))->values(),
            'candidatures_disponibles' => $candidatures,
            'lien_client' => ['actif' => $m->lienClientActif(), 'expire_le' => $m->lienClientActif() ? $m->lien_client_expire_le->toIso8601String() : null],
            'statuts_presentation' => self::LIBELLES,
        ];
    }

    /** Email à la personne candidate : son accord est demandé */
    public static function demanderAccord(Presentation $p): void
    {
        $candidat = $p->candidature?->user;
        if (!$candidat?->email) return;
        $offre = $p->candidature->offre;
        $client = $offre?->client_confidentiel ? 'un client (nom gardé confidentiel)' : ($p->mandat->client?->nom ?? 'un client');
        $prenom = $candidat->profile?->prenom;
        try {
            Mail::to($candidat->email)->send(new EmailSimple(
                'Votre accord est demandé pour présenter votre candidature',
                $prenom ? "Bonjour {$prenom}" : 'Bonjour',
                'Un cabinet souhaite présenter votre candidature',
                ["{$p->entreprise->nom_entreprise} souhaite présenter votre candidature « {$offre?->titre} » à {$client}.",
                 'Votre profil (niveau d\'études, compétences) ne sera montré qu\'avec votre accord. Votre CV et vos contacts restent chez le cabinet.',
                 'Vous pouvez répondre depuis votre espace candidat, et retirer votre accord plus tard.'],
                ParametresSite::tous()['nom_plateforme'] ?? config('app.name'), 'Candidature',
                'Répondre', rtrim((string) config('app.front_url'), '/') . '/dashboardetudiant/presentations',
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Email au responsable du mandat (sinon au propriétaire du compte) */
    public static function prevenirCabinet(Mandat $m, string $objet, string $titre, array $lignes): void
    {
        $email = ($m->responsable_id ? User::find($m->responsable_id)?->email : null) ?? $m->entreprise?->user?->email;
        if (!$email) return;
        try {
            Mail::to($email)->send(new EmailSimple(
                $objet, 'Bonjour', $titre, $lignes,
                ParametresSite::tous()['nom_plateforme'] ?? config('app.name'), 'Espace professionnel',
                'Voir le mandat', rtrim((string) config('app.front_url'), '/') . "/entreprisedashboard/mandats/{$m->id}",
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
