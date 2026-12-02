#!/usr/bin/env bash
# behat-base-env.sh — maison unique du nom de la base de Behat, amateo_behat.
#
# Écrit sur la sortie les deux lignes DATABASE_URL et DATABASE_ADMIN_URL de backend/.env (mêmes
# rôles, même serveur), la base réécrite vers amateo_behat. Lu par with-behat-base.sh (poste,
# stack d'épreuve) et par le job CI Behat (`> backend/.env.local`).
set -euo pipefail

BACKEND_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
lines="$(grep -E '^DATABASE_(ADMIN_)?URL=' "$BACKEND_DIR/.env" | sed 's#/amateo_dev?#/amateo_behat?#')"
if [[ "$(printf '%s\n' "$lines" | grep -c '/amateo_behat?')" -ne 2 ]]; then
  echo "behat-base-env : backend/.env ne porte pas les deux URL vers amateo_dev attendues" >&2
  exit 1
fi
printf '%s\n' "$lines"
