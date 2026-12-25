# EmploiStage — Documentation de prise en main

Plateforme qui met en relation **candidats** (étudiants, jeunes diplômés, professionnels) et **entreprises** autour des stages, emplois, alternances et missions freelance, partout en Afrique. Un **administrateur** vérifie les entreprises (KYC) et paramètre le site.

Ce document s'adresse à un développeur ou à une IA qui reprend le projet. Il explique :

1. l'architecture ;
2. l'installation, du clonage au lancement des serveurs ;
3. les conventions à respecter ;
4. ce qui est déjà fait ;
5. ce qui reste à faire.

---

## 1. Vue d'ensemble

| Élément | Dépôt GitHub | Techno | Port en local |
|---|---|---|---|
| API | `GestionStage-api` | Laravel 12, PHP 8.3+, JWT (`tymon/jwt-auth`), Dompdf | `8000` |
| Front | `GestionStage` | Angular 20 (composants *standalone*, *signals*), SSR hybride (`@angular/ssr` + Express) | `4200` (ou `4201`) |
| Base de données | — (Docker) | PostgreSQL 16 | `5434` |

```
Navigateur ──► Front Angular (ng serve)  ── /api/* (proxy.conf.json) ──► API Laravel :8000 ──► PostgreSQL :5434
```

- Le front appelle toujours `/api/...`. En développement, le proxy d'Angular (`proxy.conf.json`) transmet ces appels à `http://127.0.0.1:8000`. En production, le front et l'API sont sur le même domaine, donc il n'y a pas de problème CORS.
- **Rôles** (`users.role`) :
  - `etudiant` : tous les candidats. Le profil précise le type : étudiant, jeune diplômé ou professionnel.
  - `entreprise`
  - `admin`
- **Connexion :** email + mot de passe, puis un **code à 6 chiffres envoyé par email** (OTP) à chaque connexion. Le jeton JWT est stocké côté front.

### Arborescence attendue

Les deux dépôts sont clonés côte à côte, dans un même dossier parent :

```
GS/
├── gestion-stage-api/     ← dépôt GestionStage-api
└── new/myfront/           ← dépôt GestionStage (le chemin n'est pas imposé)
```

---

## 2. Prérequis

| Outil | Version | Remarque |
|---|---|---|
| Git | récente | |
| Docker Desktop | récente | uniquement pour PostgreSQL en local |
| PHP | **8.3 minimum** (la CI et la prod utilisent 8.3) | extensions : `pdo_pgsql`, `pgsql`, `mbstring`, `openssl`, `fileinfo`, `gd`, `zip`, `intl` |
| Composer | 2.x | |
| Node.js | **22** | npm est fourni avec |

> Sous Windows, le projet a été développé avec PHP installé dans `C:\php85\php.exe` (PHP 8.5).
> Si ton PHP est ailleurs, adapte la variable `PHP` dans `serve.bat` et passe `PHP_BIN` au script de test (voir 3.6).

---

## 3. Installation : du clonage au lancement des serveurs

### 3.1 Cloner les deux dépôts

```bash
mkdir GS && cd GS
git clone https://github.com/<compte>/GestionStage-api.git gestion-stage-api
git clone https://github.com/<compte>/GestionStage.git new/myfront
```

Le travail se fait sur la branche **`develop`** :

```bash
cd gestion-stage-api && git checkout develop && cd ..
cd new/myfront && git checkout develop && cd ../..
```

### 3.2 API : configuration

```bash
cd gestion-stage-api
composer install
cp .env.example .env            # Windows : copy .env.example .env
```

Dans le fichier `.env`, remplis au minimum :

| Variable | Valeur en local |
|---|---|
| `DB_CONNECTION` / `DB_HOST` / `DB_PORT` | `pgsql` / `127.0.0.1` / `5434` (déjà dans l'exemple) |
| `DB_DATABASE` / `DB_USERNAME` | déjà dans l'exemple |
| `DB_PASSWORD` | **un mot de passe de ton choix** (utilisé aussi pour créer la base Docker) |
| `FRONT_URL` | `http://localhost:4200` (ou `4201` si tu changes le port du front) |
| `MAIL_MAILER` | **`log`** en local : aucun email n'est envoyé, les codes sont écrits dans le journal |
| `ADMIN_EMAIL` / `ADMIN_PASSWORD` | identifiants du compte administrateur à créer |
| `JWT_SECRET` | rempli automatiquement par la commande ci-dessous |

Génère ensuite les clés :

```bash
php artisan key:generate
php artisan jwt:secret
```

> ⚠️ **Ne jamais committer `.env`.** Il est ignoré par Git. Les modèles versionnés sont `.env.example`, `deploy/.env.production.example` et `deploy/.env.preproduction.example`.

### 3.3 Base de données

```bash
docker compose up -d        # crée le conteneur gestion_stage_db (PostgreSQL 16, port 5434)
php artisan migrate         # crée toutes les tables
php artisan db:seed         # crée le compte admin (ADMIN_EMAIL / ADMIN_PASSWORD)
php artisan storage:link    # facultatif : lien public vers storage/app/public
```

Données de démonstration, facultatives (comptes `DEMO_*` du `.env`) :

```bash
php artisan db:seed --class=DemoSeeder
```

Pour garantir l'existence du compte admin à tout moment, sans toucher un admin existant :

```bash
php artisan admin:assurer                    # crée l'admin s'il n'existe pas
php artisan admin:assurer --reinitialiser    # remet le mot de passe ADMIN_PASSWORD
```

Docker, pour référence :

```bash
docker compose down       # arrête la base (données conservées)
docker compose down -v    # arrête et efface toutes les données
```

### 3.4 Lancer l'API

- **Windows :** double-clic sur `serve.bat` (ou `.\serve.bat` dans un terminal). Le script démarre la base Docker, puis l'API sur **http://127.0.0.1:8000**. Il masque les avertissements *Deprecated* de PHP 8.5, qui sinon se glisseraient dans les réponses JSON.
- **Linux / macOS / PHP 8.3 :** `php artisan serve --host=127.0.0.1 --port=8000`

Vérification : http://127.0.0.1:8000/api/sante doit répondre en JSON.

Tâches planifiées, facultatives en local :

```bash
php artisan schedule:work
```

| Tâche | Horaire | Rôle |
|---|---|---|
| `alertes:envoyer` | 07:15 | emails d'offres recommandées |
| `kyc:purger` | 03:15 | suppression des pièces KYC après le délai de conservation |
| `queue:prune-failed` | 03:30 | nettoyage des tâches échouées |
| `abonnements:rappeler` | 08:00 | rappels de fin de pass (7 jours et 1 jour avant), puis retour à Gratuit |
| `a-la-une:terminer` | toutes les heures | fin des mises en avant « À la une » (7 jours, ou offre plus ouverte) |

### 3.5 Front : installation et lancement

```bash
cd new/myfront
npm ci            # ou npm install
npm start         # = ng serve → http://localhost:4200
```

Si le port 4200 est déjà pris (par un autre projet) :

```bash
npx ng serve --port 4201
```

Dans ce cas, mets `FRONT_URL=http://localhost:4201` dans le `.env` de l'API.

Le front a besoin de l'API sur le port 8000 : le proxy de `proxy.conf.json` y renvoie tous les appels `/api`.

Build de production, avec rendu serveur :

```bash
npx ng build
node dist/myfront/server/server.mjs   # variables : PORT, API_INTERNE, SITE_URL, INDEXATION
```

> ⚠️ Ne lance pas `ng build` pendant qu'un `ng serve` tourne : le serveur de dev peut se figer ou servir d'anciens gabarits. Arrête `ng serve`, fais le build, puis relance `ng serve`.

### 3.6 Se connecter et tester

1. Ouvre le front. Connexions :
   - candidat : `/connexion` ;
   - entreprise : `/pro/connexion` ;
   - admin : `/back-office/connexion`.
2. Après le mot de passe, un code à 6 chiffres est demandé. En local (`MAIL_MAILER=log`), il se trouve dans `storage/logs/laravel.log`, sur une ligne `[OTP-DEV] email : 123456`.
3. Test de bout en bout de l'API. Il crée des comptes jetables et joue les parcours candidat, entreprise et admin (environ 290 vérifications). Il suppose l'API lancée et `MAIL_MAILER=log` :

   ```bash
   cd gestion-stage-api
   node scripts/test-api.mjs
   # PHP ailleurs que C:\php85\php.exe :
   PHP_BIN=php node scripts/test-api.mjs          # Linux/macOS
   $env:PHP_BIN="php"; node scripts/test-api.mjs  # PowerShell
   ```

   Résultat attendu : **toutes les vérifications OK, 0 échec**.
4. Tests navigateur du front (Playwright). L'API est simulée dans les tests, il n'y a donc besoin ni de base ni d'API :

   ```bash
   cd new/myfront
   npx playwright install chromium   # une seule fois
   npx ng build
   npm run e2e                       # ou npm run e2e:ui (mode interactif)
   ```

### 3.7 Problèmes fréquents

| Symptôme | Cause / solution |
|---|---|
| `SQLSTATE … connection refused` | Docker Desktop n'est pas lancé, ou le port n'est pas 5434 → `docker compose up -d` |
| Erreurs JSON côté front avec « Deprecated » | PHP 8.4+ : lancer l'API via `serve.bat`, pas `artisan serve` |
| « Token could not be parsed » / 401 partout | `JWT_SECRET` vide → `php artisan jwt:secret` |
| Pas de code OTP reçu | Normal en local : il est dans `storage/logs/laravel.log` (`MAIL_MAILER=log`) |
| `npm install` échoue (ERESOLVE) | Tous les paquets `@angular/*` doivent rester à la **même version** (20.3.x) |
| `node_modules` verrouillé sous Windows | Arrêter `ng serve` et les processus `esbuild` restants, puis réinstaller |
| CORS en local | Toujours passer par `/api` (proxy), jamais par `http://127.0.0.1:8000` dans le front |

---

## 4. Organisation du code

### 4.1 API (`gestion-stage-api`)

| Dossier / fichier | Contenu |
|---|---|
| `routes/api.php` | Toutes les routes, groupées par middleware : public, `auth:api`, `etudiant`, `entreprise`, `entreprise:dossier`, `adminentreprise`, `admin`, plus des limites de débit (`throttle:*`) |
| `routes/console.php` | Commandes Artisan maison (`admin:assurer`, `alertes:envoyer`, `kyc:purger`, `candidatures:cloturer`, `candidatures:rappeler`, `abonnements:rappeler`, `a-la-une:terminer`) et planification |
| `app/Http/Controllers` | `AuthController` (inscription, connexion, OTP), `OffreController`, `CandidatureController`, `ProfileController`, `CvController` (générateur de CV, PDF), `StageController` (dossiers stage, emploi, mission ; conventions ; attestations), `DossierEntrepriseController` et `KycAdminController` (vérification des entreprises), `ParametreController` (textes du site), `RecommandationController`, `SitemapController`, `CompteController` (export RGPD, suppression), `MotDePasseOublieController`, `SanteController` |
| `app/Services` | Logique métier : `DossierStage`, `Recommandations`, `AlertesOffres`, `OtpConnexionService`, `ReinitialisationMotDePasseService`, `SuppressionCompte`, `CompteAdmin`, `NotificationEntreprise` |
| `app/Models` | `User`, `Profile`, `Entreprise`, `DocumentEntreprise`, `HistoriqueKyc`, `Offre`, `Candidature`, `Stage`, `SuiviStage`, `Message`, `Parametre`, `OtpConnexion`, `ReinitialisationMotDePasse` |
| `app/Http/Middleware` | Contrôle des rôles (`Etudiant`, `Entreprise`, `AdminEntreprise`, `Admin`) |
| `app/Mail` + `resources/views/emails` | Emails : code de connexion, statut KYC, alertes d'offres, notifications de dossier |
| `resources/views/cv`, `resources/views/stages` | Gabarits PDF : CV (classique, moderne), convention, contrat d'embauche, mission, attestation |
| `database/migrations` | Schéma complet, en PostgreSQL |
| `database/seeders` | `AdminSeeder`, `DemoSeeder` |
| `scripts/test-api.mjs` | Test de bout en bout (voir 3.6) |
| `app/Http/Controllers/AvisController.php`, `ImpactController.php` | Avis sur les entreprises (point 15), tableau de bord d'impact (point 18) |
| `deploy/` | Production : README détaillé (Dokploy, CI, préproduction, SonarQube), modèles d'`.env`, script `entrypoint.d/60-admin.sh` |
| `Dockerfile`, `docker-compose.prod.yml` | Image de prod (`serversideup/php:8.3-fpm-nginx`) avec les services api, worker et scheduler |
| `docker-compose.yml` | PostgreSQL de **développement** uniquement |
| `_sauvegarde_*` | Anciennes sauvegardes locales, ignorées par Git |

### 4.2 Front (`myfront`)

| Dossier / fichier | Contenu |
|---|---|
| `src/app/app.routes.ts` | Routes. Pages publiques en *lazy loading*. Espaces protégés par `guards/role.guard.ts` et `entreprise-validee.guard.ts` |
| `src/app/app.routes.server.ts` | Mode de rendu par route : `Server` (SSR) pour les pages publiques, `Client` pour les espaces connectés |
| `src/server.ts` | Serveur Express : SSR, `robots.txt`, `sitemap.xml` (proxy de l'API), en-têtes de sécurité |
| `src/app/pages/` | Pages publiques : accueil, connexion, inscriptions candidat et entreprise, OTP, mot de passe oublié, offre publique, page entreprise, vérification d'attestation, CGU, 404 |
| `src/app/Template/` | Écrans des espaces connectés : tableau de bord, profil, CV, candidatures, offres, dossiers de stage, KYC, administration, paramètres |
| `src/app/services/` | Appels HTTP par domaine (`Auth`, `offre`, `candidature`, `cv`, `stage`, `kyc`, `parametres`…) |
| `src/app/shared/` | Composants partagés : `espace-layout` (menu des espaces), `auth-layout`, `entete-publique`, `confirmation`, `toasts`, `saisie-code`… Libellés : `type-offre.ts`, `statut-*.ts`. Référencement : `seo.ts`, `donnees-structurees.ts` |
| `src/app/shared/preferences/` | **Langue et thème** : `langue.ts`, `traduction.ts` (pipe `t`), `en.ts` (dictionnaire), `theme.ts`, `preferences-affichage.ts` (boutons FR/EN et clair/sombre) |
| `src/app/interceptors/` | Jeton JWT, en-tête `Accept-Language`, adresse de l'API côté serveur (SSR) |
| `src/styles.css` | Variables du thème (`--gs-*`), bloc `[data-theme="sombre"]`, composants partagés |
| `src/environments/` | `API_BASE = '/api'` (dev et prod), DSN Sentry facultatif |
| `outils/alleger-css.mjs` | Génère les versions allégées de Bootstrap, Remix Icon et du thème (voir section 5) |
| `proxy.conf.json` | Redirige `/api` vers `http://127.0.0.1:8000` en développement |
| `e2e/`, `playwright.config.ts` | Tests navigateur : `outils.ts` (API simulée, session factice), `serveur-statique.mjs` (sert le build), un fichier `*.spec.ts` par parcours |

---

## 5. Conventions à respecter

- **Langue du code et de l'interface : français** (noms de variables, commentaires, messages).
- **Front :**
  - composants *standalone* et `signal()`/`computed()` ;
  - pas de `window`/`document`/`localStorage` sans garde navigateur (`isPlatformBrowser`, ou `shared/stockage.ts`), à cause du SSR ;
  - couleurs : **toujours les variables CSS du thème**, jamais de couleur en dur, sinon le mode sombre casse :
    - `var(--gs-primaire)` : fonds de marque ;
    - `var(--gs-primaire-texte)` : texte et liens couleur marque ;
    - `var(--gs-surface)` / `var(--gs-surface-douce)` : cartes ;
    - `var(--gs-fond)` : fond de page ;
    - `var(--gs-sur-fonce)` : texte clair sur un bandeau foncé ;
    - `var(--gs-texte)`, `var(--gs-texte-doux)`, `var(--gs-bordure)`, `var(--gs-accent)` (vert) ;
  - texte sur un bouton vert : `var(--gs-primaire)` (contraste).
- **Bootstrap et icônes allégés :** angular.json charge `src/assets/css/*.allege.css`, qui ne gardent que les classes présentes dans le code.
  - Après avoir utilisé une **nouvelle** classe Bootstrap ou une **nouvelle** icône `ri-…`, lancer `npm run css:alleger` et commiter les fichiers régénérés. La CI échoue sinon (`npm run css:verifier`).
  - Écrire les noms de classe en entier : une classe construite par concaténation (`'text-bg-' + x`) n'est pas détectée.
  - Le JavaScript de Bootstrap n'est plus chargé : pas de `data-bs-toggle` ; les menus, fenêtres et onglets sont faits en Angular.
- **Traductions :** le **texte français sert de clé**.
  - Dans un gabarit : `{{ 'Se connecter' | t }}`. Importer `TPipe` depuis `shared/preferences/traduction`.
  - Ajouter la version anglaise dans `shared/preferences/en.ts`. Sans traduction, le français s'affiche, rien ne casse.
  - Dans le code TypeScript : injecter `Traduction` et appeler `this.trad.t('Texte')`.
  - Variables : `'Bonjour {nom}' | t: { nom: prenom }`.
  - La langue est fixée au démarrage (cookie `gs_langue`). Le bouton FR/EN recharge la page.
- **API :**
  - validation dans les contrôleurs (`$request->validate`) ;
  - logique métier dans `app/Services` ;
  - chaque route sensible a une limite de débit ;
  - fichiers privés (CV, pièces KYC) servis uniquement par des routes authentifiées.
- **Git :**
  - une branche par chantier, créée depuis `develop` (`feature/...`) ;
  - PR vers `develop`, puis `develop` → `main` pour la production ;
  - messages de commit en français, sans information personnelle ni secret ;
  - `.env` n'est jamais commité. La CI lance Gitleaks sur tout l'historique.
- **Avant chaque PR :**
  - `node scripts/test-api.mjs` : 0 échec ;
  - `npx ng build` : sans erreur ;
  - `npm run e2e` : tests navigateur au vert ; ajouter un test pour chaque nouvel écran important ;
  - vérification visuelle en clair **et** en sombre, en FR **et** en EN.

---

## 6. CI/CD et déploiement (résumé)

Le détail complet se trouve dans `gestion-stage-api/deploy/README.md`.

- **GitHub Actions** (`.github/workflows/ci-cd.yml` dans chaque dépôt), sur les PR et pushes vers `main` et `develop`.
  - API :
    - syntaxe PHP, `composer audit` ;
    - tests de bout en bout sur PostgreSQL ;
    - Semgrep et Gitleaks ;
    - SonarQube ;
    - construction de l'image Docker, avec vérification que l'admin est créé puis conservé après redémarrage.
  - Front :
    - build de production, `npm audit` ;
    - tests navigateur Playwright sur le build (ordinateur et mobile) ;
    - Semgrep et Gitleaks ;
    - image Docker.
- **Environnements :**
  - `develop` → **préproduction** : bandeau « Préproduction », site non indexé (`INDEXATION=non`), emails redirigés vers `MAIL_ALWAYS_TO` ;
  - `main` → **production**.
- **Hébergement :** VPS + **Dokploy** (Traefik/HTTPS).
  - Services de l'API : `nimbajobs-api`, `nimbajobs-worker` (emails) et `nimbajobs-scheduler` (préfixés : le réseau de Dokploy est partagé avec les autres projets du serveur).
  - Le front tourne sur un serveur Node (port 8080).
  - PostgreSQL est géré par Dokploy.
- **Déploiement :** il n'a lieu que si toutes les étapes de la CI sont vertes et si `DEPLOY_ACTIVE` (ou `DEPLOY_PREPROD_ACTIVE`) vaut `true`.
- **Compte admin en production :** créé au démarrage du conteneur par `admin:assurer` (variables `ADMIN_EMAIL` / `ADMIN_PASSWORD`). Un admin existant n'est jamais modifié.

---

## 7. Ce qui est fait

### Socle

- **Comptes et connexion :**
  - inscription candidat (trois profils : étudiant, jeune diplômé, professionnel) ;
  - inscription entreprise en 3 étapes ;
  - connexion JWT + **OTP par email** ;
  - mot de passe oublié par code ;
  - acceptation des CGU versionnées ;
  - export des données et suppression du compte (RGPD).
- **Entreprises (KYC) :**
  - dépôt des pièces (RCCM, NIF, pièce d'identité, mandat…) ;
  - circuit de validation par l'admin (demande de compléments, refus, historique) ;
  - badge « Entreprise vérifiée » ;
  - purge automatique des pièces.
- **Offres :**
  - types stage, emploi, alternance, freelance ;
  - pays, ville, mode (sur site, hybride, télétravail), devise ;
  - publication, expiration ;
  - pages publiques partageables (WhatsApp, LinkedIn).
- **Candidatures :**
  - lettre + CV PDF (ou CV enregistré) ;
  - statuts (envoyée, consultée, entretien, acceptée, refusée) ;
  - messages entre l'entreprise et le candidat.
- **Administration :**
  - gestion des comptes, offres et candidatures ;
  - paramètres du site (textes d'accueil, FAQ, contacts, logo, réseaux).
- **Qualité et sécurité :**
  - limites de débit, en-têtes de sécurité ;
  - Sentry (facultatif) ;
  - SonarQube, Semgrep, Gitleaks ;
  - accessibilité (contrastes, navigation clavier).

### Évolutions livrées (numérotation du plan d'amélioration)

| N° | Fonctionnalité | Détails |
|---|---|---|
| 1 | **Recommandations et alertes email** | Offres recommandées selon le profil (tableau de bord). Email quotidien des nouvelles offres pertinentes, désinscription en un clic (lien signé) |
| 2 | **SEO** | SSR hybride : pages publiques rendues côté serveur, balises meta et Open Graph, données structurées `JobPosting`/`Organization`, `sitemap.xml`, `robots.txt` |
| 4 | **Générateur de CV** | Saisie des expériences, formations, langues et liens. Deux modèles (classique, moderne). Aperçu en direct, PDF, utilisation directe pour postuler |
| 5 | **Suivi de stage** | Dossier ouvert à l'acceptation d'une candidature. Convention à compléter et à valider par les deux parties, PDF. Suivis et commentaires, évaluation finale. **Attestation PDF avec code de vérification** public (`/verifier/:code`) |
| 5 bis | **Emploi et freelance** | Même dossier selon la nature : contrat (CDI, CDD, intérim…) pour l'emploi, mission pour le freelance. Documents adaptés (embauche, mission, certificat de travail) |
| 10 | **Préproduction** | Branche `develop`, environnement dédié, admin garanti, emails redirigés, site non indexé |
| 15 | **Avis sur les entreprises** | Le candidat note l'entreprise une fois son dossier terminé (note, 4 critères, commentaire). Publication après modération par l'admin, réponse publique unique de l'entreprise, moyenne et avis anonymes sur la page publique |
| 18 | **Tableau de bord d'impact** | Administration > Impact : placements, délai moyen de recrutement, taux d'acceptation, satisfaction, répartitions par pays, filière, profil et genre, évolution sur 12 mois |
| — | **Pays dans le KYC entreprise** | Pays du siège obligatoire à l'inscription et dans le dossier, affiché à l'admin et sur la page publique |
| 11 | **Front allégé** | Chargement initial de 840 à 484 kB (transfert 175 → 129 kB) : JavaScript de Bootstrap retiré (inutilisé), Bootstrap, Remix Icon et le thème de base réduits aux classes réellement utilisées (`npm run css:alleger`) |
| 13 | **Tests navigateur (Playwright)** | Accueil, langue, thème, connexion avec code, inscription entreprise, pages publiques, administration (accès, impact, modération). Lancés dans la CI |
| 12 | **Anglais + mode sombre/clair** | Bouton FR/EN et bouton de thème (auto, clair, sombre). Traduits : pages publiques, connexion, inscriptions, mot de passe oublié, menus des espaces, libellés partagés |
| Premium 2.1 | **Respect du candidat : clôture et réponse automatique** | Date limite de candidature facultative (par défaut la date de début ; pour une bourse, la date de fin). Clôture manuelle définitive (`POST offre/{id}/cloturer`). Candidatures closes : l'entreprise est prévenue et a 7 jours (et 7 jours après un entretien) ; ensuite les candidatures sans réponse passent en `cloturee` avec un email poli au candidat (`candidatures:cloturer`, toutes les heures). Ces réponses automatiques ne comptent pas comme des réponses de l'entreprise (`repondue_le` reste vide). Petit boulot commencé : les personnes non retenues sont prévenues. Offre supprimée : les candidats sans réponse sont prévenus avant. Alerte des candidatures sans réponse depuis plus de 10 jours (`GET entreprise/me/candidatures/en-retard`, `candidatures_en_retard_count` dans « Mes offres », `en_attente_depuis` sur chaque candidature) |
| Premium 2.2 | **Respect du candidat : réactivité** | « Répond à 92 % des candidatures, en 4 jours en moyenne » sur la page publique de l'entreprise, la page de l'offre, le tableau de bord (`GET entreprise/me/reactivite`) et le back-office (colonne et filtre « Ne répond pas », moins de 50 %). Candidatures des 6 derniers mois reçues après la mise en ligne (`parametres.reactivite_depuis`), petits boulots exclus ; une candidature compte quand l'entreprise a répondu (entretien ou décision) ou aurait dû (réponse automatique, ou plus de 10 jours sans réponse) ; affiché à partir de 5. Badge « Répond à ses candidats » : au moins 80 % et 10 jours au plus. Rappel groupé par email des candidats sans réponse depuis 7 jours, au plus tous les 3 jours (`candidatures:rappeler`, chaque jour à 9 h) |
| Premium 3.1 | **Base premium : offres, crédits et pass** | Gratuit : 3 offres ouvertes en même temps (date de fin non passée, offre non retirée), petits boulots illimités ; au-delà, 1 crédit par offre (`utiliser_credit`, erreurs 422 `limite_offres` et `credit_a_confirmer`), même règle quand on rouvre une offre expirée. Crédits en packs, valables 12 mois. Pass Pro et Pass Entreprise de 6 ou 12 mois : offres illimitées et crédits inclus chaque mois. Prix, packs, devise et numéros Orange Money / MTN réglés dans Paramètres (rien n'est en vente tant qu'aucun prix n'est saisi). Paiement : demande avec référence NJ-XXXXX (`POST entreprise/me/demandes`), « J'ai payé » avec le numéro de transaction, vérification et activation par l'admin (`/admin/abonnements`), qui peut aussi refuser avec motif, offrir, prolonger ou arrêter un pass ; journal de chaque action, rien n'est supprimé. Rappels 7 jours et 1 jour avant la fin, puis retour à Gratuit sans perte de données (`abonnements:rappeler`, chaque jour à 8 h) |
| Premium 3.2 | **Mise en avant « À la une »** | 2 crédits pour 7 jours (`POST entreprise/me/offres/{id}/a-la-une`), offre en ligne qui accepte encore des candidatures, petits boulots exclus. 3 offres au plus à la une en même temps sur tout le site, sans file d'attente (422 `places_pleines` avec la date de la prochaine place libre, `credits_insuffisants`, `deja_a_la_une`, `non_eligible`) ; places et solde : `GET entreprise/me/a-la-une`. Badge « À la une » (`a_la_une`) et tri en tête des listes d'offres. Fin automatique après 7 jours, ou plus tôt si l'offre expire, est clôturée ou retirée, sans remboursement (`a-la-une:terminer`, toutes les heures). L'admin peut retirer une offre de la une avec un motif envoyé à l'entreprise : les 2 crédits sont rendus (`POST admin/offres/{id}/retirer-une`). Emails de début et de fin, journal de l'entreprise, lignes jamais supprimées (`mises_en_avant`) |
| Premium 4.1 | **Membres et rôles** | Le propriétaire (créateur du compte) a tous les droits et ne peut pas être retiré. Il invite des collègues par email (`POST entreprise/me/membres` : email, prénom, nom, rôle) ; lien valable 7 jours (`GET/POST public/invitations/{jeton}`), la personne choisit son mot de passe puis se connecte normalement avec le code email. Email déjà utilisé par un candidat ou une autre entreprise refusé. Rôles prêts : Administrateur (tout sauf abonnement et paiements), Recruteur (publier, voir les candidatures, décider), Lecteur (voir seulement) ; droits du compte connecté : `GET entreprise/me/droits`. Le middleware `droits.membre` vérifie les droits à chaque requête (403 `permission_refusee`) ; un membre retiré perd l'accès tout de suite (403 `acces_retire`), rien n'est supprimé et il peut être réinvité. Places en plus du propriétaire : Gratuit 1, Pass Pro 5, Pass Entreprise 20 ; à la fin d'un pass, les membres en trop passent en lecture seule et le propriétaire choisit qui garde ses droits (`PUT entreprise/me/membres/{id}/lecture-seule`). Fiche admin : liste des membres et coupure d'accès avec motif (`GET admin/entreprises/{userId}/membres`, `POST admin/membres/{id}/retirer`). Emails : invitation, accès retiré, invitation acceptée (au propriétaire) |
| Premium 4.2 | **Rôles personnalisés** | Section « Rôles » de la page Membres : les rôles prêts à l'emploi restent non modifiables ; l'entreprise crée ses rôles avec un nom (2 à 40 caractères, unique, différent des rôles prêts) et des permissions cochées (`POST entreprise/me/roles`, `PUT/DELETE entreprise/me/roles/{id}`), 10 au plus. « Décider » entraîne « Voir les candidatures ». Valeur enregistrée sur le membre : `perso-{id}` ; une modification s'applique tout de suite (droits vérifiés à chaque requête). Suppression refusée tant que le rôle est donné à un membre actif ou à une invitation en cours. Un membre ne crée, ne modifie ni ne donne un rôle qui a plus de droits que les siens ; « Gérer l'abonnement et les paiements » : propriétaire seulement. Journal de l'entreprise (`role_cree`, `role_modifie`, `role_supprime`, avec l'auteur) ; fiche admin : rôles et permissions en lecture. Toutes les formules |
| Premium 5.1 | **Historique d'activité infalsifiable** | Table `historique_activites` : chaque action importante réussie d'un compte entreprise est notée par le middleware `historique` d'après le nom de la route (offres, candidatures, petits boulots, stages, équipe et rôles, abonnement, profil et dossier), plus la connexion, l'arrivée d'un membre et les actions de notre équipe (paiement validé, pass offert, accès coupé). Chaque ligne recopie la personne (nom, email, rôle à ce moment ; email de l'admin jamais montré), l'objet (titre gardé même après suppression) et les détails (avant → après). Pas d'adresse IP. Lignes jamais modifiées ni supprimées : garde-fou du modèle et déclencheur PostgreSQL (seule la suppression du compte entreprise efface ses lignes) ; chaque ligne porte l'empreinte SHA-256 de la précédente (`Historique::empreinteDe`). Page `GET entreprise/me/historique` (permission « Voir l'historique », donnée au propriétaire et à l'Administrateur) : filtres personne, type, du/au, recherche, 50 par page |
| Premium 5.2 | **Historique : formule, export et contrôle** | Tout est enregistré pour toutes les entreprises ; la formule Gratuit voit les 90 derniers jours (`limite_jours`, `lignes_masquees`), les Pass voient tout l'historique. Export CSV (Pass, permission « Voir l'historique ») de la liste filtrée : `GET entreprise/me/historique/export`, un an au plus (par défaut la dernière année, 422 au-delà, 403 `pass_requis` sans pass), séparateur « ; », BOM pour Excel, cellules commençant par = + - @ neutralisées. Admin : historique complet sur la fiche entreprise (`GET admin/entreprises/{userId}/historique`) et contrôle de la chaîne d'empreintes (`GET admin/entreprises/{userId}/historique/verifier` : intacte, lignes vérifiées, première ligne en cause et raison) |
| Nos formules | **Tarifs sur le site public** | `GET public/tarifs` (sans connexion) : avantages de chaque formule (offres ouvertes, membres, historique, export, crédits de mise en avant par mois, rôles personnalisés), prix des pass 6 et 12 mois et packs de crédits saisis par l'admin, opérateurs de paiement disponibles. Les numéros de paiement et le titulaire ne sont jamais renvoyés (seulement une fois connecté, `GET entreprise/me/abonnement`). Front : section « Nos formules » de l'accueil et page `/tarifs` |
| 6.1 | **Recrutement en équipe** | Notes internes : `GET/POST candidature/{id}/notes`, `PUT/DELETE notes-candidature/{note}` (droit « candidatures », entreprise de l'offre seulement, modifiables 15 minutes par leur auteur puis figées, jamais renvoyées au candidat ni à l'admin, `notes_count` dans `offrescandidature/{id}`). Modèles de messages : `entreprise/me/modeles-messages` (droit « décider » ; statut entretien, acceptée ou refusée ; variables {prenom}, {offre}, {entreprise} remplacées dans le navigateur ; Gratuit 3, pass 20, rien n'est supprimé à la fin d'un pass). CV anonyme : `offres.cv_anonyme` ; tant qu'aucun entretien n'est programmé, nom, contacts, âge, CV et lettre sont cachés à l'entreprise (`anonyme`, `libelle_anonyme`), aussi dans l'historique ; l'option ne se retire plus après la première candidature. Email au candidat quand l'entretien est programmé ou déplacé, en cas de refus, et à l'acceptation sans dossier (avec le message de l'entreprise) |
| 6.2 | **Entretiens : modes, agenda, réponse** | `PUT candidature/{id}/statut` accepte `mode_entretien` (sur_place : adresse dans `lieu_entretien` ; telephone : numéro dans `lieu_entretien` ; lien : `lien_entretien` en https) et `duree_entretien` (30, 45 ou 60, 30 par défaut) ; sans mode, « sur place » comme avant. L'email d'invitation joint un fichier `.ics` ; `GET candidature/{id}/entretien.ics` (candidat, entreprise, admin). `PUT candidature/{id}/entretien/reponse` (candidat) : `confirme` ou `autre_creneau` + disponibilités ; l'entreprise reçoit un email, l'historique note l'action au nom de la plateforme. Un entretien déplacé ou changé efface la réponse. Commande `entretiens:rappeler` (toutes les heures) : rappel une seule fois, entre 1 h et 24 h avant, au candidat et à l'entreprise, sauf si un autre créneau est demandé |
| 6.3 | **Visio des entretiens (LiveKit)** | Mode `visio` dans `PUT candidature/{id}/statut` (ni lieu ni lien ; refusé si `LIVEKIT_URL`, `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET` manquent). `GET candidature/{id}/visio` et `POST candidature/{id}/visio/jeton` : personne candidate ou membres avec le droit « candidatures » (pas l'admin), salle ouverte de 15 min avant à 1 h après la fin prévue ; jeton LiveKit HS256 signé par l'API. `POST livekit/webhook` (signé) note la première arrivée de chaque côté et la fin de la salle. Commande `visios:historiser` (toutes les 15 min) : action `visio_terminee` avec début, fin et durée, une seule fois. Aucun enregistrement. Déploiement : `deploy/livekit/docker-compose.yml`, section 5 ter de `deploy/README.md` |
| 7.1 | **Compétences confirmées et expériences vérifiées** | `POST stages/{id}/evaluation` accepte `competences` (5 au plus, 40 caractères chacune) ; `PUT petits-boulots/reponses/{id}/terminer` accepte `competences` (3 au plus) et `recommande`. Le détail d'un dossier et les réponses retenues donnent `competences_proposees` (compétences du profil). Une expérience vérifiée (`experiences_verifiees`) est créée à la clôture, seulement si l'entreprise est validée ou si la personne qui publie le petit boulot a son identité vérifiée ; un email l'annonce et l'historique note `competences_confirmees`. La migration rattrape les dossiers évalués et petits boulots terminés (sans compétences). `GET experiences-verifiees` et `PUT experiences-verifiees/{id}` (candidat : masquer ou afficher, rien d'autre). Le dossier de candidature montre au recruteur les expériences non masquées (`user.experiences_verifiees`). Profil métier : `metier`, `annees_experience`, `quartier`, `presentation_courte` (300) |
| 7.2 | **Passeport de compétences public** | `GET passeport` (créé à la première ouverture, désactivé, code de 10 caractères sans 0/O/1/I/L ; renvoie les réglages, l'aperçu et `qr_svg`), `PUT passeport` (`actif`, `blocs` parmi metier, experiences, competences, langues, disponibilite, ville ; `nom_complet` ; `telephone`), `POST passeport/nouveau-lien` (l'ancien lien et l'ancien QR ne marchent plus), `GET passeport/pdf` (A5 avec QR, seulement si actif). Public : `GET public/passeport/{code}` (404 si désactivé ou compte bloqué ; en-tête `X-Robots-Tag: noindex, nofollow`). Prénom + initiale par défaut ; jamais l'âge, le genre, l'email, le quartier ni l'adresse ; téléphone seulement si choisi ; expériences masquées exclues. QR dessiné en SVG avec `chillerlan/php-qrcode` 6.0.1 (sans extension GD) |
| 8.1 | **NimbaJobs Bureau : clients et dossiers** | `GET/POST bureau/clients`, `GET/PUT/DELETE bureau/clients/{id}` (client sans compte ; supprimable seulement sans dossier). `GET/POST bureau/dossiers`, `GET/PUT bureau/dossiers/{id}` : numéro par entreprise (#1, #2…), client facultatif (dossier interne), responsable = propriétaire ou membre actif, échéance, statut ouvert / en_attente / termine / archive (archivés masqués par défaut ; filtres statut, client_id, responsable=moi\|id, q sur titre ou #numéro ; pas de suppression). Formule Gratuite : 10 dossiers ouverts ou en attente à la fois (422 `limite_dossiers` à la création ou à la réouverture). Permissions `bureau` (voir) et `bureau_gerer` (gérer entraîne voir) : Administrateur les deux, Lecteur voir. Historique : catégorie `bureau`, actions bureau_client_cree / modifie / supprime, bureau_dossier_cree / modifie / statut |
| 8.2 | **NimbaJobs Bureau : documents** | `GET/POST bureau/dossiers/{id}/documents` (champ `fichier` : PDF, JPG, PNG, Word, Excel, 10 Mo au plus ; disque privé, jamais d'adresse publique ; même nom dans le dossier, casse ignorée = nouvelle version), `GET bureau/documents/{id}/telecharger?version=n`, `PUT bureau/documents/{id}/corbeille` et `/restaurer`, `GET bureau/corbeille`, `DELETE bureau/documents/{id}` (depuis la corbeille, propriétaire seulement). Espace (toutes les versions, corbeille comprise) : Gratuit 200 Mo, Pass Pro 2 Go, Pass Entreprise 10 Go (422 `stockage_plein`). Dossier archivé : plus d'ajout. Lien client : `POST/DELETE bureau/dossiers/{id}/lien-depot` (jeton de 48 caractères montré une seule fois, haché en base, 7 jours, 20 fichiers au plus, un nouveau lien désactive l'ancien) ; public `GET/POST public/depot/{jeton}` (le client ne voit pas les documents du dossier ; un email au responsable, ou au propriétaire, au plus un par heure). Historique : bureau_document_ajoute / depose_client / corbeille / restaure / supprime, bureau_lien_depot_cree / desactive |
| 8.3 | **NimbaJobs Bureau : tâches et modèles** | `GET/POST bureau/taches` (filtres dossier_id, assigne=moi\|id, etat=a_faire\|fait\|toutes), `PUT/DELETE bureau/taches/{id}`, `PUT bureau/taches/{id}/fait` (`gérer`, ou la personne à qui la tâche est confiée). Tâche liée à un dossier (pas archivé) ou libre, personne de l'équipe, échéance. Rappel `bureau:rappeler-taches` chaque jour à 07:00 : un email groupé par personne (tâches en retard, du jour et du lendemain), jamais deux le même jour (table `bureau_rappels_taches`), anciens membres exclus. Modèles : `GET bureau/modeles` (10 modèles prêts dans 6 secteurs : comptabilité, immobilier, transit, BTP, recrutement, ONG) ; `POST/PUT/DELETE bureau/modeles` personnalisés avec un pass (20 au plus, 30 tâches chacun ; pass terminé : visibles, ni utilisés ni modifiés, suppression possible). `POST bureau/dossiers` accepte `modele` (`pret:cle` ou `perso:id`) : ses tâches sont créées, confiées au responsable (sinon à qui crée le dossier), échéance = création + jours. Historique : bureau_tache_creee / faite / supprimee, bureau_modele_cree / modifie / supprime |
| 9 | **Départs, absences, tableau du patron** | Départ : `GET entreprise/me/membres/{id}/passation` (dossiers en cours et tâches à faire de la personne) ; `POST entreprise/me/membres/{id}/retirer` exige `reprendre_par` (personne de l'équipe) dès qu'il reste quelque chose (422 `passation_requise`), transfère avant le retrait (dossiers terminés et tâches faites inchangés), action d'historique `passation` ; retrait par l'admin de la plateforme : tout revient au propriétaire. Absences : `GET/POST bureau/absences`, `DELETE bureau/absences/{id}` (chacun pour soi, propriétaire et droit `membres` pour tous ; congé, maladie, mission, formation, autre ; pas de chevauchement ; remplaçant facultatif) ; `Bureau::equipe` donne `absent_jusqu_au` ; le rappel du matin n'est pas envoyé à la personne absente, ses tâches vont à qui la remplace. Tableau : `GET bureau/tableau` (droit `membres`) : totaux (dossiers en cours, en retard, sans responsable, tâches, clients, absents), par personne (dossiers, tâches, retards, clients suivis seule, part du travail, absence dans les 14 jours) et score de dépendance = part du travail en cours de la personne la plus chargée (faible < 40, moyen ≤ 60, fort > 60 ; rien sous 5 éléments ou seul) |
| 11.1 | **Statistiques d'offre et CVthèque** | Vues : `POST public/offres/{id}/vue` (appelé par le navigateur sur la page de l'offre ; robots ignorés ; une fois par jour et par navigateur grâce à une empreinte en cache qui disparaît à minuit ; table `offre_vues` = un compteur par offre et par jour, rien sur les visiteurs). `GET entreprise/me/offres/{id}/statistiques` (droit `candidatures`) : vues, candidatures, taux (à partir de 20 vues), statuts ; avec un pass, en plus les 30 derniers jours et les vues par jour pendant et hors mise à la une. `GET entreprise/me/offres` donne `vues_total`. CVthèque : le candidat choisit d'y figurer (`GET/PUT cvtheque`, désactivé par défaut, métier, domaine ou compétences demandés) et voit les entreprises qui l'ont contacté (90 jours). `GET entreprise/me/cvtheque` (droit `candidatures`) : Gratuit = nombre de profils seulement ; pass = recherche (q sur métier, domaine, filière, présentation, compétences ; ville, pays, type de profil, expériences vérifiées), fiche « Prénom N. » sans email, téléphone, adresse, âge, genre ni CV. `POST entreprise/me/cvtheque/{userId}/contacter` (droit `decider`) : message de 20 à 1000 caractères, offre facultative, email au candidat avec l'adresse du compte entreprise pour répondre ; 30 contacts par 30 jours (Pass Pro), 100 (Pass Entreprise) ; même personne pas avant 30 jours. Historique : `cvtheque_contact` |
| 11.2 | **Candidat Plus et parrainage** | Plus ne donne jamais de priorité dans les candidatures : alertes des nouvelles offres dans l'heure (commande `alertes:plus`, de 8 h à 21 h), modèle de CV « elegant » (aperçu pour tous ; enregistrement réservé à Plus ; sans Plus le PDF revient au modèle classique), statistiques du profil sur 30 jours (apparitions dans la CVthèque, contacts reçus, candidatures envoyées et ouvertes). Prix : paramètres `prix_plus_3` et `prix_plus_12` (vide = pas en vente). `GET plus` : état, demande en cours, dernier refus, tarifs et numéros de paiement, statistiques. `POST plus/demande` {mois, operateur, numero_transaction} : référence NJ-XXXXX, email à l'admin, une seule demande à la fois, numéro de transaction unique. `POST plus/code` {code} : code d'une organisation, une place par personne. Les périodes s'ajoutent à la suite de la période en cours. Admin : `GET admin/plus?onglet=demandes|actifs|parrainages`, `POST admin/plus/{id}/valider|refuser` (motif), `POST admin/candidats/{userId}/plus` {mois, motif}, `POST admin/parrainages` {nom_organisation, type ong|ecole|autre, email_contact, places, mois 1|3|6|12, expire_le}, `PUT admin/parrainages/{id}`. Suivi public `GET public/parrainages/{jeton}` (jeton secret de 40 caractères remis à l'organisation) : places, utilisées, actives ; résultats des candidatures (envoyées, ouvertes, entretiens, acceptées) seulement à partir de 3 jeunes ; aucun nom ni email. Tables `abonnements_plus`, `parrainages`, `cvtheque_apparitions` |
| 12 | **Rapport d'impact public et espace Établissements** | `GET public/impact` (404 tant que le paramètre `impact_public` est faux ; cache 1 h) : candidats inscrits, entreprises vérifiées, offres publiées, candidatures, personnes placées, petits boulots terminés, expériences vérifiées, taux de vraie réponse (candidatures de 12 mois vieilles de 10 jours, réponses automatiques exclues, à partir de 5), délai moyen, part des femmes placées (à partir de 20), placements par pays (moins de 5 = « Autres pays »), 12 derniers mois. Établissements : l'admin crée (`GET/POST admin/etablissements`, `PUT admin/etablissements/{id}`, `POST admin/etablissements/{id}/nouveau-lien`) un établissement avec un code de 8 caractères pour les étudiants et un lien d'espace secret (jeton de 40 caractères). Candidat : `GET/PUT/DELETE etablissement` {code}. Espace `GET public/etablissements/{jeton}` : nombre d'étudiants rattachés ; à partir de 3, sur 12 mois : CV, CVthèque, personnes qui ont postulé, candidatures, entretiens, personnes placées (par nature), expériences vérifiées, petits boulots terminés, filières (moins de 3 = « Autres filières ») ; jamais de nom ni d'email. Table `etablissements`, colonnes `profiles.etablissement_id` et `etablissement_depuis` |

---

## 8. Ce qui reste à faire

Ordre de priorité proposé :

| N° | Chantier | Ce qu'il faut faire |
|---|---|---|
| 12 (suite) | Traduction complète | Passer au pipe `t` les écrans internes des espaces (tableaux de bord, profil, CV, dossiers, admin), les titres de page (`Seo`) et les notifications (toasts). Traduire les messages d'erreur de l'API selon `Accept-Language` (fichiers `lang/` de Laravel). Prévoir une version anglaise des textes modifiés par l'admin |
| 7 | **WhatsApp** | Notifications (code, statut de candidature) via l'API WhatsApp Business |
| 16 | **Monétisation** | Offres mises en avant, abonnements entreprise (à définir) |
| 17 | **Mobile Money** | Paiement (Orange Money, MTN MoMo…) pour la monétisation |
| 6 | Espace université | **Abandon proposé** : les écoles n'utiliseront pas l'application. À confirmer |

Petites dettes connues :

- `serve.bat` contourne les avertissements PHP 8.5 ; à supprimer après `composer update laravel/framework`.
- La traduction automatique ne couvre pas les phrases mêlées à des variables : elles sont découpées en morceaux (« Du », « au »…).

---

## 9. Pour une IA qui reprend le projet

- Lire d'abord ce fichier, puis `deploy/README.md` (API), `routes/api.php` et `src/app/app.routes.ts`.
- Respecter les conventions de la section 5, notamment les couleurs du thème et le pipe `t`.
- Toute nouvelle fonctionnalité de l'API doit être ajoutée à `scripts/test-api.mjs`.
- Ne jamais committer `.env`, ni d'information personnelle ou de secret dans les commits et les PR.
- Travailler sur une branche issue de `develop` et ouvrir la PR vers `develop`.
