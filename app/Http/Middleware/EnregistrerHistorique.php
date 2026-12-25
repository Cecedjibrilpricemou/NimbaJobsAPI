<?php

namespace App\Http\Middleware;

use App\Models\Candidature;
use App\Models\DemandePaiement;
use App\Models\Entreprise;
use App\Models\Membre;
use App\Models\Offre;
use App\Models\RoleEntreprise;
use App\Models\Stage;
use App\Models\User;
use App\Services\Historique;
use App\Services\Membres;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lot 5.1 : note dans l'historique de l'entreprise chaque action importante
 * réussie (réponse 2xx) d'un compte entreprise, d'après le nom de la route.
 * L'état « avant » est lu avant l'action (titre d'une offre supprimée,
 * ancien statut d'une candidature, ancien rôle d'un membre…).
 */
class EnregistrerHistorique
{
    private const ROUTES = [
        'offres.store', 'offres.update', 'offres.destroy', 'offres.cloturer', 'entreprise.a_la_une.mettre',
        'petits_boulots.store', 'petits_boulots.update', 'petits_boulots.destroy',
        'candidatures.accepter', 'candidatures.refuser', 'candidatures.statut', 'candidatures.annuler_acceptation',
        'petits_boulots.retenir', 'petits_boulots.refuser', 'petits_boulots.terminer', 'petits_boulots.annuler',
        'stages.convention', 'stages.valider', 'stages.evaluation', 'stages.annuler',
        'entreprise.parametre.update', 'pro.dossier.update', 'pro.dossier.soumettre',
        'entreprise.demandes.store', 'entreprise.demandes.paiement', 'entreprise.demandes.annuler',
        'membres.inviter', 'membres.renvoyer', 'membres.modifier', 'membres.retirer', 'membres.lecture_seule',
        'roles.creer', 'roles.modifier', 'roles.supprimer',
    ];

    private const STATUTS = [
        'en_attente' => 'En attente', 'vue' => 'Vue', 'entretien' => 'Entretien', 'acceptee' => 'Acceptée', 'refusee' => 'Refusée',
        'annulee' => 'Acceptation annulée', 'retenue' => 'Retenue', 'terminee' => 'Terminée', 'cloturee' => 'Clôturée',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route()?->getName();
        $user = $request->user();
        if (!$route || !in_array($route, self::ROUTES, true) || !$user || $user->role !== 'entreprise' || !($entreprise = $user->entreprise)) {
            return $next($request);
        }
        $avant = rescue(fn () => $this->avant($route, $request, $entreprise), [], true);
        $reponse = $next($request);
        if ($reponse->getStatusCode() >= 200 && $reponse->getStatusCode() < 300) {
            rescue(fn () => $this->noter($route, $request, $entreprise, $avant, $user), null, true);
        }
        return $reponse;
    }

    /** Identifiant de la route ({id} ou {stage}, lié ou non à un modèle) */
    private function idRoute(Request $request): int
    {
        $param = $request->route('id') ?? $request->route('stage');
        return (int) ($param instanceof \Illuminate\Database\Eloquent\Model ? $param->getKey() : $param);
    }

    /** État avant l'action */
    private function avant(string $route, Request $request, Entreprise $entreprise): array
    {
        $id = $this->idRoute($request);
        return match (true) {
            in_array($route, ['offres.update', 'offres.destroy', 'offres.cloturer', 'entreprise.a_la_une.mettre', 'petits_boulots.update', 'petits_boulots.destroy'], true)
                => ($o = Offre::where('entreprise_id', $entreprise->id)->find($id)) ? ['objet' => $o->titre] : [],
            str_starts_with($route, 'candidatures.') || in_array($route, ['petits_boulots.retenir', 'petits_boulots.refuser', 'petits_boulots.terminer', 'petits_boulots.annuler'], true)
                => ($c = $this->candidature($id, $entreprise)) ? ['objet' => $this->objetCandidature($c), 'statut' => $c->status] : [],
            str_starts_with($route, 'stages.')
                => ($s = Stage::with(['candidature.user.profile', 'offre'])->find($id)) && $s->offre?->entreprise_id === $entreprise->id
                    ? ['objet' => $this->objetCandidature($s->candidature, $s->offre)] : [],
            in_array($route, ['membres.renvoyer', 'membres.modifier', 'membres.retirer', 'membres.lecture_seule'], true)
                => ($m = Membre::where('entreprise_id', $entreprise->id)->find($id))
                    ? ['objet' => trim("{$m->prenom} {$m->nom}"), 'role' => Membres::libelleRole($m), 'statut' => $m->statut] : [],
            in_array($route, ['roles.modifier', 'roles.supprimer'], true)
                => ($r = RoleEntreprise::where('entreprise_id', $entreprise->id)->find($id)) ? ['objet' => $r->nom, 'permissions' => $r->permissions] : [],
            in_array($route, ['entreprise.demandes.paiement', 'entreprise.demandes.annuler'], true)
                => ($d = DemandePaiement::where('entreprise_id', $entreprise->id)->find($id)) ? ['objet' => $d->libelle() . " (réf. {$d->reference})"] : [],
            default => [],
        };
    }

    private function noter(string $route, Request $request, Entreprise $entreprise, array $avant, User $user): void
    {
        $id = $this->idRoute($request);
        $objet = $avant['objet'] ?? null;
        $details = [];
        $action = match ($route) {
            'offres.store' => 'offre_publiee',
            'offres.update' => 'offre_modifiee',
            'offres.destroy' => 'offre_supprimee',
            'offres.cloturer' => 'offre_cloturee',
            'entreprise.a_la_une.mettre' => 'offre_a_la_une',
            'petits_boulots.store' => 'petit_boulot_publie',
            'petits_boulots.update' => 'petit_boulot_modifie',
            'petits_boulots.destroy' => 'petit_boulot_supprime',
            'candidatures.accepter' => 'candidature_acceptee',
            'candidatures.refuser' => 'candidature_refusee',
            'candidatures.annuler_acceptation' => 'acceptation_annulee',
            'candidatures.statut' => null,
            'petits_boulots.retenir' => 'petit_boulot_retenu',
            'petits_boulots.refuser' => 'petit_boulot_refuse',
            'petits_boulots.terminer' => 'mission_terminee',
            'petits_boulots.annuler' => 'mission_annulee',
            'stages.convention' => 'convention_stage',
            'stages.valider' => 'convention_validee',
            'stages.evaluation' => 'stage_evalue',
            'stages.annuler' => 'stage_annule',
            'entreprise.parametre.update' => 'profil_modifie',
            'pro.dossier.update' => 'dossier_modifie',
            'pro.dossier.soumettre' => 'dossier_soumis',
            'entreprise.demandes.store' => 'demande_pass',
            'entreprise.demandes.paiement' => 'paiement_declare',
            'entreprise.demandes.annuler' => 'demande_annulee',
            'membres.inviter' => 'membre_invite',
            'membres.renvoyer' => 'invitation_renvoyee',
            'membres.modifier' => 'role_membre_change',
            'membres.retirer' => ($avant['statut'] ?? null) === Membre::INVITE ? 'invitation_annulee' : 'membre_retire',
            'membres.lecture_seule' => $request->boolean('lecture_seule') ? 'membre_lecture_seule' : 'membre_droits_rendus',
            'roles.creer' => 'role_cree',
            'roles.modifier' => 'role_modifie',
            'roles.supprimer' => 'role_supprime',
        };

        // Objet et détails selon l'action
        if (in_array($route, ['offres.store', 'petits_boulots.store'], true)) {
            $objet = (string) $request->input('titre');
        } elseif (in_array($route, ['offres.update', 'petits_boulots.update'], true)) {
            $nouveau = Offre::find($id)?->titre;
            if ($nouveau && $objet && $nouveau !== $objet) {
                $details['ancien_titre'] = $objet;
            }
            $objet = $nouveau ?? $objet;
        } elseif (str_starts_with($route, 'candidatures.') || str_starts_with($route, 'petits_boulots.') && isset($avant['statut'])) {
            $c = Candidature::find($id);
            if ($c) {
                if ($route === 'candidatures.statut') {
                    $action = match ($c->status) {
                        Candidature::STATUS_ENTRETIEN => ($avant['statut'] ?? null) === Candidature::STATUS_ENTRETIEN ? 'entretien_modifie' : 'entretien_programme',
                        Candidature::STATUS_ACCEPTEE => 'candidature_acceptee',
                        Candidature::STATUS_REFUSEE => 'candidature_refusee',
                        default => 'candidature_statut',
                    };
                    if ($c->status === Candidature::STATUS_ENTRETIEN && $c->date_entretien) {
                        $details['date_entretien'] = $c->date_entretien->format('Y-m-d H:i');
                    }
                }
                if (isset($avant['statut']) && $avant['statut'] !== $c->status) {
                    $details['avant'] = self::STATUTS[$avant['statut']] ?? $avant['statut'];
                    $details['apres'] = self::STATUTS[$c->status] ?? $c->status;
                }
            }
        } elseif (in_array($route, ['entreprise.parametre.update', 'pro.dossier.update', 'pro.dossier.soumettre'], true)) {
            $objet = $entreprise->fresh()?->nom_entreprise;
        } elseif ($route === 'entreprise.demandes.store') {
            $demande = DemandePaiement::where('entreprise_id', $entreprise->id)->latest('id')->first();
            $objet = $demande ? $demande->libelle() . " (réf. {$demande->reference})" : null;
        } elseif ($route === 'membres.inviter') {
            $objet = trim($request->input('prenom') . ' ' . $request->input('nom')) . ' (' . mb_strtolower(trim((string) $request->input('email'))) . ')';
            $details['role'] = Membres::role($entreprise, (string) $request->input('role'))['libelle'] ?? null;
        } elseif ($route === 'membres.modifier') {
            $m = Membre::find($id);
            $details = ['avant' => $avant['role'] ?? null, 'apres' => $m ? Membres::libelleRole($m) : null];
        } elseif ($route === 'roles.creer') {
            $objet = trim(preg_replace('/\s+/', ' ', (string) $request->input('nom')));
            $details['permissions'] = $this->libellesPermissions(Membres::normaliserPermissions((array) $request->input('permissions', [])));
        } elseif ($route === 'roles.modifier') {
            $r = RoleEntreprise::find($id);
            if ($r && $objet !== $r->nom) {
                $details['ancien_nom'] = $objet;
            }
            $objet = $r?->nom ?? $objet;
            $details['avant'] = $this->libellesPermissions($avant['permissions'] ?? []);
            $details['apres'] = $this->libellesPermissions($r?->permissions ?? []);
        } elseif ($route === 'roles.supprimer') {
            $details['permissions'] = $this->libellesPermissions($avant['permissions'] ?? []);
        }

        Historique::noter($entreprise, $action, $objet, $details, $user);
    }

    private function candidature(int $id, Entreprise $entreprise): ?Candidature
    {
        $c = Candidature::with(['user.profile', 'offre'])->find($id);
        return $c && $c->offre?->entreprise_id === $entreprise->id ? $c : null;
    }

    private function objetCandidature(?Candidature $c, ?Offre $offre = null): string
    {
        $nom = $c?->nomPourEntreprise() ?? 'Candidat';
        $titre = ($offre ?? $c?->offre)?->titre;
        return $titre ? "{$nom} — {$titre}" : $nom;
    }

    private function libellesPermissions(array $permissions): array
    {
        return array_values(array_map(fn ($p) => Membres::PERMISSIONS[$p] ?? $p, $permissions));
    }
}
