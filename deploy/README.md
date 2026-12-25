# Mise en production — Dokploy (VPS Hostinger ou autre)

Architecture sur un seul domaine (`https://votre-domaine.com`) :

```
Internet ─► Traefik (Dokploy, HTTPS Let's Encrypt)
              ├─ /api/...  ─► service "nimbajobs-api" (dépôt GestionStage-api, docker-compose.prod.yml)
              │               + service "nimbajobs-worker" (emails en arrière-plan, codes en priorité)
              │               + service "nimbajobs-scheduler" (tâches planifiées, même image)
              │               + volume "fichiers"   (pièces KYC, CV : conservés entre déploiements)
              └─ le reste   ─► application "front" (dépôt GestionStage, Dockerfile, serveur Node :
                              pages publiques rendues côté serveur, /sitemap.xml, /robots.txt)
           PostgreSQL 16 ─► service Database de Dokploy (sauvegardes automatiques)
```

## 1. Ce que vérifie la CI (GitHub Actions)

Sur chaque pull request vers `main` et chaque push sur `main` :

| Étape | API | Front |
|---|---|---|
| Qualité | syntaxe PHP, `composer audit` | build de production, `npm audit` (dépendances livrées) |
| Tests | PostgreSQL 16, tests de bout en bout (`scripts/test-api.mjs`) | — |
| Sécurité | Semgrep + Gitleaks (tout l'historique) | Semgrep + Gitleaks |
| SonarQube | quality gate (dès que configuré) | quality gate |
| Image Docker | l'image se construit et répond sur `/up` | l'image se construit et sert l'application |
| Déploiement | appel à l'API Dokploy | appel à l'API Dokploy |

Le déploiement n'a lieu **que** sur un push sur `main`, si **toutes** les étapes sont
vertes et si la variable `DEPLOY_ACTIVE` vaut `true`.

## 2. Branches et environnements

| Branche | Environnement | Adresse |
|---|---|---|
| `develop` | **Préproduction** : chaque fusion y est testée d'abord | `https://preprod.votre-domaine.com` |
| `main` | **Production** | `https://votre-domaine.com` |

Cycle : branche de travail → PR vers `develop` (CI) → test sur la préproduction →
PR de `develop` vers `main` (CI) → production. Créer `develop` une fois depuis `main` dans
chaque dépôt (`git checkout main && git checkout -b develop && git push -u origin develop`).

## 2 bis. Protéger `main` et `develop` (dans chaque dépôt)

**Settings → Rules → Rulesets → New branch ruleset** : *Active*, cibles *default branch* et `develop`,
cocher *Restrict deletions*, *Block force pushes*, *Require a pull request before merging*,
*Require status checks to pass* (ajouter toutes les étapes ci-dessus, visibles après une
première exécution) et *Require branches to be up to date*. Liste de contournement vide.

## 3. VPS et Dokploy

1. VPS Ubuntu 24.04 avec **au moins 4 Go de RAM** (8 Go si SonarQube tourne sur le même VPS).
   Chez Hostinger, un modèle de VPS avec Dokploy préinstallé existe ; sinon installer Dokploy
   en suivant https://docs.dokploy.com.
2. Ouvrir l'interface Dokploy (port 3000), créer le compte administrateur, puis **mettre
   Dokploy lui-même derrière un domaine en HTTPS** (ex. `dokploy.votre-domaine.com`).
3. DNS du domaine : enregistrement **A** `votre-domaine.com` (et `dokploy.`, `sonar.` si
   utilisés) vers l'IP du VPS.
4. Relier GitHub : *Settings → Git → GitHub* (application GitHub de Dokploy, accès aux deux dépôts).
5. Créer un **projet** « EmploiStage ».

## 4. Base de données

*Projet → Create Service → Database → PostgreSQL 16* : base `gestion_stage`, utilisateur
`gestion_stage`, mot de passe fort. **Ne pas l'exposer** publiquement.
*Backups* : planifier une sauvegarde quotidienne vers un stockage S3 (Backblaze, Cloudflare R2…).

## 5. API (service Docker Compose)

*Create Service → Compose* :
- Provider : GitHub, dépôt `GestionStage-api`, branche `main`, fichier `docker-compose.prod.yml`.
- **Auto Deploy : désactivé** (c'est la CI qui déclenche le déploiement après les vérifications).
- *Environment* : coller `deploy/.env.production.example` et le compléter.
  - `APP_KEY` : `php artisan key:generate --show` (en local)
  - `JWT_SECRET` : `php artisan jwt:secret --show` (en local)
  - `DB_HOST` : l'*Internal Host* de la base PostgreSQL de Dokploy
- *Domains* : service **nimbajobs-api**, hôte `votre-domaine.com`, **chemin `/api`** (sans retirer le
  préfixe : les routes Laravel commencent par `/api`), port **8080**, HTTPS activé.
- Déployer une première fois à la main (*Deploy*). Les migrations s'exécutent au démarrage.
- **Administrateur** : renseigner `ADMIN_EMAIL` (adresse réelle : le code de connexion y
  est envoyé) et `ADMIN_PASSWORD` (12 caractères minimum). À **chaque démarrage**, l'API
  crée ce compte s'il n'existe pas (`php artisan admin:assurer`, lancé par
  `deploy/entrypoint.d/60-admin.sh` après les migrations) ; un admin existant n'est jamais
  modifié. Le message apparaît dans l'onglet *Logs* du service `nimbajobs-api`. Pour réinitialiser
  le mot de passe : onglet *Terminal* du conteneur `nimbajobs-api`,
  `php artisan db:seed --class=AdminSeeder --force` (reprend `ADMIN_PASSWORD`).
- Vérifier : `https://votre-domaine.com/api/offre` répond.

Le service `nimbajobs-worker` envoie les emails en arrière-plan : s'il est arrêté, les codes à
6 chiffres ne partent plus (onglet *Logs* du service pour vérifier). Les emails en échec
définitif sont gardés 7 jours (table `failed_jobs`) ; les renvoyer avec
`php artisan queue:retry all` dans le terminal du conteneur `nimbajobs-api`.

Le volume `fichiers` (pièces KYC, CV) est conservé entre les déploiements : l'inclure dans
les sauvegardes du VPS (*Volume Backups* dans Dokploy).

## 5 ter. Visio des entretiens (LiveKit)

Service séparé : les entretiens « Sur NimbaJobs » passent par un serveur LiveKit sur le même VPS.
Aucun enregistrement n'est possible (le module d'enregistrement n'est pas installé).

1. **DNS** : ajouter un enregistrement **A** `visio` vers l'IP du VPS (sans toucher aux autres).
2. **Pare-feu du VPS** (hPanel, puis pare-feu de Dokploy/ufw s'il est actif) : ouvrir
   **7881/TCP** et **7882/UDP**. Rien d'autre (le 7881/TCP sert de repli quand l'UDP est bloqué).
3. **Clés** : dans le terminal du VPS, `docker run --rm livekit/livekit-server:v1.13.11 generate-keys`
   affiche une clé et un secret. Ne pas les copier ailleurs que dans Dokploy.
4. *Create Service → Compose* : dépôt de l'API, branche `main`, fichier `deploy/livekit/docker-compose.yml`.
   *Environment* : `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET`,
   `NIMBAJOBS_API=https://votre-domaine.com`.
   *Domains* : service **nimbajobs-visio**, hôte `visio.votre-domaine.com`, chemin `/`, port **7880**, HTTPS activé.
5. Dans l'*Environment* de l'API : `LIVEKIT_URL=wss://visio.votre-domaine.com` et les **mêmes**
   `LIVEKIT_API_KEY` / `LIVEKIT_API_SECRET`, puis redéployer l'API.
6. Vérifier : `https://visio.votre-domaine.com` répond « OK ». Tant que l'API n'a pas les trois
   variables, le mode « Visio NimbaJobs » est refusé avec un message clair.

## 6. Front (application)

*Create Service → Application* :
- Provider : GitHub, dépôt `GestionStage`, branche `main`, *Build Type* : **Dockerfile**.
- **Auto Deploy : désactivé**.
- *Domains* : hôte `votre-domaine.com`, chemin `/`, port **8080**, HTTPS activé.
- *Environment* (variables d'exécution) :
  - `SITE_URL=https://votre-domaine.com` : adresse publique (liens canoniques, aperçus de
    partage). **Obligatoire** pour le référencement : sans elle, les pages ne sont pas
    rendues par le serveur sur votre domaine (le site marche, mais Google voit une page vide).
  - `API_INTERNE=http://gestionstage-api:8080` : l'API vue depuis le front, sur le réseau
    Docker (nom fixé dans `docker-compose.prod.yml`). En secours : `https://votre-domaine.com`.
- Déployer une première fois à la main.
- Vérifier : `https://votre-domaine.com/robots.txt` et `/sitemap.xml` répondent ; le code
  source d'une offre (`Ctrl+U` sur `/offres/1`) contient le titre et le bloc `JobPosting`.

### Référencement (Google)

1. [Google Search Console](https://search.google.com/search-console) : ajouter le domaine
   (vérification par enregistrement DNS chez Hostinger).
2. *Sitemaps* : soumettre `https://votre-domaine.com/sitemap.xml`.
3. Tester une offre avec le [test des résultats enrichis](https://search.google.com/test/rich-results)
   (type « Offre d'emploi »).
Les offres expirées sont retirées du plan du site et marquées « ne pas indexer ».

## 7. Déploiement automatique depuis la CI

1. Dokploy : *Settings → Profile → API/CLI* : générer une **clé API**.
2. Relever les identifiants : `composeId` du service API et `applicationId` du front
   (visibles dans l'adresse de leur page dans Dokploy).
3. GitHub, **dans chaque dépôt**, *Settings → Secrets and variables → Actions* :

| Secret | Dépôt | Valeur |
|---|---|---|
| `DOKPLOY_URL` | les deux | ex. `https://dokploy.votre-domaine.com` |
| `DOKPLOY_API_KEY` | les deux | la clé API |
| `DOKPLOY_API_COMPOSE_ID` | API | `composeId` du service API |
| `DOKPLOY_FRONT_APPLICATION_ID` | Front | `applicationId` du front |
| `DOKPLOY_PREPROD_API_COMPOSE_ID` | API | `composeId` du service `api-preprod` (voir 7 bis) |
| `DOKPLOY_PREPROD_FRONT_APPLICATION_ID` | Front | `applicationId` de `front-preprod` |

| Variable | Valeur |
|---|---|
| `DEPLOY_ACTIVE` | `true` (tant qu'elle est absente, rien n'est déployé en production) |
| `DEPLOY_PREPROD_ACTIVE` | `true` pour déployer la préproduction à chaque push sur `develop` |

4. *Settings → Environments → production* : on peut exiger une validation manuelle
   avant chaque déploiement (*Required reviewers*).

## 7 bis. Préproduction

Même VPS, mêmes images, **tout séparé** : base, secrets, domaine, emails.

1. **DNS** : enregistrement `preprod` vers l'IP du VPS (type A, chez Hostinger).
2. **Base** : *Create Service → Database → PostgreSQL* `gestion-stage-preprod` (sauvegardes
   facultatives : données de test).
3. **API** : *Create Service → Compose* `api-preprod`, dépôt `GestionStage-api`, branche
   **`develop`**, fichier `docker-compose.prod.yml`, *Auto Deploy* désactivé.
   *Environment* : coller `deploy/.env.preproduction.example` et le compléter :
   - `APP_KEY` et `JWT_SECRET` **différents** de la production ;
   - `API_ALIAS=gestionstage-api-preprod` (sinon les deux API partagent le même nom réseau) ;
   - `MAIL_ALWAYS_TO` : adresse de l'équipe, qui reçoit **tous** les emails de la préprod
     (codes de connexion compris) : aucun vrai utilisateur n'est jamais contacté ;
   - `ADMIN_EMAIL` / `ADMIN_PASSWORD` : l'admin de préprod est créé au démarrage.
   *Domains* : `preprod.votre-domaine.com`, chemin `/api`, port 8080, HTTPS.
4. **Front** : *Create Service → Application* `front-preprod`, dépôt `GestionStage`,
   branche **`develop`**, *Dockerfile*. *Environment* :
   `SITE_URL=https://preprod.votre-domaine.com`, `API_INTERNE=http://gestionstage-api-preprod:8080`,
   `INDEXATION=non` (robots exclus et en-tête `noindex` : la préprod n'apparaît jamais dans
   Google). *Domains* : `preprod.votre-domaine.com`, chemin `/`, port 8080, HTTPS.
5. **CI** : dans chaque dépôt, secrets `DOKPLOY_PREPROD_API_COMPOSE_ID` (API) et
   `DOKPLOY_PREPROD_FRONT_APPLICATION_ID` (front), variable `DEPLOY_PREPROD_ACTIVE=true`.
   Chaque push sur `develop` redéploie alors la préproduction si toutes les vérifications passent.

Un bandeau orange « Préproduction » s'affiche en haut de chaque page (l'API répond
`APP_ENV=staging`) : impossible de la confondre avec la production.

## 8. SonarQube (facultatif mais recommandé)

`deploy/sonarqube/docker-compose.yml` peut être déployé dans Dokploy (*Compose*, domaine
`sonar.votre-domaine.com`, port 9000). Prérequis sur le VPS (une fois) :
`echo "vm.max_map_count=524288" | sudo tee /etc/sysctl.d/99-sonarqube.conf && sudo sysctl --system`.
Ensuite : changer le mot de passe `admin`, créer les projets `gestionstage-api` et
`gestionstage-front`, générer un jeton, et ajouter dans les deux dépôts les secrets
`SONAR_HOST_URL` et `SONAR_TOKEN`.

## 9. Emails

Ajouter le domaine dans Brevo (*Senders, Domains*) et créer chez le registrar les
enregistrements **SPF**, **DKIM** et **DMARC** indiqués par Brevo. Sans cela, les emails
(codes à 6 chiffres) risquent de tomber en spam.

## 10. Surveillance

**Erreurs (Sentry)** — compte gratuit sur sentry.io, puis deux projets :
- *Laravel* (API) : copier la clé (DSN) dans la variable `SENTRY_LARAVEL_DSN` du service API ;
- *Angular* (front) : copier sa clé dans l'argument de construction `SENTRY_DSN` de
  l'application front (*Advanced → Build-time Arguments*), puis redéployer.
Sans clé, rien n'est envoyé (et le front ne télécharge même pas Sentry). Aucune donnée
personnelle n'est transmise (pas d'IP, pas d'email, pas de contenu de formulaire).

**Disponibilité (Uptime Kuma)** — *Create Service → Template → Uptime Kuma* dans Dokploy
(domaine ex. `status.votre-domaine.com`), puis ajouter des sondes HTTP toutes les minutes :

| Sonde | Adresse | Attendu |
|---|---|---|
| Site | `https://votre-domaine.com/` | 200 |
| API (base + emails) | `https://votre-domaine.com/api/sante` | 200 (`503` si la base ne répond pas ou si des codes à 6 chiffres attendent depuis plus de 2 min : worker arrêté) |
| Certificat HTTPS | sonde du site, option *expiration du certificat* | alerte 14 jours avant |

Notifications : email, Telegram ou WhatsApp (via un service compatible) selon tes préférences.
Idéalement, héberger Uptime Kuma **ailleurs** que sur le VPS surveillé (un petit second VPS
ou un service externe), sinon une panne du VPS coupe aussi la surveillance.

## Retour arrière

Dans Dokploy, onglet *Deployments* du service : redéployer une version précédente.
Une migration déjà appliquée n'est pas annulée automatiquement.
