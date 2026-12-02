# CI/CD — vérifications et déploiement sur le VPS

Les deux dépôts (**GestionStage-api** et **GestionStage**) ont un workflow
`.github/workflows/ci-cd.yml`, lancé sur **chaque pull request vers `main`**
et **chaque push sur `main`**.

| Étape | API | Front | Bloquant |
|---|---|---|---|
| Qualité | syntaxe PHP, `composer audit` | build de production, `npm audit` (dépendances livrées) | oui |
| Tests | PostgreSQL 16, migrations, tests de bout en bout (`scripts/test-api.mjs`) | — | oui |
| Sécurité | Semgrep (`p/php`, `p/secrets`) + Gitleaks (tout l'historique) | Semgrep (`p/typescript`, `p/secrets`) + Gitleaks | oui |
| SonarQube | quality gate | quality gate | oui, dès que configuré |
| Déploiement | rsync + migrations + bascule sans coupure | rsync + bascule sans coupure | seulement push sur `main`, tout vert, `DEPLOY_ACTIVE=true` |

## 1. Protéger `main` (obligatoire, à faire dans chaque dépôt)

Sans cette étape, la CI s'exécute mais n'empêche pas un push direct.

**Settings → Rules → Rulesets → New ruleset → New branch ruleset**
- Nom : `Protection de main`, *Enforcement status* : **Active**
- *Target branches* : **Add target → Include default branch**
- Cocher :
  - **Restrict deletions**
  - **Block force pushes**
  - **Require a pull request before merging**
  - **Require status checks to pass** → *Add checks* :
    - API : `Qualité (syntaxe, dépendances)`, `Tests API (PostgreSQL)`, `Sécurité (Semgrep, Gitleaks)`, `SonarQube (quality gate)`
    - Front : `Build de production`, `Sécurité (Semgrep, Gitleaks)`, `SonarQube (quality gate)`
    - (les noms n'apparaissent qu'après une première exécution de la CI : ouvrir d'abord la PR)
  - **Require branches to be up to date before merging**
- *Bypass list* : vide (même l'administrateur passe par une PR).

## 2. SonarQube

**Option A — sur le VPS** (gratuit, dépôts privés OK) : `deploy/sonarqube/docker-compose.yml`
(2 Go de RAM libres minimum). Puis dans SonarQube :
1. changer le mot de passe `admin` ;
2. créer les projets `gestionstage-api` et `gestionstage-front` (*Create project → Manually*) ;
3. *My Account → Security* : générer un jeton de type **Global Analysis Token**.

**Option B — SonarQube Cloud** (sonarcloud.io) : gratuit pour les dépôts publics
seulement ; payant pour des dépôts privés.

Secrets à ajouter dans **les deux dépôts** :
| Secret | Valeur |
|---|---|
| `SONAR_HOST_URL` | ex. `https://sonar.votre-domaine` |
| `SONAR_TOKEN` | le jeton généré |

Tant que ces secrets sont absents, l'étape SonarQube affiche un avertissement et passe.

## 3. Préparer le VPS (une fois)

Ubuntu 24.04 : Nginx, PHP 8.3 (`php8.3-fpm php8.3-pgsql php8.3-mbstring php8.3-xml php8.3-intl php8.3-curl php8.3-zip`),
PostgreSQL 16, rsync, certbot.

```bash
# Utilisateur de déploiement (sans mot de passe, clé SSH uniquement)
sudo adduser --disabled-password deploy
sudo usermod -aG www-data deploy
sudo mkdir -p /var/www/emploistage/{api/shared,front}
sudo chown -R deploy:www-data /var/www/emploistage
sudo chmod -R g+w /var/www/emploistage

# Configuration de production de l'API (APP_ENV=production, APP_DEBUG=false,
# DB_*, MAIL_* Brevo, FRONT_URL=https://votre-domaine, APP_KEY, JWT_SECRET)
sudo -u deploy nano /var/www/emploistage/api/shared/.env

# Recharger PHP-FPM sans mot de passe (vide le cache OPcache à chaque version)
echo 'deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.3-fpm' | sudo tee /etc/sudoers.d/deploy

# Tâches planifiées Laravel (purge KYC à 90 jours…)
echo '* * * * * deploy cd /var/www/emploistage/api/current && php artisan schedule:run >> /dev/null 2>&1' | sudo tee /etc/cron.d/emploistage
```

Nginx : `deploy/nginx/emploistage.conf` (front + `/api` sur le même domaine, HTTPS via certbot).

Clé SSH dédiée à la CI (sur ton PC) :
```bash
ssh-keygen -t ed25519 -f deploy_emploistage -C "ci-emploistage" -N ""
# la clé publique va sur le VPS :
ssh-copy-id -i deploy_emploistage.pub deploy@IP_DU_VPS
# empreinte du serveur, pour VPS_KNOWN_HOSTS :
ssh-keyscan -H IP_DU_VPS
```

## 4. Secrets et variables du déploiement (dans les deux dépôts)

**Settings → Secrets and variables → Actions**
| Secret | Valeur |
|---|---|
| `VPS_HOST` | IP ou nom du VPS |
| `VPS_USER` | `deploy` |
| `VPS_PORT` | port SSH (facultatif, 22 par défaut) |
| `VPS_SSH_KEY` | contenu de `deploy_emploistage` (clé **privée**) |
| `VPS_KNOWN_HOSTS` | sortie de `ssh-keyscan` |

| Variable | Valeur |
|---|---|
| `DEPLOY_ACTIVE` | `true` (tant qu'elle est absente, rien n'est déployé) |
| `PHP_FPM_SERVICE` | `php8.3-fpm` (API seulement) |
| `DEPLOY_PATH_API` / `DEPLOY_PATH_FRONT` | facultatif (`/var/www/emploistage/api` et `/front` par défaut) |

Créer aussi l'environnement **production** (*Settings → Environments*) : on peut y
exiger une validation manuelle avant chaque déploiement (*Required reviewers*).

## Retour arrière

Les 5 dernières versions restent sur le VPS :
```bash
ls -1dt /var/www/emploistage/api/releases/*/
ln -sfn /var/www/emploistage/api/releases/<version> /var/www/emploistage/api/current
sudo systemctl reload php8.3-fpm
```
(une migration déjà appliquée n'est pas annulée automatiquement).
