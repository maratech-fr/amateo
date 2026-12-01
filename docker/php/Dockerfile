# Épinglé sur 8.4.27 (2026-10-22) — correctif des failles critiques PHP2Shell
# CVE-2026-109618 / CVE-2026-109619 (exécution de code à distance non authentifiée,
# PHP-FPM touché) : un tag flottant `8.4-fpm` pouvait réutiliser une couche de base
# en cache antérieure au correctif. Ne jamais redescendre sous 8.4.27 ; les montées
# suivantes passent par Dependabot (écosystème docker).
FROM php:8.4.27-fpm AS base

ARG UID=1000
ARG GID=1000

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/tmp/composer \
    PATH="/root/.composer/vendor/bin:${PATH}"

WORKDIR /app

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        curl \
        ca-certificates \
        unzip \
        libicu-dev \
        libzip-dev \
        libpq-dev \
        libonig-dev \
        libxml2-dev \
        libpng-dev \
        libjpeg-dev \
        libwebp-dev \
        libfreetype6-dev \
        pkg-config \
    && docker-php-ext-configure intl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        gd \
        intl \
        opcache \
        pcntl \
        pdo_pgsql \
        sockets \
        zip \
    # P4-89 — phpredis via PECL (miroir pecl.php.net), pas via codeload GitHub :
    # trois jobs CI tués le 2026-08-12 par un 503 GitHub sur cette couche.
    #
    # P4-124 — et le RETRY que P4-89 n'avait pas : changer de source n'avait pas traité le
    # mode d'échec, seulement déplacé (le 2026-08-22, un téléchargement TRONQUÉ — 95 714 octets
    # sur 399 284 — a tué la CI de la même façon que les 503 de 2026-08-12). Trois essais,
    # back-off 10 s/20 s, et le cache de téléchargement PEAR est PURGÉ avant chaque essai :
    # sans cette purge, le .tgz tronqué du 1er essai fait échouer le 2e sur « unable to
    # unpack » alors que le réseau, lui, est revenu. PAS de `--force` : il masquerait un
    # échec au lieu de le rejouer. Si les trois essais échouent, le build échoue FRANCHEMENT
    # — c'est `docker-php-ext-enable` qui reste le contrôle d'intégrité final (pas de .so,
    # pas d'image). Prouvé en cassant volontairement le téléchargement (voir la PR P4-124).
    && for attempt in 1 2 3; do \
         rm -rf /tmp/pear/download; \
         if pecl install redis-6.3.0; then break; fi; \
         if [ "$attempt" = 3 ]; then echo "pecl install redis: échec après 3 essais" >&2; exit 1; fi; \
         sleep $((attempt * 10)); \
       done \
    && docker-php-ext-enable redis \
    && echo "memory_limit = 512M" > /usr/local/etc/php/conf.d/zz-memory.ini \
    && echo "max_execution_time = 0" >> /usr/local/etc/php/conf.d/zz-memory.ini \
    # SEC-22 — échelle des bornes d'upload, épinglée contre une dérive upstream :
    # appli 2 Mo (XlsxUploadGuard) < PHP upload 4M < POST 8M < nginx 20m
    # (docker/nginx, partagé avec les autres uploads dont le logo). Le garde
    # applicatif refuse toujours EN PREMIER, avec un message lisible.
    && echo "upload_max_filesize = 4M" > /usr/local/etc/php/conf.d/zz-upload.ini \
    && echo "post_max_size = 8M" >> /usr/local/etc/php/conf.d/zz-upload.ini \
    && rm -rf /var/lib/apt/lists/*

# P4-166 — driver de couverture pcov, DEV/TEST UNIQUEMENT (décision B1).
# `ARG WITH_PCOV` vaut 0 par défaut : l'étage `prod` ci-dessous (`FROM base`, sans
# cet arg) le laisse à 0, donc l'image de PROD publiée n'embarque JAMAIS pcov —
# Trivy et `php -m` prod inchangés. `docker-compose.yml` (dev) passe WITH_PCOV=1 et
# l'action CI `build-php-cached` (images dev/test) aussi ; l'installation n'a lieu
# que dans ce cas. Même robustesse réseau que redis ci-dessus (miroir PECL, 3
# essais, back-off, purge du cache tronqué avant chaque essai, pas de `--force`).
# `pcov.enabled = 0` par défaut : l'extension est CHARGÉE mais INERTE — `unit-tests`
# et `blocking-tests` ne paient aucun coût d'instrumentation ; seuls la cible
# `make -C backend coverage` et le job `backend-coverage` l'activent (`-d
# pcov.enabled=1`). `pcov.directory` borne la mesure au code applicatif.
ARG WITH_PCOV=0
RUN if [ "$WITH_PCOV" = "1" ]; then \
      for attempt in 1 2 3; do \
        rm -rf /tmp/pear/download; \
        if pecl install pcov-1.0.12; then break; fi; \
        if [ "$attempt" = 3 ]; then echo "pecl install pcov: échec après 3 essais" >&2; exit 1; fi; \
        sleep $((attempt * 10)); \
      done \
      && docker-php-ext-enable pcov \
      && { \
           echo "pcov.enabled = 0"; \
           echo "pcov.directory = /app/backend/src"; \
         } > /usr/local/etc/php/conf.d/zz-pcov.ini; \
    fi

# Client PostgreSQL 16 (pg_dump/pg_restore/psql) pour app:db:backup / restore-check :
# le client Debian par défaut est en 15 et pg_dump refuse un serveur plus récent —
# on prend la version EXACTE du serveur (postgres:16) via le dépôt PGDG officiel.
#
# P4-253 — reprise réseau, portée à cette couche voisine comme P4-124 l'a fait pour PECL :
# le 2026-09-22 la CI `functional-tests` est sortie ROUGE sans qu'un test tombe — la clé
# PGDG téléchargée à vide (`curl: (56) … unexpected eof`) puis `gpg: no valid OpenPGP data`,
# donc postgresql-client-16 absent. Une relance a suffi. La couche tire DEUX ressources
# réseau, donc DEUX reprises (trois essais, back-off 10 s/20 s comme la couche redis) :
#   1. la CLÉ sur postgresql.org. ⚠ Piège du tube : `curl … | gpg --dearmor` ne rapporte
#      que le statut de `gpg`, JAMAIS celui de `curl` — c'est CE tube qui a masqué l'échec
#      réseau derrière un « no valid OpenPGP data » trompeur ; une boucle enveloppant le
#      tube reboucle sans savoir pourquoi, voire sur un faux succès. On rend donc l'échec
#      détectable à CHAQUE essai : `curl` écrit dans un fichier, on exige son succès ET un
#      fichier non vide (`[ -s ]`), et `gpg --dearmor` ne s'exécute qu'APRÈS le break, hors
#      tube — un essai raté est alors franchement raté.
#   2. le PAQUET sur apt.postgresql.org (`apt-get update` + install) — c'est celle-ci qui
#      lâchera le jour où c'est le dépôt, et non la clé, qui est indisponible.
# PAS de `|| true` ni aucun masquage, et AUCUN repli sur le client Debian 15 (pg_dump
# refuserait le serveur 16 → app:db:backup casserait EN SILENCE, ce que cette couche existe
# pour empêcher). Au bout des trois essais, le build échoue FRANCHEMENT (exit 1).
RUN apt-get update \
    && apt-get install -y --no-install-recommends gnupg lsb-release \
    && for attempt in 1 2 3; do \
         if curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc -o /tmp/pgdg.asc && [ -s /tmp/pgdg.asc ]; then break; fi; \
         if [ "$attempt" = 3 ]; then echo "téléchargement de la clé PGDG : échec après 3 essais" >&2; exit 1; fi; \
         sleep $((attempt * 10)); \
       done \
    && gpg --dearmor -o /usr/share/keyrings/pgdg.gpg /tmp/pgdg.asc \
    && rm -f /tmp/pgdg.asc \
    && echo "deb [signed-by=/usr/share/keyrings/pgdg.gpg] http://apt.postgresql.org/pub/repos/apt $(lsb_release -cs)-pgdg main" > /etc/apt/sources.list.d/pgdg.list \
    && for attempt in 1 2 3; do \
         if apt-get update && apt-get install -y --no-install-recommends postgresql-client-16; then break; fi; \
         if [ "$attempt" = 3 ]; then echo "installation de postgresql-client-16 : échec après 3 essais" >&2; exit 1; fi; \
         sleep $((attempt * 10)); \
       done \
    && rm -rf /var/lib/apt/lists/*

# `-o` : le GID hôte peut être déjà pris dans Debian (macOS : 20 `staff` = `dialout`).
RUN usermod -u ${UID} www-data && groupmod -o -g ${GID} www-data

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

EXPOSE 9000

# SEC-15 (2026-08-07) — cet étage `base` sert le DEV et la CI uniquement : le
# master php-fpm y reste root (il se setuide, les workers tournent www-data —
# pool www) parce que le bind-mount dev appartient à l'uid hôte et que les
# cibles Makefile passent déjà `-u` là où il faut. L'image de PROD, elle, est
# non-root : l'étage `prod` ci-dessous termine par `USER www-data`.
# nosemgrep: dockerfile.security.missing-user.missing-user
CMD ["php-fpm"]

# ---------------------------------------------------------------------------
# prod — self-contained image: the code and vendor/ live IN the image, no bind
# mount. Deploys pull a tagged image; rollback = run the previous tag. The
# default (base) stage above stays untouched for dev/CI compose builds.
FROM base AS prod

# rclone backs the optional BACKUP_SYNC_COMMAND off-site hook (DatabaseBackupCommand).
# SEC A19 — même règle que nginx-prod (`apk upgrade`) : l'image de base php:8.4-fpm
# traîne des paquets Debian troués entre deux rebuilds upstream (2e prise Trivy,
# 2026-09-12 : perl 5.40.1-6 avec 12 CVE CRITICAL, correctif 5.40.1-6+deb13u1
# déjà publié côté Debian). L'upgrade au build ramène les paquets au niveau des
# dépôts — le gate Trivy de build-docker vérifie derrière.
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends rclone \
    && rm -rf /var/lib/apt/lists/*

# Prod PHP overrides (zz-prod sorts after zz-memory, so these win): bounded
# execution instead of the dev max_execution_time=0, and opcache that never
# re-stats files — safe ONLY because the code in this image cannot change.
# NB: NO global memory_limit here — the CLI SAPI (messenger-worker, cron jobs,
# pg_dump ticks) keeps the base image's 512M so Messenger's --memory-limit=256M
# graceful stop stays reachable. The 192M request cap is FPM-only, set as
# php_admin_value in the pool below.
RUN { \
        echo "max_execution_time = 120"; \
        echo "opcache.enable = 1"; \
        echo "opcache.validate_timestamps = 0"; \
        echo "opcache.memory_consumption = 192"; \
        echo "opcache.max_accelerated_files = 20000"; \
        echo "expose_php = Off"; \
    } > /usr/local/etc/php/conf.d/zz-prod.ini \
    && { \
        echo "[www]"; \
        echo "pm = dynamic"; \
        echo "pm.max_children = 4"; \
        echo "pm.start_servers = 2"; \
        echo "pm.min_spare_servers = 1"; \
        echo "pm.max_spare_servers = 3"; \
        echo "php_admin_value[memory_limit] = 192M"; \
    } > /usr/local/etc/php-fpm.d/zz-prod-pool.conf
# Memory model (worst case fits the cgroup): 4 children × 192M request limit
# + 192M opcache shm + ~30M master ≈ 990M < the 1g container cap
# (docker-compose.prod.yml) — a heavy request dies with a clean PHP memory
# error, the OOM-killer never takes the FPM master, and 4 children keep two
# slow 60s requests from freezing the whole API.

# .dockerignore keeps var/, vendor/, config/jwt and every *.local env file out
# of the build context — only committed code and safe env defaults get in.
COPY backend/ /app/backend/
WORKDIR /app/backend

ENV APP_ENV=prod
# --no-scripts: flex auto-scripts (cache:clear) would need runtime env/DB.
# Both steps are STRICT (no fail-open): a failed composer install must never
# ship a vendor-less image, and a failed assets:install would silently strip
# public/bundles from the nginx-prod stage below.
RUN composer install --no-dev --classmap-authoritative --no-interaction --no-progress --no-scripts
# assets:install just copies bundle assets but boots the kernel, and
# ProdSecretGuard rightly refuses every committed dev secret in prod (its 5
# GUARDED_KEYS). Throwaway build-time values satisfy it; they protect nothing
# (assets:install produces no state, opens no connection) and the real secrets
# come from the runtime env at deploy.
RUN APP_SECRET=build-throwaway \
    JWT_PASSPHRASE=build-throwaway \
    MERCURE_JWT_SECRET=build-throwaway \
    DATABASE_URL=postgresql://build:build@build:5432/build?serverVersion=16 \
    DATABASE_ADMIN_URL=postgresql://build:build@build:5432/build?serverVersion=16 \
    php bin/console assets:install public --env=prod --no-interaction

# Runtime-written dirs (volumes mount over most of them in the prod compose):
# var/backups (dumps), var/storage/logos, var/exports (pdf-worker renders, P4-357 — hors
# docroot), var cache/log, config/jwt (mounted read-only from the host at deploy time).
# var/exports is created www-data-owned so a FRESH `exports` named volume seeds from it
# and the pdf-worker (uid 1000 = www-data) can write into the mountpoint.
RUN mkdir -p var/cache var/log var/backups var/storage/logos var/exports config/jwt \
    && chown -R www-data:www-data var

USER www-data

# ---------------------------------------------------------------------------
# nginx-prod — the backend edge, built FROM the prod stage's public/ so it
# ships the assets:install output (public/bundles is gitignored: a COPY from
# the build context would silently miss it in a clean CI checkout, breaking
# /api/docs assets in every ghcr-built image).
FROM nginx:1.31-alpine AS nginx-prod
# SEC A19 — l'image de base traîne parfois des paquets Alpine troués (1er run
# Trivy : OpenSSL 3.3.3 avec CVE-2026-31789 CRITICAL, correctif déjà publié
# côté Alpine). L'upgrade au build ramène les paquets au niveau des dépôts —
# le gate Trivy de build-docker vérifie derrière.
RUN apk upgrade --no-cache

COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=prod /app/backend/public /app/backend/public

# Default (last) stage = base, so a target-less build — the dev compose's
# php-fpm/messenger-worker/cron-runner services — still gets the dev runtime.
# Prod builds pick their stage explicitly (--target prod / nginx-prod).
FROM base

# procps (pgrep, pkill) — dev/CI seulement : with-behat-base.sh arrête Behat dans php-fpm avec.
RUN apt-get update \
    && apt-get install -y --no-install-recommends procps \
    && rm -rf /var/lib/apt/lists/*