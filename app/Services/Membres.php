<?php

namespace App\Services;

use App\Mail\EmailSimple;
use App\Models\Entreprise;
use App\Models\Membre;
use App\Models\User;
use App\Support\Conditions;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Lot 4.1 premium : membres et rôles d'un compte entreprise.
 *  - le propriétaire (entreprises.user_id) a tous les droits ;
 *  - les membres sont invités par email, avec un rôle prêt à l'emploi ;
 *  - nombre de membres selon la formule ; au-delà (fin d'un pass), les
 *    membres en trop passent en lecture seule, personne n'est supprimé.
 */
class Membres
{
    public const PERMISSIONS = [
        'offres' => 'Publier et modifier les offres',
        'candidatures' => 'Voir les candidatures',
        'decider' => 'Décider (entretien, accepter, refuser, annuler une acceptation)',
        'stages' => 'Gérer les recrues et les stages',
        'profil' => "Modifier le profil de l'entreprise",
        'membres' => 'Gérer les membres et les rôles',
        'abonnement' => "Gérer l'abonnement et les paiements",
    ];

    public const ROLES = [
        'administrateur' => ['libelle' => 'Administrateur', 'permissions' => ['offres', 'candidatures', 'decider', 'stages', 'profil', 'membres']],
        'recruteur' => ['libelle' => 'Recruteur', 'permissions' => ['offres', 'candidatures', 'decider']],
        'lecteur' => ['libelle' => 'Lecteur', 'permissions' => ['candidatures']],
    ];

    /** Membres autorisés en plus du propriétaire, selon la formule */
    public const LIMITES = ['gratuit' => 1, 'pro' => 5, 'entreprise' => 20];

    public const JOURS_INVITATION = 7;

    public static function limite(Entreprise $entreprise): int
    {
        return self::LIMITES[Premium::formule($entreprise)] ?? self::LIMITES['gratuit'];
    }

    /** Droits de l'utilisateur connecté dans son entreprise */
    public static function droits(User $user): array
    {
        $entreprise = $user->entreprise;
        $membre = $user->membreActif();
        if (!$membre) {
            return ['proprietaire' => true, 'role' => 'proprietaire', 'libelle_role' => 'Propriétaire',
                'permissions' => array_keys(self::PERMISSIONS), 'lecture_seule' => false, 'entreprise' => $entreprise?->nom_entreprise];
        }
        return ['proprietaire' => false, 'role' => $membre->role, 'libelle_role' => self::ROLES[$membre->role]['libelle'] ?? $membre->role,
            'permissions' => self::ROLES[$membre->role]['permissions'] ?? [], 'lecture_seule' => self::enLectureSeule($membre),
            'entreprise' => $entreprise?->nom_entreprise];
    }

    public static function peut(User $user, string $permission): bool
    {
        $membre = $user->membreActif();
        return !$membre || in_array($permission, self::ROLES[$membre->role]['permissions'] ?? [], true);
    }

    /**
     * Lecture seule : choisie par le propriétaire, ou automatique quand il y a
     * plus de membres que la formule n'en permet (les plus anciens gardent leurs droits).
     */
    public static function enLectureSeule(Membre $membre): bool
    {
        if ($membre->lecture_seule) {
            return true;
        }
        $avecDroits = Membre::where('entreprise_id', $membre->entreprise_id)->where('statut', Membre::ACTIF)->where('lecture_seule', false)
            ->orderBy('accepte_le')->orderBy('id')->pluck('id');
        $rang = $avecDroits->search($membre->id);
        return $rang === false || $rang >= self::limite($membre->entreprise);
    }

    /** Membres actifs et invitations en cours (comptent dans la limite) */
    public static function placesUtilisees(Entreprise $entreprise): int
    {
        return Membre::where('entreprise_id', $entreprise->id)->where(fn ($q) => $q
            ->where(fn ($a) => $a->where('statut', Membre::ACTIF)->where('lecture_seule', false))
            ->orWhere(fn ($i) => $i->where('statut', Membre::INVITE)->where('jeton_expire_le', '>', now())))->count();
    }

    public static function liste(Entreprise $entreprise): array
    {
        $membres = Membre::where('entreprise_id', $entreprise->id)->whereIn('statut', [Membre::INVITE, Membre::ACTIF, Membre::RETIRE])
            ->orderByRaw("CASE statut WHEN 'actif' THEN 0 WHEN 'invite' THEN 1 ELSE 2 END")->orderBy('id')->get();
        return [
            'membres' => $membres->map(fn (Membre $m) => [
                'id' => $m->id, 'email' => $m->email, 'prenom' => $m->prenom, 'nom' => $m->nom, 'role' => $m->role,
                'libelle_role' => self::ROLES[$m->role]['libelle'] ?? $m->role,
                'statut' => $m->statut === Membre::INVITE && !$m->invitationValable() ? 'invitation_expiree' : $m->statut,
                'lecture_seule' => $m->statut === Membre::ACTIF && self::enLectureSeule($m), 'lecture_seule_choisie' => $m->lecture_seule,
                'invite_le' => $m->created_at, 'jeton_expire_le' => $m->jeton_expire_le, 'accepte_le' => $m->accepte_le,
                'retire_le' => $m->retire_le, 'dernier_acces_le' => $m->dernier_acces_le,
            ])->values(),
            'proprietaire' => ['email' => $entreprise->user?->email],
            'limite' => self::limite($entreprise),
            'places_utilisees' => self::placesUtilisees($entreprise),
            'formule' => Premium::formule($entreprise),
            'roles' => collect(self::ROLES)->map(fn ($r, $cle) => ['valeur' => $cle, 'libelle' => $r['libelle'],
                'permissions' => $r['permissions']])->values(),
            'permissions' => collect(self::PERMISSIONS)->map(fn ($l, $cle) => ['valeur' => $cle, 'libelle' => $l])->values(),
        ];
    }

    /** Invite une personne ; renvoie le membre, ou un message d'erreur */
    public static function inviter(Entreprise $entreprise, User $auteur, array $donnees): Membre|string
    {
        $email = Str::lower(trim($donnees['email']));
        $compte = User::whereRaw('LOWER(email) = ?', [$email])->first();
        // Un ancien membre retiré de CETTE entreprise peut être réinvité (il garde son compte)
        $ancien = $compte?->membre && $compte->membre->entreprise_id === $entreprise->id && $compte->membre->statut === Membre::RETIRE ? $compte->membre : null;
        if ($compte && !$ancien) {
            return 'Cet email est déjà utilisé par un compte Nimba Jobs (candidat ou entreprise). Un membre ne peut appartenir qu\'à une seule entreprise : utilisez une autre adresse.';
        }
        if (Membre::where('email', $email)->where('statut', Membre::INVITE)->where('jeton_expire_le', '>', now())->where('entreprise_id', '!=', $entreprise->id)->exists()) {
            return 'Cette personne a déjà une invitation en cours d\'une autre entreprise.';
        }
        $existant = $ancien ?? Membre::where('entreprise_id', $entreprise->id)->where('email', $email)->whereIn('statut', [Membre::INVITE, Membre::ANNULE])
            ->whereNull('user_id')->latest('id')->first();
        if ($existant?->invitationValable()) {
            return 'Cette personne a déjà une invitation en cours : utilisez « Renvoyer l\'invitation ».';
        }
        if (self::placesUtilisees($entreprise) >= self::limite($entreprise)) {
            return 'limite';
        }

        $jeton = Str::random(48);
        $valeurs = ['email' => $email, 'prenom' => trim($donnees['prenom']), 'nom' => trim($donnees['nom']), 'role' => $donnees['role'],
            'statut' => Membre::INVITE, 'jeton_hash' => hash('sha256', $jeton), 'jeton_expire_le' => now()->addDays(self::JOURS_INVITATION),
            'invite_par' => $auteur->id, 'retire_le' => null, 'retire_par' => null, 'motif_retrait' => null, 'lecture_seule' => false];
        $membre = $existant ? tap($existant)->update($valeurs) : Membre::create(['entreprise_id' => $entreprise->id, ...$valeurs]);
        self::envoyerInvitation($membre, $entreprise, $jeton);
        return $membre;
    }

    public static function renvoyer(Membre $membre): void
    {
        $jeton = Str::random(48);
        $membre->update(['jeton_hash' => hash('sha256', $jeton), 'jeton_expire_le' => now()->addDays(self::JOURS_INVITATION)]);
        self::envoyerInvitation($membre, $membre->entreprise, $jeton);
    }

    public static function trouverInvitation(string $jeton): ?Membre
    {
        return Membre::where('jeton_hash', hash('sha256', $jeton))->with('entreprise')->first();
    }

    /**
     * La personne invitée choisit son mot de passe : son compte est créé et actif.
     * Un ancien membre réinvité garde son compte et son mot de passe.
     */
    public static function accepter(Membre $membre, ?string $motDePasse): User
    {
        return DB::transaction(function () use ($membre, $motDePasse) {
            $user = $membre->user;
            if (!$user) {
                $user = User::create(['email' => $membre->email, 'password' => Hash::make($motDePasse), 'role' => 'entreprise']);
                $user->forceFill([...Conditions::acceptation(), 'email_verified_at' => now()])->save();
            }
            $membre->update(['user_id' => $user->id, 'retire_le' => null, 'retire_par' => null, 'motif_retrait' => null, 'statut' => Membre::ACTIF, 'accepte_le' => now(), 'jeton_hash' => null, 'jeton_expire_le' => null]);

            $entreprise = $membre->entreprise;
            self::envoyer($entreprise->user?->email, new EmailSimple(
                "{$membre->prenom} {$membre->nom} a rejoint votre équipe", "Bonjour {$entreprise->nom_entreprise}", 'Un membre a rejoint votre équipe',
                ["{$membre->prenom} {$membre->nom} ({$membre->email}) a accepté votre invitation, avec le rôle « " . (self::ROLES[$membre->role]['libelle'] ?? $membre->role) . ' ».'],
                self::plateforme(), 'Espace professionnel', 'Voir les membres', config('app.front_url') . '/entreprisedashboard/membres'));
            return $user;
        });
    }

    /** Retire un membre (accès coupé tout de suite) ou annule une invitation */
    public static function retirer(Membre $membre, User $auteur, ?string $motif = null): void
    {
        if ($membre->statut === Membre::INVITE) {
            $membre->update(['statut' => Membre::ANNULE, 'jeton_hash' => null, 'jeton_expire_le' => null, 'retire_le' => now(), 'retire_par' => $auteur->id]);
            return;
        }
        $membre->update(['statut' => Membre::RETIRE, 'retire_le' => now(), 'retire_par' => $auteur->id, 'motif_retrait' => $motif]);
        $entreprise = $membre->entreprise;
        self::envoyer($membre->email, new EmailSimple(
            "Votre accès à l'espace de {$entreprise->nom_entreprise} est retiré", "Bonjour {$membre->prenom}", 'Votre accès est retiré',
            array_values(array_filter(["Vous n'êtes plus membre de l'espace de {$entreprise->nom_entreprise} sur " . self::plateforme() . '.',
                $motif ? "Motif : {$motif}" : null])),
            self::plateforme(), 'Espace professionnel'));
    }

    private static function envoyerInvitation(Membre $membre, Entreprise $entreprise, string $jeton): void
    {
        // Développement uniquement (emails écrits dans le journal) : pour les tests
        if (app()->environment('local') && config('mail.default') === 'log') {
            \Illuminate\Support\Facades\Log::info("[LIEN-INVITATION-DEV] {$membre->email} : {$jeton}");
        }
        self::envoyer($membre->email, new EmailSimple(
            "{$entreprise->nom_entreprise} vous invite sur " . self::plateforme(), "Bonjour {$membre->prenom}", "Rejoignez l'équipe de {$entreprise->nom_entreprise}",
            ["{$entreprise->nom_entreprise} vous invite à rejoindre son espace de recrutement, avec le rôle « " . (self::ROLES[$membre->role]['libelle'] ?? $membre->role) . ' ».',
                'Choisissez votre mot de passe avec le bouton ci-dessous. Le lien est valable ' . self::JOURS_INVITATION . ' jours.',
                "Si vous ne connaissez pas cette entreprise, ignorez simplement cet email."],
            self::plateforme(), 'Espace professionnel', 'Accepter l\'invitation', config('app.front_url') . '/invitation/' . $jeton));
    }

    private static function envoyer(?string $destinataire, EmailSimple $email): void
    {
        if (!$destinataire) {
            return;
        }
        try {
            Mail::to($destinataire)->queue($email);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function plateforme(): string
    {
        return ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
    }
}
