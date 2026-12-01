#!/usr/bin/env bash
# Promesse : une cible Docker lancée depuis une copie de travail ne touche QUE la stack de cette
# copie — jamais celle du fondateur, jamais le code d'une autre copie — et, si la copie n'est pas
# identifiable, elle ne touche rien.
#
# Banc HERMÉTIQUE : un vrai dépôt git temporaire + de vrais worktrees + les VRAIS Makefiles et
# scripts du dépôt (recopiés), et un FAUX `docker` en tête de PATH qui journalise ses appels et
# rend les labels voulus. Aucun conteneur n'est démarré, arrêté ni interrogé.
#
# Les refus se prouvent par une exécution RÉELLE (faux docker), pas par `make -n` : `-n` n'exécute
# pas une ligne de recette, un refus porté par la recette y serait vert sans rien refuser.
#
# Volet statique (compose, .env*, grep des recettes) : Unit/Dependency/ComposeStackParametrizationTest
# et Unit/Scripts/WorktreeTestRoutingTest.
set -uo pipefail

SRC=$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd -P)
RESOLVE_REL=backend/scripts/lib/stack-resolve.sh
UNKNOWN_MSG='stack-resolve : dépôt non identifié (git absent ou dossier hors dépôt) — aucune cible Docker'

unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE MAKEFLAGS MFLAGS MAKELEVEL SANDBOX_GUARD_LOADED \
  SANDBOX_GUARD_COMPOSE MUTATION_CONFIRM_COMPOSE SANDBOX_DB COMPOSE_PROJECT_NAME AMATEO_STACK APP_ENV 2>/dev/null
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null

failures=0
passes=0
pass() { passes=$((passes + 1)); }
fail() {
  failures=$((failures + 1))
  printf 'FAIL: %s\n' "$1" >&2
}
check() { # check <libellé> <commande…>
  local label=$1
  shift
  if "$@"; then pass; else fail "$label"; fi
}
section() { printf -- '--- %s\n' "$1"; }

tmp=$(mktemp -d)
tmp=$(cd "$tmp" && pwd -P)
trap 'rm -rf "$tmp"' EXIT
bin="$tmp/fake-bin"
mkdir -p "$bin"
export FAKE_DOCKER_LOG="$tmp/docker.log"
export FAKE_DOCKER_STATE="$tmp/epreuve-working-dir"

# ---------------------------------------------------------------------------- faux docker
cat >"$bin/docker" <<'EOF'
#!/usr/bin/env bash
# Faux docker : journalise, rend le label working_dir du projet amateo-epreuve, et imite juste
# assez `up`/`down` pour que l'occupation de la stack d'épreuve évolue comme en vrai.
#
# Balayage (section F) : FAKE_DOCKER_PROJECTS nomme un fichier « <type> <projet> [<nom>] » (type :
# container, volume, network, image). `ps -a` / `volume ls` / `network ls` au format
# '{{.Label "com.docker.compose.project"}}' rendent un projet par objet ; filtrés par
# `label=com.docker.compose.project=<p>` en `-q`, ils rendent les objets de <p> (ctr-<p>-<nom>,
# <p>_<nom>) ; `images -q --filter reference=<p>-*` rend <p>-<nom>. Les retraits (rm, volume rm,
# network rm, rmi, builder prune…) sont seulement journalisés : rien n'est jamais retiré.
# Le banc M1 borne la taille des fichiers écrits par le script (ulimit -S -f 0) : le faux docker,
# lui, journalise toujours.
ulimit -S -f unlimited 2>/dev/null || true
printf '%s\n' "$*" >>"${FAKE_DOCKER_LOG:?}"
all="$*"
if [[ -n "${FAKE_DOCKER_FAIL_ON:-}" && "$all" == *"$FAKE_DOCKER_FAIL_ON"* ]]; then
  exit 1
fi
# Section G, FAKE_DB_IN_USE=1 : la base est « utilisée » tant qu'un consommateur long-vivant y est
# connecté — comme Postgres, le drop est refusé. La stack est montée : messenger-worker et
# cron-runner tournent, sauf si la dernière ligne compose qui les arrête ou (re)démarre est un stop.
if [[ "${FAKE_DB_IN_USE:-0}" == "1" && "$all" == *doctrine:database:drop* ]]; then
  for svc in messenger-worker cron-runner; do
    last=$(head -n -1 "$FAKE_DOCKER_LOG" | grep -E "^compose( .*)? (stop|start|restart|up)( .*)? $svc( |$)" | grep -v ' exec ' | tail -n 1)
    if [[ " $last " != *" stop "* ]]; then
      printf 'SQLSTATE[55006]: Object in use: 7 ERROR:  database "amateo_behat" is being accessed by other users (%s)\nDETAIL:  There is 1 other session using the database.\n' "$svc" >&2
      exit 1
    fi
  done
fi
objects() { # objects <type> [<projet>] : lignes « projet nom » du fichier d'état
  [[ -n "${FAKE_DOCKER_PROJECTS:-}" && -s "$FAKE_DOCKER_PROJECTS" ]] || return 0
  awk -v t="$1" -v p="${2:-}" '$1 == t && (p == "" || $2 == p) { print $2, ($3 == "" ? "x" : $3) }' "$FAKE_DOCKER_PROJECTS"
}
label_filter() { # projet d'un --filter label=com.docker.compose.project=<p>, vide sinon
  local prev="" a
  for a in "$@"; do
    case "$a" in --filter=label=com.docker.compose.project=*)
      printf '%s' "${a#--filter=label=com.docker.compose.project=}"
      return
      ;;
    esac
    if [[ "$prev" == "--filter" || "$prev" == "-f" ]]; then
      case "$a" in label=com.docker.compose.project=*)
        printf '%s' "${a#label=com.docker.compose.project=}"
        return
        ;;
      esac
    fi
    prev=$a
  done
}
quiet() { [[ " $all " == *" -q "* || " $all " == *" -aq "* || " $all " == *" -qa "* || " $all " == *" --quiet "* ]]; }
lists_projects() { [[ "$all" == *'"com.docker.compose.project"'* ]]; }
listing() { # listing <type> <préfixe d'id> <séparateur> : réponse d'un ps -a / volume ls / network ls
  local type=$1 pre=$2 sep=$3 p
  p=$(label_filter "$@")
  if [[ -n "$p" ]] && quiet; then
    objects "$type" "$p" | while read -r proj name; do printf '%s%s%s%s\n' "$pre" "$proj" "$sep" "$name"; done
  elif [[ -z "$p" ]] && lists_projects; then
    objects "$type" | while read -r proj _; do printf '%s\n' "$proj"; done
  fi
}
case "${1:-}" in
  ps)
    [[ "${FAKE_DOCKER_PS_FAIL:-0}" == "1" ]] && exit 1
    if [[ "$all" == *amateo-epreuve* ]] && ! quiet; then
      if [[ -s "${FAKE_DOCKER_STATE:?}" ]]; then cat "$FAKE_DOCKER_STATE"; fi
      exit 0
    fi
    listing container ctr- - "$@"
    exit 0
    ;;
  volume)
    [[ "${2:-}" == ls ]] && listing volume '' _ "$@"
    exit 0
    ;;
  network)
    if [[ "${2:-}" == ls ]]; then
      listing network '' _ "$@"
      exit 0
    fi
    # Le réseau du fondateur : seuls SES conteneurs y sont.
    printf 'amateo-postgres amateo-php-fpm\n'
    exit 0
    ;;
  images | image)
    if [[ "${1}" == images || "${2:-}" == ls ]]; then
      for a in "$@"; do
        case "$a" in reference=*-\* | --filter=reference=*-\*)
          ref=${a#--filter=}
          ref=${ref#reference=}
          objects image "${ref%-\*}" | while read -r proj name; do printf '%s-%s\n' "$proj" "$name"; done
          ;;
        esac
      done
    fi
    exit 0
    ;;
  inspect)
    if [[ "$all" == *amateo-postgres* ]]; then printf '172.18.0.2\n'; else printf '172.31.0.2\n'; fi
    exit 0
    ;;
  compose)
    if [[ "$all" == *"-p amateo-epreuve"* ]]; then
      file=""
      prev=""
      for arg in "$@"; do
        if [[ "$prev" == "-f" && -z "$file" ]]; then file=$arg; fi
        prev=$arg
      done
      case " $all " in
        *" up "*) dirname "$file" >"$FAKE_DOCKER_STATE" ;;
        *" down "* | *" down") : >"$FAKE_DOCKER_STATE" ;;
      esac
    fi
    # Section G, témoin : sous pkill, pgrep et cache:clear, une ligne « ↳ env=<…> verrou=<…> copie=<…> »
    # dit ce que backend/.env.local visait (amateo_behat ou autre), si le verrou du run était tenu et si
    # un fichier (la copie du mode jeu) existait à côté du verrou à cet instant — l'ordre face aux
    # écritures et à la remise du mode jeu (cp, mv : invisibles au journal) se lit là.
    if [[ -n "${FAKE_ENV_LOCAL:-}" && ("$all" == *pkill* || "$all" == *pgrep* || "$all" == *cache:clear*) ]]; then
      if grep -q amateo_behat "$FAKE_ENV_LOCAL" 2>/dev/null; then t_env=amateo_behat; else t_env=autre; fi
      if [[ -n "${FAKE_BEHAT_LOCK:-}" && -d "$FAKE_BEHAT_LOCK" ]]; then t_lock=oui; else t_lock=non; fi
      t_copy=non
      if [[ -n "${FAKE_BEHAT_LOCK:-}" ]] && find "$(dirname "$FAKE_BEHAT_LOCK")" -maxdepth 1 -type f 2>/dev/null | grep -q .; then t_copy=oui; fi
      printf '  ↳ env=%s verrou=%s copie=%s\n' "$t_env" "$t_lock" "$t_copy" >>"$FAKE_DOCKER_LOG"
    fi
    # Section G, image périmée (php-fpm sans procps) : pgrep et pkill introuvables, `docker exec`
    # rend 127. Forme RÉELLE (constatée en épreuve) : l'erreur OCI est écrite sur la SORTIE
    # STANDARD, pas sur stderr — un `2>/dev/null` ne la fait pas taire. FAKE_PGREP_MISSING=1 : dès
    # le départ ; FAKE_PGREP_MISSING=silent : 127 sans aucune sortie ; FAKE_PGREP_MISSING=after :
    # l'outil disparaît une fois la commande enveloppée lancée (le contrôle de départ passe).
    # FAKE_PGREP_NOISE=1 : pgrep sans Behat rend 1 mais écrit une ligne parasite sur sa sortie.
    # FAKE_BEHAT_ALIVE=silent : Behat vivant, pgrep rend 0 SANS écrire de PID.
    tool=""
    [[ "$all" == *" pgrep "* ]] && tool=pgrep
    [[ "$all" == *" pkill "* ]] && tool=pkill
    if [[ -n "$tool" ]]; then
      case "${FAKE_PGREP_MISSING:-0}" in
        1) missing=oci ;;
        silent) missing=silent ;;
        after) if grep -qx commande-enveloppee "$FAKE_DOCKER_LOG"; then missing=oci; else missing=""; fi ;;
        *) missing="" ;;
      esac
      if [[ "$missing" == oci ]]; then
        printf 'OCI runtime exec failed: exec failed: unable to start container process: exec: "%s": executable file not found in $PATH: unknown\n' "$tool"
        exit 127
      fi
      [[ "$missing" == silent ]] && exit 127
    fi
    # Section G, Behat dans php-fpm : comme procps, pgrep/pkill sans processus trouvé rendent 1 (rien
    # sur la sortie). FAKE_BEHAT_UNDYING=1 : le Behat lancé par CE run ne meurt pas — une fois la
    # commande enveloppée lancée, pgrep rend toujours un PID, pkill « réussit » sans effet (avant, rien
    # ne tourne : le contrôle de départ passe). FAKE_BEHAT_ALIVE=1 : un Behat tourne déjà AVANT le run
    # (et ne meurt pas).
    if [[ "${FAKE_BEHAT_ALIVE:-0}" != "0" ]] \
      || { [[ "${FAKE_BEHAT_UNDYING:-0}" == "1" ]] && grep -qx commande-enveloppee "$FAKE_DOCKER_LOG"; }; then
      behat_alive=1
    else
      behat_alive=0
    fi
    if [[ "$all" == *pgrep*vendor/bin/behat* ]]; then
      if [[ "$behat_alive" == "1" ]]; then
        [[ "${FAKE_BEHAT_ALIVE:-0}" == silent ]] || printf '4242\n'
        exit 0
      fi
      [[ "${FAKE_PGREP_NOISE:-0}" == "1" ]] && printf 'avertissement parasite sur la sortie standard\n'
      exit 1
    fi
    if [[ "$all" == *pkill*vendor/bin/behat* ]]; then
      [[ "$behat_alive" == "1" ]] && exit 0
      exit 1
    fi
    # Section G : la base vue par l'application suit le backend/.env.local nommé par FAKE_ENV_LOCAL
    # (amateo_behat, amateo_local, sinon amateo_dev) ; FAKE_DB_FORCE l'impose (montage WSL figé dès
    # le départ) ; FAKE_DB_FROZEN nomme un fichier qui, non vide, dit la base vue quel que soit
    # .env.local (montage figé pendant le run, qui survit à la remise en place).
    # FAKE_DB_ADMIN_FORCE : la seule connexion admin répond cette base (preuve admin falsifiée).
    # Second acteur (fichiers à usage unique, déplacés sur FAKE_ENV_LOCAL) : FAKE_ENV_MARK_ON_READ à la
    # première lecture de la base ; FAKE_ENV_REWRITE juste après la preuve admin réussie.
    if [[ "$all" == *current_database* && -n "${FAKE_DB_FORCE:-}${FAKE_ENV_LOCAL:-}" ]]; then
      if [[ -n "${FAKE_ENV_MARK_ON_READ:-}" && -s "$FAKE_ENV_MARK_ON_READ" ]]; then
        mv -f "$FAKE_ENV_MARK_ON_READ" "$FAKE_ENV_LOCAL"
      fi
      if [[ -n "${FAKE_DB_ADMIN_FORCE:-}" && "$all" == *connection*admin* ]]; then
        db=$FAKE_DB_ADMIN_FORCE
      elif [[ -n "${FAKE_DB_FORCE:-}" ]]; then
        db=$FAKE_DB_FORCE
      elif [[ -n "${FAKE_DB_FROZEN:-}" && -s "$FAKE_DB_FROZEN" ]]; then
        db=$(cat "$FAKE_DB_FROZEN")
      elif grep -q amateo_behat "$FAKE_ENV_LOCAL" 2>/dev/null; then
        db=amateo_behat
      elif grep -q amateo_local "$FAKE_ENV_LOCAL" 2>/dev/null; then
        db=amateo_local
      else
        db=amateo_dev
      fi
      # FAKE_DB_BEHAT_ABSENT=1 : stack neuve, amateo_behat n'existe pas tant qu'aucun
      # `doctrine:database:create` n'est journalisé — la connexion échoue comme Postgres.
      if [[ "${FAKE_DB_BEHAT_ABSENT:-0}" == "1" && "$db" == amateo_behat ]] \
        && ! grep -q 'doctrine:database:create' "$FAKE_DOCKER_LOG"; then
        printf 'FATAL:  database "amateo_behat" does not exist\n' >&2
        exit 1
      fi
      if [[ "$all" == *psql* ]]; then printf '%s\n' "$db"; else printf ' db\n----\n%s\n' "$db"; fi
      if [[ -n "${FAKE_ENV_REWRITE:-}" && -s "$FAKE_ENV_REWRITE" && "$all" == *connection*admin* && "$db" == amateo_behat ]]; then
        mv -f "$FAKE_ENV_REWRITE" "$FAKE_ENV_LOCAL"
      fi
      exit 0
    fi
    # Second signal : à la lecture de la file Messenger (remise en place), le PID nommé par
    # FAKE_SECOND_SIGNAL_PIDFILE (à usage unique) reçoit FAKE_SECOND_SIGNAL, puis la file est vide.
    if [[ "$all" == *XLEN* && -n "${FAKE_SECOND_SIGNAL:-}" && -s "${FAKE_SECOND_SIGNAL_PIDFILE:-}" ]]; then
      kill -"$FAKE_SECOND_SIGNAL" "$(cat "$FAKE_SECOND_SIGNAL_PIDFILE")"
      rm -f "$FAKE_SECOND_SIGNAL_PIDFILE"
      printf '0\n'
      exit 0
    fi
    case "$all" in
      *pg_database*) printf 'amateo_dev\namateo_test\npostgres\n' ;;
      *psql*current_database*) printf 'amateo_dev\n' ;;
      *current_database*) printf ' db\n----\namateo_dev\n' ;;
      *" ps -q"* | *" ps --quiet"*) printf 'fakecontainerid\n' ;;
      *up-to-date*) : ;;
    esac
    exit 0
    ;;
esac
exit 0
EOF
chmod +x "$bin/docker"

# Un PATH sans git (git réellement ABSENT, pas un git qui échoue).
nogit="$tmp/no-git-bin"
mkdir -p "$nogit"
ln -s "$bin/docker" "$nogit/docker"
for tool in sh bash env sed awk grep cat printf basename dirname head tail tr cut sha1sum test id mktemp wc \
  pwd readlink realpath rm cp mv mkdir touch make date sleep sort uname; do
  path=$(command -v "$tool" 2>/dev/null) || continue
  [[ "$path" == /* ]] && ln -s "$path" "$nogit/$tool"
done

# ---------------------------------------------------------------------------- banc git
git_q() { git -c user.name=t -c user.email=t@t.t "$@" >/dev/null 2>&1; }

seed_repo() { # seed_repo <dossier> : un dépôt qui porte les vrais Makefiles et scripts
  local dest=$1 f
  mkdir -p "$dest"
  for f in Makefile backend/Makefile engine/Makefile frontend/Makefile docker-compose.yml \
    docker-compose.test.yml docker-compose.worktree.yml .env.dist .env.epreuve.dist .gitignore backend/.env \
    backend/scripts/with-sandbox.sh backend/scripts/with-behat-base.sh; do
    if [[ -f "$SRC/$f" ]]; then
      mkdir -p "$dest/$(dirname "$f")"
      cp -p "$SRC/$f" "$dest/$f"
    fi
  done
  mkdir -p "$dest/backend/scripts/lib"
  cp -p "$SRC"/backend/scripts/lib/*.sh "$dest/backend/scripts/lib/"
  git_q -C "$dest" init -b main
  git_q -C "$dest" add -f .
  git_q -C "$dest" commit -m seed
}

MAIN="$tmp/main"
seed_repo "$MAIN"
cp "$MAIN/.env.dist" "$MAIN/.env"
add_wt() { git_q -C "$MAIN" worktree add -b "branche-$(basename "$1")" "$1"; }

WT_A="$tmp/wt-a"
WT_B="$tmp/wt-b"
WT_C="$tmp/wt-c"
WT_D="$tmp/wt-d"
WT_E="$tmp/wt-e"
WT_SCHED="$tmp/nomme/scheduler"
mkdir -p "$tmp/nomme"
for w in "$WT_A" "$WT_B" "$WT_C" "$WT_D" "$WT_E" "$WT_SCHED"; do add_wt "$w"; done

FOREIGN="$tmp/autre-depot"
seed_repo "$FOREIGN"
FOREIGN_WT="$tmp/autre-depot-wt"
git_q -C "$FOREIGN" worktree add -b branche-etrangere "$FOREIGN_WT"

hash_of() { printf '%s' "$1" | sha1sum | cut -c1-12; }
H_A=$(hash_of "$WT_A")

write_nu_env() { # write_nu_env <worktree> : le .env qu'attend le mode nu
  cat "$MAIN/.env.dist" >"$1/.env"
  printf 'AMATEO_STACK=amateo-test-%s\n' "$(hash_of "$1")" >>"$1/.env"
}
set_label() { printf '%s\n' "$1" >"$FAKE_DOCKER_STATE"; }
clear_label() { : >"$FAKE_DOCKER_STATE"; }
reset_log() { : >"$FAKE_DOCKER_LOG"; }
clear_label
reset_log

PRINCIPAL_COMPOSE="docker compose --env-file $MAIN/.env -f $MAIN/docker-compose.yml"
EPREUVE_COMPOSE="docker compose -p amateo-epreuve --env-file $WT_A/.env -f $WT_A/docker-compose.yml -f $WT_A/docker-compose.worktree.yml"
NU_COMPOSE="docker compose -p amateo-test-$H_A --env-file $WT_A/.env -f $WT_A/docker-compose.yml -f $WT_A/docker-compose.worktree.yml -f $WT_A/docker-compose.test.yml"

# ---------------------------------------------------------------------------- outils d'assertion
resolve_out=""
resolve_rc=0
resolve() { # resolve <root> [faire avec PATH…]
  resolve_out=$(PATH="$bin:$PATH" sh "$MAIN/$RESOLVE_REL" "$1" 2>/dev/null)
  resolve_rc=$?
}
field() { # valeur d'une ligne KEY= (guillemets d'un éventuel format eval-able retirés)
  printf '%s\n' "$resolve_out" | sed -n "s/^$1=//p" | sed "s/^['\"]//; s/['\"]\$//"
}
assert_mode() { # assert_mode <libellé> <mode attendu>
  if [[ "$resolve_rc" -ne 0 ]]; then
    fail "$1 : stack-resolve doit sortir 0, a rendu $resolve_rc"
  elif [[ "$(field STACK_MODE)" != "$2" ]]; then
    fail "$1 : STACK_MODE attendu « $2 », obtenu « $(field STACK_MODE) »"
  else
    pass
  fi
}
assert_field() { # assert_field <libellé> <clé> <valeur>
  if [[ "$(field "$2")" == "$3" ]]; then
    pass
  else
    fail "$1 : $2 attendu « $3 », obtenu « $(field "$2") »"
  fi
}

mk_out=""
mk_rc=0
mk() { # exécution réelle sous faux docker ; journal remis à zéro
  reset_log
  mk_out=$(PATH="$bin:$PATH" make "$@" 2>&1)
  mk_rc=$?
}
mkn() { # make -n sous faux docker
  mk_out=$(PATH="$bin:$PATH" make -n "$@" 2>&1)
  mk_rc=$?
}
compose_lines() { # lignes de docker compose du make -n, commentaires de recette exclus
  printf '%s\n' "$mk_out" | grep -F 'docker compose' | grep -vE '^[[:space:]]*#'
}
assert_all_compose() { # assert_all_compose <libellé> <préfixe exact attendu> [<sous-chaîne interdite>]
  local label=$1 want=$2 forbid=${3:-} lines
  if [[ "$mk_rc" -ne 0 ]]; then
    fail "$label : make -n a échoué ($mk_rc) : $(printf '%s' "$mk_out" | tail -n 2)"
    return
  fi
  lines=$(compose_lines)
  if [[ -z "$lines" ]]; then
    fail "$label : aucune ligne docker compose (témoin vide)"
    return
  fi
  local bad
  bad=$(printf '%s\n' "$lines" | grep -vF -- "$want" | head -n 1)
  if [[ -n "$bad" ]]; then
    fail "$label : ligne hors stack attendue : $bad"
    return
  fi
  if [[ -n "$forbid" ]] && printf '%s\n' "$lines" | grep -qF -- "$forbid"; then
    fail "$label : « $forbid » ne doit pas apparaître"
    return
  fi
  pass
}
assert_php_exec_is_test() { # assert_php_exec_is_test <libellé> : chaque exec php/composer force APP_ENV=test
  local label=$1 lines bad
  lines=$(compose_lines | grep -E ' php-fpm (php|composer) ')
  if [[ -z "$lines" ]]; then
    fail "$label : aucune exécution php/composer (témoin vide)"
    return
  fi
  bad=$(printf '%s\n' "$lines" | grep -vF -- '-e APP_ENV=test' | head -n 1)
  if [[ -n "$bad" ]]; then fail "$label : APP_ENV=test non forcé : $bad"; else pass; fi
}
no_compose_called() { ! grep -q '^compose' "$FAKE_DOCKER_LOG"; }
assert_refused() { # assert_refused <libellé> <message exact attendu, vide = tout message>
  local label=$1 msg=${2:-}
  if [[ "$mk_rc" -eq 0 ]]; then
    fail "$label : devait être refusé, a réussi"
    return
  fi
  if ! no_compose_called; then
    fail "$label : refus APRÈS un appel compose : $(grep -m1 '^compose' "$FAKE_DOCKER_LOG")"
    return
  fi
  if [[ -n "$msg" ]] && ! printf '%s' "$mk_out" | grep -qF -- "$msg"; then
    fail "$label : message attendu « $msg », obtenu : $(printf '%s' "$mk_out" | tail -n 2)"
    return
  fi
  pass
}
log_has() { grep -qF -- "$1" "$FAKE_DOCKER_LOG"; }
log_lacks() { ! grep -qF -- "$1" "$FAKE_DOCKER_LOG"; }
env_has_exact() { grep -qxF -- "$2" "$1/.env" 2>/dev/null; }

# ============================================================================== A. résolution
section "A. stack-resolve : les quatre états et unknown"

check "stack-resolve.sh doit exister" test -f "$SRC/$RESOLVE_REL"

clear_label
resolve "$MAIN"
assert_mode "principal" principal
assert_field "principal" STACK_ROOT "$MAIN"
assert_field "principal" COMPOSE "$PRINCIPAL_COMPOSE"

set_label "$WT_A"
resolve "$WT_A"
assert_mode "épreuve (label == worktree)" epreuve
assert_field "épreuve" STACK_ROOT "$WT_A"
assert_field "épreuve" COMPOSE "$EPREUVE_COMPOSE"

# La stack d'épreuve appartient à un AUTRE worktree : celui-ci reste nu.
resolve "$WT_B"
assert_mode "nu (label == autre worktree)" nu

clear_label
resolve "$WT_A"
assert_mode "nu (aucun label)" nu
assert_field "nu" STACK_ROOT "$WT_A"
assert_field "nu" COMPOSE "$NU_COMPOSE"
assert_field "nu" TEST_PROJECT "amateo-test-$H_A"

# Le hook pre-commit de git exporte GIT_DIR : la détection ne doit pas s'y laisser prendre.
resolve_out=$(GIT_DIR="$MAIN/.git" GIT_WORK_TREE="$MAIN" PATH="$bin:$PATH" sh "$MAIN/$RESOLVE_REL" "$WT_A" 2>/dev/null)
resolve_rc=$?
assert_mode "nu même avec GIT_DIR/GIT_WORK_TREE hérités" nu

# Sans argument : la racine se déduit de l'emplacement du script.
resolve_out=$(cd / && PATH="$bin:$PATH" sh "$WT_A/$RESOLVE_REL" 2>/dev/null)
resolve_rc=$?
assert_mode "racine déduite du script" nu
assert_field "racine déduite du script" STACK_ROOT "$WT_A"

resolve_out=$(PATH="$nogit" sh "$MAIN/$RESOLVE_REL" "$MAIN" 2>/dev/null)
resolve_rc=$?
assert_mode "git absent" unknown

resolve "$WT_A/backend"
assert_mode "toplevel ≠ root (sous-dossier)" unknown

NOT_REPO="$tmp/hors-depot"
mkdir -p "$NOT_REPO"
resolve "$NOT_REPO"
assert_mode "dossier hors dépôt (sortie git vide)" unknown

resolve_out=$(FAKE_DOCKER_PS_FAIL=1 PATH="$bin:$PATH" sh "$MAIN/$RESOLVE_REL" "$WT_A" 2>/dev/null)
resolve_rc=$?
assert_mode "docker ps en échec : on ne sait pas qui occupe, donc unknown" unknown

resolve "$WT_SCHED"
assert_mode "worktree nommé scheduler (projet compose par défaut du fondateur)" unknown

# ============================================================================== B. routage (make -n)
section "B. routage des cibles (make -n)"

write_nu_env "$WT_A"
clear_label

backend_closed="install tests-complete test phpunit phpstan cs cs-fix rector db-init-test db-empty-test purge-test-cache coverage jwt-keys lint composer-unused test-up test-down test-destroy test-check"
for target in $backend_closed; do
  mkn -C "$WT_A/backend" "$target"
  assert_all_compose "nu backend/$target" "$NU_COMPOSE"
done
# Celles qui exécutent du php/composer : APP_ENV=test forcé (EXEC et EXECROOT).
for target in install tests-complete test phpunit phpstan cs cs-fix rector db-init-test db-empty-test purge-test-cache coverage jwt-keys lint composer-unused; do
  mkn -C "$WT_A/backend" "$target"
  assert_php_exec_is_test "nu backend/$target"
done
# Le forçage résiste à une surcharge en ligne de commande.
mkn -C "$WT_A/backend" rector APP_ENV=dev
assert_php_exec_is_test "nu backend/rector APP_ENV=dev"
# EXECROOT nommément : db-empty-test est sa seule cible de la liste fermée.
mkn -C "$WT_A/backend" db-empty-test
if compose_lines | grep -F 'doctrine:database:drop' | grep -qF -- "$NU_COMPOSE exec -e APP_ENV=test"; then
  pass
else
  fail "nu : EXECROOT doit porter la compose privée et -e APP_ENV=test (db-empty-test)"
fi

for target in install test coverage lint; do
  mkn -C "$WT_A/engine" "$target"
  assert_all_compose "nu engine/$target" "$NU_COMPOSE"
done
for target in install test coverage lint; do
  mkn -C "$WT_A/frontend" "$target"
  assert_all_compose "nu frontend/$target" "$NU_COMPOSE"
done
for target in install test lint; do
  mkn -C "$WT_A" "$target"
  assert_all_compose "nu racine/$target" "$NU_COMPOSE"
done

# Épreuve : tout passe, sur le projet littéral, sans la compose privée.
set_label "$WT_A"
for spec in "backend test" "backend tests-complete" "backend db-empty" "backend db-init" "backend seed-bccl" "backend behat" \
  "backend tests-engine-semantics" "engine test" "frontend e2e" "frontend dev" ". start" ". restart" ". status"; do
  read -r dir target <<<"$spec"
  mkn -C "$WT_A/$dir" "$target"
  assert_all_compose "épreuve $dir/$target" "$EPREUVE_COMPOSE" "docker-compose.test.yml"
done
clear_label

# Principal : le défaut du fondateur, sans -p, sans compose privée.
for spec in "backend test" "backend tests-complete" "backend db-empty" "backend seed-demo" "backend behat" "engine test" \
  "frontend lint" "frontend dev" ". start" ". restart" ". play"; do
  read -r dir target <<<"$spec"
  mkn -C "$MAIN/$dir" "$target"
  assert_all_compose "principal $dir/$target" "$PRINCIPAL_COMPOSE" " -p "
done
mkn -C "$MAIN/backend" phpunit
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "principal : make -n phpunit doit rester permis"; fi

# ============================================================================== C. refus (exécution réelle)
section "C. refus (exécution réelle sous faux docker)"

# C.1 — cibles hors liste fermée, en nu.
assert_nu_refuses() { # assert_nu_refuses <sous-dossier> <cible…>
  local dir=$1 target
  shift
  for target in "$@"; do
    mk -C "$WT_A/$dir" "$target"
    assert_refused "nu $dir/$target" "$target : indisponible en worktree nu"
  done
}
write_nu_env "$WT_A"
clear_label
assert_nu_refuses backend play-env db-empty db-init seed-demo seed-bccl seed-holidays seed-league behat tests-engine-semantics
assert_nu_refuses . play db-empty start restart stop clean-volumes reset bootstrap
assert_nu_refuses frontend start dev e2e stop
assert_nu_refuses engine exec format
check "nu : play-env refusé ne doit pas écrire backend/.env.local" test ! -e "$WT_A/backend/.env.local"

# C.2 — .env du mode nu : sans le bon AMATEO_STACK, un conteneur retomberait sur amateo_network.
rm -f "$WT_A/.env"
mk -C "$WT_A/backend" test
assert_refused "nu sans .env" "AMATEO_STACK"
printf 'AMATEO_STACK=amateo-test-000000000000\n' >"$WT_A/.env"
mk -C "$WT_A/backend" test
assert_refused "nu avec AMATEO_STACK d'un autre worktree" "AMATEO_STACK"
printf 'AMATEO_STACK=amateo-test-%sx\n' "$H_A" >"$WT_A/.env"
mk -C "$WT_A/backend" test
assert_refused "nu avec AMATEO_STACK presque exact" "AMATEO_STACK"
cat "$MAIN/.env.dist" >"$WT_A/.env"
mk -C "$WT_A/engine" test
assert_refused "nu engine/test sans AMATEO_STACK" "AMATEO_STACK"
mk -C "$WT_A/frontend" lint
assert_refused "nu frontend/lint sans AMATEO_STACK" "AMATEO_STACK"

# C.3 — sauf test-up, qui le réécrit toujours (absent, puis faux).
rm -f "$WT_A/.env"
mk -C "$WT_A/backend" test-up
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "test-up sans .env doit réussir : $(printf '%s' "$mk_out" | tail -n 2)"; fi
check "test-up sans .env : AMATEO_STACK exact" env_has_exact "$WT_A" "AMATEO_STACK=amateo-test-$H_A"
check "test-up : les clés requises par la compose sont là" grep -q '^POSTGRES_DB=' "$WT_A/.env"
check "test-up démarre la compose privée" log_has "compose -p amateo-test-$H_A --env-file $WT_A/.env -f $WT_A/docker-compose.yml -f $WT_A/docker-compose.worktree.yml -f $WT_A/docker-compose.test.yml up"
printf 'AMATEO_STACK=amateo-epreuve\n' >"$WT_A/.env"
cat "$MAIN/.env.dist" >>"$WT_A/.env"
mk -C "$WT_A/backend" test-up
check "test-up réécrit un AMATEO_STACK faux" env_has_exact "$WT_A" "AMATEO_STACK=amateo-test-$H_A"
if [[ "$(grep -c '^AMATEO_STACK=' "$WT_A/.env")" == "1" ]]; then pass; else fail "test-up : AMATEO_STACK doit apparaître une seule fois"; fi
mk -C "$WT_A/backend" test-down
check "test-down arrête la compose privée" grep -qE "^compose -p amateo-test-$H_A .* down" "$FAKE_DOCKER_LOG"
mk -C "$WT_A/backend" test-destroy
check "test-destroy détruit les volumes privés" grep -qE "compose -p amateo-test-$H_A .* down .*(-v|--volumes)" "$FAKE_DOCKER_LOG"

# C.4 — création de .env refusée hors principal.
rm -f "$WT_A/.env"
mk -C "$WT_A" .env
assert_refused "règle .env en nu"
check "règle .env en nu : aucun .env créé" test ! -e "$WT_A/.env"
mk -C "$WT_A/frontend" ../.env
check "règle ../.env du frontend en nu : aucun .env créé" test ! -e "$WT_A/.env"
set_label "$WT_A"
mk -C "$WT_A" .env
assert_refused "règle .env en épreuve"
clear_label
rm -f "$MAIN/.env"
mkn -C "$MAIN" .env
if [[ "$mk_rc" -eq 0 ]] && printf '%s' "$mk_out" | grep -qF 'cp .env.dist .env'; then pass; else fail "principal : la règle .env reste permise"; fi
cp "$MAIN/.env.dist" "$MAIN/.env"

# C.5 — play-env refusé en épreuve aussi.
set_label "$WT_A"
cat "$MAIN/.env.dist" >"$WT_A/.env"
mk -C "$WT_A/backend" play-env
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "épreuve : play-env doit être refusé"; fi
check "épreuve : play-env n'écrit pas backend/.env.local" test ! -e "$WT_A/backend/.env.local"
clear_label

# C.6 — unknown : toute cible Docker refusée, message exact.
write_nu_env "$WT_A"
FAKE_DOCKER_PS_FAIL=1 mk -C "$WT_A/backend" test
assert_refused "unknown (docker ps KO) backend/test" "$UNKNOWN_MSG"
FAKE_DOCKER_PS_FAIL=1 mk -C "$WT_A" test
assert_refused "unknown (docker ps KO) racine/test" "$UNKNOWN_MSG"
FAKE_DOCKER_PS_FAIL=1 mk -C "$WT_A/engine" test
assert_refused "unknown (docker ps KO) engine/test" "$UNKNOWN_MSG"
FAKE_DOCKER_PS_FAIL=1 mk -C "$WT_A/frontend" test
assert_refused "unknown (docker ps KO) frontend/test" "$UNKNOWN_MSG"
cp -a "$MAIN/backend" "$NOT_REPO/backend"
cp -p "$MAIN/docker-compose.yml" "$MAIN/.env" "$NOT_REPO/"
mk -C "$NOT_REPO/backend" test
assert_refused "copie hors dépôt backend/test" "$UNKNOWN_MSG"

# C.7 — worktree nommé scheduler : refus nommé, sur chaque Makefile.
for dir in backend engine frontend .; do
  mk -C "$WT_SCHED/$dir" test
  assert_refused "worktree scheduler $dir/test" "worktree nommé “scheduler” : refusé"
done

# ============================================================================== D. epreuve-up
section "D. epreuve-up (exécution réelle sous faux docker)"
clear_label

assert_no_mount() { # assert_no_mount <libellé>
  if [[ "$mk_rc" -eq 0 ]]; then
    fail "$1 : devait être refusé"
    return
  fi
  if log_has ' up '; then
    fail "$1 : un montage a été lancé malgré le refus"
    return
  fi
  pass
}

# D.1 — preuve : chaque dossier qui n'est pas un worktree de CE dépôt est refusé.
mk -C "$MAIN" epreuve-up
assert_no_mount "WT absent"
mk -C "$MAIN" epreuve-up "WT=$MAIN"
assert_no_mount "WT = le dépôt principal"
mk -C "$MAIN" epreuve-up "WT=$WT_A/backend"
assert_no_mount "WT = sous-dossier d'un worktree"
mk -C "$MAIN" epreuve-up "WT=$FOREIGN_WT"
assert_no_mount "WT = worktree d'un autre dépôt"
mk -C "$MAIN" epreuve-up "WT=$WT_SCHED"
assert_no_mount "WT = worktree nommé scheduler"
mk -C "$MAIN" epreuve-up "WT=$tmp/nexiste-pas"
assert_no_mount "WT inexistant"
reset_log
mk_out=$(PATH="$nogit" make -C "$MAIN" epreuve-up "WT=$WT_A" 2>&1)
mk_rc=$?
assert_no_mount "git absent : les lignes de preuve sont vides"
check "un refus laisse la stack libre" test ! -s "$FAKE_DOCKER_STATE"

# D.2 — montage complet, avec slash final (WT normalisé).
rm -f "$WT_A/.env"
mk -C "$MAIN" epreuve-up "WT=$WT_A/"
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "epreuve-up doit réussir : $(printf '%s' "$mk_out" | tail -n 3)"; fi
if [[ "$(cat "$FAKE_DOCKER_STATE")" == "$WT_A" ]]; then
  pass
else
  fail "slash final : label attendu $WT_A, obtenu « $(cat "$FAKE_DOCKER_STATE") »"
fi
check "montage : test-down du worktree d'abord" log_has "compose -p amateo-test-$H_A"
check "montage : .env issu de .env.epreuve.dist" env_has_exact "$WT_A" "AMATEO_STACK=amateo-epreuve"
check "montage : seed-bccl" log_has "app:bccl:seed"
check "montage : vacances" log_has "app:school-holidays:seed"
check "montage : fériés" log_has "app:public-holidays:seed"
check "montage : ligue" log_has "app:league-windows:seed"
check "montage : jamais seed-demo avec seed-bccl" log_lacks "app:demo:seed"
check "montage : clés JWT" log_has "lexik:jwt:generate-keypair"
stray=$(grep '^compose' "$FAKE_DOCKER_LOG" | grep -vE -- "-p (amateo-epreuve|amateo-test-$H_A) " | head -n 1)
if [[ -z "$stray" ]]; then pass; else fail "montage : appel compose hors projet (stack du fondateur ?) : $stray"; fi

# D.3 — même worktree, montage terminé : statut, aucun effet.
sum_before=$(sha1sum "$WT_A/.env" | cut -d' ' -f1)
mk -C "$MAIN" epreuve-up "WT=$WT_A"
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "second epreuve-up : statut attendu, a échoué"; fi
check "second epreuve-up : aucun up" log_lacks " up "
check "second epreuve-up : aucun seed" log_lacks "app:bccl:seed"
if [[ "$(sha1sum "$WT_A/.env" | cut -d' ' -f1)" == "$sum_before" ]]; then pass; else fail "second epreuve-up : .env modifié"; fi

# D.4 — sauf RESEED=1.
mk -C "$MAIN" epreuve-up "WT=$WT_A" RESEED=1
check "RESEED=1 rejoue le seed" log_has "app:bccl:seed"

# D.5 — occupée par un autre.
mk -C "$MAIN" epreuve-up "WT=$WT_B"
assert_no_mount "stack occupée"
if printf '%s' "$mk_out" | grep -qF "stack d'épreuve OCCUPÉE par $WT_A (branche-wt-a) — make epreuve-down d'abord"; then
  pass
else
  fail "stack occupée : message attendu, obtenu : $(printf '%s' "$mk_out" | tail -n 2)"
fi
if [[ "$(cat "$FAKE_DOCKER_STATE")" == "$WT_A" ]]; then pass; else fail "stack occupée : l'occupant a changé"; fi

# D.6 — les autres cibles, toutes sur le projet littéral.
mk -C "$MAIN" epreuve-status
if [[ "$mk_rc" -eq 0 ]] && printf '%s' "$mk_out" | grep -qF "$WT_A"; then pass; else fail "epreuve-status doit nommer l'occupant"; fi
mkn -C "$MAIN" epreuve-dev "WT=$WT_A"
if [[ "$mk_rc" -eq 0 ]] && compose_lines | grep -F -- '-p amateo-epreuve' | grep -qF -- '--profile dev'; then
  pass
else
  fail "epreuve-dev : doit lancer le profil dev sur -p amateo-epreuve"
fi
mk -C "$MAIN" epreuve-check "WT=$WT_A"
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "epreuve-check sur une stack saine : $(printf '%s' "$mk_out" | tail -n 3)"; fi
check "epreuve-check interroge la base réelle" log_has "current_database"
mk -C "$MAIN" epreuve-down
check "epreuve-down vise le projet littéral" grep -qE '^compose -p amateo-epreuve .*down' "$FAKE_DOCKER_LOG"

# D.7 — montage interrompu : pas de marque → refus demandant RESEED=1 ou epreuve-destroy.
clear_label
FAKE_DOCKER_FAIL_ON=app:bccl:seed mk -C "$MAIN" epreuve-up "WT=$WT_C"
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "un seed en échec doit faire échouer epreuve-up"; fi
if [[ "$(cat "$FAKE_DOCKER_STATE")" == "$WT_C" ]]; then pass; else fail "banc : montage interrompu, stack attendue occupée par WT_C"; fi
mk -C "$MAIN" epreuve-up "WT=$WT_C"
assert_no_mount "même worktree sans marque"
if printf '%s' "$mk_out" | grep -qF 'RESEED=1' && printf '%s' "$mk_out" | grep -qF 'epreuve-destroy'; then
  pass
else
  fail "sans marque : le refus doit nommer RESEED=1 et epreuve-destroy : $(printf '%s' "$mk_out" | tail -n 2)"
fi
mk -C "$MAIN" epreuve-up "WT=$WT_C" RESEED=1
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "RESEED=1 après interruption doit terminer le montage"; fi
mk -C "$MAIN" epreuve-up "WT=$WT_C"
check "marque posée par RESEED=1 : second appel sans effet" log_lacks "app:bccl:seed"

# D.8 — destroy : volumes, .env retiré, marque effacée (un remontage rejoue le seed).
mk -C "$MAIN" epreuve-destroy "WT=$WT_C"
check "epreuve-destroy détruit les volumes" grep -qE '^compose -p amateo-epreuve .*down .*(-v|--volumes)' "$FAKE_DOCKER_LOG"
check "epreuve-destroy retire le .env du worktree" test ! -e "$WT_C/.env"
clear_label
mk -C "$MAIN" epreuve-up "WT=$WT_C"
check "après destroy, la marque est partie : remontage complet" log_has "app:bccl:seed"
clear_label

# ============================================================================== E. scripts mutateurs
section "E. sandbox-guard, mutation-confirm, with-sandbox suivent la stack résolue"

run_tool() { # run_tool <commande…> : journal remis à zéro, faux docker
  reset_log
  mk_out=$(PATH="$bin:$PATH" "$@" 2>&1)
  mk_rc=$?
}
assert_log_compose() { # assert_log_compose <libellé> <préfixe exact, sans "docker ">
  local label=$1 want=$2 lines bad
  lines=$(grep '^compose' "$FAKE_DOCKER_LOG")
  if [[ -z "$lines" ]]; then
    fail "$label : aucun appel compose (rc=$mk_rc)"
    return
  fi
  bad=$(printf '%s\n' "$lines" | grep -vF -- "$want" | head -n 1)
  if [[ -n "$bad" ]]; then fail "$label : appel hors stack : $bad"; else pass; fi
}
EP_D="compose -p amateo-epreuve --env-file $WT_D/.env -f $WT_D/docker-compose.yml -f $WT_D/docker-compose.worktree.yml"
PR_D="compose --env-file $MAIN/.env -f $MAIN/docker-compose.yml"
H_E=$(hash_of "$WT_E")
NU_E="compose -p amateo-test-$H_E --env-file $WT_E/.env -f $WT_E/docker-compose.yml -f $WT_E/docker-compose.worktree.yml -f $WT_E/docker-compose.test.yml"

cat "$MAIN/.env.dist" >"$WT_D/.env"
set_label "$WT_D"
run_tool bash "$WT_D/backend/scripts/lib/sandbox-guard.sh"
assert_log_compose "sandbox-guard en épreuve" "$EP_D"
run_tool bash "$WT_D/backend/scripts/lib/mutation-confirm.sh" etiquette
assert_log_compose "mutation-confirm en épreuve" "$EP_D"
run_tool bash "$WT_D/backend/scripts/with-sandbox.sh" true
assert_log_compose "with-sandbox en épreuve" "$EP_D"
clear_label

run_tool bash "$MAIN/backend/scripts/lib/sandbox-guard.sh"
assert_log_compose "sandbox-guard en principal" "$PR_D"
run_tool bash "$MAIN/backend/scripts/lib/mutation-confirm.sh" etiquette
assert_log_compose "mutation-confirm en principal" "$PR_D"
run_tool bash "$MAIN/backend/scripts/with-sandbox.sh" true
assert_log_compose "with-sandbox en principal" "$PR_D"

write_nu_env "$WT_E"
run_tool bash "$WT_E/backend/scripts/lib/sandbox-guard.sh"
assert_log_compose "sandbox-guard en nu" "$NU_E"

for tool in "lib/sandbox-guard.sh" "lib/mutation-confirm.sh etiquette" "with-sandbox.sh true"; do
  read -r script arg <<<"$tool"
  # shellcheck disable=SC2086
  FAKE_DOCKER_PS_FAIL=1 run_tool bash "$WT_E/backend/scripts/$script" $arg
  assert_refused "unknown : $script" ""
done

# ============================================================================== F. balayage
# Promesse : `stack-sweep.sh` retire les stacks amateo-test-*/agent-* dont le worktree a disparu,
# jamais celle d'un worktree vivant (chemin brut ET physique, basename), ni `scheduler`, ni
# `amateo-epreuve`, ni la copie courante ; il ne prune que le cache de build, et ne fait jamais
# échouer `tests-complete`, qu'il ouvre dans les trois modes. Volet statique (recette, prérequis) :
# Unit/Scripts/WorktreeTestRoutingTest::testSweepTargetRetiresProjectsWithoutAWorktree et
# ::testTestsCompleteSweepsFirst.
section "F. stack-sweep : balayage des stacks orphelines (exécution réelle sous faux docker)"

SWEEP_REL=backend/scripts/lib/stack-sweep.sh
export FAKE_DOCKER_PROJECTS="$tmp/docker-projects"
ORPH=amateo-test-0123456789ab
check "stack-sweep.sh doit exister" test -f "$SRC/$SWEEP_REL"

projects() { printf '%s\n' "$@" >"$FAKE_DOCKER_PROJECTS"; } # projects "<type> <projet> [<nom>]"…
full() { printf 'container %s php-fpm\nvolume %s pgdata\nnetwork %s default\nimage %s php-fpm\n' "$1" "$1" "$1" "$1"; }
paused() { printf 'volume %s pgdata\nimage %s php-fpm\n' "$1" "$1"; } # après test-down : volumes et images
sweep_out=""
sweep_err=""
sweep_rc=0
sweep() { # sweep <racine> [<projet de test>] ; SWEEP_PATH remplace le PATH (git absent)
  reset_log
  sweep_out=$(PATH="${SWEEP_PATH:-$bin:$PATH}" sh "$MAIN/$SWEEP_REL" "$@" 2>"$tmp/sweep.err")
  sweep_rc=$?
  sweep_err=$(cat "$tmp/sweep.err")
}
REMOVAL='^(rm|container rm|volume rm|network rm|rmi|image rm) |^compose .* down'
touched() { grep -E -- "$REMOVAL" "$FAKE_DOCKER_LOG" | grep -qF -- "$1"; }
assert_sweep_ran() { # assert_sweep_ran <libellé> : exit 0 et au moins un message du balayage
  if [[ "$sweep_rc" -ne 0 ]]; then
    fail "$1 : stack-sweep doit sortir 0, a rendu $sweep_rc : $(printf '%s' "$sweep_err" | tail -n 2)"
  elif ! printf '%s\n' "$sweep_err" | grep -q '^test-sweep : '; then
    fail "$1 : aucun message « test-sweep : » sur stderr (témoin vide)"
  else
    pass
  fi
}
assert_err_line() { # assert_err_line <libellé> <ligne exacte attendue sur stderr>
  if printf '%s\n' "$sweep_err" | grep -qxF -- "$2"; then pass; else fail "$1 : ligne attendue « $2 », stderr : $(printf '%s' "$sweep_err" | tail -n 3)"; fi
}
assert_removed() { # assert_removed <libellé> <projet> : conteneurs, volumes, réseau, images, par label
  local label=$1 p=$2 kind
  for kind in "^(rm|container rm) (-f|--force) .*ctr-$p-" "^volume rm .*${p}_" "^network rm .*${p}_" "^(rmi|image rm) .*$p-"; do
    if ! grep -qE -- "$kind" "$FAKE_DOCKER_LOG"; then
      fail "$label : $p non retiré (attendu une ligne $kind)"
      return
    fi
  done
  if ! log_has "label=com.docker.compose.project=$p"; then
    fail "$label : objets de $p non cherchés par leur label compose"
    return
  fi
  if ! log_has "reference=$p-*"; then
    fail "$label : images de $p non cherchées par reference=$p-*"
    return
  fi
  assert_err_line "$label" "test-sweep : retrait de $p (worktree disparu)"
}
assert_kept() { # assert_kept <libellé> <projet>
  if touched "$2"; then
    fail "$1 : $2 retiré alors qu'il doit survivre : $(grep -E -- "$REMOVAL" "$FAKE_DOCKER_LOG" | grep -F -- "$2" | head -n 1)"
  elif printf '%s\n' "$sweep_err" | grep -qF -- "retrait de $2 "; then
    fail "$1 : $2 annoncé retiré"
  else
    pass
  fi
}
assert_nothing_removed() { # assert_nothing_removed <libellé> : aucun retrait, aucun prune
  if grep -qE -- "$REMOVAL|prune" "$FAKE_DOCKER_LOG"; then
    fail "$1 : retrait ou prune inattendu : $(grep -E -- "$REMOVAL|prune" "$FAKE_DOCKER_LOG" | head -n 1)"
  else
    pass
  fi
}

# F1 — un orphelin (hash d'aucun worktree) est retiré en entier, par label.
projects "$(full "$ORPH")"
sweep "$MAIN"
assert_sweep_ran "F1"
assert_removed "F1 orphelin" "$ORPH"
assert_err_line "F1 compte" "test-sweep : 1 stack orpheline retirée"

# F2 — la stack d'un worktree vivant (pausée par test-down ou epreuve-up) survit ; témoin : l'orphelin part.
projects "$(paused "amateo-test-$H_A")" "$(full "$ORPH")"
sweep "$MAIN"
assert_sweep_ran "F2"
assert_kept "F2 worktree vivant" "amateo-test-$H_A"
assert_removed "F2 témoin" "$ORPH"
projects "$(paused "amateo-test-$H_A")"
sweep "$MAIN"
assert_sweep_ran "F2 sans orphelin"
if grep -qE -- "$REMOVAL" "$FAKE_DOCKER_LOG"; then fail "F2 sans orphelin : retrait inattendu"; else pass; fi
assert_err_line "F2 sans orphelin" "test-sweep : aucune stack orpheline"

# F3a — worktree ajouté via un lien symbolique : la stack née de son chemin physique survit.
mkdir -p "$tmp/reel-s"
ln -s "$tmp/reel-s" "$tmp/lien"
add_wt "$tmp/lien/wt-s"
H_S=$(hash_of "$tmp/reel-s/wt-s")
projects "$(full "amateo-test-$H_S")" "$(full "$ORPH")"
sweep "$MAIN"
assert_sweep_ran "F3a"
assert_kept "F3a worktree ajouté via un lien" "amateo-test-$H_S"
assert_removed "F3a témoin" "$ORPH"

# F3b — parent déplacé derrière un lien APRÈS l'ajout : git rend le chemin brut, stack-resolve le
# physique ; les deux stacks survivent. Une version ne gardant que le hash brut rend F3b rouge.
mkdir -p "$tmp/real"
add_wt "$tmp/real/wt-m"
mv "$tmp/real" "$tmp/real2"
ln -s "$tmp/real2" "$tmp/real"
H_RAW=$(hash_of "$tmp/real/wt-m")
H_PHYS=$(hash_of "$tmp/real2/wt-m")
if [[ "$H_RAW" != "$H_PHYS" ]] && git -C "$MAIN" worktree list --porcelain | grep -qxF "worktree $tmp/real/wt-m"; then
  pass
else
  fail "F3b banc : git doit lister le chemin brut $tmp/real/wt-m, de hash distinct du physique"
fi
projects "$(full "amateo-test-$H_RAW")" "$(full "amateo-test-$H_PHYS")" "$(full "$ORPH")"
sweep "$MAIN"
assert_sweep_ran "F3b"
assert_kept "F3b hash du chemin brut" "amateo-test-$H_RAW"
assert_kept "F3b hash du chemin physique" "amateo-test-$H_PHYS"
assert_removed "F3b témoin" "$ORPH"

# F4 — la stack du fondateur et l'épreuve (4 volumes sans conteneur) ne sont jamais touchées.
projects "$(full scheduler)" "volume amateo-epreuve pgdata" "volume amateo-epreuve redis" \
  "volume amateo-epreuve mercure_data" "volume amateo-epreuve mercure_config" "image amateo-epreuve php-fpm" "$(full "$ORPH")"
sweep "$MAIN"
assert_sweep_ran "F4"
assert_kept "F4 stack du fondateur" scheduler
assert_kept "F4 stack d'épreuve" amateo-epreuve
assert_removed "F4 témoin" "$ORPH"

# F5 — la copie courante (TEST_PROJECT) est gardée même si git ne la liste pas.
projects "$(full amateo-test-fedcba987654)" "$(full "$ORPH")"
sweep "$MAIN" amateo-test-fedcba987654
assert_sweep_ran "F5"
assert_kept "F5 copie courante" amateo-test-fedcba987654
assert_removed "F5 témoin" "$ORPH"

# F6 — agent-* : retiré sans worktree, gardé si le basename d'un worktree vivant répond.
add_wt "$tmp/agent-keep"
projects "$(full agent-zz)" "$(full agent-keep)"
sweep "$MAIN"
assert_sweep_ran "F6"
assert_removed "F6 agent-* sans worktree" agent-zz
assert_kept "F6 agent-* au basename vivant" agent-keep

# F7 — liste des worktrees indisponible : message, aucun retrait, aucun prune, exit 0.
UNAVAILABLE='test-sweep : liste des worktrees indisponible, aucun retrait'
projects "$(full "$ORPH")"
SWEEP_PATH=$nogit sweep "$MAIN"
assert_sweep_ran "F7 git absent"
assert_err_line "F7 git absent" "$UNAVAILABLE"
assert_nothing_removed "F7 git absent"
sweep "$NOT_REPO"
assert_sweep_ran "F7 dossier hors dépôt"
assert_err_line "F7 dossier hors dépôt" "$UNAVAILABLE"
assert_nothing_removed "F7 dossier hors dépôt"
FAKE_DOCKER_PS_FAIL=1 sweep "$MAIN"
assert_sweep_ran "F7 docker ps en échec"
assert_err_line "F7 docker ps en échec" "$UNAVAILABLE"
assert_nothing_removed "F7 docker ps en échec"

# F9 — seul le cache de build se prune : --force, --filter until=, jamais --all ; aucun autre prune.
projects "$(full "$ORPH")"
sweep "$MAIN"
prune_line=$(grep -E '^builder prune' "$FAKE_DOCKER_LOG" | head -n 1)
if [[ "$prune_line" == *--force* && "$prune_line" == *"--filter until=168h"* && "$prune_line" != *--all* && "$prune_line" != *" -a"* ]]; then
  pass
else
  fail "F9 : builder prune --force --filter until=168h sans --all attendu, obtenu « $prune_line »"
fi
other_prune=$(grep -E 'prune' "$FAKE_DOCKER_LOG" | grep -vE '^builder prune' | head -n 1)
if [[ -z "$other_prune" ]]; then pass; else fail "F9 : prune interdit : $other_prune"; fi
assert_err_line "F9 annonce" "test-sweep : cache de build — docker builder prune (until=168h)"
SWEEP_CACHE_AGE=24h sweep "$MAIN"
check "F9 SWEEP_CACHE_AGE surcharge l'âge" grep -qE '^builder prune .*--filter until=24h' "$FAKE_DOCKER_LOG"

# F10 — DRY_RUN=1 : rien retiré, rien pruné, lignes [simulation].
projects "$(full "$ORPH")"
DRY_RUN=1 sweep "$MAIN"
assert_sweep_ran "F10"
assert_nothing_removed "F10"
assert_err_line "F10 retrait simulé" "test-sweep : [simulation] retirerait $ORPH"
assert_err_line "F10 prune simulé" "test-sweep : [simulation] docker builder prune (until=168h) non lancé"

# F12 — un retrait en échec est dit, n'arrête ni le balayage (projet suivant, prune) ni la suite.
projects "$(full agent-zz)" "$(full "$ORPH")"
FAKE_DOCKER_FAIL_ON='volume rm' sweep "$MAIN"
assert_sweep_ran "F12"
assert_err_line "F12 retrait incomplet" "test-sweep : $ORPH : retrait incomplet, à reprendre à la main (make -C backend test-sweep)"
check "F12 projet suivant traité (agent-zz)" grep -qE '^network rm .*agent-zz_' "$FAKE_DOCKER_LOG"
check "F12 projet suivant traité ($ORPH)" grep -qE "^network rm .*${ORPH}_" "$FAKE_DOCKER_LOG"
check "F12 prune lancé malgré l'échec" grep -qE '^builder prune' "$FAKE_DOCKER_LOG"

# F11 — tests-complete commence par le balayage, dans les trois modes.
first_recipe_line() { printf '%s\n' "$mk_out" | grep -vE '^[[:space:]]*#' | grep -vE '^make(\[[0-9]+\])?: ' | sed -n 1p; }
assert_sweeps_first() { # assert_sweeps_first <libellé>
  local first
  first=$(first_recipe_line)
  if [[ "$mk_rc" -eq 0 && "$first" == *stack-sweep.sh* ]]; then
    pass
  else
    fail "$1 : première ligne de tests-complete attendue stack-sweep.sh, obtenue « $first » (rc=$mk_rc)"
  fi
}
projects ""
clear_label
mkn -C "$MAIN/backend" tests-complete
assert_sweeps_first "F11 principal"
write_nu_env "$WT_A"
mkn -C "$WT_A/backend" tests-complete
assert_sweeps_first "F11 nu"
set_label "$WT_A"
mkn -C "$WT_A/backend" tests-complete
assert_sweeps_first "F11 épreuve"
clear_label
# Exécution réelle en nu : le listage du balayage (`volume ls`, que lui seul fait) précède le premier up.
write_nu_env "$WT_A"
mk -C "$WT_A/backend" tests-complete
sweep_at=$(grep -nE '^volume ls' "$FAKE_DOCKER_LOG" | head -n 1 | cut -d: -f1)
up_at=$(grep -nE '^compose .* up( |$)' "$FAKE_DOCKER_LOG" | head -n 1 | cut -d: -f1)
if [[ "$mk_rc" -eq 0 && -n "$sweep_at" && -n "$up_at" && "$sweep_at" -lt "$up_at" ]]; then
  pass
else
  fail "F11 nu réel : balayage (ligne ${sweep_at:-absente}) avant le premier up (ligne ${up_at:-absente}), rc=$mk_rc"
fi
# F12 (suite) — un retrait en échec ne fait pas échouer tests-complete.
projects "$(full "$ORPH")"
FAKE_DOCKER_FAIL_ON='volume rm' mk -C "$WT_A/backend" tests-complete
if [[ "$mk_rc" -eq 0 ]] && log_has "volume rm" && log_has "phpunit tests/"; then
  pass
else
  fail "F12 : tests-complete doit aller au bout malgré un retrait en échec (rc=$mk_rc)"
fi

# F8 — entrée prunable (dossier supprimé sans `git worktree remove`) : sa stack est retirée. En
# dernier : WT_E disparaît. Les trois orphelins disent le pluriel.
rm -rf "$WT_E"
projects "$(full "amateo-test-$H_E")" "$(full "$ORPH")" "$(full agent-zz)"
sweep "$MAIN"
assert_sweep_ran "F8"
assert_removed "F8 worktree supprimé à la main" "amateo-test-$H_E"
assert_err_line "F8 compte" "test-sweep : 3 stacks orphelines retirées"

# ============================================================================== G. base de Behat
# Promesse : Behat a sa base, amateo_behat, qui ne contient jamais rien au fondateur ; un run, réussi,
# raté, interrompu ou tué, ne laisse jamais le poste pointé sur la mauvaise base sans le dire.
# `with-behat-base.sh` bascule l'application sur amateo_behat le temps d'une commande et rend le mode
# jeu (backend/.env.local) à l'identique ; les autres scripts mutateurs refusent amateo_behat.
# Le refus côté scénario (BaseContext::refusalFor) : Unit/Behat/BehatBaseGuardTest ; la recette
# `make -C backend behat` : Unit/Scripts/WorktreeTestRoutingTest::testBehatRecipeRunsOnItsOwnBase.
# Hors banc (faux docker sans Redis ni Postgres) : l'attente de la file Redis vide avant de rendre le
# mode jeu, et le run entier — stack d'épreuve.
section "G. with-behat-base : Behat sur sa base, le mode jeu rendu (exécution réelle sous faux docker)"
unset FAKE_DOCKER_PROJECTS

WBB_REL=backend/scripts/with-behat-base.sh
check "with-behat-base.sh doit exister" test -f "$SRC/$WBB_REL"
check "behat-base-env.sh doit exister" test -f "$SRC/backend/scripts/lib/behat-base-env.sh"

G_ENV_LOCAL="$MAIN/backend/.env.local"
G_VAR="$MAIN/backend/var"
G_TMPDIR="$tmp/g-tmpdir"
G_CAPTURE="$tmp/g-capture"
G_SENTINEL="$tmp/g-commande-lancee"
G_VAR_CAPTURE="$tmp/g-var-pendant-le-run"
G_FROZEN="$tmp/g-montage-fige"
G_PIDFILE="$tmp/g-pid-du-script"
G_CHILD_PIDFILE="$tmp/g-pid-de-la-commande"
: >"$G_FROZEN"
export FAKE_DB_FROZEN="$G_FROZEN"
mkdir -p "$G_TMPDIR"
export FAKE_ENV_LOCAL="$G_ENV_LOCAL"
export FAKE_BEHAT_LOCK="$MAIN/backend/var/with-behat-base/run.lock"
# La commande enveloppée : relève ce que voit le run (son .env.local, la copie du mode jeu sous
# backend/var/), puis sort avec le code demandé, ou joue le geste demandé.
G_CMD="$tmp/g-cmd.sh"
cat >"$G_CMD" <<EOF
#!/usr/bin/env bash
touch "$G_SENTINEL"
printf 'commande-enveloppee\n' >>"$FAKE_DOCKER_LOG"
cp -p "$G_ENV_LOCAL" "$G_CAPTURE" 2>/dev/null || : >"$G_CAPTURE"
rm -rf "$G_VAR_CAPTURE"
cp -a "$G_VAR" "$G_VAR_CAPTURE" 2>/dev/null || mkdir -p "$G_VAR_CAPTURE"
case "\${1:-0}" in
  term) kill -TERM "\$PPID"; exit 0 ;;
  term2) printf '%s\n' "\$PPID" >"$G_PIDFILE"; kill -TERM "\$PPID"; exit 0 ;;
  frozen) printf 'amateo_behat\n' >"$G_FROZEN"; exit 0 ;;
  play) printf 'DATABASE_URL="postgresql://amateo_app:x@postgres:5432/amateo_local?serverVersion=16"\n# make play rejoué pendant le run\n' >"$G_ENV_LOCAL"; exit 0 ;;
  dort) printf '%s\n' "\$\$" >"$G_CHILD_PIDFILE"; exec sleep 120 ;;
  *) exit "\$1" ;;
esac
EOF
chmod +x "$G_CMD"
PLAY_ENV='# édité à la main par le fondateur
DATABASE_URL="postgresql://amateo_app:app_user_password@postgres:5432/amateo_local?serverVersion=16&charset=utf8"
'
g_play() {
  printf '%s' "$PLAY_ENV" >"$G_ENV_LOCAL"
  touch -t 202601020304.05 "$G_ENV_LOCAL"
  G_PLAY_MTIME=$(stat -c %Y "$G_ENV_LOCAL")
}
g_run() { # g_run <argument de la commande enveloppée> : depuis le principal, journal remis à zéro
  rm -f "$G_SENTINEL" "$G_CAPTURE"
  reset_log
  mk_out=$(TMPDIR="$G_TMPDIR" PATH="$bin:$PATH" bash "$MAIN/$WBB_REL" bash "$G_CMD" "$1" 2>&1)
  mk_rc=$?
}
g_same_as_play() { [[ -f "$G_ENV_LOCAL" && "$(cat "$G_ENV_LOCAL")" == "$(printf '%s' "$PLAY_ENV")" ]]; }
g_line_of() { grep -nF -- "$1" "$FAKE_DOCKER_LOG" | head -n 1 | cut -d: -f1; }
# Le create qui fait naître amateo_behat avant la preuve (G17) : non destructeur, cible figée par
# les deux `-e` vers amateo_behat. Seul geste admis avant la preuve, ou malgré une preuve ratée.
G_BIRTH_RE='doctrine:database:create .*--if-not-exists'
g_is_birth() { # g_is_birth <ligne du journal>
  printf '%s' "$1" | grep -qE -- "$G_BIRTH_RE" \
    && printf '%s' "$1" | grep -qE -- '-e DATABASE_URL=[^ ]*/amateo_behat\?' \
    && printf '%s' "$1" | grep -qE -- '-e DATABASE_ADMIN_URL=[^ ]*/amateo_behat\?'
}
g_mutations() { # lignes mutatrices du journal, create de naissance exclu
  local l
  grep -E 'doctrine:database:(drop|create)|doctrine:migrations:migrate|:seed' "$FAKE_DOCKER_LOG" \
    | while IFS= read -r l; do g_is_birth "$l" || printf '%s\n' "$l"; done
}
g_no_mutation() { [[ -z "$(g_mutations)" ]]; }
# Le create de RECRÉATION (après le drop), distinct du create de naissance.
g_recreate_at() { grep -nF 'doctrine:database:create' "$FAKE_DOCKER_LOG" | grep -vE -- '--if-not-exists' | head -n 1 | cut -d: -f1; }
clear_label

# G1 — behat-base-env.sh : les deux URL de backend/.env (mêmes rôles), vers amateo_behat seulement.
want=$(grep -E '^DATABASE_(ADMIN_)?URL=' "$MAIN/backend/.env" | sed 's#/amateo_dev?#/amateo_behat?#')
got=$(bash "$MAIN/backend/scripts/lib/behat-base-env.sh" 2>/dev/null)
if [[ -n "$want" && "$got" == "$want" ]]; then pass; else fail "G1 behat-base-env.sh : attendu « $want », obtenu « $got »"; fi

# G2 — mode jeu, commande en échec : la commande voit amateo_behat, son code retour sort, le mode jeu
# revient à l'identique, la copie est sous backend/var/ (jamais un mktemp), la base est recréée de
# zéro puis migrée et seedée, les consommateurs long-vivants rechargent aux deux bascules.
g_play
g_run 3
if [[ "$mk_rc" -eq 3 ]]; then pass; else fail "G2 : code retour de la commande (3) attendu, obtenu $mk_rc : $(printf '%s' "$mk_out" | tail -n 2)"; fi
check "G2 : la commande a été lancée" test -e "$G_SENTINEL"
cp -p "$G_CAPTURE" "$G_CAPTURE.g2" 2>/dev/null || : >"$G_CAPTURE.g2"
if grep -q amateo_behat "$G_CAPTURE" 2>/dev/null && ! grep -q amateo_local "$G_CAPTURE"; then pass; else fail "G2 : pendant la commande, backend/.env.local doit viser amateo_behat seulement"; fi
check "G2 : mode jeu rendu à l'identique (contenu)" g_same_as_play
if [[ "$(stat -c %Y "$G_ENV_LOCAL" 2>/dev/null)" == "$G_PLAY_MTIME" ]]; then pass; else fail "G2 : mode jeu rendu à l'identique (date conservée, jamais réécrit)"; fi
if grep -rqxF -- 'DATABASE_URL="postgresql://amateo_app:app_user_password@postgres:5432/amateo_local?serverVersion=16&charset=utf8"' "$G_VAR_CAPTURE" 2>/dev/null; then
  pass
else
  fail "G2 : pendant le run, la copie du mode jeu est sous backend/var/ (chemin fixe), introuvable"
fi
drop_at=$(g_line_of 'doctrine:database:drop')
create_at=$(g_recreate_at)
migrate_at=$(g_line_of 'doctrine:migrations:migrate')
if [[ -n "$drop_at" && -n "$create_at" && -n "$migrate_at" && "$drop_at" -lt "$create_at" && "$create_at" -lt "$migrate_at" ]]; then
  pass
else
  fail "G2 : amateo_behat recréée de zéro (drop ${drop_at:-absent} < create ${create_at:-absent} < migrate ${migrate_at:-absent})"
fi
check "G2 : create par la connexion admin" grep -qE 'doctrine:database:create.*--connection admin' "$FAKE_DOCKER_LOG"
for seed in app:bccl:seed app:school-holidays:seed app:public-holidays:seed; do
  check "G2 : seed $seed" log_has "$seed"
done
if [[ "$(grep -cE '^compose .* (restart|start|up) .*messenger-worker' "$FAKE_DOCKER_LOG")" -ge 2 ]]; then pass; else fail "G2 : worker et cron (re)démarrés aux deux bascules"; fi

# G3 — Ctrl-C (TERM) en plein run : le mode jeu revient quand même.
g_play
g_run term
check "G3 : la commande a été lancée" test -e "$G_SENTINEL"
check "G3 : TERM en plein run, mode jeu rendu à l'identique" g_same_as_play

# G4 — sans mode jeu : .env.local absent avant, absent après ; code retour 0 propagé.
rm -f "$G_ENV_LOCAL"
g_run 0
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "G4 : sans mode jeu, la commande réussie rend 0, obtenu $mk_rc : $(printf '%s' "$mk_out" | tail -n 2)"; fi
check "G4 : .env.local absent avant, absent après" test ! -e "$G_ENV_LOCAL"

# G5 — la base RÉELLEMENT visée n'est pas amateo_behat (montage WSL figé) : abandon, rien d'écrit,
# commande non lancée, mode jeu rendu.
g_play
FAKE_DB_FORCE=amateo_local g_run 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G5 : base visée amateo_local, le script doit abandonner"; fi
check "G5 : commande non lancée" test ! -e "$G_SENTINEL"
if g_no_mutation; then pass; else fail "G5 : écriture malgré une base visée autre qu'amateo_behat : $(g_mutations | head -n 1)"; fi
check "G5 : mode jeu rendu à l'identique" g_same_as_play

# G6 — un run tué (kill -9) a laissé le .env.local de Behat : au départ, refus nommé, rien d'écrit,
# commande non lancée, la copie du mode jeu sous backend/var/ intacte. Le .env.local marqué est
# celui que le script a lui-même écrit (G2), le texte de la marque n'est pas figé ici.
cp -p "$G_CAPTURE.g2" "$G_ENV_LOCAL"
check "G6 banc : le .env.local de Behat relevé en G2 vise amateo_behat" grep -q amateo_behat "$G_ENV_LOCAL"
var_before=$(cd "$G_VAR" 2>/dev/null && find . -type f -exec sha1sum {} + | sort)
marked_before=$(sha1sum "$G_ENV_LOCAL")
g_run 0
if [[ "$mk_rc" -ne 0 ]] && printf '%s' "$mk_out" | grep -qF 'un run Behat précédent a été interrompu' && printf '%s' "$mk_out" | grep -qF 'make play'; then
  pass
else
  fail "G6 : .env.local marqué au départ, refus « un run Behat précédent a été interrompu ; make play … » attendu (rc=$mk_rc) : $(printf '%s' "$mk_out" | tail -n 2)"
fi
check "G6 : commande non lancée" test ! -e "$G_SENTINEL"
if [[ "$(sha1sum "$G_ENV_LOCAL")" == "$marked_before" ]]; then pass; else fail "G6 : le .env.local marqué ne doit pas être touché"; fi
if [[ "$(cd "$G_VAR" 2>/dev/null && find . -type f -exec sha1sum {} + | sort)" == "$var_before" ]]; then pass; else fail "G6 : la copie du mode jeu sous backend/var/ ne doit pas être écrasée"; fi
if grep -qE ' (stop|start|restart|up) |doctrine:|:seed' "$FAKE_DOCKER_LOG"; then fail "G6 : rien ne s'exécute avant le refus : $(grep -m1 -E ' (stop|start|restart|up) |doctrine:|:seed' "$FAKE_DOCKER_LOG")"; else pass; fi
check "G6 : aucun cache:clear avant le refus (il suit le test de la marque)" log_lacks cache:clear

# G7 — le fondateur a refait `make play` pendant le run : le .env.local n'est plus celui de Behat
# (marque absente), le trap n'y touche pas.
g_play
g_run play
if grep -qF 'make play rejoué pendant le run' "$G_ENV_LOCAL" 2>/dev/null; then pass; else fail "G7 : un .env.local réécrit pendant le run (make play) ne doit pas être remplacé à la sortie"; fi

# G8 — après remise en place, la base visée n'est pas celle d'avant (montage figé sur amateo_behat) :
# erreur bruyante qui nomme la base attendue, code retour non nul même si la commande a réussi.
g_play
g_run frozen
: >"$G_FROZEN"
if [[ "$mk_rc" -ne 0 ]] && printf '%s' "$mk_out" | grep -qF 'amateo_local'; then
  pass
else
  fail "G8 : après remise en place la base visée reste amateo_behat, erreur nommant amateo_local attendue (rc=$mk_rc) : $(printf '%s' "$mk_out" | tail -n 2)"
fi

# G9 — worktree nu : refus avant toute écriture (modèle backend/Makefile, liste fermée du mode nu).
write_nu_env "$WT_A"
rm -f "$WT_A/backend/.env.local" "$G_SENTINEL"
run_tool bash "$WT_A/$WBB_REL" bash "$G_CMD" 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G9 : with-behat-base.sh doit refuser un worktree nu"; fi
check "G9 : commande non lancée" test ! -e "$G_SENTINEL"
check "G9 : aucun .env.local écrit" test ! -e "$WT_A/backend/.env.local"
check "G9 : aucun appel compose" no_compose_called

# G10 — les autres scripts mutateurs refusent amateo_behat (seuls amateo_dev et *_test passent).
FAKE_DB_FORCE=amateo_behat run_tool bash "$MAIN/backend/scripts/lib/sandbox-guard.sh"
if [[ "$mk_rc" -ne 0 ]] && printf '%s' "$mk_out" | grep -qF 'cible refusée « amateo_behat »'; then
  pass
else
  fail "G10 : sandbox-guard doit refuser amateo_behat (rc=$mk_rc) : $(printf '%s' "$mk_out" | tail -n 1)"
fi

# G11 à G16 — un second acteur (autre terminal, second lancement, second signal) ne déplace jamais la
# cible d'un geste destructeur, et ne laisse jamais le poste sur amateo_behat sans le dire.
G_MARK=$(head -n 1 "$G_CAPTURE.g2")
G_LOCK="$G_VAR/with-behat-base/run.lock"
g_var_snapshot() { (cd "$G_VAR" 2>/dev/null && find . -type f -exec sha1sum {} + | sort); }

# G11 — cible figée : `.env.local` réécrit par un autre terminal juste après la preuve (sans marque,
# vers une autre base) ; drop, create, migrate et les trois seeds reçoivent quand même les URL de
# Behat en variables d'environnement (`-e DATABASE_URL=…amateo_behat… -e DATABASE_ADMIN_URL=…`).
g_play
printf 'DATABASE_URL="postgresql://amateo_app:x@postgres:5432/amateo_autre?serverVersion=16"\nDATABASE_ADMIN_URL="postgresql://amateo_owner:x@postgres:5432/amateo_autre?serverVersion=16"\n' >"$tmp/g-reecriture"
FAKE_ENV_REWRITE="$tmp/g-reecriture" g_run 0
check "G11 banc : .env.local réécrit après la preuve" grep -q amateo_autre "$G_ENV_LOCAL"
for gesture in doctrine:database:drop doctrine:database:create doctrine:migrations:migrate app:bccl:seed app:school-holidays:seed app:public-holidays:seed; do
  line=$(grep -F -- "$gesture" "$FAKE_DOCKER_LOG" | grep -vE -- '--if-not-exists' | head -n 1)
  if [[ -n "$line" ]] \
    && printf '%s' "$line" | grep -qE -- '-e DATABASE_URL=[^ ]*/amateo_behat\?' \
    && printf '%s' "$line" | grep -qE -- '-e DATABASE_ADMIN_URL=[^ ]*/amateo_behat\?'; then
    pass
  else
    fail "G11 : $gesture doit porter -e DATABASE_URL et -e DATABASE_ADMIN_URL vers amateo_behat : « ${line:-absent} »"
  fi
done

# G12 — un seul run à la fois : verrou (répertoire) backend/var/with-behat-base/run.lock, pris avant
# le test de la marque. Verrou d'un autre run présent : refus « un run Behat est en cours », rien
# d'écrit, commande non lancée, .env.local et copie intacts, verrou d'autrui laissé en place.
g_play
mkdir -p "$G_LOCK"
var_before=$(g_var_snapshot)
g_run 0
if [[ "$mk_rc" -ne 0 ]] && printf '%s' "$mk_out" | grep -qF 'un run Behat est en cours'; then
  pass
else
  fail "G12 : verrou présent, refus « un run Behat est en cours » attendu (rc=$mk_rc) : $(printf '%s' "$mk_out" | tail -n 2)"
fi
check "G12 : commande non lancée" test ! -e "$G_SENTINEL"
check "G12 : .env.local intact" g_same_as_play
if [[ "$(stat -c %Y "$G_ENV_LOCAL" 2>/dev/null)" == "$G_PLAY_MTIME" ]]; then pass; else fail "G12 : .env.local intact (date)"; fi
if [[ "$(g_var_snapshot)" == "$var_before" ]]; then pass; else fail "G12 : la copie du mode jeu sous backend/var/ ne doit pas être touchée"; fi
check "G12 : le verrou d'autrui reste en place" test -d "$G_LOCK"
if grep -qE ' (stop|start|restart|up) |doctrine:|:seed' "$FAKE_DOCKER_LOG"; then fail "G12 : rien ne s'exécute avant le refus : $(grep -m1 -E ' (stop|start|restart|up) |doctrine:|:seed' "$FAKE_DOCKER_LOG")"; else pass; fi
# Un second lancement refusé ne touche à rien du premier : ni cache vidé, ni service relancé, ni
# Behat tué — aucun appel compose.
check "G12 : second lancement refusé, aucun cache:clear" log_lacks cache:clear
check "G12 : second lancement refusé, aucun geste compose" no_compose_called
# Le run en cours a marqué .env.local : le verrou passe avant la marque (« en cours », pas « interrompu »).
cp -p "$G_CAPTURE.g2" "$G_ENV_LOCAL"
g_run 0
if [[ "$mk_rc" -ne 0 ]] && printf '%s' "$mk_out" | grep -qF 'un run Behat est en cours'; then
  pass
else
  fail "G12 : verrou présent et .env.local marqué, refus « un run Behat est en cours » attendu (rc=$mk_rc) : $(printf '%s' "$mk_out" | tail -n 2)"
fi
check "G12 : verrou présent et .env.local marqué, aucun geste compose" no_compose_called
rmdir "$G_LOCK"
# Pris pendant le run, relâché à la sortie (succès comme échec de la commande).
g_play
g_run 0
check "G12 : verrou tenu pendant la commande" test -d "$G_VAR_CAPTURE/with-behat-base/run.lock"
check "G12 : verrou relâché après un succès" test ! -e "$G_LOCK"
g_play
g_run 7
if [[ "$mk_rc" -eq 7 ]]; then pass; else fail "G12 : code retour de la commande (7) attendu, obtenu $mk_rc"; fi
check "G12 : verrou relâché après un échec" test ! -e "$G_LOCK"
rm -rf "$G_LOCK"

# G13 — un .env.local marqué n'est jamais copié comme mode jeu : un autre acteur pose le .env.local de
# Behat à la première lecture de la base ; aucun fichier sous backend/var/with-behat-base/ ne porte
# la marque, ni pendant le run ni après.
g_play
cp -p "$G_CAPTURE.g2" "$tmp/g-marque-posee"
rm -rf "$G_VAR_CAPTURE"
FAKE_ENV_MARK_ON_READ="$tmp/g-marque-posee" g_run 0
if grep -rqxF -- "$G_MARK" "$G_VAR/with-behat-base" "$G_VAR_CAPTURE/with-behat-base" 2>/dev/null; then
  fail "G13 : un .env.local marqué a été copié comme mode jeu : $(grep -rlxF -- "$G_MARK" "$G_VAR/with-behat-base" "$G_VAR_CAPTURE/with-behat-base" 2>/dev/null | head -n 1)"
else
  pass
fi
rm -rf "$G_LOCK"

# G14 — second signal pendant la remise en place (TERM pendant la commande, puis TERM ou HUP pendant
# l'attente de la file) : ignoré, le mode jeu est rendu quand même.
for sig in TERM HUP; do
  g_play
  rm -f "$G_PIDFILE"
  FAKE_SECOND_SIGNAL=$sig FAKE_SECOND_SIGNAL_PIDFILE="$G_PIDFILE" g_run term2
  check "G14 banc ($sig) : la commande a été lancée" test -e "$G_SENTINEL"
  check "G14 banc ($sig) : le second signal a été envoyé" test ! -e "$G_PIDFILE"
  check "G14 : second $sig pendant la remise en place, mode jeu rendu à l'identique" g_same_as_play
  rm -rf "$G_LOCK"
done

# G15 — l'écriture du .env.local de Behat échoue (taille de fichier bornée à 0 : écriture tronquée,
# comme un disque plein) : abandon, commande non lancée, aucun geste mutateur, le .env.local d'avant
# rendu à l'identique (absent reste absent ; vide reste vide, date comprise, depuis la copie).
g_run_nowrite() {
  rm -f "$G_SENTINEL" "$G_CAPTURE"
  reset_log
  mk_out=$(TMPDIR="$G_TMPDIR" PATH="$bin:$PATH" bash -c 'trap "" XFSZ; ulimit -S -f 0; exec bash "$@"' _ "$MAIN/$WBB_REL" bash "$G_CMD" 0 2>&1)
  mk_rc=$?
}
rm -f "$G_ENV_LOCAL"
g_run_nowrite
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G15 : écriture impossible, le script doit abandonner"; fi
check "G15 : commande non lancée" test ! -e "$G_SENTINEL"
check "G15 : aucun geste mutateur" g_no_mutation
check "G15 : .env.local absent avant, absent après" test ! -e "$G_ENV_LOCAL"
rm -rf "$G_LOCK"
: >"$G_ENV_LOCAL"
touch -t 202601020304.05 "$G_ENV_LOCAL"
empty_mtime=$(stat -c %Y "$G_ENV_LOCAL")
g_run_nowrite
check "G15 : commande non lancée (mode jeu vide)" test ! -e "$G_SENTINEL"
if [[ -f "$G_ENV_LOCAL" && ! -s "$G_ENV_LOCAL" && "$(stat -c %Y "$G_ENV_LOCAL")" == "$empty_mtime" ]]; then
  pass
else
  fail "G15 : le .env.local vide d'avant doit être rendu depuis la copie, date comprise"
fi
rm -rf "$G_LOCK"

# G16 — preuve admin falsifiée : seule la connexion admin vise une autre base ; abandon, aucun geste
# mutateur, commande non lancée, mode jeu rendu.
g_play
FAKE_DB_ADMIN_FORCE=amateo_local g_run 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G16 : connexion admin sur amateo_local, le script doit abandonner"; fi
check "G16 : commande non lancée" test ! -e "$G_SENTINEL"
if g_no_mutation; then pass; else fail "G16 : geste mutateur malgré une connexion admin hors amateo_behat : $(g_mutations | head -n 1)"; fi
check "G16 : mode jeu rendu à l'identique" g_same_as_play
rm -rf "$G_LOCK"

# G17 — stack neuve : amateo_behat n'a jamais existé (la preuve par current_database() échoue tant
# qu'elle n'est pas née). Le premier run passe : un `doctrine:database:create --if-not-exists
# --connection admin`, cible figée par les deux `-e` vers amateo_behat, la fait naître SANS RIEN
# EFFACER, AVANT toute preuve ; la preuve reste lue via .env.local (sans `-e`), sur les deux
# connexions ; ensuite seulement drop, create, migrate, seeds. G5/G16 : une preuve ratée après ce
# create n'efface toujours rien (g_no_mutation n'admet que ce create de naissance).
g_play
FAKE_DB_BEHAT_ABSENT=1 g_run 5
if [[ "$mk_rc" -eq 5 ]]; then pass; else fail "G17 : stack neuve, code retour de la commande (5) attendu, obtenu $mk_rc : $(printf '%s' "$mk_out" | grep -m1 -E 'ABANDON|ERREUR' || printf '%s' "$mk_out" | tail -n 2)"; fi
check "G17 : stack neuve, la commande a été lancée" test -e "$G_SENTINEL"
for gesture in doctrine:database:drop doctrine:migrations:migrate app:bccl:seed app:school-holidays:seed app:public-holidays:seed; do
  check "G17 : stack neuve, geste $gesture" log_has "$gesture"
done
check "G17 : stack neuve, create de recréation (sans --if-not-exists)" test -n "$(g_recreate_at)"
check "G17 : stack neuve, mode jeu rendu à l'identique" g_same_as_play
check "G17 : stack neuve, verrou relâché" test ! -e "$G_LOCK"
birth_line=$(grep -E -- "$G_BIRTH_RE" "$FAKE_DOCKER_LOG" | head -n 1)
if g_is_birth "$birth_line" && printf '%s' "$birth_line" | grep -qE -- '--connection(=| )admin'; then
  pass
else
  fail "G17 : naissance attendue « doctrine:database:create --if-not-exists --connection admin » avec -e DATABASE_URL et -e DATABASE_ADMIN_URL vers amateo_behat : « ${birth_line:-absent} »"
fi
# Lectures de current_database() : 1re = base d'avant le run, 2e = preuve applicative, 3e = preuve admin.
birth_at=$(grep -nE -- "$G_BIRTH_RE" "$FAKE_DOCKER_LOG" | head -n 1 | cut -d: -f1)
proof_app_at=$(grep -nF current_database "$FAKE_DOCKER_LOG" | sed -n 2p | cut -d: -f1)
proof_admin_at=$(grep -nF current_database "$FAKE_DOCKER_LOG" | sed -n 3p | cut -d: -f1)
drop_at=$(g_line_of 'doctrine:database:drop')
if [[ -n "$birth_at" && -n "$proof_app_at" && "$birth_at" -lt "$proof_app_at" ]]; then
  pass
else
  fail "G17 : la naissance précède toute preuve de la cible (naissance ${birth_at:-absente} < preuve ${proof_app_at:-absente})"
fi
if [[ -n "$proof_admin_at" && -n "$drop_at" && "$proof_admin_at" -lt "$drop_at" ]]; then
  pass
else
  fail "G17 : aucun drop avant la preuve (preuve admin ${proof_admin_at:-absente} < drop ${drop_at:-absent})"
fi
proof_lines=$(grep -F current_database "$FAKE_DOCKER_LOG" | sed -n 2,3p)
if [[ "$(printf '%s\n' "$proof_lines" | grep -c .)" -eq 2 ]] \
  && ! printf '%s' "$proof_lines" | grep -qE -- '-e DATABASE_(ADMIN_)?URL=' \
  && printf '%s' "$proof_lines" | sed -n 2p | grep -qE -- '--connection(=| )admin'; then
  pass
else
  fail "G17 : preuve lue via .env.local (sans -e), connexion applicative puis admin : « $proof_lines »"
fi
rm -rf "$G_LOCK"

# G18 à G20 — aucun consommateur (messenger-worker, cron-runner) n'est connecté à amateo_behat
# pendant qu'elle est détruite et refaite : à la bascule `compose stop` des deux, arrêtés pendant
# naissance, preuve, drop, create, migrate, seeds ; démarrés après le dernier seed et avant la
# commande (ils lisent alors le .env.local de Behat) ; relancés à la sortie, abandon compris.
g_ctl() { # g_ctl <service> : « <n° de ligne> stop|start » des lignes compose qui l'arrêtent ou le (re)démarrent
  grep -nE "^compose( .*)? (stop|start|restart|up)( .*)? $1( |\$)" "$FAKE_DOCKER_LOG" | grep -v ' exec ' \
    | while IFS=: read -r n l; do
      if [[ " $l " == *" stop "* ]]; then printf '%s stop\n' "$n"; else printf '%s start\n' "$n"; fi
    done
}
g_first() { # g_first <service> <stop|start> [<n° de ligne>] : premier geste de ce verbe après la ligne
  g_ctl "$1" | awk -v v="$2" -v after="${3:-0}" '$2 == v && $1 > after { print $1; exit }'
}
g_left_running() { # g_left_running <service> : arrêté pendant le run, et la dernière ligne le (re)démarre
  [[ -n "$(g_first "$1" stop)" && "$(g_ctl "$1" | tail -n 1 | cut -d' ' -f2)" == start ]]
}

# G18 banc — le crochet FAKE_DB_IN_USE reproduit la panne : stack montée (worker et cron tournent),
# ou relancés sans stop postérieur → drop refusé ; les deux arrêtés → drop accepté.
g_drop_direct() {
  mk_out=$(FAKE_DB_IN_USE=1 PATH="$bin:$PATH" docker compose exec -T php-fpm php bin/console doctrine:database:drop --force --if-exists --connection admin 2>&1)
  mk_rc=$?
}
reset_log
g_drop_direct
if [[ "$mk_rc" -ne 0 ]] && printf '%s' "$mk_out" | grep -qF 'is being accessed by other users'; then pass; else fail "G18 banc : stack montée, le drop doit être refusé (rc=$mk_rc)"; fi
reset_log
PATH="$bin:$PATH" docker compose stop messenger-worker cron-runner >/dev/null
PATH="$bin:$PATH" docker compose restart messenger-worker cron-runner >/dev/null
g_drop_direct
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G18 banc : worker et cron relancés après le stop, le drop doit être refusé"; fi
reset_log
PATH="$bin:$PATH" docker compose stop messenger-worker cron-runner >/dev/null
g_drop_direct
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "G18 banc : worker et cron arrêtés, le drop doit passer : $mk_out"; fi

# G18 — base de Behat déjà là (second run) : le drop n'est accepté que si worker et cron sont
# arrêtés ; le run va au bout, dans l'ordre stop < naissance < drop … dernier seed < démarrage <
# commande < relance à la sortie.
g_play
FAKE_DB_IN_USE=1 g_run 4
if [[ "$mk_rc" -eq 4 ]]; then pass; else fail "G18 : base existante, code retour de la commande (4) attendu, obtenu $mk_rc : $(printf '%s' "$mk_out" | grep -m1 -E 'accessed by other users|ABANDON|ERREUR' || printf '%s' "$mk_out" | tail -n 2)"; fi
check "G18 : base existante, la commande a été lancée" test -e "$G_SENTINEL"
for gesture in doctrine:database:drop doctrine:migrations:migrate app:bccl:seed app:school-holidays:seed app:public-holidays:seed; do
  check "G18 : base existante, geste $gesture" log_has "$gesture"
done
check "G18 : base existante, create de recréation (sans --if-not-exists)" test -n "$(g_recreate_at)"
check "G18 : base existante, mode jeu rendu à l'identique" g_same_as_play
check "G18 : base existante, verrou relâché" test ! -e "$G_LOCK"
birth_at=$(grep -nE -- "$G_BIRTH_RE" "$FAKE_DOCKER_LOG" | head -n 1 | cut -d: -f1)
drop_at=$(g_line_of 'doctrine:database:drop')
last_seed_at=$(grep -nE ':seed' "$FAKE_DOCKER_LOG" | tail -n 1 | cut -d: -f1)
cmd_at=$(g_line_of commande-enveloppee)
for svc in messenger-worker cron-runner; do
  stop_at=$(g_first "$svc" stop)
  if [[ -n "$stop_at" && -n "$birth_at" && -n "$drop_at" && "$stop_at" -lt "$birth_at" && "$stop_at" -lt "$drop_at" ]]; then
    pass
  else
    fail "G18 : $svc arrêté (compose stop) avant la naissance et avant le drop (stop ${stop_at:-absent} < naissance ${birth_at:-absente}, drop ${drop_at:-absent})"
  fi
  early=""
  [[ -n "$stop_at" ]] && early=$(g_first "$svc" start "$stop_at")
  if [[ -n "$stop_at" && -n "$last_seed_at" && (-z "$early" || "$early" -gt "$last_seed_at") ]]; then
    pass
  else
    fail "G18 : $svc ni démarré ni relancé entre son stop (${stop_at:-absent}) et le dernier seed (${last_seed_at:-absent}) : ligne ${early:-?}"
  fi
  if [[ -n "$early" && -n "$last_seed_at" && -n "$cmd_at" && "$early" -gt "$last_seed_at" && "$early" -lt "$cmd_at" ]]; then
    pass
  else
    fail "G18 : $svc démarré après le dernier seed et avant la commande (seed ${last_seed_at:-absent} < démarrage ${early:-absent} < commande ${cmd_at:-absente})"
  fi
  if [[ -n "$cmd_at" && -n "$(g_first "$svc" start "$cmd_at")" ]]; then pass; else fail "G18 : $svc relancé à la sortie, après la commande"; fi
done
rm -rf "$G_LOCK"

# G19 — abandon APRÈS l'arrêt : la preuve répond une autre base (connexion admin) ; worker et cron,
# arrêtés à la bascule, sont relancés à la sortie — jamais laissés à l'arrêt.
g_play
FAKE_DB_ADMIN_FORCE=amateo_local g_run 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G19 : preuve sur amateo_local, le script doit abandonner"; fi
check "G19 : commande non lancée" test ! -e "$G_SENTINEL"
check "G19 : mode jeu rendu à l'identique" g_same_as_play
check "G19 : verrou relâché" test ! -e "$G_LOCK"
for svc in messenger-worker cron-runner; do
  check "G19 : $svc arrêté à la bascule puis relancé à la sortie" g_left_running "$svc"
done
rm -rf "$G_LOCK"

# G20 — le drop échoue quand même : abandon propre (rien de recréé, commande non lancée), mode jeu
# rendu, verrou relâché, worker et cron relancés, code retour non nul.
g_play
FAKE_DOCKER_FAIL_ON=doctrine:database:drop g_run 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G20 : drop en échec, code retour non nul attendu"; fi
check "G20 : commande non lancée" test ! -e "$G_SENTINEL"
check "G20 : rien de recréé après le drop raté" test -z "$(g_recreate_at)"
check "G20 : mode jeu rendu à l'identique" g_same_as_play
check "G20 : verrou relâché" test ! -e "$G_LOCK"
for svc in messenger-worker cron-runner; do
  check "G20 : $svc arrêté à la bascule puis relancé à la sortie" g_left_running "$svc"
done
rm -rf "$G_LOCK"

# G21 à G24 — le mode jeu n'est jamais rendu tant qu'un Behat lancé par ce run tourne encore dans
# php-fpm : Behat appelle l'API en HTTP réel et php-fpm relit .env.local à chaque requête, ses
# étapes restantes écriraient dans la base du mode jeu. À la sortie, AVANT la remise : `pkill -f
# vendor/bin/behat` dans php-fpm (TERM, puis KILL), puis `pgrep -f vendor/bin/behat` qui ne trouve
# plus rien ; s'il en reste un, le mode jeu n'est PAS rendu, et le script le dit.
g_pkills() { grep -nE ' exec .*php-fpm.* pkill .*vendor/bin/behat' "$FAKE_DOCKER_LOG" | cut -d: -f1; }
g_pgreps() { grep -nE ' exec .*php-fpm.* pgrep .*vendor/bin/behat' "$FAKE_DOCKER_LOG" | cut -d: -f1; }
g_is_kill() { sed -n "${1}p" "$FAKE_DOCKER_LOG" | grep -qE -- ' pkill .*(-KILL|-9|-SIGKILL|--signal[ =](SIG)?KILL|--signal[ =]9|-s (SIG)?KILL)( |$)'; }
g_witness() { sed -n "$(($1 + 1))p" "$FAKE_DOCKER_LOG"; } # témoin « ↳ env=… verrou=… » de la ligne n
g_play_copy_kept() { # la copie du mode jeu, contenu ET date, est encore sous backend/var/with-behat-base/
  local f
  for f in "$G_VAR"/with-behat-base/*; do
    [[ -f "$f" && "$(cat "$f")" == "$(printf '%s' "$PLAY_ENV")" && "$(stat -c %Y "$f")" == "$G_PLAY_MTIME" ]] && return 0
  done
  return 1
}
# Run en arrière-plan, commande factice qui dort (le Behat en cours) ; TERM au SEUL script dès
# qu'elle tourne. Un veilleur tue la commande factice après 15 s : un script qui attend la fin de sa
# commande sort alors à 15 s (rouge), jamais au bout des 120 s. La commande factice est toujours
# tuée à la fin (elle tient la place du client `docker exec`, que le banc ne laisse pas derrière).
g_run_term_bg() {
  local pid watcher
  rm -f "$G_SENTINEL" "$G_CAPTURE" "$G_CHILD_PIDFILE"
  reset_log
  TMPDIR="$G_TMPDIR" PATH="$bin:$PATH" bash "$MAIN/$WBB_REL" bash "$G_CMD" dort >"$tmp/g-bg-out" 2>&1 &
  pid=$!
  for ((i = 0; i < 300; i++)); do
    [[ -s "$G_CHILD_PIDFILE" ]] && break
    sleep 0.1
  done
  g_bg_started=0
  [[ -s "$G_CHILD_PIDFILE" ]] && g_bg_started=1
  local t0=$SECONDS
  kill -TERM "$pid" 2>/dev/null
  (
    sleep 15
    [[ -s "$G_CHILD_PIDFILE" ]] && kill "$(cat "$G_CHILD_PIDFILE")" 2>/dev/null
    sleep 30
    kill -KILL "$pid" 2>/dev/null
  ) >/dev/null 2>&1 &
  watcher=$!
  wait "$pid"
  mk_rc=$?
  g_bg_seconds=$((SECONDS - t0))
  kill "$watcher" 2>/dev/null
  [[ -s "$G_CHILD_PIDFILE" ]] && kill "$(cat "$G_CHILD_PIDFILE")" 2>/dev/null
  mk_out=$(cat "$tmp/g-bg-out")
}

# G21 — TERM au script pendant la commande : pkill (TERM d'abord) puis pgrep dans php-fpm, les deux
# APRÈS le lancement de la commande et AVANT la remise (.env.local vise encore amateo_behat à cet
# instant) ; mode jeu rendu ; code 143.
g_play
g_run_term_bg
check "G21 banc : la commande factice tournait au moment du TERM" test "$g_bg_started" -eq 1
if [[ "$mk_rc" -eq 143 ]]; then pass; else fail "G21 : TERM pendant la commande, code 143 attendu, obtenu $mk_rc : $(printf '%s' "$mk_out" | tail -n 2)"; fi
check "G21 : TERM pendant la commande, mode jeu rendu à l'identique" g_same_as_play
cmd_at=$(g_line_of commande-enveloppee)
pkill_at=$(g_pkills | head -n 1)
pgrep_at=$(g_pgreps | tail -n 1)
if [[ -n "$cmd_at" && -n "$pkill_at" && -n "$pgrep_at" && "$cmd_at" -lt "$pkill_at" && "$pkill_at" -lt "$pgrep_at" ]]; then
  pass
else
  fail "G21 : à la sortie, « compose exec … php-fpm pkill -f vendor/bin/behat » puis « … pgrep -f vendor/bin/behat » (commande ${cmd_at:-absente} < pkill ${pkill_at:-absent} < pgrep ${pgrep_at:-absent})"
fi
if [[ -n "$pkill_at" ]] && ! g_is_kill "$pkill_at"; then pass; else fail "G21 : le premier pkill envoie TERM (pas KILL) : « $(sed -n "${pkill_at:-0}p" "$FAKE_DOCKER_LOG") »"; fi
for at in $pkill_at $pgrep_at; do
  if g_witness "$at" | grep -qF 'env=amateo_behat'; then pass; else fail "G21 : ligne $at, pkill/pgrep doivent précéder la remise du mode jeu (témoin « $(g_witness "$at") »)"; fi
done
[[ -z "$pkill_at$pgrep_at" ]] && fail "G21 : ni pkill ni pgrep, aucun témoin à lire"
check "G21 : verrou relâché" test ! -e "$G_LOCK"
rm -rf "$G_LOCK"

# G22 — le signal est traité tout de suite : la commande est lancée en arrière-plan et attendue par
# `wait`, le script sort en quelques secondes alors que la commande dort encore (borne large, 10 s ;
# sans `wait`, bash attend la fin de la commande avant le trap : sortie au veilleur, 15 s).
if [[ "$g_bg_seconds" -le 10 ]]; then pass; else fail "G22 : TERM au script pendant la commande, sortie en ≤ 10 s attendue, obtenue en $g_bg_seconds s (le script attendait la fin de sa commande)"; fi

# G23 — un Behat qui ne meurt pas (pgrep le trouve encore après TERM puis KILL) : le mode jeu N'EST
# PAS rendu — .env.local reste celui de Behat (marqué), la copie du mode jeu reste intacte sous
# backend/var/ — erreur « Behat tourne encore » qui donne le geste (`make play`), code non nul même
# si la commande a réussi, verrou relâché, worker et cron relancés.
g_play
FAKE_BEHAT_UNDYING=1 g_run 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G23 : Behat encore vivant, code retour non nul attendu (obtenu 0)"; fi
if printf '%s' "$mk_out" | grep -qF 'Behat tourne encore' && printf '%s' "$mk_out" | grep -qF 'make play'; then
  pass
else
  fail "G23 : erreur « Behat tourne encore … make play » attendue : $(printf '%s' "$mk_out" | tail -n 2)"
fi
check "G23 : .env.local reste celui de Behat (marqué)" grep -qxF -- "$G_MARK" "$G_ENV_LOCAL"
check "G23 : copie du mode jeu intacte (contenu et date)" g_play_copy_kept
check "G23 : verrou relâché" test ! -e "$G_LOCK"
for svc in messenger-worker cron-runner; do
  check "G23 : $svc arrêté à la bascule puis relancé à la sortie" g_left_running "$svc"
done
kill_at=""
for at in $(g_pkills); do g_is_kill "$at" && kill_at=$at; done
if [[ -n "$kill_at" && -n "$(g_pgreps | awk -v k="$kill_at" '$1 > k')" ]]; then
  pass
else
  fail "G23 : pkill -KILL puis pgrep encore, avant de conclure (KILL ${kill_at:-absent})"
fi
rm -rf "$G_LOCK"

# G24 — sortie normale (commande finie) : pgrep consulté après la commande, AVANT la remise.
# Même run, défaut B : `cache:clear` (env dev) est joué PAR LE SCRIPT, verrou tenu, avant le
# démarrage de worker et cron qui précède la commande (ils chargent le conteneur reconstruit) et
# avant la commande ; la recette `make -C backend behat` ne fait plus aucun geste Docker avant le
# script (Unit/Scripts/WorktreeTestRoutingTest::testBehatRecipeRunsOnItsOwnBase).
g_play
g_run 0
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "G24 : sortie normale, code 0 attendu, obtenu $mk_rc : $(printf '%s' "$mk_out" | tail -n 2)"; fi
check "G24 : mode jeu rendu à l'identique" g_same_as_play
cmd_at=$(g_line_of commande-enveloppee)
pgrep_at=$(g_pgreps | tail -n 1)
if [[ -n "$cmd_at" && -n "$pgrep_at" && "$cmd_at" -lt "$pgrep_at" ]] && g_witness "$pgrep_at" | grep -qF 'env=amateo_behat'; then
  pass
else
  fail "G24 : sortie normale, pgrep -f vendor/bin/behat après la commande et avant la remise (commande ${cmd_at:-absente}, pgrep ${pgrep_at:-absent}, témoin « $([[ -n "$pgrep_at" ]] && g_witness "$pgrep_at") »)"
fi
cc_at=$(grep -nF 'cache:clear' "$FAKE_DOCKER_LOG" | head -n 1 | cut -d: -f1)
if [[ -n "$cc_at" ]] && sed -n "${cc_at}p" "$FAKE_DOCKER_LOG" | grep -qE -- '--env=dev|APP_ENV=dev' && g_witness "$cc_at" | grep -qF 'verrou=oui'; then
  pass
else
  fail "G24 : cache:clear (env dev) joué par le script, verrou tenu : « $([[ -n "$cc_at" ]] && sed -n "${cc_at}p" "$FAKE_DOCKER_LOG") » $([[ -n "$cc_at" ]] && g_witness "$cc_at")"
fi
for svc in messenger-worker cron-runner; do
  stop_at=$(g_first "$svc" stop)
  start_at=""
  [[ -n "$stop_at" ]] && start_at=$(g_first "$svc" start "$stop_at")
  if [[ -n "$cc_at" && -n "$start_at" && -n "$cmd_at" && "$cc_at" -lt "$start_at" && "$start_at" -lt "$cmd_at" ]]; then
    pass
  else
    fail "G24 : cache:clear avant le démarrage de $svc qui précède la commande (cache:clear ${cc_at:-absent} < démarrage ${start_at:-absent} < commande ${cmd_at:-absente})"
  fi
done
rm -rf "$G_LOCK"

# G25 à G27 — l'outil qui arrête Behat est vérifié AU DÉPART, avant toute écriture : une image php
# périmée (sans procps : pgrep/pkill introuvables, code 127) finirait chaque run sur « mode jeu non
# rendu » ; elle est refusée avant de toucher quoi que ce soit, avec la commande qui la reconstruit.
# Un Behat déjà vivant au départ est refusé de même. Le contrôle : `compose exec … php-fpm pgrep -f
# vendor/bin/behat` (appel direct), après le verrou et le test de la marque, avant la copie du mode
# jeu, le .env.local de Behat, l'arrêt de worker et cron et cache:clear.
G_START_GESTURE_RE=' (stop|start|restart|up) |doctrine:|:seed|cache:clear| pkill '
g_start_refused() { # g_start_refused <cas> : refus de départ, rien d'écrit, aucun geste, verrou relâché
  check "$1 : commande non lancée" test ! -e "$G_SENTINEL"
  check "$1 : .env.local intact (contenu)" g_same_as_play
  if [[ "$(stat -c %Y "$G_ENV_LOCAL" 2>/dev/null)" == "$G_PLAY_MTIME" ]]; then pass; else fail "$1 : .env.local intact (date)"; fi
  if [[ "$(g_var_snapshot)" == "$var_before" ]]; then pass; else fail "$1 : aucune copie du mode jeu écrite sous backend/var/ : $(g_var_snapshot)"; fi
  if grep -qE -- "$G_START_GESTURE_RE" "$FAKE_DOCKER_LOG"; then
    fail "$1 : aucun geste (stop, start, restart, up, doctrine, seed, cache:clear, pkill) : $(grep -m1 -E -- "$G_START_GESTURE_RE" "$FAKE_DOCKER_LOG")"
  else
    pass
  fi
  check "$1 : verrou relâché" test ! -e "$G_LOCK"
  if printf '%s' "$mk_out" | grep -qF "Rien n'a été écrit"; then pass; else fail "$1 : « Rien n'a été écrit » attendu : $(printf '%s' "$mk_out" | tail -n 2)"; fi
}
find "$G_VAR/with-behat-base" -maxdepth 1 -type f -delete 2>/dev/null

# G25 — image périmée : pgrep introuvable dans php-fpm (127) au départ ; refus qui nomme l'image et
# la commande de reconstruction (`make build`), code non nul, rien d'écrit, aucun geste.
g_play
var_before=$(g_var_snapshot)
FAKE_PGREP_MISSING=1 g_run 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G25 : image sans pgrep, code retour non nul attendu (obtenu 0)"; fi
if printf '%s' "$mk_out" | grep -qF 'image' && printf '%s' "$mk_out" | grep -qF 'make build'; then
  pass
else
  fail "G25 : refus nommant l'image et « make build » attendu : $(printf '%s' "$mk_out" | tail -n 3)"
fi
if printf '%s' "$mk_out" | grep -qF "N'EST PAS rendu"; then fail "G25 : l'image périmée est refusée au départ, pas à la sortie (« mode jeu N'EST PAS rendu »)"; else pass; fi
# Le diagnostic se lit au CODE RETOUR de pgrep (0 vivant, 1 aucun, autre inconnu), jamais à sa
# sortie : l'erreur OCI écrite sur stdout n'est pas un PID.
if printf '%s' "$mk_out" | grep -qF 'Behat tourne encore'; then fail "G25 : pgrep introuvable (127, erreur OCI sur stdout) lu comme un Behat vivant : « $(printf '%s' "$mk_out" | grep -F 'Behat tourne encore' | head -n 1) »"; else pass; fi
g_start_refused "G25"
rm -rf "$G_LOCK"

# G25b — même image périmée, forme sans sortie (127, rien sur stdout) : même refus « image … make build ».
g_play
find "$G_VAR/with-behat-base" -maxdepth 1 -type f -delete 2>/dev/null
var_before=$(g_var_snapshot)
FAKE_PGREP_MISSING=silent g_run 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G25b : image sans pgrep (127 muet), code retour non nul attendu (obtenu 0)"; fi
if printf '%s' "$mk_out" | grep -qF 'image' && printf '%s' "$mk_out" | grep -qF 'make build'; then
  pass
else
  fail "G25b : refus nommant l'image et « make build » attendu : $(printf '%s' "$mk_out" | tail -n 3)"
fi
if printf '%s' "$mk_out" | grep -qF 'Behat tourne encore'; then fail "G25b : pgrep introuvable lu comme un Behat vivant"; else pass; fi
g_start_refused "G25b"
rm -rf "$G_LOCK"

# G25c — l'image perd pgrep/pkill PENDANT le run (le contrôle de départ est passé ; à la sortie,
# 127 avec l'erreur OCI sur stdout) : « impossible de savoir », mode jeu NON rendu (.env.local
# reste celui de Behat), jamais « Behat tourne encore malgré TERM puis KILL ».
g_play
find "$G_VAR/with-behat-base" -maxdepth 1 -type f -delete 2>/dev/null
FAKE_PGREP_MISSING=after g_run 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G25c : outil perdu en cours de run, code retour non nul attendu (obtenu 0)"; fi
if printf '%s' "$mk_out" | grep -qF 'impossible de savoir' && printf '%s' "$mk_out" | grep -qF "N'EST PAS rendu"; then
  pass
else
  fail "G25c : « impossible de savoir … N'EST PAS rendu » attendu : $(printf '%s' "$mk_out" | grep -F 'ERREUR' | head -n 1)"
fi
# Toute ligne qui affirme « Behat tourne encore » sans dire « impossible de savoir » est le faux
# diagnostic (« … malgré TERM puis KILL »).
alive_claim=$(printf '%s\n' "$mk_out" | grep -F 'Behat tourne encore' | grep -vF 'impossible de savoir' | head -n 1)
if [[ -n "$alive_claim" ]]; then fail "G25c : pgrep introuvable à la sortie lu comme un Behat vivant : « $alive_claim »"; else pass; fi
check "G25c : .env.local reste celui de Behat (marqué), mode jeu non rendu" grep -qxF -- "$G_MARK" "$G_ENV_LOCAL"
check "G25c : verrou relâché" test ! -e "$G_LOCK"
rm -rf "$G_LOCK"
find "$G_VAR/with-behat-base" -maxdepth 1 -type f -delete 2>/dev/null

# G26 — un Behat tourne déjà dans php-fpm au départ : refus « Behat tourne encore », rien d'écrit,
# aucun geste (ni pkill : ce Behat n'est pas celui du run).
g_play
find "$G_VAR/with-behat-base" -maxdepth 1 -type f -delete 2>/dev/null
var_before=$(g_var_snapshot)
FAKE_BEHAT_ALIVE=1 g_run 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G26 : Behat vivant au départ, code retour non nul attendu (obtenu 0)"; fi
if printf '%s' "$mk_out" | grep -qF 'Behat tourne encore'; then pass; else fail "G26 : refus « Behat tourne encore » attendu : $(printf '%s' "$mk_out" | tail -n 2)"; fi
if printf '%s' "$mk_out" | grep -qF "N'EST PAS rendu"; then fail "G26 : Behat vivant refusé au départ, pas constaté à la sortie (« mode jeu N'EST PAS rendu »)"; else pass; fi
g_start_refused "G26"
rm -rf "$G_LOCK"

# G26b — pgrep rend 0 SANS écrire de PID : c'est le code qui dit « vivant » ; même refus que G26.
g_play
find "$G_VAR/with-behat-base" -maxdepth 1 -type f -delete 2>/dev/null
var_before=$(g_var_snapshot)
FAKE_BEHAT_ALIVE=silent g_run 0
if [[ "$mk_rc" -ne 0 ]]; then pass; else fail "G26b : pgrep code 0 muet, code retour non nul attendu (obtenu 0)"; fi
if printf '%s' "$mk_out" | grep -qF 'Behat tourne encore'; then pass; else fail "G26b : pgrep code 0 sans sortie, refus « Behat tourne encore » attendu : $(printf '%s' "$mk_out" | tail -n 2)"; fi
g_start_refused "G26b"
rm -rf "$G_LOCK"

# G26c — pgrep rend 1 avec une ligne parasite sur sa sortie : c'est le code qui dit « aucun
# Behat » ; le run se joue normalement et rend le mode jeu.
g_play
find "$G_VAR/with-behat-base" -maxdepth 1 -type f -delete 2>/dev/null
FAKE_PGREP_NOISE=1 g_run 0
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "G26c : pgrep code 1 avec sortie parasite = plus de Behat, code 0 attendu, obtenu $mk_rc : $(printf '%s' "$mk_out" | tail -n 2)"; fi
check "G26c : commande lancée" test -e "$G_SENTINEL"
check "G26c : mode jeu rendu à l'identique" g_same_as_play
rm -rf "$G_LOCK"

# G27 — chemin normal : le pgrep de contrôle est journalisé verrou tenu, .env.local encore celui du
# mode jeu, aucune copie écrite, et avant tout arrêt/création de service, cache:clear et doctrine.
g_play
find "$G_VAR/with-behat-base" -maxdepth 1 -type f -delete 2>/dev/null
g_run 0
if [[ "$mk_rc" -eq 0 ]]; then pass; else fail "G27 : chemin normal, code 0 attendu, obtenu $mk_rc : $(printf '%s' "$mk_out" | tail -n 2)"; fi
first_pgrep_at=$(g_pgreps | head -n 1)
first_gesture_at=$(grep -nE -- "$G_START_GESTURE_RE" "$FAKE_DOCKER_LOG" | head -n 1 | cut -d: -f1)
if [[ -n "$first_pgrep_at" && -n "$first_gesture_at" && "$first_pgrep_at" -lt "$first_gesture_at" ]]; then
  pass
else
  fail "G27 : pgrep de contrôle avant le premier geste (pgrep ${first_pgrep_at:-absent} < geste ${first_gesture_at:-absent} « $([[ -n "$first_gesture_at" ]] && sed -n "${first_gesture_at}p" "$FAKE_DOCKER_LOG") »)"
fi
if [[ -n "$first_pgrep_at" ]] && g_witness "$first_pgrep_at" | grep -qF 'env=autre verrou=oui copie=non'; then
  pass
else
  fail "G27 : pgrep de contrôle après le verrou, avant la copie et le .env.local de Behat (témoin « $([[ -n "$first_pgrep_at" ]] && g_witness "$first_pgrep_at") »)"
fi
check "G27 : mode jeu rendu à l'identique" g_same_as_play
rm -rf "$G_LOCK"

rm -f "$G_ENV_LOCAL"
unset FAKE_ENV_LOCAL FAKE_DB_FROZEN FAKE_BEHAT_LOCK

# ==============================================================================
printf '%d vérifications passées, %d échouées\n' "$passes" "$failures"
if [[ "$failures" -ne 0 ]]; then
  exit 1
fi
printf 'PASS: All tests passed\n'
