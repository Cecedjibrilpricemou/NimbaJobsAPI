#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# Activation d'une version de l'API sur le VPS (lancé par la CI après rsync).
#   deploy-api.sh <dossier de base> <version> [service php-fpm]
#
# Arborescence :
#   <base>/releases/<version>   versions envoyées par la CI (5 dernières gardées)
#   <base>/shared/.env          configuration de production (créée à la main)
#   <base>/shared/storage       fichiers persistants (pièces KYC, CV, journaux)
#   <base>/current -> releases/<version>   version servie par Nginx
# La bascule du lien "current" est atomique : pas de coupure.
# ---------------------------------------------------------------------------
set -euo pipefail

BASE="$1"
VERSION="$2"
PHP_FPM="${3:-}"
RELEASE="$BASE/releases/$VERSION"

[ -f "$BASE/shared/.env" ] || { echo "Manque $BASE/shared/.env (voir deploy/README.md)"; exit 1; }

mkdir -p "$BASE/shared/storage"/{app/private,framework/{cache/data,sessions,views},logs}

ln -sfn "$BASE/shared/.env" "$RELEASE/.env"
rm -rf "$RELEASE/storage"
ln -sfn "$BASE/shared/storage" "$RELEASE/storage"

cd "$RELEASE"
php artisan migrate --force --no-interaction
php artisan optimize          # config, routes, vues, événements en cache

ln -sfn "$RELEASE" "$BASE/current.tmp"
mv -Tf "$BASE/current.tmp" "$BASE/current"

# Vide le cache d'OPcache de PHP-FPM (nouvelle version servie immédiatement)
if [ -n "$PHP_FPM" ]; then
  sudo systemctl reload "$PHP_FPM"
fi

# Garde les 5 dernières versions (retour arrière possible)
ls -1dt "$BASE"/releases/*/ | tail -n +6 | xargs -r rm -rf

echo "API : version $VERSION en ligne."
