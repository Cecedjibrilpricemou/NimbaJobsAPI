<?php

namespace App\Services;

use App\Mail\EmailSimple;
use App\Models\Abonnement;
use App\Models\DemandePaiement;
use App\Models\Entreprise;
use App\Models\JournalAbonnement;
use App\Models\LotCredit;
use App\Models\MouvementCredit;
use App\Models\Offre;
use App\Models\User;
use App\Support\ParametresSite;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Lot 3.1 — Base premium, sans paiement en ligne.
 *
 *  - Gratuit : 3 offres ouvertes en même temps (petits boulots à part).
 *  - Crédits : 1 crédit = 1 offre de plus ; valables 12 mois.
 *  - Pass Pro / Pass Entreprise de 6 ou 12 mois : offres illimitées et
 *    crédits inclus (valables jusqu'à la fin du pass).
 *  - Paiement Orange Money ou MTN hors plateforme, avec une référence ;
 *    l'admin vérifie puis active. Rien n'est jamais supprimé : à la fin
 *    d'un pass, l'entreprise repasse en Gratuit.
 */
class Premium
{
    public const LIMITE_GRATUIT = 3;
    public const FORMULES = ['pro', 'entreprise', 'cabinet'];
    /** Lot C4 : formules affichées sur le site public (le Pass Cabinet est réservé aux comptes cabinet) */
    public const FORMULES_PUBLIQUES = ['pro', 'entreprise'];
    public const DUREES = [6, 12];
    public const VALIDITE_CREDITS_MOIS = 12;
    /** Crédits pour publier une offre au-delà des 3 gratuites */
    public const CREDITS_OFFRE = 1;
    /** Au plus 3 demandes non traitées par entreprise */
    public const DEMANDES_MAX = 3;

    /* ------------------------------------------------------------------
     | État d'une entreprise
     * ------------------------------------------------------------------ */

    public static function abonnementEnCours(Entreprise $entreprise): ?Abonnement
    {
        return $entreprise->abonnements()->enCours()
            ->orderByRaw("CASE formule WHEN 'cabinet' THEN 0 WHEN 'entreprise' THEN 1 ELSE 2 END")->orderByDesc('fin_le')->first();
    }

    /** gratuit | pro | entreprise | cabinet */
    public static function formule(Entreprise $entreprise): string
    {
        return self::abonnementEnCours($entreprise)?->formule ?? 'gratuit';
    }

    /** Offres classiques encore ouvertes (date de fin pas passée, pas retirées) */
    public static function offresOuvertes(Entreprise $entreprise, ?int $sauf = null): int
    {
        return $entreprise->offres()->where('type', '!=', Offre::TYPE_PETIT_BOULOT)
            ->where('date_fin', '>=', now()->toDateString())
            ->where('moderation', '!=', Offre::MODERATION_RETIREE)
            ->when($sauf, fn ($q) => $q->where('id', '!=', $sauf))
            ->count();
    }

    public static function soldeCredits(Entreprise $entreprise): int
    {
        return (int) $entreprise->lotsCredits()->utilisables()->sum('restant');
    }

    /**
     * Peut-on ouvrir une offre de plus ? Renvoie null si oui, sinon la réponse d'erreur (422).
     * $credit : vrai si l'entreprise a confirmé utiliser un crédit.
     * Sortie 'credit' => true : la publication doit consommer un crédit.
     */
    public static function verifierOuverture(Entreprise $entreprise, bool $credit, ?int $sauf = null): array
    {
        if (self::abonnementEnCours($entreprise)) {
            return ['ok' => true, 'credit' => false];
        }
        $ouvertes = self::offresOuvertes($entreprise, $sauf);
        if ($ouvertes < self::LIMITE_GRATUIT) {
            return ['ok' => true, 'credit' => false];
        }
        $solde = self::soldeCredits($entreprise);
        $base = ['ok' => false, 'offres_ouvertes' => $ouvertes, 'limite' => self::LIMITE_GRATUIT, 'solde_credits' => $solde];
        if ($solde < self::CREDITS_OFFRE) {
            return $base + ['code' => 'limite_offres',
                'message' => "Avec l'offre Gratuite, vous pouvez avoir " . self::LIMITE_GRATUIT . ' offres ouvertes en même temps. Achetez des crédits ou un pass pour en publier davantage.'];
        }
        if (!$credit) {
            return $base + ['code' => 'credit_a_confirmer',
                'message' => "Vous avez déjà {$ouvertes} offres ouvertes : cette offre utilisera 1 crédit (il vous en reste {$solde})."];
        }
        return ['ok' => true, 'credit' => true];
    }

    /** Utilise des crédits, du lot qui expire le plus tôt au plus tard. Faux si le solde ne suffit pas. */
    public static function consommer(Entreprise $entreprise, int $quantite, string $motif, ?Offre $offre = null): bool
    {
        return DB::transaction(function () use ($entreprise, $quantite, $motif, $offre) {
            $lots = $entreprise->lotsCredits()->utilisables()->orderBy('expire_le')->orderBy('id')->lockForUpdate()->get();
            if ($lots->sum('restant') < $quantite) {
                return false;
            }
            $reste = $quantite;
            foreach ($lots as $lot) {
                $pris = min($reste, $lot->restant);
                $lot->decrement('restant', $pris);
                MouvementCredit::create(['entreprise_id' => $entreprise->id, 'lot_credit_id' => $lot->id,
                    'quantite' => $pris, 'motif' => $motif, 'offre_id' => $offre?->id]);
                $reste -= $pris;
                if ($reste === 0) {
                    break;
                }
            }
            return true;
        });
    }

    /** Résumé pour l'espace de l'entreprise (et la fiche admin) */
    public static function etat(Entreprise $entreprise): array
    {
        $enCours = self::abonnementEnCours($entreprise);
        $prochain = $enCours
            ? $entreprise->abonnements()->where('statut', Abonnement::ACTIF)->where('debut_le', '>=', $enCours->fin_le)->orderBy('debut_le')->first()
            : null;
        return [
            'formule' => $enCours?->formule ?? 'gratuit',
            'abonnement' => $enCours ? self::resumeAbonnement($enCours) : null,
            'prochain' => $prochain ? self::resumeAbonnement($prochain) : null,
            'credits' => [
                'solde' => self::soldeCredits($entreprise),
                'lots' => $entreprise->lotsCredits()->utilisables()->orderBy('expire_le')
                    ->get(['restant', 'expire_le', 'origine'])->map(fn ($l) => ['restant' => $l->restant, 'expire_le' => $l->expire_le, 'origine' => $l->origine]),
            ],
            'offres_ouvertes' => self::offresOuvertes($entreprise),
            'limite_gratuite' => self::LIMITE_GRATUIT,
            'demandes' => DemandePaiement::where('entreprise_id', $entreprise->id)->latest()->limit(10)
                ->get(['id', 'objet', 'formule', 'duree_mois', 'credits', 'montant', 'devise', 'reference', 'operateur', 'numero_transaction', 'statut', 'motif_refus', 'declaree_le', 'traitee_le', 'created_at']),
        ];
    }

    private static function resumeAbonnement(Abonnement $a): array
    {
        return ['id' => $a->id, 'formule' => $a->formule, 'debut_le' => $a->debut_le, 'fin_le' => $a->fin_le,
            'jours_restants' => max(0, (int) ceil(now()->diffInDays($a->fin_le, false)))];
    }

    /* ------------------------------------------------------------------
     | Tarifs (réglés par l'admin dans Paramètres)
     * ------------------------------------------------------------------ */

    /** Lot C4 : le Pass Cabinet n'est proposé qu'aux comptes cabinet */
    public static function tarifsPour(Entreprise $entreprise): array
    {
        $t = self::tarifs();
        if (!$entreprise->cabinet) {
            $t['pass'] = array_values(array_filter($t['pass'], fn ($p) => $p['formule'] !== 'cabinet'));
        }
        return $t;
    }

    public static function tarifs(): array
    {
        $p = ParametresSite::tous();
        $pass = [];
        foreach (self::FORMULES as $formule) {
            foreach (self::DUREES as $mois) {
                $prix = $p["prix_{$formule}_{$mois}"] ?? null;
                if ($prix !== null && $prix !== '') {
                    $pass[] = ['formule' => $formule, 'mois' => $mois, 'prix' => (int) $prix,
                        'credits_inclus' => $mois * (int) ($p["credits_par_mois_{$formule}"] ?? 0)];
                }
            }
        }
        return [
            'pass' => $pass,
            'packs' => array_values(array_map(fn ($k) => ['credits' => (int) $k['credits'], 'prix' => (int) $k['prix']], $p['packs_credits'] ?? [])),
            'devise' => $p['devise_tarifs'] ?? 'GNF',
            'limite_gratuite' => self::LIMITE_GRATUIT,
            'validite_credits_mois' => self::VALIDITE_CREDITS_MOIS,
            'paiement' => ['orange_money' => $p['paiement_orange_money'] ?? null, 'mtn' => $p['paiement_mtn'] ?? null, 'titulaire' => $p['paiement_titulaire'] ?? null],
        ];
    }

    /**
     * Lot « Nos formules » : tarifs et avantages pour le site public.
     * Sans les numéros de paiement (visibles seulement une fois connecté).
     */
    public static function tarifsPublics(): array
    {
        $t = self::tarifs();
        $p = ParametresSite::tous();
        $avantages = fn (string $formule) => [
            'formule' => $formule,
            'offres_ouvertes' => $formule === 'gratuit' ? self::LIMITE_GRATUIT : null, // null = illimité
            'membres' => Membres::LIMITES[$formule],
            'historique_jours' => $formule === 'gratuit' ? Historique::JOURS_GRATUIT : null, // null = tout
            'export_historique' => $formule !== 'gratuit',
            'credits_par_mois' => $formule === 'gratuit' ? 0 : (int) ($p["credits_par_mois_{$formule}"] ?? 0),
            'roles_personnalises' => true,
            // Lot 6.1 : modèles de messages (entretien, acceptation, refus)
            'modeles_messages' => \App\Models\ModeleMessage::LIMITES[$formule],
        ];
        return [
            'formules' => array_map($avantages, ['gratuit', ...self::FORMULES_PUBLIQUES]),
            'pass' => array_values(array_filter($t['pass'], fn ($p) => in_array($p['formule'], self::FORMULES_PUBLIQUES, true))),
            'packs' => $t['packs'],
            'devise' => $t['devise'],
            'validite_credits_mois' => $t['validite_credits_mois'],
            'operateurs' => ['orange_money' => !empty($t['paiement']['orange_money']), 'mtn' => !empty($t['paiement']['mtn'])],
        ];
    }

    /* ------------------------------------------------------------------
     | Demandes (entreprise)
     * ------------------------------------------------------------------ */

    /** Crée une demande au tarif du moment ; null si ce tarif n'existe pas */
    public static function creerDemande(Entreprise $entreprise, array $choix): ?DemandePaiement
    {
        $tarifs = self::tarifs();
        if ($choix['objet'] === 'pass') {
            $tarif = collect($tarifs['pass'])->first(fn ($t) => $t['formule'] === $choix['formule'] && $t['mois'] === (int) $choix['duree_mois']);
        } else {
            $tarif = collect($tarifs['packs'])->first(fn ($t) => $t['credits'] === (int) $choix['credits']);
        }
        if (!$tarif) {
            return null;
        }
        $demande = DemandePaiement::create([
            'entreprise_id' => $entreprise->id, 'nom_entreprise' => $entreprise->nom_entreprise,
            'objet' => $choix['objet'],
            'formule' => $choix['objet'] === 'pass' ? $choix['formule'] : null,
            'duree_mois' => $choix['objet'] === 'pass' ? (int) $choix['duree_mois'] : null,
            'credits' => $choix['objet'] === 'credits' ? (int) $choix['credits'] : null,
            'montant' => $tarif['prix'], 'devise' => $tarifs['devise'],
            'reference' => self::nouvelleReference(), 'statut' => DemandePaiement::A_PAYER,
        ]);
        self::journal($entreprise, 'demande', ['demande' => $demande->reference, 'objet' => $demande->libelle(), 'montant' => $demande->montant]);
        return $demande;
    }

    /** Référence à écrire dans le transfert : NJ- + 5 caractères sans confusion (pas de O/0, I/1) */
    private static function nouvelleReference(): string
    {
        do {
            $ref = 'NJ-' . collect(range(1, 5))->map(fn () => '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'[random_int(0, 31)])->implode('');
        } while (DemandePaiement::where('reference', $ref)->exists());
        return $ref;
    }

    public static function declarerPaiement(DemandePaiement $demande, string $operateur, string $numero): void
    {
        $demande->update(['operateur' => $operateur, 'numero_transaction' => $numero,
            'statut' => DemandePaiement::A_VERIFIER, 'declaree_le' => now()]);
        if ($demande->entreprise) {
            self::journal($demande->entreprise, 'paiement_declare', ['demande' => $demande->reference, 'operateur' => $operateur]);
        }
        $admin = config('app.admin_email');
        if ($admin) {
            self::envoyer($admin, new EmailSimple(
                "Paiement à vérifier : {$demande->reference}", 'Bonjour', 'Un paiement attend votre vérification',
                [
                    "{$demande->nom_entreprise} déclare avoir payé : {$demande->libelle()}.",
                    'Montant : ' . self::montant($demande->montant, $demande->devise) . ', par ' . ($operateur === 'orange' ? 'Orange Money' : 'MTN Mobile Money') . '.',
                    "Référence : {$demande->reference}. Numéro de transaction : {$numero}.",
                    "Vérifiez la réception sur votre téléphone avant d'activer.",
                ],
                self::plateforme(), 'Administration', 'Ouvrir les abonnements', config('app.front_url') . '/admin/abonnements',
            ));
        }
    }

    /* ------------------------------------------------------------------
     | Actions de l'admin
     * ------------------------------------------------------------------ */

    /** Paiement vérifié : active le pass ou ajoute les crédits */
    public static function valider(DemandePaiement $demande, User $admin): void
    {
        DB::transaction(function () use ($demande, $admin) {
            $entreprise = $demande->entreprise;
            $demande->update(['statut' => DemandePaiement::VALIDEE, 'traitee_le' => now(), 'traitee_par' => $admin->id]);
            if ($demande->objet === 'pass') {
                $a = self::ajouterPass($entreprise, $demande->formule, $demande->duree_mois, $admin, 'paiement', null, $demande);
                $lignes = ["Votre paiement de " . self::montant($demande->montant, $demande->devise) . " (référence {$demande->reference}) est bien reçu.",
                    'Votre ' . $demande->libelle() . ' est actif du ' . self::jour($a->debut_le) . ' au ' . self::jour($a->fin_le) . ' : offres illimitées et crédits de mise en avant inclus.'];
            } else {
                self::crediter($entreprise, $demande->credits, now()->addMonths(self::VALIDITE_CREDITS_MOIS), 'achat', $admin, null, $demande);
                $lignes = ["Votre paiement de " . self::montant($demande->montant, $demande->devise) . " (référence {$demande->reference}) est bien reçu.",
                    "{$demande->credits} crédits sont ajoutés à votre compte, valables jusqu'au " . self::jour(now()->addMonths(self::VALIDITE_CREDITS_MOIS)) . '. 1 crédit = 1 offre de plus.'];
            }
            self::journal($entreprise, 'demande_validee', ['demande' => $demande->reference, 'objet' => $demande->libelle()], $admin);
            Historique::noter($entreprise, 'paiement_valide', $demande->libelle() . " (réf. {$demande->reference})", [], $admin);
            self::emailEntreprise($entreprise, 'Paiement reçu : ' . $demande->libelle(), 'Merci, votre paiement est reçu', $lignes);
        });
    }

    public static function refuser(DemandePaiement $demande, User $admin, string $motif): void
    {
        $demande->update(['statut' => DemandePaiement::REFUSEE, 'motif_refus' => $motif, 'traitee_le' => now(), 'traitee_par' => $admin->id]);
        if ($demande->entreprise) {
            self::journal($demande->entreprise, 'demande_refusee', ['demande' => $demande->reference, 'motif' => $motif], $admin);
            self::emailEntreprise($demande->entreprise, "Paiement non reconnu : {$demande->reference}", 'Nous n\'avons pas pu confirmer votre paiement', [
                "Votre demande « {$demande->libelle()} » (référence {$demande->reference}) n'a pas pu être validée.",
                "Motif : {$motif}",
                "Si vous avez bien payé, répondez à cet email avec la capture du message de confirmation de l'opérateur.",
            ]);
        }
    }

    /** Pass offert par l'admin (geste commercial, partenariat…) */
    public static function offrirPass(Entreprise $entreprise, string $formule, int $mois, User $admin, string $motif): Abonnement
    {
        return DB::transaction(function () use ($entreprise, $formule, $mois, $admin, $motif) {
            $a = self::ajouterPass($entreprise, $formule, $mois, $admin, 'offert', $motif);
            self::journal($entreprise, 'pass_offert', ['formule' => $formule, 'mois' => $mois, 'motif' => $motif], $admin);
            Historique::noter($entreprise, 'pass_offert', 'Pass ' . ucfirst($formule) . " {$mois} mois", [], $admin);
            self::emailEntreprise($entreprise, 'Un pass vous est offert', 'Votre Pass ' . ucfirst($formule) . ' est actif', [
                'Le Pass ' . ucfirst($formule) . " de {$mois} mois vous est offert, du " . self::jour($a->debut_le) . ' au ' . self::jour($a->fin_le) . '.',
                'Offres illimitées et crédits de mise en avant inclus.',
            ]);
            return $a;
        });
    }

    public static function offrirCredits(Entreprise $entreprise, int $quantite, User $admin, string $motif): void
    {
        $expire = now()->addMonths(self::VALIDITE_CREDITS_MOIS);
        self::crediter($entreprise, $quantite, $expire, 'offert', $admin, $motif);
        self::journal($entreprise, 'credits_offerts', ['credits' => $quantite, 'motif' => $motif], $admin);
        self::emailEntreprise($entreprise, "{$quantite} crédits offerts", 'Des crédits vous sont offerts', [
            "{$quantite} crédits sont ajoutés à votre compte, valables jusqu'au " . self::jour($expire) . '.',
            '1 crédit = 1 offre de plus au-delà des ' . self::LIMITE_GRATUIT . ' offres gratuites.',
        ]);
    }

    public static function prolonger(Abonnement $a, int $jours, User $admin, string $motif): void
    {
        $avant = $a->fin_le->copy();
        $a->update(['fin_le' => $a->fin_le->copy()->addDays($jours), 'rappel_j7_le' => null, 'rappel_j1_le' => null, 'fin_notifiee_le' => null]);
        // Les pass déjà prévus à la suite sont décalés d'autant
        Abonnement::where('entreprise_id', $a->entreprise_id)->where('statut', Abonnement::ACTIF)
            ->where('id', '!=', $a->id)->where('debut_le', '>=', $avant)
            ->each(fn ($s) => $s->update(['debut_le' => $s->debut_le->copy()->addDays($jours), 'fin_le' => $s->fin_le->copy()->addDays($jours)]));
        self::journal($a->entreprise, 'pass_prolonge', ['formule' => $a->formule, 'jours' => $jours, 'fin_le' => $a->fin_le->toDateString(), 'motif' => $motif], $admin);
        self::emailEntreprise($a->entreprise, 'Votre pass est prolongé', 'Votre pass est prolongé', [
            'Votre Pass ' . ucfirst($a->formule) . " est prolongé de {$jours} jours, jusqu'au " . self::jour($a->fin_le) . '.',
        ]);
    }

    public static function arreter(Abonnement $a, User $admin, string $motif): void
    {
        $a->update(['statut' => Abonnement::ARRETE, 'arrete_le' => now(), 'arrete_par' => $admin->id, 'motif_arret' => $motif]);
        self::journal($a->entreprise, 'pass_arrete', ['formule' => $a->formule, 'motif' => $motif], $admin);
        self::emailEntreprise($a->entreprise, 'Votre pass est arrêté', 'Votre pass est arrêté', [
            'Votre Pass ' . ucfirst($a->formule) . ' est arrêté.',
            "Motif : {$motif}",
            "Vos données et vos offres restent en place ; vous repassez à l'offre Gratuite (" . self::LIMITE_GRATUIT . ' offres ouvertes en même temps).',
        ]);
    }

    /**
     * Ajoute un pass. Même formule qu'un pass en cours : il commence à la fin de celui-ci.
     * Autre formule : il commence tout de suite et remplace le pass en cours.
     */
    private static function ajouterPass(Entreprise $entreprise, string $formule, int $mois, User $admin, string $origine, ?string $motif = null, ?DemandePaiement $demande = null): Abonnement
    {
        $dernier = $entreprise->abonnements()->where('statut', Abonnement::ACTIF)->where('fin_le', '>', now())
            ->where('formule', $formule)->orderByDesc('fin_le')->first();
        $debut = $dernier ? $dernier->fin_le->copy() : now();
        if (!$dernier) {
            $entreprise->abonnements()->enCours()->where('formule', '!=', $formule)->each(fn ($autre) => $autre->update([
                'statut' => Abonnement::REMPLACE, 'arrete_le' => now(), 'arrete_par' => $admin->id, 'motif_arret' => 'Remplacé par le Pass ' . ucfirst($formule),
            ]));
        }
        $a = Abonnement::create([
            'entreprise_id' => $entreprise->id, 'formule' => $formule, 'debut_le' => $debut, 'fin_le' => $debut->copy()->addMonths($mois),
            'statut' => Abonnement::ACTIF, 'origine' => $origine, 'demande_id' => $demande?->id, 'cree_par' => $admin->id, 'motif' => $motif,
        ]);
        $inclus = $mois * (int) (ParametresSite::tous()["credits_par_mois_{$formule}"] ?? 0);
        if ($inclus > 0) {
            self::crediter($entreprise, $inclus, $a->fin_le, 'pass', $admin, null, $demande, $a);
        }
        return $a;
    }

    public static function crediter(Entreprise $entreprise, int $quantite, Carbon $expire, string $origine, ?User $auteur, ?string $motif = null, ?DemandePaiement $demande = null, ?Abonnement $abonnement = null): void
    {
        LotCredit::create(['entreprise_id' => $entreprise->id, 'quantite' => $quantite, 'restant' => $quantite, 'expire_le' => $expire,
            'origine' => $origine, 'demande_id' => $demande?->id, 'abonnement_id' => $abonnement?->id, 'cree_par' => $auteur?->id, 'motif' => $motif]);
    }

    /* ------------------------------------------------------------------
     | Rappels et fin de pass (tâche quotidienne)
     * ------------------------------------------------------------------ */

    public static function envoyerRappels(): int
    {
        $n = 0;
        Abonnement::with('entreprise.user')->whereNotNull('entreprise_id')->where('statut', Abonnement::ACTIF)
            ->where('fin_le', '>', now()->subDays(2))->where('fin_le', '<=', now()->addDays(7))
            ->lazyById()->each(function (Abonnement $a) use (&$n) {
                // Un autre pass prend le relais : pas de rappel
                $suite = Abonnement::where('entreprise_id', $a->entreprise_id)->where('statut', Abonnement::ACTIF)
                    ->where('id', '!=', $a->id)->where('fin_le', '>', $a->fin_le)->where('debut_le', '<=', $a->fin_le)->exists();
                if ($suite || !$a->entreprise) {
                    return;
                }
                $nom = 'Pass ' . ucfirst($a->formule);
                if ($a->fin_le->lte(now())) {
                    if ($a->fin_notifiee_le) {
                        return;
                    }
                    $a->forceFill(['fin_notifiee_le' => now()])->save();
                    self::journal($a->entreprise, 'pass_termine', ['formule' => $a->formule]);
                    self::emailEntreprise($a->entreprise, "Votre {$nom} est terminé", "Votre {$nom} est terminé", [
                        "Votre {$nom} est arrivé à son terme le " . self::jour($a->fin_le) . '.',
                        "Rien n'est supprimé : vos offres en ligne restent jusqu'à leur date de fin. Vous repassez à l'offre Gratuite (" . self::LIMITE_GRATUIT . ' offres ouvertes en même temps).',
                        'Pour continuer avec les offres illimitées, renouvelez votre pass depuis « Mon abonnement ».',
                    ], 'Renouveler mon pass');
                    $n++;
                    return;
                }
                $champ = $a->fin_le->lte(now()->addDay()) ? 'rappel_j1_le' : 'rappel_j7_le';
                if ($a->{$champ} || ($champ === 'rappel_j7_le' && $a->rappel_j1_le)) {
                    return;
                }
                $a->forceFill([$champ => now()])->save();
                self::emailEntreprise($a->entreprise, "Votre {$nom} se termine le " . self::jour($a->fin_le), "Votre {$nom} se termine bientôt", [
                    "Votre {$nom} se termine le " . self::jour($a->fin_le) . '.',
                    "Ensuite, rien n'est supprimé, mais vous repassez à l'offre Gratuite : " . self::LIMITE_GRATUIT . ' offres ouvertes en même temps.',
                    'Renouvelez dès maintenant : le nouveau pass commencera à la fin de celui-ci.',
                ], 'Renouveler mon pass');
                $n++;
            });
        return $n;
    }

    /* ------------------------------------------------------------------
     | Outils
     * ------------------------------------------------------------------ */

    public static function journal(?Entreprise $entreprise, string $action, array $details = [], ?User $auteur = null): void
    {
        JournalAbonnement::create(['entreprise_id' => $entreprise?->id, 'nom_entreprise' => $entreprise?->nom_entreprise ?? '—',
            'action' => $action, 'details' => $details, 'auteur_id' => $auteur?->id]);
    }

    public static function emailEntreprise(?Entreprise $entreprise, string $objet, string $titre, array $lignes, string $bouton = 'Voir mon abonnement', string $chemin = '/entreprisedashboard/abonnement'): void
    {
        $email = $entreprise?->user?->email;
        if (!$email) {
            return;
        }
        self::envoyer($email, new EmailSimple($objet, "Bonjour {$entreprise->nom_entreprise}", $titre, $lignes, self::plateforme(),
            'Espace professionnel', $bouton, config('app.front_url') . $chemin));
    }

    private static function envoyer(string $destinataire, EmailSimple $email): void
    {
        try {
            Mail::to($destinataire)->send($email);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function montant(int $montant, string $devise): string
    {
        return number_format($montant, 0, ',', ' ') . ' ' . $devise;
    }

    public static function jour(Carbon $date): string
    {
        return $date->copy()->timezone('Africa/Conakry')->format('d/m/Y');
    }

    private static function plateforme(): string
    {
        return ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
    }
}
