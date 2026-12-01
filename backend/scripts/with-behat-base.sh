#!/usr/bin/env bash
# with-behat-base.sh — exécute une commande (Behat) sur la base de Behat, amateo_behat, puis rend
# la stack telle qu'elle était (mode jeu amateo_local, ou bac à sable amateo_dev).
#
# Usage :  backend/scripts/with-behat-base.sh <commande…>   (la recette `make -C backend behat`)
#
# Déroulé :
#   1. refus en worktree nu (Behat vit sur la stack d'épreuve ou celle du dépôt principal) ;
#   2. un run à la fois : verrou = répertoire backend/var/with-behat-base/run.lock (mkdir atomique),
#      relâché à toute sortie par le run qui l'a pris ; présent → refus, rien n'est touché ;
#   3. refus si backend/.env.local porte la MARQUE de ce script : un run précédent a été tué
#      (kill -9, WSL fermé) avant sa remise en place — le prendre pour le mode jeu l'y figerait ;
#      puis contrôle de départ, avant toute écriture, par pgrep dans php-fpm : outil introuvable ou
#      en échec (image php sans procps → make build) ou Behat déjà vivant (pas tué) = abandon,
#      rien n'est écrit ni arrêté ;
#   4. copie du backend/.env.local présent (mode jeu) dans un chemin FIXE sous backend/var/ (contenu
#      et date préservés ; une copie marquée = abandon), écriture du sien (marque +
#      lib/behat-base-env.sh) par fichier voisin puis mv (écriture ratée = abandon, .env.local
#      intact), puis worker et cron créés s'ils n'existent pas (compose up --no-start) et
#      ARRÊTÉS (compose stop ; ils se reconnectent à la base visée et bloqueraient le drop de
#      amateo_behat ; échec = abandon), puis cache dev vidé (cache:clear supprime le conteneur
#      compilé qu'un worker déjà démarré aurait chargé : il est vidé worker et cron arrêtés) ;
#   5. naissance de amateo_behat si elle n'existe pas (create --if-not-exists, connexion admin,
#      cible figée par les URL de Behat en variables d'environnement ; non destructeur ; échec =
#      abandon), puis preuve par current_database(), lue via .env.local, connexions applicative ET
#      admin, que la base visée est amateo_behat — sinon abandon : rien n'est effacé, la commande
#      n'est pas lancée ;
#   6. amateo_behat recréée de zéro (drop, create admin, migrations, trois seeds), chaque geste
#      portant les URL de Behat en variables d'environnement (un .env.local réécrit par un autre
#      terminal après la preuve ne déplace pas la cible), puis worker et cron démarrés (compose
#      start, ils lisent le .env.local de Behat), puis la commande, en arrière-plan attendue par
#      `wait` (un signal est traité tout de suite, pas à la fin de la commande) ;
#   7. à la sortie (succès, échec, abandon, TERM/INT/HUP ; un second signal est ignoré) : Behat
#      arrêté dans php-fpm (pkill TERM, puis KILL s'il survit ; Behat appelle l'API, qui relit
#      .env.local : ses étapes restantes écriraient dans la base du mode jeu) et la commande locale
#      tuée si elle vit encore ; si pgrep trouve encore un Behat (ou ne peut pas répondre), le mode
#      jeu N'EST PAS rendu (erreur, code non nul, copie gardée, worker et cron relancés) ; sinon
#      attente bornée de la file Messenger vide, remise du mode jeu SEULEMENT si backend/.env.local porte
#      encore la marque (sinon `make play`/`make sandbox` a été rejoué pendant le run : rien n'est
#      écrasé), worker et cron relancés dans les deux cas dès que le script les a arrêtés, puis
#      (mode jeu remis) preuve que la base visée est celle d'avant le run — sinon erreur et code
#      retour non nul.
# Code retour : celui de la commande, sauf abandon ou remise en place non prouvée.
#
# Ne source pas sandbox-guard.sh : elle refuse amateo_behat (seuls amateo_dev et *_test y passent).

set -uo pipefail

if [[ $# -eq 0 ]]; then
  echo "usage: with-behat-base.sh <commande…>" >&2
  exit 2
fi

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_LOCAL="$REPO_ROOT/backend/.env.local"
PLAY_COPY="$REPO_ROOT/backend/var/with-behat-base/env.local.mode-jeu"
LOCK="$REPO_ROOT/backend/var/with-behat-base/run.lock"
# Voisin de .env.local (même système de fichiers : le mv est atomique) ; ignoré par git
# (/.env.*.local) et jamais chargé par dotenv (aucun APP_ENV « with-behat-base »).
ENV_LOCAL_NEXT="$REPO_ROOT/backend/.env.with-behat-base.local"
MARK="# with-behat-base.sh : base de Behat (amateo_behat) le temps d'un run — s'il survit au run, le run a été interrompu : make play pour revenir au mode jeu"
QUEUE_WAIT_SECONDS=60

RESOLVED="$(sh "$REPO_ROOT/backend/scripts/lib/stack-resolve.sh" "$REPO_ROOT")"
DC="$(printf '%s\n' "$RESOLVED" | sed -n 's/^COMPOSE=//p')"
if [[ -z "$DC" ]]; then
  echo "==> with-behat-base: ABANDON — $(printf '%s\n' "$RESOLVED" | sed -n 's/^STACK_REASON=//p')" >&2
  exit 1
fi
if [[ "$(printf '%s\n' "$RESOLVED" | sed -n 's/^STACK_MODE=//p')" == "nu" ]]; then
  echo "==> with-behat-base: indisponible en worktree nu — stack d'épreuve (make epreuve-up WT=…) ou dépôt principal" >&2
  exit 1
fi

mkdir -p "$(dirname "$LOCK")"
if ! mkdir "$LOCK" 2>/dev/null; then
  echo "==> with-behat-base: ABANDON — un run Behat est en cours (verrou ${LOCK#"$REPO_ROOT/"}). Rien n'a été écrit." >&2
  echo "    Si aucun run ne tourne (run tué par kill -9 ou WSL fermé), retire le verrou : rmdir ${LOCK#"$REPO_ROOT/"}" >&2
  exit 1
fi
release_lock() {
  rmdir "$LOCK" 2>/dev/null || true
}
trap release_lock EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

if [[ -f "$ENV_LOCAL" ]] && grep -qxF -- "$MARK" "$ENV_LOCAL"; then
  echo "==> with-behat-base: ABANDON — un run Behat précédent a été interrompu ; \`make play\` pour revenir au mode jeu." >&2
  echo "    backend/.env.local vise encore amateo_behat ; la copie du mode jeu est restée dans ${PLAY_COPY#"$REPO_ROOT/"}. Rien n'a été écrit." >&2
  exit 1
fi

compose() {
  # shellcheck disable=SC2086 # une ligne de commande, le découpage est voulu
  $DC "$@"
}

console() {
  compose exec -T -e APP_ENV=dev -u "$(id -u):$(id -g)" php-fpm php bin/console "$@"
}

restart_workers() {
  compose restart messenger-worker cron-runner >/dev/null 2>&1 || true
}

# 1 dès que le script tente d'arrêter worker et cron : la sortie les relance alors dans tous les cas.
WORKERS_STOPPED=0
# PID local de la commande (client `docker exec` de Behat), une fois lancée.
CMD_PID=""

# Behat dans php-fpm, par pgrep appelé DIRECTEMENT (sous `sh -c "…"` le motif se trouverait
# lui-même), en root (Behat peut tourner sous l'uid de l'hôte). Verdict au CODE RETOUR de pgrep
# seul, jamais à sa sortie (sans procps, l'erreur OCI arrive sur stdout). Code : 0 plus de Behat
# (pgrep 1), 1 Behat vivant (pgrep 0), 2 on ne sait pas (pgrep introuvable 126/127, autre échec).
behat_state() {
  compose exec -T --user root php-fpm pgrep -f vendor/bin/behat >/dev/null 2>&1
  case $? in
    0) return 1 ;;
    1) return 0 ;;
    *) return 2 ;;
  esac
}

# Arrête Behat dans php-fpm : TERM, puis KILL s'il survit ; rend behat_state.
stop_behat() {
  compose exec -T --user root php-fpm pkill -TERM -f vendor/bin/behat >/dev/null 2>&1
  behat_state && return 0
  sleep 2
  compose exec -T --user root php-fpm pkill -KILL -f vendor/bin/behat >/dev/null 2>&1
  sleep 1
  behat_state
}

# Base RÉELLEMENT visée (toute la précédence dotenv, .env.local compris) — idiome de sandbox-guard.sh.
# Vide si la stack est à l'arrêt. `target_db --connection admin` lit la connexion admin.
target_db() {
  console dbal:run-sql "$@" "SELECT current_database() AS db" 2>/dev/null \
    | sed -E 's/[[:space:]]//g' | grep -vE '^-*$' | grep -vxE 'db' | head -1
}

# File Messenger (stream Redis `messages`, entrée retirée à l'acquittement) : lecture de
# backend/scripts/load-test/run-load-test.sh. Un message retardé (réessai) n'y est pas compté.
wait_queue_empty() {
  local i n
  for ((i = 0; i < QUEUE_WAIT_SECONDS; i++)); do
    n="$(compose exec -T redis redis-cli XLEN messages 2>/dev/null | tr -d '[:space:]')"
    if [[ ! "$n" =~ ^[0-9]+$ ]]; then
      echo "==> with-behat-base: file Messenger illisible — remise en place sans attendre." >&2
      return 0
    fi
    [[ "$n" == "0" ]] && return 0
    sleep 1
  done
  echo "==> with-behat-base: la file Messenger porte encore $n message(s) après ${QUEUE_WAIT_SECONDS} s — remise en place quand même." >&2
}

BEFORE_DB="$(target_db || true)"
if [[ -z "$BEFORE_DB" ]]; then
  echo "==> with-behat-base: ABANDON — base visée non résolue (stack à l'arrêt ? make start). Rien n'a été écrit." >&2
  exit 1
fi

# Contrôle de départ, avant toute écriture : sans pgrep (image php périmée, sans procps) la sortie
# ne saurait pas prouver Behat arrêté et ne rendrait jamais le mode jeu ; un Behat déjà vivant
# n'est pas celui de ce run (il n'est pas tué).
behat_state
case $? in
  0) ;;
  1)
    echo "==> with-behat-base: ABANDON — Behat tourne encore dans php-fpm (un autre run ?). Rien n'a été écrit." >&2
    exit 1
    ;;
  *)
    echo "==> with-behat-base: ABANDON — pgrep introuvable ou en échec dans php-fpm : image php périmée (sans procps), reconstruis-la (make build). Rien n'a été écrit." >&2
    exit 1
    ;;
esac

on_exit() {
  local rc=$? after
  # Un second signal (Ctrl-C répété, terminal fermé) n'interrompt pas la remise en place.
  trap '' INT TERM HUP
  trap - EXIT
  # Avant toute remise : plus aucun Behat dans php-fpm, puis la commande locale tuée.
  stop_behat
  local behat=$?
  if [[ -n "$CMD_PID" ]] && kill -0 "$CMD_PID" 2>/dev/null; then
    kill -TERM "$CMD_PID" 2>/dev/null
  fi
  if [[ "$behat" -ne 0 ]]; then
    if [[ "$behat" -eq 1 ]]; then
      echo "==> with-behat-base: ERREUR — Behat tourne encore dans php-fpm malgré TERM puis KILL : le mode jeu N'EST PAS rendu." >&2
    else
      echo "==> with-behat-base: ERREUR — impossible de savoir si Behat tourne encore dans php-fpm (pgrep/pkill introuvables ou en échec) : le mode jeu N'EST PAS rendu." >&2
    fi
    echo "    backend/.env.local est laissé tel quel." >&2
    [[ -f "$PLAY_COPY" ]] && echo "    La copie du mode jeu est gardée dans ${PLAY_COPY#"$REPO_ROOT/"}." >&2
    echo "    Tue le processus vendor/bin/behat de php-fpm (PID côté hôte : $DC top php-fpm, puis kill <PID>), puis \`make play\` pour revenir au mode jeu." >&2
    [[ "$WORKERS_STOPPED" -eq 1 ]] && restart_workers
    [[ "$rc" -eq 0 ]] && rc=1
    release_lock
    exit "$rc"
  fi
  wait_queue_empty
  if [[ -f "$ENV_LOCAL" ]] && grep -qxF -- "$MARK" "$ENV_LOCAL"; then
    if [[ -f "$PLAY_COPY" ]]; then
      mv -f "$PLAY_COPY" "$ENV_LOCAL"
    else
      rm -f "$ENV_LOCAL"
    fi
    [[ "$WORKERS_STOPPED" -eq 1 ]] && restart_workers
    after="$(target_db || true)"
    if [[ "$after" != "$BEFORE_DB" ]]; then
      echo "==> with-behat-base: ERREUR — après remise en place, l'application vise « ${after:-non résolue} », pas « $BEFORE_DB » comme avant le run." >&2
      echo "    Cause probable : bind-mount WSL figé. Redémarre la stack (make stop && make start) et vérifie la base avant d'écrire quoi que ce soit." >&2
      [[ "$rc" -eq 0 ]] && rc=1
    else
      echo "==> with-behat-base: stack rendue à « $BEFORE_DB »." >&2
    fi
  else
    echo "==> with-behat-base: backend/.env.local n'est plus celui de Behat (make play ou make sandbox rejoué pendant le run) : il n'est pas touché." >&2
    [[ "$WORKERS_STOPPED" -eq 1 ]] && restart_workers
  fi
  release_lock
  exit "$rc"
}

if [[ -f "$ENV_LOCAL" ]]; then
  cp -p "$ENV_LOCAL" "$PLAY_COPY" || {
    echo "==> with-behat-base: ABANDON — copie du mode jeu impossible. Rien n'a été écrit." >&2
    exit 1
  }
  # Un autre acteur a posé le .env.local de Behat depuis le test de la marque : ce n'est pas le
  # mode jeu, il ne doit jamais être rendu comme tel.
  if grep -qxF -- "$MARK" "$PLAY_COPY"; then
    rm -f "$PLAY_COPY"
    echo "==> with-behat-base: ABANDON — backend/.env.local vise amateo_behat (posé pendant le démarrage par un autre run) ; \`make play\` pour revenir au mode jeu. Rien n'a été écrit." >&2
    exit 1
  fi
else
  rm -f "$PLAY_COPY"
fi

BEHAT_ENV="$(bash "$REPO_ROOT/backend/scripts/lib/behat-base-env.sh")" || exit 1
APP_URL="$(printf '%s\n' "$BEHAT_ENV" | sed -n 's/^DATABASE_URL=//p' | tr -d '"')"
ADMIN_URL="$(printf '%s\n' "$BEHAT_ENV" | sed -n 's/^DATABASE_ADMIN_URL=//p' | tr -d '"')"
if ! printf '%s\n%s\n' "$MARK" "$BEHAT_ENV" >"$ENV_LOCAL_NEXT"; then
  rm -f "$ENV_LOCAL_NEXT"
  echo "==> with-behat-base: ABANDON — écriture du .env.local de Behat impossible (disque plein ?). backend/.env.local n'a pas été touché." >&2
  exit 1
fi
trap on_exit EXIT
if ! mv -f "$ENV_LOCAL_NEXT" "$ENV_LOCAL"; then
  trap release_lock EXIT
  rm -f "$ENV_LOCAL_NEXT"
  echo "==> with-behat-base: ABANDON — mise en place du .env.local de Behat impossible. Rien n'est effacé ni écrit." >&2
  exit 1
fi
# Worker et cron se reconnectent à la base visée : connectés à amateo_behat, ils bloqueraient son
# drop (« being accessed by other users »). Arrêtés jusqu'après le dernier seed.
WORKERS_STOPPED=1
# up --no-start : un service jamais créé (stack montée sans lui) n'aurait aucun conteneur à démarrer
# plus bas ; rien n'est démarré, ni lui ni ses dépendances.
if ! compose up --no-start --no-deps messenger-worker cron-runner >&2 || ! compose stop messenger-worker cron-runner >&2; then
  echo "==> with-behat-base: ABANDON — création ou arrêt de messenger-worker et cron-runner impossible. Rien n'est effacé." >&2
  exit 1
fi
# Cache dev reconstruit worker et cron arrêtés : ils chargeront le conteneur neuf à leur démarrage.
if ! console cache:clear --env=dev >&2; then
  echo "==> with-behat-base: ABANDON — cache:clear (env dev) impossible. Rien n'est effacé." >&2
  exit 1
fi
echo "==> with-behat-base: bascule vers amateo_behat (stack précédente : « $BEFORE_DB »)." >&2

# Gestes sur amateo_behat (naissance ci-dessous, puis recréation après la preuve) : la cible est
# figée par les variables d'environnement (elles priment sur .env.local), pas relue dans un fichier
# qu'un autre terminal peut réécrire.
behat_console() { # behat_console <URL de DATABASE_URL> <arguments de bin/console…>
  local url=$1
  shift
  compose exec -T -e APP_ENV=dev -e DATABASE_URL="$url" -e DATABASE_ADMIN_URL="$ADMIN_URL" \
    -u "$(id -u):$(id -g)" php-fpm php bin/console "$@"
}

# Naissance : sur une stack neuve amateo_behat n'existe pas, la preuve ne pourrait pas s'y connecter.
# Non destructeur (--if-not-exists) : rien n'est effacé avant la preuve.
if ! behat_console "$APP_URL" doctrine:database:create --if-not-exists --connection admin >&2; then
  echo "==> with-behat-base: ABANDON — création de amateo_behat impossible. Rien n'est effacé." >&2
  exit 1
fi

for conn in "" "--connection=admin"; do
  # shellcheck disable=SC2086 # option vide ou un seul mot
  db="$(target_db $conn || true)"
  if [[ "$db" != "amateo_behat" ]]; then
    echo "==> with-behat-base: ABANDON — la base visée${conn:+ ($conn)} est « ${db:-non résolue} », PAS amateo_behat. Rien n'est effacé." >&2
    echo "    Cause probable : bind-mount WSL figé, ou une URL de base dans backend/.env.dev.local." >&2
    exit 1
  fi
done

echo "==> with-behat-base: amateo_behat recréée de zéro (drop, create, migrations, seeds)…" >&2
behat_console "$APP_URL" doctrine:database:drop --force --if-exists --connection admin >&2 || exit 1
behat_console "$APP_URL" doctrine:database:create --connection admin >&2 || exit 1
behat_console "$APP_URL" doctrine:migrations:migrate --no-interaction >&2 || exit 1
behat_console "$ADMIN_URL" app:bccl:seed --no-interaction >&2 || exit 1
behat_console "$APP_URL" app:school-holidays:seed --no-interaction >&2 || exit 1
behat_console "$APP_URL" app:public-holidays:seed --no-interaction >&2 || exit 1
# Démarrés sur la base prête : ils lisent le .env.local de Behat.
compose start messenger-worker cron-runner >&2 || exit 1

# En arrière-plan puis `wait` : un signal reçu pendant la commande est traité tout de suite (au
# premier plan, bash attendrait la fin de la commande). Sans contrôle de tâches, l'entrée d'une
# commande en arrière-plan serait /dev/null : elle garde celle du script.
"$@" <&0 &
CMD_PID=$!
wait "$CMD_PID"
exit $?
