#!/bin/sh
# ---------------------------------------------------------------------------
# Point 10 — au démarrage du conteneur "api" (après les migrations lancées par
# AUTORUN) : le compte administrateur est créé s'il n'existe pas.
# Les conteneurs worker et scheduler (AUTORUN_ENABLED=false) ne font rien.
# Un échec n'empêche pas l'API de démarrer : il est visible dans les Logs.
# ---------------------------------------------------------------------------
if [ "${AUTORUN_ENABLED:-false}" = "true" ]; then
  php /var/www/html/artisan admin:assurer --no-interaction || echo "ATTENTION : compte administrateur non garanti (voir le message ci-dessus)."
fi
