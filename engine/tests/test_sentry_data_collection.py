"""Une erreur du solveur remontée à Sentry n'emporte jamais de donnée de club ni de personne.

Ni corps de requête (noms d'équipes, de coachs, de gymnases du payload `/generate`), ni identité
utilisateur, ni cookies ou en-têtes, ni variables locales des frames (un solve en porte des
listes entières), et aucune trace de performance (erreurs uniquement).

En sentry-sdk 3, `send_default_pii` a disparu : la collecte se règle par `data_collection`, dont
les DÉFAUTS collectent tout (identité, corps HTTP, en-têtes, cookies, variables locales non
filtrées). Ce test lit les options EFFECTIVES du client Sentry tel que `app/main.py` l'initialise
(défauts du SDK résolus compris) : un `data_collection` absent ou relâché sur une seule catégorie
rougit. Jumeau côté écran : `frontend/src/test/sentryOptions.test.ts`.

Le démarrage se fait dans un sous-processus : l'init de Sentry est un effet d'import de
`app.main`, global au processus — l'activer ici armerait Sentry pour toute la suite pytest.
"""

from __future__ import annotations

import json
import os
import subprocess
import sys
from pathlib import Path
from typing import Any

import pytest

_ENGINE_ROOT = Path(__file__).resolve().parents[1]
# DSN factice : l'init n'envoie rien tant qu'aucun événement n'est capturé.
_FAKE_DSN = "https://public@127.0.0.1/1"

_PROBE = """
import json
import sentry_sdk
import app.main  # noqa: F401 — l'import EST l'init Sentry de la prod
client = sentry_sdk.get_client()
print(json.dumps({
    "active": client.is_active(),
    "traces_sample_rate": client.options.get("traces_sample_rate"),
    "data_collection": client.options.get("data_collection"),
}))
"""

_OFF = {"mode": "off"}


@pytest.fixture(scope="module")
def sentry_options() -> dict[str, Any]:
    env = {**os.environ, "ENGINE_SENTRY_DSN": _FAKE_DSN, "ENGINE_ENVIRONMENT": "test"}
    completed = subprocess.run(
        [sys.executable, "-c", _PROBE],
        cwd=_ENGINE_ROOT,
        env=env,
        capture_output=True,
        text=True,
        timeout=120,
        check=True,
    )
    options: dict[str, Any] = json.loads(completed.stdout.strip().splitlines()[-1])
    assert options["active"], f"Sentry non initialisé par app.main : {completed.stderr}"
    return options


def test_no_performance_trace_is_sent(sentry_options: dict[str, Any]) -> None:
    assert sentry_options["traces_sample_rate"] == 0.0


_SWITCHED_OFF: dict[str, Any] = {
    "user_info": False,  # ni id, ni e-mail, ni adresse IP
    "http_bodies": [],  # le payload /generate porte les noms d'équipes, coachs, gymnases
    "cookies": _OFF,
    "http_headers": {"request": _OFF},
    "url_query_params": _OFF,
    "stack_frame_variables": False,  # les locales d'un solve portent le club entier
    "graphql": {"document": False, "variables": False},
    "gen_ai": {"inputs": False, "outputs": False},
    "mcp": {"inputs": False, "outputs": False},
    "database_query_data": False,
    "queues": False,
}

# Catégories laissées à leur défaut, chacune justifiée : aucune ne porte de donnée de club.
_ADMITTED = {
    "frame_context_lines",  # lignes de NOTRE code source autour d'une frame, pas de donnée saisie
}


@pytest.mark.parametrize(("category", "expected"), list(_SWITCHED_OFF.items()))
def test_data_collection_category_is_off(sentry_options: dict[str, Any], category: str, expected: Any) -> None:
    data_collection = sentry_options["data_collection"]
    assert data_collection is not None, "data_collection absent : sentry-sdk 3 collecte tout par défaut"
    assert data_collection[category] == expected


def test_every_resolved_category_is_switched_off_or_admitted(sentry_options: dict[str, Any]) -> None:
    """Une catégorie que le SDK ajoute à une montée (défaut : collecter) rougit tant qu'on ne l'a pas tranchée."""
    data_collection = sentry_options["data_collection"]
    assert data_collection is not None, "data_collection absent : sentry-sdk 3 collecte tout par défaut"
    assert set(data_collection) == set(_SWITCHED_OFF) | _ADMITTED
