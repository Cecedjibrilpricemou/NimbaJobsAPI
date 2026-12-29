# ---------------------------------------------------------------------------
# API Laravel — image de production (Dokploy / tout hébergeur Docker)
# Base : serversideup/php (PHP 8.3 + PHP-FPM + Nginx, non-root, port 8080).
# Version figée : PHP 8.3.38 (correctifs de sécurité du 17/12/2026), image v5.2.9.
# Pour un futur correctif PHP, changer les deux numéros ci-dessous ensemble.
# Au démarrage (AUTORUN_ENABLED=true) : migrations et mise en cache Laravel.
# Le même image sert aussi aux tâches planifiées (commande schedule:work).
# ---------------------------------------------------------------------------
FROM serversideup/php:8.3.38-fpm-nginx-v5.2.9

ENV PHP_OPCACHE_ENABLE=1 \
    NGINX_WEBROOT=/var/www/html/public \
    LOG_CHANNEL=stderr

USER root
RUN install-php-extensions intl zip
USER www-data

WORKDIR /var/www/html

# Dépendances d'abord (couche mise en cache tant que composer.lock ne change pas)
COPY --chown=www-data:www-data composer.json composer.lock ./
# GitHub limite parfois les téléchargements anonymes (HTTP 429) : jusqu'à 3 essais espacés
RUN for essai in 1 2 3; do \
      composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader && exit 0; \
      echo "composer install : essai $essai échoué, nouvel essai dans $((essai * 20)) s"; sleep $((essai * 20)); \
    done; exit 1

COPY --chown=www-data:www-data . .
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/fonts

# Point 10 : au démarrage, création du compte administrateur s'il n'existe pas
COPY --chmod=755 deploy/entrypoint.d/60-admin.sh /etc/entrypoint.d/60-admin.sh

EXPOSE 8080
