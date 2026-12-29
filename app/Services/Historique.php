<?php

namespace App\Services;

use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Lot 5.1 : historique d'activité infalsifiable d'une entreprise.
 * Chaque ligne recopie la personne (nom, email, rôle à ce moment) et porte
 * l'empreinte de la ligne précédente : toute retouche casse la chaîne.
 */
class Historique
{
    public const PAR_PAGE = 50;

    /** Lot 5.2 : jours visibles avec la formule Gratuit (tout reste enregistré) */
    public const JOURS_GRATUIT = 90;

    /** Lot 5.2 : un export couvre au plus un an */
    public const JOURS_EXPORT_MAX = 366;

    /** Types d'action (filtre « type ») */
    public const CATEGORIES = [
        'offres' => 'Offres',
        'candidatures' => 'Candidatures',
        'petits_boulots' => 'Petits boulots',
        'stages' => 'Stages',
        'equipe' => 'Équipe',
        'abonnement' => 'Abonnement',
        'profil' => 'Profil de l\'entreprise',
        'bureau' => 'Bureau',
        'cabinet' => 'Cabinet',
        'connexion' => 'Connexions',
    ];

    /** Action => [catégorie, libellé] */
    public const ACTIONS = [
        'offre_publiee' => ['offres', 'Offre publiée'],
        'offre_modifiee' => ['offres', 'Offre modifiée'],
        'offre_cloturee' => ['offres', 'Candidatures clôturées'],
        'offre_supprimee' => ['offres', 'Offre supprimée'],
        'offre_a_la_une' => ['offres', 'Offre mise à la une'],
        'entretien_programme' => ['candidatures', 'Entretien programmé'],
        'entretien_modifie' => ['candidatures', 'Entretien modifié'],
        'candidature_acceptee' => ['candidatures', 'Candidature acceptée'],
        'candidature_refusee' => ['candidatures', 'Candidature refusée'],
        'candidature_statut' => ['candidatures', 'Statut de candidature changé'],
        'acceptation_annulee' => ['candidatures', 'Acceptation annulée'],
        'petit_boulot_publie' => ['petits_boulots', 'Petit boulot publié'],
        'petit_boulot_modifie' => ['petits_boulots', 'Petit boulot modifié'],
        'petit_boulot_supprime' => ['petits_boulots', 'Petit boulot supprimé'],
        'petit_boulot_retenu' => ['petits_boulots', 'Personne retenue'],
        'petit_boulot_refuse' => ['petits_boulots', 'Réponse refusée'],
        'mission_terminee' => ['petits_boulots', 'Mission terminée'],
        'mission_annulee' => ['petits_boulots', 'Mission annulée'],
        'convention_stage' => ['stages', 'Convention de stage remplie'],
        'convention_validee' => ['stages', 'Convention validée'],
        'stage_evalue' => ['stages', 'Stage évalué'],
        'stage_annule' => ['stages', 'Stage annulé'],
        'membre_invite' => ['equipe', 'Membre invité'],
        'invitation_renvoyee' => ['equipe', 'Invitation renvoyée'],
        'invitation_annulee' => ['equipe', 'Invitation annulée'],
        'membre_arrive' => ['equipe', 'Membre arrivé'],
        'role_membre_change' => ['equipe', 'Rôle d\'un membre changé'],
        'membre_lecture_seule' => ['equipe', 'Membre passé en lecture seule'],
        'membre_droits_rendus' => ['equipe', 'Droits rendus à un membre'],
        'membre_retire' => ['equipe', 'Membre retiré'],
        'passation' => ['equipe', 'Dossiers et tâches confiés à une autre personne'],
        'absence_declaree' => ['equipe', 'Absence déclarée'],
        'absence_annulee' => ['equipe', 'Absence annulée'],
        // Lot 11.1
        'cvtheque_contact' => ['candidatures', 'Personne contactée depuis la CVthèque'],
        'cvtheque_telechargement' => ['candidatures', 'CV téléchargé depuis la CVthèque'],
        'role_cree' => ['equipe', 'Rôle créé'],
        'role_modifie' => ['equipe', 'Rôle modifié'],
        'role_supprime' => ['equipe', 'Rôle supprimé'],
        // Lot 6.1 : notes internes et modèles de messages (le texte n'est pas copié ici)
        'note_ajoutee' => ['candidatures', 'Note interne ajoutée'],
        // Lot 6.2 : réponse de la personne candidate à l'entretien (auteur : la plateforme)
        'entretien_confirme' => ['candidatures', 'Entretien confirmé par la personne candidate'],
        'entretien_autre_creneau' => ['candidatures', 'Autre créneau demandé par la personne candidate'],
        'visio_terminee' => ['candidatures', 'Entretien en visio terminé'],
        'competences_confirmees' => ['stages', 'Compétences confirmées'],
        // Lot 8.1 : NimbaJobs Bureau
        'bureau_client_cree' => ['bureau', 'Client ajouté'],
        // Lot C1 : cabinet et mandats
        'cabinet_active' => ['cabinet', 'Compte cabinet activé'],
        'cabinet_desactive' => ['cabinet', 'Compte cabinet désactivé'],
        'mandat_cree' => ['cabinet', 'Mandat créé'],
        'mandat_modifie' => ['cabinet', 'Mandat modifié'],
        'mandat_statut' => ['cabinet', 'Statut du mandat changé'],
        // Lot C3 : liste courte
        'presentation_ajoutee' => ['cabinet', 'Candidature ajoutée à la liste courte'],
        'presentation_retiree' => ['cabinet', 'Candidature retirée de la liste courte'],
        'presentation_accord' => ['cabinet', 'Réponse de la personne candidate pour la liste courte'],
        'presentation_avis_client' => ['cabinet', 'Avis du client sur la liste courte'],
        'lien_client_cree' => ['cabinet', 'Lien envoyé au client créé'],
        'lien_client_desactive' => ['cabinet', 'Lien envoyé au client désactivé'],
        'bureau_client_modifie' => ['bureau', 'Client modifié'],
        'bureau_client_supprime' => ['bureau', 'Client supprimé'],
        'bureau_dossier_cree' => ['bureau', 'Dossier créé'],
        'bureau_dossier_modifie' => ['bureau', 'Dossier modifié'],
        'bureau_dossier_statut' => ['bureau', 'Statut du dossier changé'],
        'bureau_document_ajoute' => ['bureau', 'Document ajouté'],
        'bureau_document_depose_client' => ['bureau', 'Document déposé par le client'],
        'bureau_document_corbeille' => ['bureau', 'Document mis à la corbeille'],
        'bureau_document_restaure' => ['bureau', 'Document restauré'],
        'bureau_document_supprime' => ['bureau', 'Document supprimé pour de bon'],
        'bureau_lien_depot_cree' => ['bureau', 'Lien de dépôt envoyé au client'],
        'bureau_lien_depot_desactive' => ['bureau', 'Lien de dépôt désactivé'],
        'bureau_tache_creee' => ['bureau', 'Tâche ajoutée'],
        'bureau_tache_faite' => ['bureau', 'Tâche faite'],
        'bureau_tache_supprimee' => ['bureau', 'Tâche supprimée'],
        'bureau_modele_cree' => ['bureau', 'Modèle de dossier créé'],
        'bureau_modele_modifie' => ['bureau', 'Modèle de dossier modifié'],
        'bureau_modele_supprime' => ['bureau', 'Modèle de dossier supprimé'],
        'note_modifiee' => ['candidatures', 'Note interne modifiée'],
        'note_supprimee' => ['candidatures', 'Note interne retirée'],
        'modele_cree' => ['candidatures', 'Modèle de message créé'],
        'modele_modifie' => ['candidatures', 'Modèle de message modifié'],
        'modele_supprime' => ['candidatures', 'Modèle de message supprimé'],
        'demande_pass' => ['abonnement', 'Demande de paiement créée'],
        'paiement_declare' => ['abonnement', 'Paiement déclaré'],
        'demande_annulee' => ['abonnement', 'Demande de paiement annulée'],
        'paiement_valide' => ['abonnement', 'Paiement validé'],
        'pass_offert' => ['abonnement', 'Pass offert'],
        'profil_modifie' => ['profil', 'Profil de l\'entreprise modifié'],
        'dossier_modifie' => ['profil', 'Dossier de vérification modifié'],
        'dossier_soumis' => ['profil', 'Dossier de vérification envoyé'],
        'connexion' => ['connexion', 'Connexion'],
    ];

    /**
     * Ajoute une ligne. Ne bloque jamais l'action de l'utilisateur : une
     * erreur d'écriture est signalée (report) sans interrompre la requête.
     */
    /** $parPlateforme : action venue d'une personne extérieure (la personne candidate), notée au nom de la plateforme */
    public static function noter(?Entreprise $entreprise, string $action, ?string $objet = null, array $details = [], ?User $auteur = null, bool $parPlateforme = false): void
    {
        if (!$entreprise || !isset(self::ACTIONS[$action])) {
            return;
        }
        try {
            $auteur = $parPlateforme ? null : ($auteur ?? Auth::user());
            $personne = self::personne($entreprise, $auteur);
            DB::transaction(function () use ($entreprise, $action, $objet, $details, $personne) {
                // Une seule écriture à la fois par entreprise : la chaîne reste dans l'ordre
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(5005, ?)', [$entreprise->id]);
                }
                $precedente = HistoriqueActivite::where('entreprise_id', $entreprise->id)->orderByDesc('id')->value('empreinte');
                $ligne = [
                    'entreprise_id' => $entreprise->id, ...$personne,
                    'categorie' => self::ACTIONS[$action][0], 'action' => $action,
                    'objet' => $objet !== null ? mb_substr($objet, 0, 255) : null,
                    'details' => $details ?: null,
                    'cree_le' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
                    'empreinte_precedente' => $precedente,
                ];
                $ligne['empreinte'] = self::empreinte($ligne);
                HistoriqueActivite::create($ligne);
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Empreinte d'une ligne : tout son contenu + l'empreinte précédente */
    public static function empreinte(array $ligne): string
    {
        $cree = $ligne['cree_le'] instanceof \DateTimeInterface
            ? Carbon::instance($ligne['cree_le'])->utc()->format('Y-m-d H:i:s.u') : (string) $ligne['cree_le'];
        $contenu = [
            $ligne['empreinte_precedente'] ?? '', $ligne['entreprise_id'], $ligne['user_id'] ?? '', $ligne['auteur_type'],
            $ligne['auteur_nom'] ?? '', $ligne['auteur_email'] ?? '', $ligne['auteur_role'] ?? '', $ligne['categorie'],
            $ligne['action'], $ligne['objet'] ?? '', self::canonique($ligne['details'] ?? null), $cree,
        ];
        return hash('sha256', json_encode($contenu, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Empreinte recalculée d'une ligne lue en base (contrôle de la chaîne) */
    public static function empreinteDe(HistoriqueActivite $l): string
    {
        return self::empreinte([...$l->getAttributes(), 'details' => $l->details, 'cree_le' => $l->cree_le]);
    }

    /** JSON stable (clés triées) pour que l'empreinte se recalcule à l'identique */
    private static function canonique(mixed $valeur): string
    {
        $trier = function ($v) use (&$trier) {
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v);
            }
            return array_map($trier, $v);
        };
        return $valeur === null ? '' : json_encode($trier($valeur), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** La personne telle qu'elle est au moment de l'action */
    private static function personne(Entreprise $entreprise, ?User $auteur): array
    {
        if (!$auteur) {
            return ['user_id' => null, 'auteur_type' => 'systeme', 'auteur_nom' => self::plateforme(), 'auteur_email' => null, 'auteur_role' => null];
        }
        if ($auteur->role === 'admin') {
            // L'email de l'administrateur n'est pas montré à l'entreprise
            return ['user_id' => $auteur->id, 'auteur_type' => 'admin', 'auteur_nom' => 'Équipe ' . self::plateforme(), 'auteur_email' => null, 'auteur_role' => null];
        }
        $membre = $auteur->membre;
        if ($membre && $membre->entreprise_id === $entreprise->id) {
            return ['user_id' => $auteur->id, 'auteur_type' => 'membre', 'auteur_nom' => trim("{$membre->prenom} {$membre->nom}"),
                'auteur_email' => $auteur->email, 'auteur_role' => Membres::libelleRole($membre)];
        }
        return ['user_id' => $auteur->id, 'auteur_type' => 'proprietaire', 'auteur_nom' => null, 'auteur_email' => $auteur->email, 'auteur_role' => 'Propriétaire'];
    }

    /** Lot 5.2 : jours visibles selon la formule (null = tout l'historique) */
    public static function limiteJours(Entreprise $entreprise): ?int
    {
        return Premium::formule($entreprise) === 'gratuit' ? self::JOURS_GRATUIT : null;
    }

    public static function exportPossible(Entreprise $entreprise): bool
    {
        return self::limiteJours($entreprise) === null;
    }

    /** Requête filtrée (page, export) ; $limiteJours cache les lignes plus anciennes */
    public static function requete(Entreprise $entreprise, array $filtres, ?int $limiteJours = null)
    {
        return HistoriqueActivite::where('entreprise_id', $entreprise->id)
            ->when($limiteJours, fn ($q, $j) => $q->where('cree_le', '>=', now()->subDays($j)->startOfDay()))
            ->when($filtres['personne'] ?? null, fn ($q, $p) => $p === 'equipe-plateforme'
                ? $q->whereIn('auteur_type', ['admin', 'systeme']) : $q->where('user_id', (int) $p)->whereNotIn('auteur_type', ['admin', 'systeme']))
            ->when($filtres['type'] ?? null, fn ($q, $t) => $q->where('categorie', $t))
            ->when($filtres['du'] ?? null, fn ($q, $d) => $q->where('cree_le', '>=', Carbon::parse($d)->startOfDay()))
            ->when($filtres['au'] ?? null, fn ($q, $d) => $q->where('cree_le', '<=', Carbon::parse($d)->endOfDay()))
            ->when(trim($filtres['recherche'] ?? '') !== '', function ($q) use ($filtres) {
                $mot = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($filtres['recherche']))) . '%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(objet) LIKE ?', [$mot])->orWhereRaw('LOWER(auteur_nom) LIKE ?', [$mot])
                    ->orWhereRaw('LOWER(auteur_email) LIKE ?', [$mot]));
            })
            ->orderByDesc('id');
    }

    /** Liste filtrée, les plus récentes d'abord */
    public static function liste(Entreprise $entreprise, array $filtres, ?int $limiteJours = null): array
    {
        $page = self::requete($entreprise, $filtres, $limiteJours)->paginate(self::PAR_PAGE);

        $personnes = HistoriqueActivite::where('entreprise_id', $entreprise->id)->whereNotIn('auteur_type', ['admin', 'systeme'])
            ->whereNotNull('user_id')->orderByDesc('id')->get(['user_id', 'auteur_nom', 'auteur_email'])
            ->unique('user_id')->map(fn ($l) => ['valeur' => (string) $l->user_id, 'libelle' => $l->auteur_nom ?: $l->auteur_email])->values();

        return [
            'lignes' => collect($page->items())->map(fn (HistoriqueActivite $l) => [
                'id' => $l->id, 'cree_le' => $l->cree_le, 'categorie' => $l->categorie, 'action' => $l->action,
                'libelle' => self::ACTIONS[$l->action][1] ?? $l->action, 'objet' => $l->objet, 'details' => $l->details,
                'auteur' => ['type' => $l->auteur_type, 'nom' => $l->auteur_nom, 'email' => $l->auteur_email, 'role' => $l->auteur_role],
            ])->values(),
            'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total(), 'par_page' => self::PAR_PAGE,
            'personnes' => $personnes,
            'types' => collect(self::CATEGORIES)->map(fn ($l, $v) => ['valeur' => $v, 'libelle' => $l])->values(),
            'limite_jours' => $limiteJours,
            // Lignes enregistrées mais plus anciennes que la limite (visibles avec un Pass)
            'lignes_masquees' => $limiteJours ? HistoriqueActivite::where('entreprise_id', $entreprise->id)
                ->where('cree_le', '<', now()->subDays($limiteJours)->startOfDay())->count() : 0,
        ];
    }

    /** Texte des détails d'une ligne (export) */
    public static function texteDetails(?array $d): string
    {
        if (!$d) {
            return '';
        }
        $texte = fn ($v) => is_array($v) ? implode(', ', $v) : (string) $v;
        $parties = [];
        if (array_key_exists('avant', $d) || array_key_exists('apres', $d)) {
            $parties[] = ($texte($d['avant'] ?? '') ?: '—') . ' → ' . ($texte($d['apres'] ?? '') ?: '—');
        }
        foreach (['date_entretien' => 'Entretien', 'role' => 'Rôle', 'permissions' => 'Permissions', 'ancien_titre' => 'Ancien titre',
            'ancien_nom' => 'Ancien nom', 'motif' => 'Motif'] as $cle => $libelle) {
            if (!empty($d[$cle])) {
                $parties[] = "{$libelle} : " . $texte($d[$cle]);
            }
        }
        return implode(' · ', $parties);
    }

    /**
     * Lot 5.2 : contrôle de la chaîne, de la première ligne à la dernière.
     * Renvoie si elle est intacte et, sinon, la première ligne en cause.
     */
    public static function verifier(Entreprise $entreprise): array
    {
        $precedente = null;
        $n = 0;
        $erreur = null;
        foreach (HistoriqueActivite::where('entreprise_id', $entreprise->id)->orderBy('id')->lazyById(500) as $ligne) {
            $n++;
            if ($ligne->empreinte_precedente !== $precedente) {
                $erreur = ['id' => $ligne->id, 'cree_le' => $ligne->cree_le, 'raison' => 'Une ligne manque ou a été déplacée juste avant celle-ci.'];
            } elseif (!hash_equals($ligne->empreinte, self::empreinteDe($ligne))) {
                $erreur = ['id' => $ligne->id, 'cree_le' => $ligne->cree_le, 'raison' => 'Le contenu de cette ligne a été modifié.'];
            }
            if ($erreur) {
                break;
            }
            $precedente = $ligne->empreinte;
        }
        return ['intacte' => $erreur === null, 'lignes_verifiees' => $n, 'premiere_erreur' => $erreur, 'verifie_le' => now()];
    }

    private static function plateforme(): string
    {
        return ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
    }
}
