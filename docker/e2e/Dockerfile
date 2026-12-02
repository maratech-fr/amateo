# Image du service compose `e2e` : l'image Playwright officielle + les paquets du front CUITS.
# La version de base vit dans docker-compose.yml (argument PLAYWRIGHT_IMAGE), gardée égale au
# verrou par PlaywrightImageMatchesLockTest. Au run, le dossier `frontend/` de l'hôte est monté
# sur /app/frontend et un volume ANONYME sur /app/frontend/node_modules : neuf à chaque
# conteneur, Docker le remplit depuis ce que l'image porte à ce chemin.
ARG PLAYWRIGHT_IMAGE
FROM ${PLAYWRIGHT_IMAGE}

WORKDIR /app/frontend

COPY frontend/package.json frontend/package-lock.json frontend/.npmrc ./
# PUPPETEER_SKIP_DOWNLOAD : le postinstall de puppeteer (dépendance transitive) n'a rien à
# télécharger, Chromium vient de l'image.
RUN PUPPETEER_SKIP_DOWNLOAD=1 npm ci \
    && mkdir -p /usr/local/share/amateo-e2e \
    && sha256sum package-lock.json | cut -d' ' -f1 > /usr/local/share/amateo-e2e/package-lock.sha256

# Garde de fraîcheur : refuse de démarrer si le package-lock.json monté n'est plus celui de la
# construction (paquets de l'image périmés).
COPY docker/e2e/entrypoint.sh /usr/local/bin/e2e-entrypoint

# Pas de USER ici : image du DEV et de la CI seulement, lancée par `docker compose run e2e`, dont
# le service impose `user: "${USER_ID}:${GROUP_ID}"` (UID hôte, propriétaire du bind-mount
# `frontend/`) — rien n'y tourne en root, un USER de l'image serait écrasé au lancement.
# nosemgrep: dockerfile.security.missing-user-entrypoint.missing-user-entrypoint
ENTRYPOINT ["/usr/local/bin/e2e-entrypoint"]
# nosemgrep: dockerfile.security.missing-user.missing-user
CMD ["bash"]
