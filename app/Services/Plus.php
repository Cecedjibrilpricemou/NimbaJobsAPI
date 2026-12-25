<?php

namespace App\Services;

use App\Mail\EmailSimple;
use App\Models\AbonnementPlus;
use App\Models\Candidature;
use App\Models\CvthequeContact;
use App\Models\DemandePaiement;
use App\Models\Parrainage;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Lot 11.2 : formule candidat « Plus ».
 * Jamais de candidature prioritaire : Plus donne des outils (alertes dans
 * l'heure, modèle de CV en plus, statistiques du profil), pas un meilleur rang.
 */
class Plus
{
    public const DUREES = [3, 12];
    public const MODELES_CV = ['elegant'];
    public const JOURS_STATS = 30;
    /** En dessous, le lien de suivi d'un parrainage ne montre pas les résultats (personnes reconnaissables) */
    public const SEUIL_SUIVI = 3;

    public static function enCours(int $userId): ?AbonnementPlus
    {
        return AbonnementPlus::where('user_id', $userId)->enCours()->orderByDesc('fin_le')->first();
    }

    public static function estPlus(int $userId): bool
    {
        return AbonnementPlus::where('user_id', $userId)->enCours()->exists();
    }

    /** @return int[] utilisateurs Plus en ce moment */
    public static function utilisateurs(): array
    {
        return AbonnementPlus::enCours()->distinct()->pluck('user_id')->all();
    }

    public static function tarifs(): array
    {
        $p = ParametresSite::tous();
        $prix = [];
        foreach (self::DUREES as $mois) {
            $v = $p["prix_plus_{$mois}"] ?? null;
            if ($v !== null && $v !== '') {
                $prix[] = ['mois' => $mois, 'prix' => (int) $v];
            }
        }
        return [
            'prix' => $prix,
            'devise' => $p['devise_tarifs'] ?? 'GNF',
            'paiement' => ['orange_money' => $p['paiement_orange_money'] ?? null, 'mtn' => $p['paiement_mtn'] ?? null, 'titulaire' => $p['paiement_titulaire'] ?? null],
        ];
    }

    public static function etat(User $user): array
    {
        $actuel = self::enCours($user->id);
        $attente = AbonnementPlus::where('user_id', $user->id)->where('statut', AbonnementPlus::A_VERIFIER)->latest('id')->first();
        $refus = AbonnementPlus::where('user_id', $user->id)->where('statut', AbonnementPlus::REFUSE)
            ->where('traitee_le', '>=', now()->subDays(14))->latest('id')->first();
        $suivant = $actuel ? AbonnementPlus::where('user_id', $user->id)->where('statut', AbonnementPlus::ACTIF)
            ->where('debut_le', '>', now())->max('fin_le') : null;

        return [
            'actif' => (bool) $actuel,
            'plus' => $actuel ? ['debut_le' => $actuel->debut_le->toIso8601String(),
                'fin_le' => Carbon::parse($suivant ?? $actuel->fin_le)->toIso8601String(), 'origine' => $actuel->origine] : null,
            'demande' => $attente ? ['reference' => $attente->reference, 'mois' => $attente->mois, 'montant' => $attente->montant,
                'devise' => $attente->devise, 'operateur' => $attente->operateur, 'le' => $attente->created_at->toIso8601String()] : null,
            'refus' => $refus && !$attente ? ['reference' => $refus->reference, 'motif' => $refus->motif] : null,
            'tarifs' => self::tarifs(),
            'stats' => $actuel ? self::stats($user->id) : null,
        ];
    }

    /** Statistiques du profil sur 30 jours (réservées à Plus) */
    public static function stats(int $userId): array
    {
        $depuis = now()->subDays(self::JOURS_STATS);
        return [
            'jours' => self::JOURS_STATS,
            'apparitions_cvtheque' => (int) DB::table('cvtheque_apparitions')->where('user_id', $userId)
                ->where('jour', '>=', $depuis->toDateString())->sum('nb'),
            'contacts_recus' => CvthequeContact::where('user_id', $userId)->where('created_at', '>=', $depuis)->count(),
            'candidatures_ouvertes' => Candidature::where('user_id', $userId)->where('vue_le', '>=', $depuis)->count(),
            'candidatures_envoyees' => Candidature::where('user_id', $userId)->where('created_at', '>=', $depuis)->count(),
        ];
    }

    /** Une apparition de plus pour chaque profil montré dans une page de la CVthèque */
    public static function compterApparitions(array $userIds): void
    {
        if (!$userIds) {
            return;
        }
        $jour = today()->toDateString();
        DB::table('cvtheque_apparitions')->upsert(
            array_map(fn ($id) => ['user_id' => $id, 'jour' => $jour, 'nb' => 1], array_values(array_unique($userIds))),
            ['user_id', 'jour'],
            ['nb' => DB::raw('cvtheque_apparitions.nb + 1')]
        );
    }

    /** Ajoute une période à la suite de la période en cours (pas de jours perdus) */
    public static function activer(AbonnementPlus $a, ?User $admin = null): void
    {
        $fin = AbonnementPlus::where('user_id', $a->user_id)->where('statut', AbonnementPlus::ACTIF)
            ->where('fin_le', '>', now())->where('id', '!=', $a->id)->max('fin_le');
        $debut = $fin ? Carbon::parse($fin) : now();
        $a->update(['statut' => AbonnementPlus::ACTIF, 'debut_le' => $debut, 'fin_le' => $debut->copy()->addMonths($a->mois),
            'traitee_par' => $admin?->id ?? $a->traitee_par, 'traitee_le' => $a->traitee_le ?? now()]);
    }

    public static function demander(User $user, int $mois, string $operateur, string $numero): ?AbonnementPlus
    {
        $t = self::tarifs();
        $tarif = collect($t['prix'])->firstWhere('mois', $mois);
        if (!$tarif) {
            return null;
        }
        $a = AbonnementPlus::create(['user_id' => $user->id, 'mois' => $mois, 'origine' => 'paiement',
            'reference' => self::reference(), 'operateur' => $operateur, 'numero_transaction' => $numero,
            'montant' => $tarif['prix'], 'devise' => $t['devise'], 'statut' => AbonnementPlus::A_VERIFIER]);

        $admin = config('app.admin_email');
        if ($admin) {
            self::envoyer($admin, new EmailSimple(
                "Paiement Plus à vérifier : {$a->reference}", 'Bonjour', 'Un paiement attend votre vérification',
                [
                    "Une personne candidate déclare avoir payé Plus pour {$mois} mois.",
                    'Montant : ' . Premium::montant($a->montant, $a->devise) . ', par ' . ($operateur === 'orange' ? 'Orange Money' : 'MTN Mobile Money') . '.',
                    "Référence : {$a->reference}. Numéro de transaction : {$numero}.",
                    "Vérifiez la réception sur votre téléphone avant d'activer.",
                ],
                self::plateforme(), 'Administration', 'Ouvrir Plus', config('app.front_url') . '/admin/plus',
            ));
        }
        return $a;
    }

    public static function valider(AbonnementPlus $a, User $admin): void
    {
        DB::transaction(function () use ($a, $admin) {
            $a->update(['traitee_par' => $admin->id, 'traitee_le' => now()]);
            self::activer($a, $admin);
        });
        $a->refresh();
        self::emailCandidat($a->user, 'Plus est activé', 'Merci, votre paiement est reçu', [
            'Votre paiement de ' . Premium::montant((int) $a->montant, (string) $a->devise) . " (référence {$a->reference}) est bien reçu.",
            'Plus est actif du ' . Premium::jour($a->debut_le) . ' au ' . Premium::jour($a->fin_le) . '.',
        ]);
    }

    public static function refuser(AbonnementPlus $a, User $admin, string $motif): void
    {
        $a->update(['statut' => AbonnementPlus::REFUSE, 'motif' => $motif, 'traitee_par' => $admin->id, 'traitee_le' => now()]);
        self::emailCandidat($a->user, "Paiement non reconnu : {$a->reference}", "Nous n'avons pas pu confirmer votre paiement", [
            "Votre paiement Plus (référence {$a->reference}) n'a pas pu être validé.",
            "Motif : {$motif}",
            "Si vous avez bien payé, répondez à cet email avec la capture du message de confirmation de l'opérateur.",
        ]);
    }

    public static function offrir(User $user, int $mois, User $admin, string $motif): AbonnementPlus
    {
        return DB::transaction(function () use ($user, $mois, $admin, $motif) {
            $a = AbonnementPlus::create(['user_id' => $user->id, 'mois' => $mois, 'origine' => 'offert', 'motif' => $motif,
                'statut' => AbonnementPlus::A_VERIFIER, 'traitee_par' => $admin->id, 'traitee_le' => now()]);
            self::activer($a, $admin);
            return $a->refresh();
        });
    }

    /**
     * Code d'une organisation : une place par personne et par parrainage.
     * @return array{0: ?AbonnementPlus, 1: ?string} abonnement ou message d'erreur
     */
    public static function utiliserCode(User $user, string $code): array
    {
        return DB::transaction(function () use ($user, $code) {
            $p = Parrainage::where('code', strtoupper(trim($code)))->lockForUpdate()->first();
            if (!$p || !$p->ouvert()) {
                return [null, "Ce code n'existe pas ou n'est plus valable."];
            }
            if ($p->abonnements()->where('user_id', $user->id)->exists()) {
                return [null, 'Vous avez déjà utilisé ce code.'];
            }
            if ($p->abonnements()->count() >= $p->places) {
                return [null, 'Toutes les places de ce code sont déjà prises.'];
            }
            $a = AbonnementPlus::create(['user_id' => $user->id, 'mois' => $p->mois, 'origine' => 'parrainage',
                'parrainage_id' => $p->id, 'statut' => AbonnementPlus::A_VERIFIER, 'traitee_le' => now()]);
            self::activer($a);
            return [$a->refresh(), null];
        });
    }

    public static function nouveauCode(): string
    {
        do {
            $code = collect(range(1, 8))->map(fn () => '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'[random_int(0, 31)])->implode('');
        } while (Parrainage::where('code', $code)->exists());
        return $code;
    }

    public static function nouveauJeton(): string
    {
        return Str::random(40);
    }

    /** Chiffres du lien de suivi : jamais de nom, résultats masqués sous le seuil */
    public static function suivi(Parrainage $p): array
    {
        $ids = $p->abonnements()->pluck('user_id')->unique()->values();
        $debut = $p->abonnements()->min('debut_le');
        $resultats = null;
        if ($ids->count() >= self::SEUIL_SUIVI) {
            $q = fn () => Candidature::whereIn('user_id', $ids)->where('created_at', '>=', $debut);
            $resultats = [
                'candidatures' => $q()->count(),
                'ouvertes' => $q()->whereNotNull('vue_le')->count(),
                'entretiens' => $q()->whereNotNull('date_entretien')->count(),
                'acceptees' => $q()->whereIn('status', [Candidature::STATUS_ACCEPTEE, Candidature::STATUS_RETENUE, Candidature::STATUS_TERMINEE])->count(),
            ];
        }
        return [
            'organisation' => $p->nom_organisation,
            'places' => $p->places,
            'utilisees' => $ids->count(),
            'actives' => AbonnementPlus::where('parrainage_id', $p->id)->enCours()->count(),
            'mois' => $p->mois,
            'ouvert' => $p->ouvert(),
            'expire_le' => $p->expire_le?->toDateString(),
            'resultats' => $resultats,
            'seuil' => self::SEUIL_SUIVI,
        ];
    }

    /** Référence : NJ- + 5 caractères sans confusion, unique avec celles des entreprises */
    private static function reference(): string
    {
        do {
            $ref = 'NJ-' . collect(range(1, 5))->map(fn () => '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'[random_int(0, 31)])->implode('');
        } while (AbonnementPlus::where('reference', $ref)->exists() || DemandePaiement::where('reference', $ref)->exists());
        return $ref;
    }

    private static function emailCandidat(?User $user, string $objet, string $titre, array $lignes): void
    {
        if (!$user?->email) {
            return;
        }
        $prenom = $user->profile?->prenom;
        self::envoyer($user->email, new EmailSimple($objet, $prenom ? "Bonjour {$prenom}" : 'Bonjour', $titre, $lignes,
            self::plateforme(), 'Espace candidat', 'Voir Plus', config('app.front_url') . '/dashboardetudiant/plus'));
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
