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
ENTRYPOINT ["/usr/local/bin/e2e-entrypoint"]
CMD ["bash"]
