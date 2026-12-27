<?php

namespace App\Http\Middleware;

use App\Models\Membre;
use App\Services\Membres;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lot 4.1 : droits des membres d'un compte entreprise, vérifiés à CHAQUE demande.
 *  - membre retiré : accès coupé tout de suite, même avec une session ouverte ;
 *  - chaque action sensible demande une permission de son rôle ;
 *  - membre en lecture seule (choix du propriétaire, ou formule dépassée) : consultation seulement.
 * Le propriétaire de l'entreprise n'est pas concerné.
 */
class DroitsMembre
{
    /** Nom de route => permission demandée */
    private const PERMISSIONS = [
        'offres.store' => 'offres', 'offres.update' => 'offres', 'offres.destroy' => 'offres', 'offres.cloturer' => 'offres',
        'entreprise.a_la_une.mettre' => 'offres',
        'petits_boulots.store' => 'offres', 'petits_boulots.update' => 'offres', 'petits_boulots.destroy' => 'offres',
        'candidatures.index' => 'candidatures', 'offres.candidatures' => 'candidatures', 'candidatures.show' => 'candidatures',
        'candidatures.cv' => 'candidatures', 'candidatures.lettre' => 'candidatures', 'candidatures.entretien_ics' => 'candidatures',
        'candidatures.visio' => 'candidatures', 'candidatures.visio_jeton' => 'candidatures', 'petits_boulots.reponses' => 'candidatures',
        'candidatures.accepter' => 'decider', 'candidatures.refuser' => 'decider', 'candidatures.statut' => 'decider',
        'candidatures.annuler_acceptation' => 'decider', 'petits_boulots.retenir' => 'decider', 'petits_boulots.refuser' => 'decider',
        'petits_boulots.terminer' => 'decider', 'petits_boulots.annuler' => 'decider',
        // Lot 6.1 : notes internes (qui voit les candidatures), modèles de messages (qui décide)
        'candidatures.notes' => 'candidatures', 'candidatures.notes.ajouter' => 'candidatures',
        'candidatures.notes.modifier' => 'candidatures', 'candidatures.notes.supprimer' => 'candidatures',
        'modeles.index' => 'decider', 'modeles.creer' => 'decider', 'modeles.modifier' => 'decider', 'modeles.supprimer' => 'decider',
        'stages.convention' => 'stages', 'stages.valider' => 'stages', 'stages.suivis' => 'stages', 'stages.commentaire' => 'stages',
        'stages.evaluation' => 'stages', 'stages.annuler' => 'stages', 'avis.repondre' => 'stages',
        'entreprise.parametre.update' => 'profil', 'pro.dossier.update' => 'profil', 'pro.dossier.soumettre' => 'profil',
        'pro.dossier.deposer' => 'profil', 'pro.dossier.supprimer' => 'profil',
        'membres.index' => 'membres', 'membres.inviter' => 'membres', 'membres.renvoyer' => 'membres', 'membres.modifier' => 'membres',
        'membres.retirer' => 'membres', 'membres.lecture_seule' => 'membres', 'membres.passation' => 'membres',
        'roles.creer' => 'membres', 'roles.modifier' => 'membres', 'roles.supprimer' => 'membres',
        'historique.index' => 'historique', 'historique.export' => 'historique',
        'entreprise.abonnement' => 'abonnement', 'entreprise.demandes.store' => 'abonnement', 'entreprise.demandes.paiement' => 'abonnement',
        'entreprise.demandes.annuler' => 'abonnement',
        // Lot 11.1 : statistiques d'offre, CVthèque (chercher = voir les candidatures, contacter = décider)
        'offres.statistiques' => 'candidatures', 'cvtheque.chercher' => 'candidatures', 'cvtheque.contacter' => 'decider',
        // Lot 8.1 : NimbaJobs Bureau
        'bureau.clients' => 'bureau', 'bureau.clients.show' => 'bureau', 'bureau.dossiers' => 'bureau', 'bureau.dossiers.show' => 'bureau',
        'bureau.clients.creer' => 'bureau_gerer', 'bureau.clients.modifier' => 'bureau_gerer', 'bureau.clients.supprimer' => 'bureau_gerer',
        'bureau.dossiers.creer' => 'bureau_gerer', 'bureau.dossiers.modifier' => 'bureau_gerer',
        // Lot 8.2 : documents (la suppression définitive est en plus réservée au propriétaire)
        'bureau.documents' => 'bureau', 'bureau.documents.telecharger' => 'bureau', 'bureau.corbeille' => 'bureau',
        'bureau.documents.ajouter' => 'bureau_gerer', 'bureau.documents.corbeille' => 'bureau_gerer', 'bureau.documents.restaurer' => 'bureau_gerer',
        'bureau.documents.supprimer' => 'bureau_gerer', 'bureau.liens.creer' => 'bureau_gerer', 'bureau.liens.desactiver' => 'bureau_gerer',
        // Lot 8.3 : cocher une tâche = « voir » (le contrôleur vérifie « gérer » ou la personne à qui elle est confiée)
        'bureau.taches' => 'bureau', 'bureau.modeles' => 'bureau', 'bureau.taches.cocher' => 'bureau',
        'bureau.taches.creer' => 'bureau_gerer', 'bureau.taches.modifier' => 'bureau_gerer', 'bureau.taches.supprimer' => 'bureau_gerer',
        // Lot 9 : chacun déclare ses absences (le contrôleur vérifie le droit « membres » pour les autres) ; tableau du patron
        'bureau.absences' => 'bureau', 'bureau.absences.declarer' => 'bureau', 'bureau.absences.annuler' => 'bureau', 'bureau.tableau' => 'membres',
        // Lot C1 : cabinet (le passage en compte cabinet = profil de l'entreprise)
        'entreprise.cabinet' => 'profil',
        'mandats.index' => 'mandats', 'mandats.show' => 'mandats', 'mandats.creer' => 'mandats', 'mandats.modifier' => 'mandats',
        // Lot C3 : liste courte et lien d'avis du client
        'mandats.presentations.ajouter' => 'mandats', 'mandats.presentations.retirer' => 'mandats',
        'mandats.lien.creer' => 'mandats', 'mandats.lien.desactiver' => 'mandats',
        'mandats.tableau' => 'mandats', // Lot C4
        'bureau.modeles.creer' => 'bureau_gerer', 'bureau.modeles.modifier' => 'bureau_gerer', 'bureau.modeles.supprimer' => 'bureau_gerer',
    ];

    /** Réservé au propriétaire : supprimer ou exporter le compte de l'entreprise */
    private const PROPRIETAIRE = ['compte.supprimer', 'compte.export'];

    /** Toujours permis, même en lecture seule */
    private const TOUJOURS = ['auth.logout', 'auth.refresh', 'auth.me', 'compte.conditions', 'user.password', 'entreprise.droits'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if (!$user || $user->role !== 'entreprise' || $user->getRelationValue('entreprise')) {
            return $next($request);
        }
        $membre = $user->membre;
        if (!$membre) {
            return $next($request); // compte incomplet : les règles existantes s'appliquent
        }
        if ($membre->statut !== Membre::ACTIF) {
            return response()->json(['message' => "Votre accès à l'espace de cette entreprise a été retiré.", 'acces_retire' => true], 403);
        }

        if (!$membre->dernier_acces_le || $membre->dernier_acces_le->lt(now()->subMinutes(10))) {
            $membre->forceFill(['dernier_acces_le' => now()])->saveQuietly();
        }

        $route = $request->route()?->getName();
        if (in_array($route, self::TOUJOURS, true)) {
            return $next($request);
        }
        if (in_array($route, self::PROPRIETAIRE, true)) {
            return $this->refus('Seul le propriétaire du compte peut faire cette action.');
        }
        $permission = self::PERMISSIONS[$route] ?? null;
        if ($permission && !Membres::peut($user, $permission)) {
            return $this->refus("Votre rôle ne permet pas cette action. Demandez au propriétaire du compte.");
        }
        if (!$request->isMethodSafe() && Membres::enLectureSeule($membre)) {
            return $this->refus('Votre accès est en lecture seule : vous pouvez consulter, mais pas modifier.');
        }
        return $next($request);
    }

    private function refus(string $message): Response
    {
        return response()->json(['message' => $message, 'permission_refusee' => true], 403);
    }
}
