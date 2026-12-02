#!/bin/sh
# Garde de fraîcheur de l'image e2e : les paquets cuits correspondent au package-lock.json de la
# construction. Un verrou monté différent = paquets périmés → arrêt, jamais une suite qui tourne
# sur d'anciennes dépendances.
set -eu

baked=$(cat /usr/local/share/amateo-e2e/package-lock.sha256)
mounted=$(sha256sum /app/frontend/package-lock.json | cut -d' ' -f1)

if [ "$baked" != "$mounted" ]; then
  echo "image e2e périmée : frontend/package-lock.json a changé depuis sa construction. Relance « make -C frontend e2e »." >&2
  exit 1
fi

exec "$@"
