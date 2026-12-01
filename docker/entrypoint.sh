#!/bin/sh
# Démarrage du conteneur : configuration, schéma de base, puis services.
set -e

: "${PORT:=10000}"
export PORT

if [ -z "$LUDO_INTERNAL_SECRET" ]; then
  # Sans secret fourni, on en génère un pour cette exécution (PHP et Node le partagent).
  LUDO_INTERNAL_SECRET=$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')
  export LUDO_INTERNAL_SECRET
  echo "[entrypoint] LUDO_INTERNAL_SECRET généré pour cette exécution."
fi

mkdir -p /run/nginx
envsubst '${PORT}' < /etc/nginx/ludo.conf.template > /etc/nginx/http.d/default.conf

echo "[entrypoint] création des tables manquantes…"
php /var/www/ludo/bin/migrate.php || echo "[entrypoint] ATTENTION : migration impossible (vérifiez DB_HOST, DB_USER…)."

exec /usr/bin/supervisord -c /etc/supervisord.conf
