<?php

namespace App\Services;

use App\Mail\EmailSimple;
use App\Models\BureauDossier;
use App\Models\BureauModele;
use App\Models\BureauTache;
use App\Models\Entreprise;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Lot 8.3 « NimbaJobs Bureau » : tâches, modèles de dossier (prêts par secteur ou
 * personnalisés avec un pass) et rappel du matin groupé (un email au plus par jour).
 */
class BureauTaches
{
    /** Modèles personnalisés par entreprise (avec un pass) */
    public const MAX_MODELES = 20;

    /** Tâches par modèle */
    public const MAX_TACHES_MODELE = 30;

    public const SECTEURS = [
        'comptable' => 'Comptabilité et fiscalité',
        'immobilier' => 'Immobilier',
        'transit' => 'Transit et douane',
        'btp' => 'BTP',
        'recrutement' => 'Recrutement et intérim',
        'ong' => 'ONG et projets',
    ];

    /** Modèles prêts : [secteur, nom, description, [[titre, jours après la création], …]] */
    public const PRETS = [
        'declaration-tva' => ['comptable', 'Déclaration de TVA', 'Déclaration mensuelle pour un client.', [
            ['Collecter les factures d\'achat et de vente', 0], ['Saisir les opérations du mois', 3], ['Calculer la TVA à payer', 5],
            ['Déposer la déclaration', 10], ['Classer l\'accusé de dépôt', 12]]],
        'bilan-annuel' => ['comptable', 'Bilan annuel', 'Clôture des comptes de l\'année.', [
            ['Demander les relevés bancaires de l\'année', 0], ['Faire le rapprochement bancaire', 7], ['Inventaire des stocks et du matériel', 10],
            ['Passer les écritures de clôture', 20], ['Préparer les états financiers', 30], ['Déposer la liasse fiscale', 45]]],
        'mise-en-location' => ['immobilier', 'Mise en location', 'Du bien libre au locataire installé.', [
            ['Visiter le bien et noter son état', 0], ['Prendre les photos et publier l\'annonce', 2], ['Organiser les visites', 7],
            ['Vérifier les pièces du futur locataire', 10], ['Signer le bail', 14], ['État des lieux d\'entrée et remise des clés', 15]]],
        'vente-terrain' => ['immobilier', 'Vente de terrain', 'Vente d\'une parcelle pour un client.', [
            ['Vérifier le titre foncier ou le permis d\'occuper', 0], ['Faire borner la parcelle', 7], ['Fixer le prix avec le vendeur', 7],
            ['Rédiger la promesse de vente', 14], ['Signature chez le notaire', 30]]],
        'dedouanement-import' => ['transit', 'Dédouanement à l\'import', 'De l\'arrivée de la marchandise à la livraison.', [
            ['Recevoir facture, connaissement et liste de colisage', 0], ['Faire la déclaration en douane', 1], ['Payer les droits et taxes', 3],
            ['Suivre la visite de la marchandise', 4], ['Enlever la marchandise', 5], ['Livrer le client', 6]]],
        'suivi-chantier' => ['btp', 'Suivi de chantier', 'Du devis à la réception des travaux.', [
            ['Visiter le site et prendre les mesures', 0], ['Envoyer le devis', 5], ['Signer le contrat et recevoir l\'acompte', 10],
            ['Commander les matériaux', 12], ['Démarrer les travaux', 15], ['Réception des travaux avec le client', 60], ['Envoyer la facture finale', 62]]],
        'recrutement-client' => ['recrutement', 'Recrutement pour un client', 'Trouver la bonne personne pour un client.', [
            ['Recueillir le besoin (fiche de poste)', 0], ['Publier l\'offre', 2], ['Présélectionner les CV', 10], ['Faire passer les entretiens', 15],
            ['Présenter les meilleurs profils au client', 20], ['Contrat et premier jour', 30]]],
        'mission-interim' => ['recrutement', 'Mission d\'intérim', 'Une mission de travail temporaire.', [
            ['Recevoir la commande du client', 0], ['Trouver la personne disponible', 2], ['Signer le contrat de mission', 3],
            ['Suivre les heures travaillées', 7], ['Facturer la mission', 30]]],
        'projet-finance' => ['ong', 'Projet financé', 'De la note conceptuelle au rapport final.', [
            ['Écrire la note conceptuelle', 0], ['Préparer le budget détaillé', 7], ['Déposer la proposition au bailleur', 14],
            ['Lancer les activités', 45], ['Rapport intermédiaire', 135], ['Rapport final', 225]]],
        'rapport-bailleur' => ['ong', 'Rapport au bailleur', 'Rapport narratif et financier.', [
            ['Collecter les données des activités', 0], ['Rassembler les pièces des dépenses', 5], ['Rédiger le rapport narratif', 10],
            ['Préparer le rapport financier', 12], ['Faire valider en interne', 14], ['Envoyer au bailleur', 15]]],
    ];

    public static function peutPersonnaliser(Entreprise $entreprise): bool
    {
        return Premium::formule($entreprise) !== 'gratuit';
    }

    /** Modèles prêts au format de l'API */
    public static function prets(): array
    {
        $liste = [];
        foreach (self::PRETS as $cle => [$secteur, $nom, $description, $taches]) {
            $liste[] = ['cle' => "pret:{$cle}", 'nom' => $nom, 'secteur' => $secteur, 'secteur_libelle' => self::SECTEURS[$secteur],
                'description' => $description, 'taches' => array_map(fn ($t) => ['titre' => $t[0], 'jours' => $t[1]], $taches)];
        }
        return $liste;
    }

    public static function perso(BureauModele $m): array
    {
        return ['cle' => "perso:{$m->id}", 'id' => $m->id, 'nom' => $m->nom, 'secteur' => null, 'secteur_libelle' => null,
            'description' => $m->description, 'taches' => $m->taches ?? []];
    }

    /**
     * Modèle désigné par sa clé (« pret:declaration-tva » ou « perso:12 »).
     * @return array{0: ?array, 1: ?string} [modèle, message de refus]
     */
    public static function trouver(Entreprise $entreprise, string $cle): array
    {
        if (str_starts_with($cle, 'pret:')) {
            $modele = collect(self::prets())->firstWhere('cle', $cle);
            return $modele ? [$modele, null] : [null, 'Ce modèle n\'existe pas.'];
        }
        if (str_starts_with($cle, 'perso:') && ctype_digit(substr($cle, 6))) {
            $m = BureauModele::where('entreprise_id', $entreprise->id)->find((int) substr($cle, 6));
            if (!$m) return [null, 'Ce modèle n\'existe pas.'];
            if (!self::peutPersonnaliser($entreprise)) return [null, 'Les modèles personnalisés demandent un pass. Les modèles prêts restent disponibles.'];
            return [self::perso($m), null];
        }
        return [null, 'Ce modèle n\'existe pas.'];
    }

    /** Crée les tâches du modèle dans le dossier, confiées au responsable (sinon à qui crée le dossier) */
    public static function appliquer(Entreprise $entreprise, BureauDossier $dossier, array $modele, ?int $auteur): int
    {
        $n = 0;
        foreach (array_slice($modele['taches'] ?? [], 0, self::MAX_TACHES_MODELE) as $t) {
            $jours = $t['jours'] ?? null;
            $tache = new BureauTache([
                'dossier_id' => $dossier->id, 'titre' => mb_substr((string) $t['titre'], 0, 200),
                'assigne_id' => $dossier->responsable_id ?? $auteur,
                'echeance' => is_numeric($jours) ? today()->addDays((int) $jours)->toDateString() : null,
            ]);
            $tache->entreprise_id = $entreprise->id;
            $tache->cree_par = $auteur;
            $tache->save();
            $n++;
        }
        return $n;
    }

    /** Résumé d'une tâche (noms pris dans l'équipe) */
    public static function resume(BureauTache $t, array $noms): array
    {
        return [
            'id' => $t->id,
            'titre' => $t->titre,
            'note' => $t->note,
            'dossier' => $t->dossier ? ['id' => $t->dossier->id, 'libelle' => $t->dossier->libelle(), 'statut' => $t->dossier->statut] : null,
            'assigne' => $t->assigne_id
                ? ['id' => $t->assigne_id, 'nom' => $noms[$t->assigne_id] ?? 'Ancien membre', 'actif' => isset($noms[$t->assigne_id])]
                : null,
            'echeance' => $t->echeance?->toDateString(),
            'en_retard' => $t->enRetard(),
            'fait' => $t->fait_le !== null,
            'fait_le' => $t->fait_le?->toIso8601String(),
            'fait_par' => $t->fait_par ? ($noms[$t->fait_par] ?? 'Ancien membre') : null,
        ];
    }

    /**
     * Rappel du matin : à chaque personne, ses tâches en retard, du jour et du lendemain,
     * en un seul email (jamais deux le même jour). Retourne le nombre d'emails mis en file.
     */
    public static function rappeler(): int
    {
        $limite = today()->addDay()->toDateString();
        $toutes = BureauTache::with(['dossier:id,numero,titre', 'entreprise:id,nom_entreprise,statut,user_id,contact'])
            ->whereNull('fait_le')->whereNotNull('assigne_id')->whereNotNull('echeance')->whereDate('echeance', '<=', $limite)
            ->orderBy('echeance')->get()
            ->filter(fn ($t) => $t->entreprise?->statut === 'valider' && Bureau::estDeLEquipe($t->entreprise, (int) $t->assigne_id));

        // Lot 9 : personne absente aujourd'hui = pas de rappel ; ses tâches vont à qui la remplace
        $absences = \App\Models\Absence::le()->get()->keyBy(fn ($a) => "{$a->entreprise_id}-{$a->user_id}");
        $parPersonne = [];
        foreach ($toutes as $t) {
            $absence = $absences["{$t->entreprise_id}-{$t->assigne_id}"] ?? null;
            if (!$absence) {
                $parPersonne[$t->assigne_id][] = $t;
            } elseif ($absence->remplacant_id && Bureau::estDeLEquipe($t->entreprise, $absence->remplacant_id)
                && !isset($absences["{$t->entreprise_id}-{$absence->remplacant_id}"])) {
                $t->setAttribute('pour', collect(Bureau::equipe($t->entreprise))->firstWhere('id', $t->assigne_id)['nom'] ?? null);
                $parPersonne[$absence->remplacant_id][] = $t;
            }
        }

        $envoyes = 0;
        foreach ($parPersonne as $userId => $taches) {
            $taches = collect($taches)->sortBy(fn ($t) => $t->echeance->toDateString())->values();
            $user = User::find($userId);
            if ($taches->isEmpty() || !$user?->email) continue;
            // Un seul rappel par personne et par jour
            $nouveau = DB::table('bureau_rappels_taches')->insertOrIgnore(['user_id' => $userId, 'jour' => today()->toDateString(), 'created_at' => now()]);
            if (!$nouveau) continue;

            $lignes = $taches->take(10)->map(function ($t) {
                $quand = $t->echeance->isToday() ? 'aujourd\'hui' : ($t->echeance->isTomorrow() ? 'demain' : 'en retard depuis le ' . $t->echeance->format('d/m'));
                $pour = $t->getAttribute('pour') ? " [pour {$t->getAttribute('pour')}, en absence aujourd'hui]" : '';
                return "• {$t->titre}" . ($t->dossier ? " ({$t->dossier->libelle()})" : '') . " : {$quand}{$pour}";
            })->values()->all();
            if ($taches->count() > 10) $lignes[] = 'Et ' . ($taches->count() - 10) . ' autre(s) tâche(s).';
            try {
                Mail::to($user->email)->send(new EmailSimple(
                    'Vos tâches du jour', 'Bonjour', $taches->count() > 1 ? "Vous avez {$taches->count()} tâches à suivre" : 'Vous avez une tâche à suivre',
                    $lignes, ParametresSite::tous()['nom_plateforme'] ?? config('app.name'), 'Espace professionnel',
                    'Voir mes tâches', rtrim((string) config('app.front_url'), '/') . '/entreprisedashboard/bureau/taches',
                ));
                $envoyes++;
            } catch (\Throwable $e) {
                report($e);
            }
        }
        return $envoyes;
    }
}
