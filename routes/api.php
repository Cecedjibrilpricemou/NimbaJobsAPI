<?php

/*
|--------------------------------------------------------------------------
| Routes de l'API — Gestion de stage
|--------------------------------------------------------------------------
| Organisation (lot 1 — sécurité) :
|   1. Routes PUBLIQUES        : inscription, connexion, offres visibles sur
|                                l'accueil, formulaire de contact.
|   2. Routes AUTHENTIFIÉES    : tout utilisateur connecté (JWT, guard "api").
|   3. Routes ÉTUDIANT         : middleware "etudiant".
|   4. Routes ENTREPRISE       : middleware "adminentreprise" (entreprise
|                                validée par l'admin, ou admin).
|   5. Routes ADMIN            : middleware "admin".
|
| IMPORTANT : les URLs sont volontairement IDENTIQUES à l'ancienne version
| pour ne pas casser le front Angular. Seule la protection change.
|
| Après toute modification de ce fichier, lancer :
|   php artisan route:clear   (ne jamais laisser un vieux cache de routes)
*/

use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CandidatureController;
use App\Http\Controllers\OffreController;
use App\Http\Controllers\ParametreController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\MotDePasseOublieController;
use App\Http\Controllers\DossierEntrepriseController;
use App\Http\Controllers\KycAdminController;
use App\Http\Controllers\showcnadidature;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

/* ======================================================================
 | 1. ROUTES PUBLIQUES (aucun token requis)
 * ====================================================================== */

// Inscription : 10 / minute / IP (limiteur "inscription", voir AppServiceProvider)
Route::middleware('throttle:inscription')->group(function () {
    Route::post('register/etudiant', [AuthController::class, 'registerEtudiant'])->name('auth.register.etudiant');
    Route::post('register/entreprise', [AuthController::class, 'registerEntreprise'])->name('auth.register.entreprise');
});

// Lien personnel « compléter mon dossier » (entreprise pas encore validée, donc sans connexion)
Route::middleware(['throttle:dossier-lien', 'dossier.jeton'])->prefix('public/dossier/{jeton}')->where(['jeton' => '[A-Za-z0-9]{40,64}'])->group(function () {
    Route::get('/', [DossierEntrepriseController::class, 'show'])->name('public.dossier.show');
    Route::put('/', [DossierEntrepriseController::class, 'update'])->name('public.dossier.update');
    Route::post('soumettre', [DossierEntrepriseController::class, 'soumettre'])->name('public.dossier.soumettre');
    Route::get('documents/{type}', [DossierEntrepriseController::class, 'telecharger'])->whereAlpha('type')->name('public.dossier.document');
    Route::post('documents/{type}', [DossierEntrepriseController::class, 'deposer'])->whereAlpha('type')->name('public.dossier.deposer');
    Route::delete('documents/{type}', [DossierEntrepriseController::class, 'supprimer'])->whereAlpha('type')->name('public.dossier.supprimer');
});

// Lot 8.2 : dépôt de documents par le client d'une entreprise (lien reçu, sans compte)
Route::prefix('public/depot/{jeton}')->where(['jeton' => '[A-Za-z0-9]{48}'])->group(function () {
    Route::get('/', [\App\Http\Controllers\DepotClientController::class, 'show'])->middleware('throttle:30,1,depot')->name('public.depot.show');
    Route::post('/', [\App\Http\Controllers\DepotClientController::class, 'deposer'])->middleware('throttle:20,10,depot-envoi')->name('public.depot.deposer');
});

// Lot 4.1 : invitation d'un membre d'entreprise (lien reçu par email, sans connexion)
// Compteurs à part (préfixe) : sinon ils s'ajoutent à ceux des autres routes publiques de la même adresse IP
// Lot C3 : le client d'un cabinet voit la liste courte et donne son avis (lien sans compte)
Route::prefix('public/mandat-client/{jeton}')->where(['jeton' => '[A-Za-z0-9]{48}'])->group(function () {
    Route::get('/', [\App\Http\Controllers\AvisClientController::class, 'show'])->middleware('throttle:60,1,mandat-client')->name('public.mandat_client.show');
    Route::put('presentations/{id}', [\App\Http\Controllers\AvisClientController::class, 'avis'])->whereNumber('id')
        ->middleware('throttle:60,10,mandat-client-avis')->name('public.mandat_client.avis');
});
Route::middleware('throttle:30,1,invitation')->prefix('public/invitations/{jeton}')->where(['jeton' => '[A-Za-z0-9]{48}'])->group(function () {
    Route::get('/', [\App\Http\Controllers\MembreController::class, 'invitation'])->name('public.invitation.show');
    Route::post('/', [\App\Http\Controllers\MembreController::class, 'accepter'])->middleware('throttle:10,1,invitation-accepter')->name('public.invitation.accepter');
});

// Lot 6.3 : événements du serveur de visio LiveKit (signés avec le secret, pas de connexion)
Route::post('livekit/webhook', [\App\Http\Controllers\VisioController::class, 'webhook'])
    ->middleware('throttle:600,1,livekit')->name('livekit.webhook');

// Connexion : 5 essais / minute par email+IP (limiteur "login", voir AppServiceProvider)
Route::post('login', [AuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('auth.login');

// Mot de passe oublié : email -> code à 6 chiffres -> nouveau mot de passe
Route::middleware('throttle:mot-de-passe')->prefix('mot-de-passe')->group(function () {
    Route::post('oublie', [MotDePasseOublieController::class, 'demander'])->name('mdp.oublie');
    Route::post('verifier', [MotDePasseOublieController::class, 'verifier'])->name('mdp.verifier');
    Route::post('renvoyer', [MotDePasseOublieController::class, 'renvoyer'])->name('mdp.renvoyer');
    Route::post('reinitialiser', [MotDePasseOublieController::class, 'reinitialiser'])->name('mdp.reinitialiser');
});

// Double authentification : saisie et renvoi du code reçu par email
Route::middleware('throttle:otp')->group(function () {
    Route::post('login/otp/verifier', [AuthController::class, 'verifierOtp'])->name('auth.otp.verifier');
    Route::post('login/otp/renvoyer', [AuthController::class, 'renvoyerOtp'])->name('auth.otp.renvoyer');
    // Admins, application d'authentification exigée : QR code de la première connexion
    Route::post('login/application/configurer', [AuthController::class, 'configurerApplication'])->name('auth.application.configurer');
});

// Connexion et inscription avec Google (candidats et entreprises, jamais le back-office)
Route::middleware('throttle:otp')->group(function () {
    Route::get('auth/google/redirection', [AuthController::class, 'redirectionGoogle'])->name('auth.google.redirection');
    Route::get('auth/google/retour', [AuthController::class, 'retourGoogle'])->name('auth.google.retour');
    Route::post('auth/google/connexion', [AuthController::class, 'connexionGoogle'])->name('auth.google.connexion');
    Route::get('auth/google/inscription/{code}', [AuthController::class, 'inscriptionGoogle'])->name('auth.google.inscription');
});

// Offres affichées sur la page d'accueil (consultation libre)
// Alertes d'offres : désinscription par le lien de l'email (signé, sans connexion)
Route::post('alertes/desinscription/{user}', [\App\Http\Controllers\RecommandationController::class, 'desinscrire'])
    ->whereNumber('user')->middleware(['signed:relative', 'throttle:10,1'])->name('alertes.desinscription');
// Surveillance : base et file des emails (pour Uptime Kuma)
Route::get('sitemap.xml', \App\Http\Controllers\SitemapController::class)->middleware('throttle:30,1')->name('sitemap');
Route::get('sante', \App\Http\Controllers\SanteController::class)->middleware('throttle:30,1')->name('sante');
Route::get('offre', [OffreController::class, 'index'])->name('offres.index');
Route::get('offresafficher', [OffreController::class, 'toutesLesOffresPaginees'])->name('offres.paginees');
// Priorité 2 : pages publiques partageables (offre, entreprise)
Route::get('public/offres/{id}', [OffreController::class, 'publique'])->whereNumber('id')->name('public.offres.show');
// Lot 11.1 : le navigateur signale l'ouverture de l'offre (compteur de vues par jour)
Route::post('public/offres/{id}/clic-externe', [\App\Http\Controllers\OffresExternesController::class, 'clic'])->whereNumber('id')->middleware('throttle:120,1,clics-externes')->name('public.offres.clic_externe');
Route::post('public/offres/{id}/vue', [\App\Http\Controllers\StatistiquesOffreController::class, 'vue'])->whereNumber('id')->middleware('throttle:120,1,vues-offres')->name('public.offres.vue');
// Lot 11.2 : suivi d'un parrainage Plus (chiffres seulement, lien secret remis à l'organisation)
Route::get('public/parrainages/{jeton}', [\App\Http\Controllers\PlusController::class, 'suivi'])->where('jeton', '[A-Za-z0-9]{40}')->middleware('throttle:30,1,parrainage-suivi')->name('public.parrainage');
// Lot 12 : rapport d'impact public et espace des établissements (lien secret, chiffres seulement)
Route::get('public/impact', [\App\Http\Controllers\EtablissementController::class, 'impact'])->middleware('throttle:60,1,impact-public')->name('public.impact');
Route::get('public/etablissements/{jeton}', [\App\Http\Controllers\EtablissementController::class, 'espace'])->where('jeton', '[A-Za-z0-9]{40}')->middleware('throttle:30,1,etablissement-espace')->name('public.etablissement');
Route::get('public/entreprises/{id}', [OffreController::class, 'entreprisePublique'])->whereNumber('id')->name('public.entreprises.show');
// Point 5 : vérification publique d'une attestation de stage (code imprimé sur le PDF)
Route::get('public/attestations/{code}', [\App\Http\Controllers\StageController::class, 'verifier'])
    ->where('code', '[A-Za-z0-9-]{12,16}')->middleware('throttle:30,1')->name('public.attestations');
// Lot 7.2 : passeport de compétences public (jamais indexé)
Route::get('public/passeport/{code}', [\App\Http\Controllers\PasseportController::class, 'publique'])
    ->where('code', '[A-Za-z0-9]{10}')->middleware('throttle:60,1,passeport')->name('public.passeport');
// Lot « Nos formules » : tarifs et avantages pour le site public (sans numéros de paiement)
Route::get('public/tarifs', \App\Http\Controllers\TarifsController::class)->middleware('throttle:60,1,tarifs')->name('public.tarifs');
// Inscription candidat : suggestions d'universités déjà saisies (saisie libre, toute l'Afrique)
Route::get('public/etablissements', [ProfileController::class, 'suggestionsEtablissements'])->middleware('throttle:60,1')->name('public.etablissements');

// Formulaire de contact : 5 / minute / IP (limiteur "contact", voir AppServiceProvider)
Route::post('envoyer-message', [MessageController::class, 'store'])
    ->middleware('throttle:contact')
    ->name('messages.store');
// Conversation du visiteur par le lien reçu par email (30 jours, sans compte)
Route::get('public/messages/{jeton}', [MessageController::class, 'conversation'])->where('jeton', '[A-Za-z0-9]{40}')
    ->middleware('throttle:30,1,contact-conversation')->name('public.messages.show');
Route::post('public/messages/{jeton}', [MessageController::class, 'repondreVisiteur'])->where('jeton', '[A-Za-z0-9]{40}')
    ->middleware('throttle:10,10,contact-reponse')->name('public.messages.repondre');

// Paramètres du site (nom, contact, textes de l'accueil, FAQ, logo) — lecture publique
Route::get('parametres', [ParametreController::class, 'index'])->name('parametres.index');
Route::get('parametres/logo', [ParametreController::class, 'logo'])->name('parametres.logo');
Route::get('parametres/photos/{emplacement}', [ParametreController::class, 'photo'])
    ->whereIn('emplacement', ParametreController::EMPLACEMENTS_PHOTOS)->name('parametres.photo');

// Statistiques globales (simples compteurs, aucune donnée personnelle)
Route::get('nombre-etudiants', [UserController::class, 'nombreEtudiants'])->name('stats.etudiants');
Route::get('nombre-entreprises', [UserController::class, 'nombreEntreprises'])->name('stats.entreprises');


/* ======================================================================
 | 2. ROUTES AUTHENTIFIÉES (tout utilisateur connecté)
 * ====================================================================== */
// compte.actif : une entreprise bloquée perd l'accès même avec une session ouverte (lot A2)
Route::middleware(['auth:api', 'compte.actif', 'droits.membre', 'historique'])->group(function () {

    // Session JWT
    Route::post('logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::post('refresh', [AuthController::class, 'refresh'])->name('auth.refresh');
    Route::get('me', [AuthController::class, 'me'])->name('auth.me');

    // Changement de son propre mot de passe
    // Données personnelles : conditions, export, suppression du compte
    Route::post('compte/conditions', [\App\Http\Controllers\CompteController::class, 'accepterConditions'])->name('compte.conditions');
    Route::get('compte/export', [\App\Http\Controllers\CompteController::class, 'exporter'])->middleware('throttle:compte')->name('compte.export');
    Route::delete('compte', [\App\Http\Controllers\CompteController::class, 'supprimer'])->middleware('throttle:compte')->name('compte.supprimer');
    Route::delete('compte/google', [AuthController::class, 'detacherGoogle'])->middleware('throttle:compte')->name('compte.google.detacher');
    Route::post('utilisateur/changer-mot-de-passe', [UserController::class, 'changerMotDePasse'])->name('user.password');

    // Point 5 : dossiers de stage (stagiaire et entreprise ; le contrôleur vérifie à qui appartient le dossier)
    Route::controller(\App\Http\Controllers\StageController::class)->prefix('stages')->group(function () {
        Route::get('/', 'index')->name('stages.index');
        Route::get('{stage}', 'show')->whereNumber('stage')->name('stages.show');
        Route::put('{stage}/convention', 'convention')->whereNumber('stage')->name('stages.convention');
        Route::post('{stage}/convention/valider', 'valider')->whereNumber('stage')->name('stages.valider');
        Route::get('{stage}/convention/pdf', 'conventionPdf')->whereNumber('stage')->middleware('throttle:cv-pdf')->name('stages.convention.pdf');
        Route::post('{stage}/suivis', 'ajouterSuivi')->whereNumber('stage')->middleware('throttle:30,1')->name('stages.suivis');
        Route::put('{stage}/suivis/{suivi}/commentaire', 'commenter')->whereNumber(['stage', 'suivi'])->name('stages.commentaire');
        Route::post('{stage}/evaluation', 'evaluer')->whereNumber('stage')->name('stages.evaluation');
        Route::get('{stage}/attestation/pdf', 'attestation')->whereNumber('stage')->middleware('throttle:cv-pdf')->name('stages.attestation.pdf');
        Route::post('{stage}/annuler', 'annuler')->whereNumber('stage')->name('stages.annuler');
    });
    // Point 15 : avis sur l'entreprise (le contrôleur vérifie le dossier et le rôle)
    Route::post('stages/{stage}/avis', [\App\Http\Controllers\AvisController::class, 'deposer'])->whereNumber('stage')->middleware('throttle:avis')->name('avis.deposer');
    Route::put('avis/{avis}/reponse', [\App\Http\Controllers\AvisController::class, 'repondre'])->whereNumber('avis')->middleware('throttle:avis')->name('avis.repondre');

    // Liste des candidatures : le contrôleur filtre selon le rôle
    // (étudiant = les siennes, entreprise = celles de ses offres, admin = toutes)
    Route::get('candidature', [CandidatureController::class, 'index'])->name('candidatures.index');

    // Modification / suppression : le contrôleur vérifie que l'utilisateur
    // est bien propriétaire (étudiant), concerné (entreprise) ou admin.
    Route::put('candidature/{id}', [CandidatureController::class, 'update'])->whereNumber('id')->name('candidatures.update');
    Route::delete('candidature/{id}', [CandidatureController::class, 'destroy'])->whereNumber('id')->name('candidatures.destroy');

    // Détail d'une candidature : accessible à l'admin, à l'étudiant auteur
    // et à l'entreprise propriétaire de l'offre (vérifié dans le contrôleur)
    Route::get('show-candidature/{id}', [showcnadidature::class, 'show'])->whereNumber('id')->name('candidatures.show');

    // Téléchargement du CV (PDF) : étudiant auteur, entreprise de l'offre, admin
    Route::get('candidature/{id}/cv', [CandidatureController::class, 'telechargerCv'])->whereNumber('id')->name('candidatures.cv');
    Route::get('candidature/{id}/lettre', [CandidatureController::class, 'telechargerLettre'])->whereNumber('id')->name('candidatures.lettre');
    // Lot 6.2 : invitation calendrier de l'entretien (candidat, entreprise de l'offre, admin)
    Route::get('candidature/{id}/entretien.ics', [CandidatureController::class, 'entretienIcs'])->whereNumber('id')->name('candidatures.entretien_ics');
    // Lot 6.3 : visio sur NimbaJobs (personne candidate et membres avec le droit « candidatures »)
    Route::get('candidature/{id}/visio', [\App\Http\Controllers\VisioController::class, 'show'])->whereNumber('id')->name('candidatures.visio');
    Route::post('candidature/{id}/visio/jeton', [\App\Http\Controllers\VisioController::class, 'jeton'])->whereNumber('id')
        ->middleware('throttle:30,1,visio-jeton')->name('candidatures.visio_jeton');

    // Lot Confiance : signaler une offre (une fois par personne)
    Route::post('offres/{id}/signaler', [\App\Http\Controllers\SignalementController::class, 'signaler'])
        ->whereNumber('id')->middleware('throttle:signalement')->name('offres.signaler');

    // Lot A3.2 : petits boulots (candidat à l'identité vérifiée, ou entreprise validée ;
    // le rôle est contrôlé dans le contrôleur)
    Route::controller(\App\Http\Controllers\PetitBoulotController::class)->prefix('petits-boulots')->group(function () {
        Route::get('mes', 'mes')->name('petits_boulots.mes');
        Route::post('/', 'store')->middleware('throttle:30,60')->name('petits_boulots.store');
        Route::put('{id}', 'update')->whereNumber('id')->middleware('throttle:60,60')->name('petits_boulots.update');
        Route::delete('{id}', 'destroy')->whereNumber('id')->name('petits_boulots.destroy');
    });

    // Lot A3.3 : réponses à un petit boulot (la personne ou l'entreprise qui l'a publié)
    Route::controller(\App\Http\Controllers\ReponsePetitBoulotController::class)->prefix('petits-boulots')->group(function () {
        Route::get('{id}/reponses', 'reponses')->whereNumber('id')->name('petits_boulots.reponses');
        Route::middleware('throttle:120,60')->group(function () {
            Route::put('reponses/{id}/retenir', 'retenir')->whereNumber('id')->name('petits_boulots.retenir');
            Route::put('reponses/{id}/refuser', 'refuser')->whereNumber('id')->name('petits_boulots.refuser');
            Route::put('reponses/{id}/terminer', 'terminer')->whereNumber('id')->name('petits_boulots.terminer');
            Route::put('reponses/{id}/annuler', 'annuler')->whereNumber('id')->name('petits_boulots.annuler');
        });
    });


    /* ------------------------------------------------------------------
     | 3. ROUTES ÉTUDIANT
     * ------------------------------------------------------------------ */
    Route::middleware('etudiant')->group(function () {
        // Offres recommandées selon le profil (même calcul que les alertes email)
        Route::get('recommandations', [\App\Http\Controllers\RecommandationController::class, 'index'])->name('recommandations');
        // Lot 11.1 : figurer ou non dans la CVthèque, voir qui a contacté
        Route::get('cvtheque', [\App\Http\Controllers\CvthequeController::class, 'moi'])->name('etudiant.cvtheque');
        Route::put('cvtheque', [\App\Http\Controllers\CvthequeController::class, 'reglage'])->middleware('throttle:30,60,cvtheque-reglage')->name('etudiant.cvtheque.modifier');
        // Offres sur le site de l'organisme : « J'ai postulé », suivi dans Mes candidatures
        Route::get('candidatures-externes', [\App\Http\Controllers\OffresExternesController::class, 'mesCandidatures'])->name('etudiant.candidatures_externes');
        Route::post('offres/{id}/postule-ailleurs', [\App\Http\Controllers\OffresExternesController::class, 'declarer'])->whereNumber('id')
            ->middleware('throttle:60,60,postule-ailleurs')->name('etudiant.postule_ailleurs');
        Route::delete('offres/{id}/postule-ailleurs', [\App\Http\Controllers\OffresExternesController::class, 'retirer'])->whereNumber('id')
            ->middleware('throttle:60,60,postule-ailleurs')->name('etudiant.postule_ailleurs.retirer');
        // Lot 11.2 : formule Plus
        Route::get('plus', [\App\Http\Controllers\PlusController::class, 'show'])->name('etudiant.plus');
        Route::post('plus/code', [\App\Http\Controllers\PlusController::class, 'code'])->middleware('throttle:10,60,plus-code')->name('etudiant.plus.code');
        Route::post('plus/demande', [\App\Http\Controllers\PlusController::class, 'demande'])->middleware('throttle:10,60,plus-demande')->name('etudiant.plus.demande');
        // Lot 12 : établissement du candidat
        Route::get('etablissement', [\App\Http\Controllers\EtablissementController::class, 'moi'])->name('etudiant.etablissement');
        Route::put('etablissement', [\App\Http\Controllers\EtablissementController::class, 'rattacher'])->middleware('throttle:10,60,etablissement-code')->name('etudiant.etablissement.rattacher');
        Route::delete('etablissement', [\App\Http\Controllers\EtablissementController::class, 'detacher'])->name('etudiant.etablissement.detacher');
        Route::post('postuler', [CandidatureController::class, 'postuler'])->name('etudiant.postuler');
        Route::get('mes-candidatures', [CandidatureController::class, 'show'])->name('etudiant.candidatures');
        // Lot C3 : accord pour être présenté·e au client d'un cabinet
        Route::get('presentations', [\App\Http\Controllers\PresentationController::class, 'mesPresentations'])->name('etudiant.presentations');
        Route::put('presentations/{id}', [\App\Http\Controllers\PresentationController::class, 'repondre'])->whereNumber('id')
            ->middleware('throttle:30,60,presentation-accord')->name('etudiant.presentations.repondre');
        // Lot 7.1 : expériences vérifiées (masquer ou afficher, jamais modifier)
        Route::get('experiences-verifiees', [\App\Http\Controllers\ExperienceVerifieeController::class, 'index'])->name('etudiant.experiences');
        Route::put('experiences-verifiees/{id}', [\App\Http\Controllers\ExperienceVerifieeController::class, 'masquer'])->whereNumber('id')->name('etudiant.experiences.masquer');
        // Lot 7.2 : passeport de compétences (page publique, QR, PDF A5)
        Route::get('passeport', [\App\Http\Controllers\PasseportController::class, 'show'])->name('etudiant.passeport');
        Route::put('passeport', [\App\Http\Controllers\PasseportController::class, 'update'])->middleware('throttle:60,60,passeport-reglages')->name('etudiant.passeport.modifier');
        Route::post('passeport/nouveau-lien', [\App\Http\Controllers\PasseportController::class, 'nouveauLien'])->middleware('throttle:10,60,passeport-lien')->name('etudiant.passeport.lien');
        Route::get('passeport/pdf', [\App\Http\Controllers\PasseportController::class, 'pdf'])->middleware('throttle:20,60,passeport-pdf')->name('etudiant.passeport.pdf');
        // Lot 6.2 : confirmer l'entretien ou proposer un autre créneau
        Route::put('candidature/{id}/entretien/reponse', [CandidatureController::class, 'repondreEntretien'])->whereNumber('id')
            ->middleware('throttle:20,60,entretien-reponse')->name('etudiant.entretien.reponse');
        // Lot A3.3 : répondre à un petit boulot (court message, CV facultatif), se désister si retenu
        Route::post('petits-boulots/{id}/postuler', [\App\Http\Controllers\ReponsePetitBoulotController::class, 'postuler'])
            ->whereNumber('id')->middleware('throttle:30,60')->name('petits_boulots.postuler');
        Route::put('petits-boulots/candidatures/{id}/desister', [\App\Http\Controllers\ReponsePetitBoulotController::class, 'desister'])
            ->whereNumber('id')->middleware('throttle:30,60')->name('petits_boulots.desister');

        // Profil étudiant (le profil appartient toujours à l'utilisateur connecté)
        Route::get('profile', [ProfileController::class, 'index'])->name('profile.show');
        Route::post('profile', [ProfileController::class, 'store'])->name('profile.store');
        Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::delete('profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

        // Priorité 2 : CV enregistré une fois, réutilisé à chaque candidature
        Route::get('profile/cv', [ProfileController::class, 'telechargerCv'])->name('profile.cv.show');
        Route::post('profile/cv', [ProfileController::class, 'envoyerCv'])->name('profile.cv.store');
        Route::delete('profile/cv', [ProfileController::class, 'supprimerCv'])->name('profile.cv.destroy');
        // Lettre de motivation type, réutilisable comme le CV
        Route::get('profile/lettre', [ProfileController::class, 'telechargerLettre'])->name('profile.lettre.show');
        Route::post('profile/lettre', [ProfileController::class, 'envoyerLettre'])->name('profile.lettre.store');
        Route::delete('profile/lettre', [ProfileController::class, 'supprimerLettre'])->name('profile.lettre.destroy');
        // Photo du profil (privée), mise sur le CV au choix d'un candidat « Professionnel »
        Route::get('profile/photo', [ProfileController::class, 'lirePhoto'])->name('profile.photo.show');
        Route::post('profile/photo', [ProfileController::class, 'envoyerPhoto'])->middleware('throttle:20,60')->name('profile.photo.store');
        Route::delete('profile/photo', [ProfileController::class, 'supprimerPhoto'])->name('profile.photo.destroy');

        // Point 4 : générateur de CV (aperçu et PDF à partir du profil)
        Route::get('cv', [\App\Http\Controllers\CvController::class, 'show'])->name('cv.show');
        Route::put('cv', [\App\Http\Controllers\CvController::class, 'update'])->name('cv.update');
        Route::post('cv/apercu', [\App\Http\Controllers\CvController::class, 'apercu'])->middleware('throttle:cv-apercu')->name('cv.apercu');
        Route::get('cv/pdf', [\App\Http\Controllers\CvController::class, 'pdf'])->middleware('throttle:cv-pdf')->name('cv.pdf');
        Route::post('cv/utiliser', [\App\Http\Controllers\CvController::class, 'utiliser'])->middleware('throttle:cv-pdf')->name('cv.utiliser');

        // Lot A3.1 : vérification d'identité avant le premier petit boulot
        Route::get('identite', [\App\Http\Controllers\IdentiteController::class, 'etat'])->name('identite.etat');
        Route::post('identite', [\App\Http\Controllers\IdentiteController::class, 'envoyer'])->middleware('throttle:identite')->name('identite.envoyer');
    });


    /* ------------------------------------------------------------------
     | 4. ROUTES ENTREPRISE (entreprise validée) — l'admin y a aussi accès
     * ------------------------------------------------------------------ */
    Route::middleware('adminentreprise')->group(function () {
        // Gestion des offres (le contrôleur vérifie la propriété de l'offre)
        Route::post('offre', [OffreController::class, 'store'])->name('offres.store');
        Route::get('offre/{id}', [OffreController::class, 'show'])->whereNumber('id')->name('offres.show');
        Route::put('offre/{id}', [OffreController::class, 'update'])->whereNumber('id')->name('offres.update');
        Route::delete('offre/{id}', [OffreController::class, 'destroy'])->whereNumber('id')->name('offres.destroy');
        // Lot 2.1 : clôturer les candidatures (définitif)
        Route::post('offre/{id}/cloturer', [OffreController::class, 'cloturer'])->whereNumber('id')->name('offres.cloturer');
        Route::get('afficher/offre/{id}', [OffreController::class, 'afficher'])->whereNumber('id')->name('offres.afficher');

        // Traitement des candidatures reçues
        Route::put('validercandidatures/{id}', [CandidatureController::class, 'accepterCandidature'])->whereNumber('id')->name('candidatures.accepter');
        Route::put('refusercandidatures/{id}', [CandidatureController::class, 'refuserCandidature'])->whereNumber('id')->name('candidatures.refuser');
        // Priorité 2 : suivi complet (vue, entretien, acceptée, refusée) avec message au candidat
        Route::put('candidature/{id}/statut', [CandidatureController::class, 'changerStatut'])->whereNumber('id')->name('candidatures.statut');
        // Lot A2 : revenir sur une acceptation (motif obligatoire, email au candidat, dossier clos)
        Route::post('candidature/{id}/annuler-acceptation', [CandidatureController::class, 'annulerAcceptation'])->whereNumber('id')->name('candidatures.annuler_acceptation');
        Route::get('offrescandidature/{id}', [OffreController::class, 'candidatoffre'])->whereNumber('id')->name('offres.candidatures');

        // Lot 6.1 : notes internes de l'équipe (jamais visibles par la personne candidate)
        Route::get('candidature/{id}/notes', [\App\Http\Controllers\NoteCandidatureController::class, 'index'])->whereNumber('id')->name('candidatures.notes');
        Route::post('candidature/{id}/notes', [\App\Http\Controllers\NoteCandidatureController::class, 'store'])->whereNumber('id')
            ->middleware('throttle:60,1,notes')->name('candidatures.notes.ajouter');
        Route::put('notes-candidature/{note}', [\App\Http\Controllers\NoteCandidatureController::class, 'update'])->whereNumber('note')->name('candidatures.notes.modifier');
        Route::delete('notes-candidature/{note}', [\App\Http\Controllers\NoteCandidatureController::class, 'destroy'])->whereNumber('note')->name('candidatures.notes.supprimer');
        // Lot 6.1 : modèles de messages (entretien, acceptation, refus)
        Route::get('entreprise/me/modeles-messages', [\App\Http\Controllers\ModeleMessageController::class, 'index'])->name('modeles.index');
        Route::post('entreprise/me/modeles-messages', [\App\Http\Controllers\ModeleMessageController::class, 'store'])
            ->middleware('throttle:30,1,modeles')->name('modeles.creer');
        Route::put('entreprise/me/modeles-messages/{id}', [\App\Http\Controllers\ModeleMessageController::class, 'update'])->whereNumber('id')->name('modeles.modifier');
        Route::delete('entreprise/me/modeles-messages/{id}', [\App\Http\Controllers\ModeleMessageController::class, 'destroy'])->whereNumber('id')->name('modeles.supprimer');
    });

    // KYC — "Mon dossier" : accessible AVANT la validation (informations, pièces, soumission)
    Route::middleware('entreprise:dossier')->prefix('pro/dossier')->group(function () {
        Route::get('/', [DossierEntrepriseController::class, 'show'])->name('pro.dossier.show');
        Route::put('/', [DossierEntrepriseController::class, 'update'])->name('pro.dossier.update');
        Route::post('soumettre', [DossierEntrepriseController::class, 'soumettre'])->name('pro.dossier.soumettre');
        Route::get('documents/{type}', [DossierEntrepriseController::class, 'telecharger'])->whereAlpha('type')->name('pro.dossier.document');
        Route::post('documents/{type}', [DossierEntrepriseController::class, 'deposer'])->whereAlpha('type')->middleware('throttle:30,1')->name('pro.dossier.deposer');
        Route::delete('documents/{type}', [DossierEntrepriseController::class, 'supprimer'])->whereAlpha('type')->name('pro.dossier.supprimer');
    });

    // Espace entreprise uniquement (données propres à l'entreprise connectée)
    Route::middleware('entreprise')->group(function () {
        Route::post('entreprise/parametre', [ProfileController::class, 'updateParametreEntreprise'])->name('entreprise.parametre.update');
        Route::get('entreprise/parame', [ProfileController::class, 'getparametre'])->name('entreprise.parametre.show');

        // Lot 4 : les offres de l'entreprise connectée (avec le nombre de candidatures).
        // Avant, l'écran "Mes offres" affichait la liste publique de TOUTES les entreprises.
        Route::get('entreprise/me/offres', [OffreController::class, 'mesOffres'])->name('entreprise.offres');
        // Lot 11.1 : statistiques d'une offre, CVthèque
        Route::get('entreprise/me/offres/{id}/statistiques', [\App\Http\Controllers\StatistiquesOffreController::class, 'show'])->whereNumber('id')->name('offres.statistiques');
        Route::get('entreprise/me/cvtheque', [\App\Http\Controllers\CvthequeController::class, 'chercher'])->middleware('throttle:120,60,cvtheque')->name('cvtheque.chercher');
        Route::post('entreprise/me/cvtheque/{userId}/contacter', [\App\Http\Controllers\CvthequeController::class, 'contacter'])->whereNumber('userId')
            ->middleware('throttle:60,60,cvtheque-contact')->name('cvtheque.contacter');
        Route::get('entreprise/me/cvtheque/{userId}/cv', [\App\Http\Controllers\CvthequeController::class, 'telechargerCv'])->whereNumber('userId')
            ->middleware('throttle:120,60,cvtheque-cv')->name('cvtheque.cv');
        Route::post('entreprise/me/cvtheque/cv-zip', [\App\Http\Controllers\CvthequeController::class, 'telechargerZip'])
            ->middleware('throttle:20,60,cvtheque-zip')->name('cvtheque.cv-zip');

        // Compteurs du tableau de bord entreprise
        Route::get('entrepriseoffre', [AuthController::class, 'nombreOffresPubliees'])->name('entreprise.stats.offres_legacy');
        Route::get('entreprise/me/offres/count', [OffreController::class, 'countMyOffres'])->name('entreprise.stats.offres');
        Route::get('entreprise/me/candidatures/count', [OffreController::class, 'countMyCandidatures'])->name('entreprise.stats.candidatures');
        // Lot 2.1 : candidatures sans réponse depuis plus de 10 jours (alerte du tableau de bord)
        Route::get('entreprise/me/candidatures/en-retard', [OffreController::class, 'candidaturesEnRetard'])->name('entreprise.stats.en_retard');
        Route::get('entreprise/me/reactivite', [OffreController::class, 'maReactivite'])->name('entreprise.stats.reactivite');

        // Lot 4.1 : membres et rôles (droits vérifiés par le middleware droits.membre)
        Route::get('entreprise/me/droits', [\App\Http\Controllers\MembreController::class, 'droits'])->name('entreprise.droits');
        Route::get('entreprise/me/membres', [\App\Http\Controllers\MembreController::class, 'index'])->name('membres.index');
        Route::middleware('throttle:30,60')->group(function () {
            Route::post('entreprise/me/membres', [\App\Http\Controllers\MembreController::class, 'inviter'])->name('membres.inviter');
            Route::post('entreprise/me/membres/{id}/renvoyer', [\App\Http\Controllers\MembreController::class, 'renvoyer'])->whereNumber('id')->name('membres.renvoyer');
        });
        Route::put('entreprise/me/membres/{id}', [\App\Http\Controllers\MembreController::class, 'modifier'])->whereNumber('id')->name('membres.modifier');
        Route::post('entreprise/me/membres/{id}/retirer', [\App\Http\Controllers\MembreController::class, 'retirer'])->whereNumber('id')->name('membres.retirer');
        Route::get('entreprise/me/membres/{id}/passation', [\App\Http\Controllers\MembreController::class, 'passation'])->whereNumber('id')->name('membres.passation');
        Route::put('entreprise/me/membres/{id}/lecture-seule', [\App\Http\Controllers\MembreController::class, 'lectureSeule'])->whereNumber('id')->name('membres.lecture_seule');
        // Lot C1 : compte cabinet et mandats des clients (droit « mandats », compte cabinet vérifié par le contrôleur)
        Route::put('entreprise/me/cabinet', [\App\Http\Controllers\MandatController::class, 'activer'])->middleware('throttle:20,60')->name('entreprise.cabinet');
        Route::get('entreprise/me/mandats', [\App\Http\Controllers\MandatController::class, 'index'])->name('mandats.index');
        // Lot C4 : tableau de bord du cabinet
        Route::get('entreprise/me/cabinet/tableau', [\App\Http\Controllers\MandatController::class, 'tableau'])->name('mandats.tableau');
        Route::get('entreprise/me/mandats/{id}', [\App\Http\Controllers\MandatController::class, 'show'])->whereNumber('id')->name('mandats.show');
        Route::middleware('throttle:240,60,mandats')->group(function () {
            Route::post('entreprise/me/mandats', [\App\Http\Controllers\MandatController::class, 'store'])->name('mandats.creer');
            Route::put('entreprise/me/mandats/{id}', [\App\Http\Controllers\MandatController::class, 'update'])->whereNumber('id')->name('mandats.modifier');
            // Lot C3 : liste courte (accord de la personne candidate) et lien d'avis du client
            Route::post('entreprise/me/mandats/{id}/presentations', [\App\Http\Controllers\PresentationController::class, 'ajouter'])->whereNumber('id')->name('mandats.presentations.ajouter');
            Route::delete('entreprise/me/mandats/{id}/presentations/{presentationId}', [\App\Http\Controllers\PresentationController::class, 'retirer'])
                ->whereNumber(['id', 'presentationId'])->name('mandats.presentations.retirer');
            Route::post('entreprise/me/mandats/{id}/lien-client', [\App\Http\Controllers\PresentationController::class, 'creerLien'])->whereNumber('id')->name('mandats.lien.creer');
            Route::delete('entreprise/me/mandats/{id}/lien-client', [\App\Http\Controllers\PresentationController::class, 'desactiverLien'])->whereNumber('id')->name('mandats.lien.desactiver');
        });
        // Lot 8.1 : NimbaJobs Bureau, clients et dossiers (droits « bureau » / « bureau_gerer »)
        Route::prefix('bureau')->group(function () {
            Route::get('clients', [\App\Http\Controllers\BureauClientController::class, 'index'])->name('bureau.clients');
            Route::get('clients/{id}', [\App\Http\Controllers\BureauClientController::class, 'show'])->whereNumber('id')->name('bureau.clients.show');
            Route::get('dossiers', [\App\Http\Controllers\BureauDossierController::class, 'index'])->name('bureau.dossiers');
            Route::get('dossiers/{id}', [\App\Http\Controllers\BureauDossierController::class, 'show'])->whereNumber('id')->name('bureau.dossiers.show');
            Route::middleware('throttle:240,60,bureau')->group(function () {
                Route::post('clients', [\App\Http\Controllers\BureauClientController::class, 'store'])->name('bureau.clients.creer');
                Route::put('clients/{id}', [\App\Http\Controllers\BureauClientController::class, 'update'])->whereNumber('id')->name('bureau.clients.modifier');
                Route::delete('clients/{id}', [\App\Http\Controllers\BureauClientController::class, 'destroy'])->whereNumber('id')->name('bureau.clients.supprimer');
                Route::post('dossiers', [\App\Http\Controllers\BureauDossierController::class, 'store'])->name('bureau.dossiers.creer');
                Route::put('dossiers/{id}', [\App\Http\Controllers\BureauDossierController::class, 'update'])->whereNumber('id')->name('bureau.dossiers.modifier');
                // Lot 8.2 : documents, corbeille, lien de dépôt client
                Route::put('documents/{id}/corbeille', [\App\Http\Controllers\BureauDocumentController::class, 'mettreALaCorbeille'])->whereNumber('id')->name('bureau.documents.corbeille');
                Route::put('documents/{id}/restaurer', [\App\Http\Controllers\BureauDocumentController::class, 'restaurer'])->whereNumber('id')->name('bureau.documents.restaurer');
                Route::delete('documents/{id}', [\App\Http\Controllers\BureauDocumentController::class, 'destroy'])->whereNumber('id')->name('bureau.documents.supprimer');
                Route::post('dossiers/{id}/lien-depot', [\App\Http\Controllers\BureauDocumentController::class, 'creerLien'])->whereNumber('id')->name('bureau.liens.creer');
                // Lot 8.3 : tâches et modèles
                Route::post('taches', [\App\Http\Controllers\BureauTacheController::class, 'store'])->name('bureau.taches.creer');
                Route::put('taches/{id}', [\App\Http\Controllers\BureauTacheController::class, 'update'])->whereNumber('id')->name('bureau.taches.modifier');
                Route::delete('taches/{id}', [\App\Http\Controllers\BureauTacheController::class, 'destroy'])->whereNumber('id')->name('bureau.taches.supprimer');
                Route::put('taches/{id}/fait', [\App\Http\Controllers\BureauTacheController::class, 'cocher'])->whereNumber('id')->name('bureau.taches.cocher');
                Route::post('modeles', [\App\Http\Controllers\BureauModeleController::class, 'store'])->name('bureau.modeles.creer');
                Route::put('modeles/{id}', [\App\Http\Controllers\BureauModeleController::class, 'update'])->whereNumber('id')->name('bureau.modeles.modifier');
                Route::delete('modeles/{id}', [\App\Http\Controllers\BureauModeleController::class, 'destroy'])->whereNumber('id')->name('bureau.modeles.supprimer');
                // Lot 9 : absences
                Route::post('absences', [\App\Http\Controllers\EquipeBureauController::class, 'declarer'])->name('bureau.absences.declarer');
                Route::delete('absences/{id}', [\App\Http\Controllers\EquipeBureauController::class, 'annuler'])->whereNumber('id')->name('bureau.absences.annuler');
                Route::delete('dossiers/{id}/lien-depot', [\App\Http\Controllers\BureauDocumentController::class, 'desactiverLien'])->whereNumber('id')->name('bureau.liens.desactiver');
            });
            // Lot 8.2 : envoi de fichiers (10 Mo au plus chacun), compteur à part
            Route::post('dossiers/{id}/documents', [\App\Http\Controllers\BureauDocumentController::class, 'store'])->whereNumber('id')->middleware('throttle:120,60,bureau-fichiers')->name('bureau.documents.ajouter');
            Route::get('dossiers/{id}/documents', [\App\Http\Controllers\BureauDocumentController::class, 'index'])->whereNumber('id')->name('bureau.documents');
            Route::get('documents/{id}/telecharger', [\App\Http\Controllers\BureauDocumentController::class, 'telecharger'])->whereNumber('id')->middleware('throttle:300,60,bureau-telecharger')->name('bureau.documents.telecharger');
            Route::get('corbeille', [\App\Http\Controllers\BureauDocumentController::class, 'corbeille'])->name('bureau.corbeille');
            Route::get('taches', [\App\Http\Controllers\BureauTacheController::class, 'index'])->name('bureau.taches');
            Route::get('modeles', [\App\Http\Controllers\BureauModeleController::class, 'index'])->name('bureau.modeles');
            Route::get('absences', [\App\Http\Controllers\EquipeBureauController::class, 'absences'])->name('bureau.absences');
            Route::get('tableau', [\App\Http\Controllers\EquipeBureauController::class, 'tableau'])->name('bureau.tableau');
        });
        // Lot 5.1 : historique d'activité (lecture seule)
        Route::get('entreprise/me/historique', [\App\Http\Controllers\HistoriqueController::class, 'index'])->name('historique.index');
        Route::get('entreprise/me/historique/export', [\App\Http\Controllers\HistoriqueController::class, 'exporter'])->middleware('throttle:20,60,historique-export')->name('historique.export');
        // Lot 4.2 : rôles personnalisés
        Route::post('entreprise/me/roles', [\App\Http\Controllers\MembreController::class, 'creerRole'])->middleware('throttle:30,60,roles')->name('roles.creer');
        Route::put('entreprise/me/roles/{id}', [\App\Http\Controllers\MembreController::class, 'modifierRole'])->whereNumber('id')->name('roles.modifier');
        Route::delete('entreprise/me/roles/{id}', [\App\Http\Controllers\MembreController::class, 'supprimerRole'])->whereNumber('id')->name('roles.supprimer');

        // Lot 3.1 : « Mon abonnement » (pass, crédits, paiement Mobile Money vérifié par l'admin)
        Route::get('entreprise/me/abonnement', [\App\Http\Controllers\AbonnementController::class, 'show'])->name('entreprise.abonnement');
        // Lot 3.2 : mise en avant « À la une » (2 crédits, 7 jours, 3 places)
        Route::get('entreprise/me/a-la-une', [\App\Http\Controllers\ALaUneController::class, 'places'])->name('entreprise.a_la_une');
        Route::post('entreprise/me/offres/{id}/a-la-une', [\App\Http\Controllers\ALaUneController::class, 'mettre'])->whereNumber('id')->middleware('throttle:20,60')->name('entreprise.a_la_une.mettre');
        Route::middleware('throttle:20,60')->group(function () {
            Route::post('entreprise/me/demandes', [\App\Http\Controllers\AbonnementController::class, 'demander'])->name('entreprise.demandes.store');
            Route::post('entreprise/me/demandes/{id}/paiement', [\App\Http\Controllers\AbonnementController::class, 'declarer'])->whereNumber('id')->name('entreprise.demandes.paiement');
            Route::post('entreprise/me/demandes/{id}/annuler', [\App\Http\Controllers\AbonnementController::class, 'annuler'])->whereNumber('id')->name('entreprise.demandes.annuler');
        });
        Route::get('entreprise/me/candidatures/validees/count', [OffreController::class, 'countValidatedCandidatures'])->name('entreprise.stats.validees');
        Route::get('entreprise/me/candidatures/refusees/count', [OffreController::class, 'countRefusedCandidatures'])->name('entreprise.stats.refusees');
    });


    /* ------------------------------------------------------------------
     | 5. ROUTES ADMIN
     | Ces routes exposaient avant des données personnelles (emails, etc.)
     | sans authentification, ou laissaient n'importe quel utilisateur
     | modifier/supprimer n'importe quel compte (faille IDOR).
     * ------------------------------------------------------------------ */
    Route::middleware('admin')->group(function () {
        // Lot 11.2 : Plus et parrainages
        Route::get('admin/plus', [\App\Http\Controllers\PlusAdminController::class, 'index'])->name('admin.plus');
        Route::post('admin/plus/{id}/valider', [\App\Http\Controllers\PlusAdminController::class, 'valider'])->whereNumber('id')->name('admin.plus.valider');
        Route::post('admin/plus/{id}/refuser', [\App\Http\Controllers\PlusAdminController::class, 'refuser'])->whereNumber('id')->name('admin.plus.refuser');
        Route::post('admin/candidats/{userId}/plus', [\App\Http\Controllers\PlusAdminController::class, 'offrir'])->whereNumber('userId')->name('admin.plus.offrir');
        Route::post('admin/parrainages', [\App\Http\Controllers\PlusAdminController::class, 'creerParrainage'])->name('admin.parrainages.store');
        Route::put('admin/parrainages/{id}', [\App\Http\Controllers\PlusAdminController::class, 'modifierParrainage'])->whereNumber('id')->name('admin.parrainages.update');
        // Lot 12 : établissements
        Route::get('admin/etablissements', [\App\Http\Controllers\EtablissementAdminController::class, 'index'])->name('admin.etablissements');
        Route::post('admin/etablissements', [\App\Http\Controllers\EtablissementAdminController::class, 'store'])->name('admin.etablissements.store');
        Route::put('admin/etablissements/{id}', [\App\Http\Controllers\EtablissementAdminController::class, 'update'])->whereNumber('id')->name('admin.etablissements.update');
        Route::post('admin/etablissements/{id}/nouveau-lien', [\App\Http\Controllers\EtablissementAdminController::class, 'nouveauLien'])->whereNumber('id')->name('admin.etablissements.lien');
        // Lot 3.1 : abonnements (demandes à vérifier, pass, crédits) ; {userId} = id du compte
        Route::get('admin/abonnements', [\App\Http\Controllers\AbonnementAdminController::class, 'index'])->name('admin.abonnements');
        Route::post('admin/demandes/{id}/valider', [\App\Http\Controllers\AbonnementAdminController::class, 'valider'])->whereNumber('id')->name('admin.demandes.valider');
        Route::post('admin/demandes/{id}/refuser', [\App\Http\Controllers\AbonnementAdminController::class, 'refuser'])->whereNumber('id')->name('admin.demandes.refuser');
        Route::get('admin/entreprises/{userId}/abonnement', [\App\Http\Controllers\AbonnementAdminController::class, 'entreprise'])->whereNumber('userId')->name('admin.abonnement.show');
        Route::post('admin/entreprises/{userId}/pass', [\App\Http\Controllers\AbonnementAdminController::class, 'offrirPass'])->whereNumber('userId')->name('admin.abonnement.pass');
        Route::post('admin/entreprises/{userId}/credits', [\App\Http\Controllers\AbonnementAdminController::class, 'offrirCredits'])->whereNumber('userId')->name('admin.abonnement.credits');
        Route::post('admin/abonnements/{id}/prolonger', [\App\Http\Controllers\AbonnementAdminController::class, 'prolonger'])->whereNumber('id')->name('admin.abonnements.prolonger');
        Route::post('admin/abonnements/{id}/arreter', [\App\Http\Controllers\AbonnementAdminController::class, 'arreter'])->whereNumber('id')->name('admin.abonnements.arreter');
        // Lot 5.2 : historique d'une entreprise (lecture seule) et contrôle de la chaîne
        Route::get('admin/entreprises/{userId}/historique', [\App\Http\Controllers\HistoriqueController::class, 'admin'])->whereNumber('userId')->name('admin.historique');
        Route::get('admin/entreprises/{userId}/historique/verifier', [\App\Http\Controllers\HistoriqueController::class, 'verifier'])->whereNumber('userId')->middleware('throttle:20,1,historique-verifier')->name('admin.historique.verifier');
        Route::get('admin/entreprises/{userId}/membres', [\App\Http\Controllers\MembreController::class, 'adminListe'])->whereNumber('userId')->name('admin.membres');
        Route::post('admin/membres/{id}/retirer', [\App\Http\Controllers\MembreController::class, 'adminRetirer'])->whereNumber('id')->name('admin.membres.retirer');
        Route::post('admin/offres/{id}/retirer-une', [\App\Http\Controllers\ALaUneController::class, 'retirer'])->whereNumber('id')->name('admin.offres.retirer_une');

        // Lot A3.1 : pièces d'identité des particuliers (petits boulots)
        Route::get('admin/identites', [\App\Http\Controllers\IdentiteController::class, 'liste'])->name('admin.identites');
        Route::get('admin/identites/{id}/{face}', [\App\Http\Controllers\IdentiteController::class, 'piece'])->whereNumber('id')->whereIn('face', ['recto', 'verso'])->name('admin.identites.piece');
        Route::put('admin/identites/{id}/valider', [\App\Http\Controllers\IdentiteController::class, 'valider'])->whereNumber('id')->name('admin.identites.valider');
        Route::put('admin/identites/{id}/refuser', [\App\Http\Controllers\IdentiteController::class, 'refuser'])->whereNumber('id')->name('admin.identites.refuser');

        Route::get('listeuser', [AuthController::class, 'listeuser'])->name('admin.users');
        Route::get('etudiantliste', [AuthController::class, 'listeEtudiant'])->name('admin.etudiants');
        Route::get('entrepriseliste', [AuthController::class, 'listentreprise'])->name('admin.entreprises');

        Route::get('users/{id}', [UserController::class, 'show'])->whereNumber('id')->name('admin.users.show');
        Route::put('users/{id}', [UserController::class, 'update'])->whereNumber('id')->name('admin.users.update');
        Route::delete('users/{id}', [UserController::class, 'destroy'])->whereNumber('id')->name('admin.users.destroy');

        // KYC : examen du dossier d'une entreprise ({id} = id du compte)
        Route::get('admin/entreprises/{id}/dossier', [KycAdminController::class, 'show'])->whereNumber('id')->name('admin.kyc.show');
        Route::get('admin/entreprises/{id}/documents/{type}', [KycAdminController::class, 'telecharger'])->whereNumber('id')->whereAlpha('type')->name('admin.kyc.document');
        Route::put('admin/entreprises/{id}/documents/{type}', [KycAdminController::class, 'verifierDocument'])->whereNumber('id')->whereAlpha('type')->name('admin.kyc.verifier');
        Route::post('admin/entreprises/{id}/completer', [KycAdminController::class, 'demanderComplements'])->whereNumber('id')->name('admin.kyc.completer');
        Route::put('validerentreprise/{id}', [UserController::class, 'validerentreprise'])->whereNumber('id')->name('admin.entreprises.valider');
        Route::put('refuserentreprise/{id}', [UserController::class, 'refuserentreprise'])->whereNumber('id')->name('admin.entreprises.refuser');
        // Lot A2 : bloquer (motif obligatoire) puis débloquer une entreprise validée
        Route::put('admin/entreprises/{id}/bloquer', [\App\Http\Controllers\BlocageEntrepriseController::class, 'bloquer'])->whereNumber('id')->name('admin.entreprises.bloquer');
        Route::put('admin/entreprises/{id}/debloquer', [\App\Http\Controllers\BlocageEntrepriseController::class, 'debloquer'])->whereNumber('id')->name('admin.entreprises.debloquer');
        // Lot A3.2 : bloquer (motif obligatoire) puis débloquer un compte candidat
        Route::put('admin/candidats/{id}/bloquer', [\App\Http\Controllers\BlocageCandidatController::class, 'bloquer'])->whereNumber('id')->name('admin.candidats.bloquer');
        Route::put('admin/candidats/{id}/debloquer', [\App\Http\Controllers\BlocageCandidatController::class, 'debloquer'])->whereNumber('id')->name('admin.candidats.debloquer');

        Route::get('messages', [MessageController::class, 'index'])->name('admin.messages');
        Route::get('messages/non-lus', [MessageController::class, 'nonLus'])->name('admin.messages.non_lus');
        Route::get('messages/{id}', [MessageController::class, 'show'])->whereNumber('id')->name('admin.messages.show');
        Route::post('messages/{id}/reponses', [MessageController::class, 'repondre'])->whereNumber('id')->middleware('throttle:30,1,contact-equipe')->name('admin.messages.repondre');
        Route::put('messages/{id}/statut', [MessageController::class, 'changerStatut'])->whereNumber('id')->name('admin.messages.statut');
        Route::delete('messages/{id}', [MessageController::class, 'destroy'])->whereNumber('id')->name('admin.messages.supprimer');

        // Paramètres du site (Admin > Paramètres)
        Route::put('parametres', [ParametreController::class, 'update'])->name('admin.parametres.update');
        // Paramètres > Sécurité : application d'authentification des admins
        Route::get('admin/securite', [\App\Http\Controllers\SecuriteAdminController::class, 'index'])->name('admin.securite');
        Route::middleware('throttle:10,1,securite-admin')->group(function () {
            Route::put('admin/securite', [\App\Http\Controllers\SecuriteAdminController::class, 'modifier'])->name('admin.securite.modifier');
            Route::post('admin/securite/mon-application', [\App\Http\Controllers\SecuriteAdminController::class, 'preparerMonApplication'])->name('admin.securite.preparer');
            Route::post('admin/securite/codes-secours', [\App\Http\Controllers\SecuriteAdminController::class, 'regenererCodesSecours'])->name('admin.securite.codes');
            Route::post('admin/securite/admins/{id}/reinitialiser', [\App\Http\Controllers\SecuriteAdminController::class, 'reinitialiser'])->whereNumber('id')->name('admin.securite.reinitialiser');
        });
        Route::post('parametres/logo', [ParametreController::class, 'envoyerLogo'])->name('admin.parametres.logo');
        Route::delete('parametres/logo', [ParametreController::class, 'supprimerLogo'])->name('admin.parametres.logo.supprimer');
        Route::post('parametres/photos/{emplacement}', [ParametreController::class, 'envoyerPhoto'])
            ->whereIn('emplacement', ParametreController::EMPLACEMENTS_PHOTOS)->name('admin.parametres.photo');
        Route::delete('parametres/photos/{emplacement}', [ParametreController::class, 'supprimerPhoto'])
            ->whereIn('emplacement', ParametreController::EMPLACEMENTS_PHOTOS)->name('admin.parametres.photo.supprimer');

        // Point 15 : modération des avis sur les entreprises
        Route::get('admin/avis', [\App\Http\Controllers\AvisController::class, 'index'])->name('admin.avis');
        Route::put('admin/avis/{avis}', [\App\Http\Controllers\AvisController::class, 'moderer'])->whereNumber('avis')->name('admin.avis.moderer');

        // Point 18 : tableau de bord d'impact (agrégats uniquement)
        Route::get('admin/impact', \App\Http\Controllers\ImpactController::class)->middleware('throttle:statistiques')->name('admin.impact');
        // Offres sur le site de l'organisme : clics, comptes créés, candidatures déclarées
        Route::get('admin/offres-externes', [\App\Http\Controllers\OffresExternesController::class, 'statistiques'])->middleware('throttle:statistiques')->name('admin.offres_externes');

        // Collecte automatique : sources officielles et annonces à valider
        Route::get('admin/sources-offres', [\App\Http\Controllers\CollecteOffresController::class, 'sources'])->name('admin.sources_offres');
        Route::post('admin/sources-offres', [\App\Http\Controllers\CollecteOffresController::class, 'creerSource'])->name('admin.sources_offres.creer');
        Route::put('admin/sources-offres/{id}', [\App\Http\Controllers\CollecteOffresController::class, 'modifierSource'])->whereNumber('id')->name('admin.sources_offres.modifier');
        Route::delete('admin/sources-offres/{id}', [\App\Http\Controllers\CollecteOffresController::class, 'supprimerSource'])->whereNumber('id')->name('admin.sources_offres.supprimer');
        Route::post('admin/sources-offres/{id}/collecter', [\App\Http\Controllers\CollecteOffresController::class, 'collecter'])->whereNumber('id')
            ->middleware('throttle:10,10,collecte-manuelle')->name('admin.sources_offres.collecter');
        Route::get('admin/collecte-ia', [\App\Http\Controllers\CollecteOffresController::class, 'etatIa'])->name('admin.collecte_ia');
        Route::put('admin/collecte-ia', [\App\Http\Controllers\CollecteOffresController::class, 'reglerIa'])->name('admin.collecte_ia.regler');
        Route::get('admin/offres-importees', [\App\Http\Controllers\CollecteOffresController::class, 'annonces'])->name('admin.offres_importees');
        Route::post('admin/offres-importees/{id}/publier', [\App\Http\Controllers\CollecteOffresController::class, 'publier'])->whereNumber('id')->name('admin.offres_importees.publier');
        Route::post('admin/offres-importees/{id}/rejeter', [\App\Http\Controllers\CollecteOffresController::class, 'rejeter'])->whereNumber('id')->name('admin.offres_importees.rejeter');
        Route::post('admin/offres-importees/{id}/retirer', [\App\Http\Controllers\CollecteOffresController::class, 'retirer'])->whereNumber('id')->name('admin.offres_importees.retirer');
        Route::get('admin/offres-collectees/retirees', [\App\Http\Controllers\CollecteOffresController::class, 'retirees'])->name('admin.offres_collectees.retirees');
        Route::post('admin/offres-collectees/{id}/remettre', [\App\Http\Controllers\CollecteOffresController::class, 'remettre'])->whereNumber('id')->name('admin.offres_collectees.remettre');

        // Lot Confiance : offres signalées ou en vérification, décisions, signaux d'arnaque
        Route::get('admin/signalements', [\App\Http\Controllers\SignalementController::class, 'index'])->name('admin.signalements');
        Route::post('admin/signalements/{id}/decision', [\App\Http\Controllers\SignalementController::class, 'decider'])->whereNumber('id')->name('admin.signalements.decision');
        Route::get('admin/signaux-arnaque', [\App\Http\Controllers\SignalementController::class, 'signaux'])->name('admin.signaux');
        Route::put('admin/signaux-arnaque', [\App\Http\Controllers\SignalementController::class, 'enregistrerSignaux'])->name('admin.signaux.update');
    });
});
