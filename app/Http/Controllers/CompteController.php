<?php

namespace App\Http\Controllers;

use App\Models\Candidature;
use App\Services\SuppressionCompte;
use App\Support\Conditions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/**
 * Droits de l'utilisateur sur ses données :
 *  - accepter la version en vigueur des conditions d'utilisation ;
 *  - télécharger toutes ses données (fichier JSON) ;
 *  - supprimer son compte (mot de passe demandé).
 */
class CompteController extends Controller
{
    /** Acceptation de la version en vigueur des conditions. */
    public function accepterConditions(Request $request)
    {
        $request->validate(['cgu' => Conditions::REGLE], ['cgu.accepted' => Conditions::MESSAGE]);
        $request->user()->forceFill(Conditions::acceptation())->save();

        return response()->json(['message' => 'Merci, les conditions sont acceptées.', 'cgu_version' => Conditions::VERSION]);
    }

    /** Toutes les données du compte, dans un fichier JSON lisible. */
    public function exporter(Request $request)
    {
        $user = $request->user()->load(['profile', 'entreprise.offres', 'entreprise.documents', 'entreprise.historique']);

        $donnees = [
            'export' => ['plateforme' => config('app.name'), 'genere_le' => now()->toIso8601String()],
            'compte' => [
                'email' => $user->email,
                'role' => $user->role,
                'inscrit_le' => $user->created_at?->toIso8601String(),
                'email_verifie_le' => $user->email_verified_at?->toIso8601String(),
                'conditions_acceptees' => ['version' => $user->cgu_version, 'le' => $user->cgu_acceptees_le?->toIso8601String()],
            ],
        ];

        if ($user->profile) {
            $donnees['profil'] = collect($user->profile->toArray())
                ->except(['id', 'user_id', 'cv', 'lettre'])->all();
            // La photo elle-même (image JPEG en texte), pas son emplacement interne
            if ($photo = $user->profile->photoEnDataUri()) $donnees['profil']['photo'] = $photo;
        }

        // Lot A3.1 : vérification d'identité (sans le fichier, qui reste privé)
        if ($v = \App\Models\VerificationIdentite::where('user_id', $user->id)->first()) {
            $donnees['verification_identite'] = [
                'type_piece' => \App\Models\VerificationIdentite::TYPES[$v->type_piece] ?? $v->type_piece,
                'statut' => $v->statut, 'motif' => $v->motif,
                'envoyee_le' => $v->soumis_le?->toIso8601String(), 'decidee_le' => $v->decide_le?->toIso8601String(),
                'fichiers_conserves' => $v->a_recto || $v->a_verso,
            ];
        }

        // Lot A3.2 : petits boulots publiés
        $petits = $user->petitsBoulots()->latest()->get();
        if ($petits->isNotEmpty()) {
            $donnees['petits_boulots'] = $petits->map(fn ($o) => [
                'titre' => $o->titre, 'categorie' => \App\Models\Offre::CATEGORIES[$o->categorie] ?? $o->categorie,
                'debut' => $o->debut_le?->toIso8601String(), 'fin' => $o->fin_le?->toIso8601String(),
                'montant' => $o->salaire, 'devise' => $o->devise, 'periode' => $o->salaire_periode,
                'publie_le' => $o->created_at?->toIso8601String(),
            ])->values();
        }
        if ($user->bloque_le) {
            $donnees['blocage'] = ['bloque_le' => $user->bloque_le->toIso8601String(), 'motif' => $user->motif_blocage];
        }

        if ($user->role === 'etudiant') {
            $donnees['candidatures'] = Candidature::with('offre:id,titre,entreprise_id', 'offre.entreprise:id,nom_entreprise')
                ->where('user_id', $user->id)->latest()->get()
                ->map(fn ($c) => [
                    'offre' => $c->offre?->titre,
                    'entreprise' => $c->offre?->entreprise?->nom_entreprise,
                    'statut' => $c->status,
                    'envoyee_le' => $c->created_at?->toIso8601String(),
                    'lettre_motivation' => $c->lettre_motivation,
                    'message_entreprise' => $c->message_entreprise,
                    'cv_joint' => (bool) $c->cv,
                ])->all();
            // Candidatures faites sur le site de l'organisme (déclarées par la personne)
            $donnees['candidatures_sur_site_organisme'] = \App\Models\CandidatureExterne::with('offre:id,titre,organisme')
                ->where('user_id', $user->id)->latest()->get()
                ->map(fn ($c) => ['offre' => $c->offre?->titre, 'organisme' => $c->offre?->organisme, 'declaree_le' => $c->created_at?->toIso8601String()])->all();
            // Points 5 et 5 bis : dossiers (stage, embauche, mission)
            $donnees['stages'] = \App\Models\Stage::with('offre:id,titre', 'entreprise:id,nom_entreprise', 'suivis')
                ->where('etudiant_id', $user->id)->latest()->get()
                ->map(fn ($s) => [
                    'offre' => $s->offre?->titre,
                    'entreprise' => $s->entreprise?->nom_entreprise,
                    ...collect($s->toArray())->only(['nature', 'type_contrat', 'statut', 'date_debut', 'date_fin', 'date_fin_effective', 'lieu', 'horaires', 'gratification', 'devise',
                        'missions', 'tuteur_nom', 'tuteur_fonction', 'valide_etudiant_le', 'evaluation', 'evalue_le', 'motif_annulation'])->all(),
                    'attestation_code' => \App\Models\Stage::formaterCode($s->attestation_code),
                    'points_etape' => $s->suivis->map(fn ($x) => $x->only(['titre', 'contenu', 'commentaire', 'created_at']))->all(),
                ])->all();
            // Point 15 : avis déposés sur les entreprises
            $donnees['avis_entreprises'] = \App\Models\AvisEntreprise::with('entreprise:id,nom_entreprise')
                ->where('etudiant_id', $user->id)->latest()->get()
                ->map(fn ($a) => ['entreprise' => $a->entreprise?->nom_entreprise]
                    + $a->only(['note', 'criteres', 'commentaire', 'statut', 'motif_refus', 'reponse', 'created_at', 'modere_le']))->all();
        }

        if ($user->entreprise) {
            $e = $user->entreprise;
            $donnees['entreprise'] = collect($e->toArray())
                ->except(['id', 'user_id', 'offres', 'documents', 'historique', 'decide_par'])->all();
            $donnees['offres'] = $e->offres->map(fn ($o) => collect($o->toArray())->except(['entreprise_id'])->all())->all();
            $donnees['pieces_kyc'] = $e->documents->map(fn ($d) => [
                'type' => $d->type, 'fichier' => $d->nom_original, 'statut' => $d->statut,
                'commentaire' => $d->commentaire, 'deposee_le' => $d->created_at?->toIso8601String(),
            ])->all();
            $donnees['historique_kyc'] = $e->historique->map(fn ($h) => [
                'action' => $h->action, 'details' => $h->details, 'le' => $h->created_at?->toIso8601String(),
            ])->all();
        }

        return response()->json($donnees, 200, [
            'Content-Disposition' => 'attachment; filename="mes-donnees-' . now()->format('Y-m-d') . '.json"',
            'Cache-Control' => 'no-store',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Suppression définitive du compte par son titulaire. */
    public function supprimer(Request $request)
    {
        $user = $request->user();
        if ($user->role === 'admin') {
            return response()->json(['message' => "Un compte administrateur ne peut pas être supprimé depuis cet écran."], 422);
        }
        // Compte créé avec Google, sans mot de passe choisi : on confirme en recopiant son email
        if (!$user->mot_de_passe_choisi) {
            $request->validate(['confirmation' => 'required|string'], ['confirmation.required' => 'Recopiez votre adresse email pour confirmer.']);
            if (mb_strtolower(trim($request->input('confirmation'))) !== mb_strtolower($user->email)) {
                return response()->json(['message' => "L'adresse recopiée ne correspond pas.", 'errors' => ['confirmation' => ["L'adresse recopiée ne correspond pas."]]], 422);
            }
        } else {
            $request->validate(['password' => 'required|string'], ['password.required' => 'Saisissez votre mot de passe pour confirmer.']);
        }
        if ($user->mot_de_passe_choisi && !Hash::check($request->input('password'), $user->password)) {
            return response()->json(['message' => 'Mot de passe incorrect.', 'errors' => ['password' => ['Mot de passe incorrect.']]], 422);
        }

        Auth::logout();
        SuppressionCompte::supprimer($user);

        return response()->json(['message' => 'Votre compte et vos données ont été supprimés.']);
    }
}
