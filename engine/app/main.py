from __future__ import annotations

import asyncio
import contextlib
import ctypes
import ctypes.util
import logging
import math
import multiprocessing
import re
import resource
import time
import uuid
from collections.abc import Awaitable, Callable, Mapping
from concurrent.futures import ProcessPoolExecutor
from concurrent.futures.process import BrokenProcessPool
from pathlib import Path
from typing import Any, cast

from fastapi import FastAPI, HTTPException, Request, Response, status
from fastapi.responses import JSONResponse
from ortools.sat.python import cp_model

from app.core.config import get_settings
from app.core.logging import configure_logging, request_id_var
from app.schemas.input_schema import ScheduleInputSchema
from app.schemas.match_input_schema import MatchPlacementInputSchema
from app.schemas.match_output_schema import MatchPlacementOutputSchema
from app.schemas.output_schema import ScheduleOutputSchema
from app.schemas.validate_input_schema import ValidateAssignmentsInputSchema
from app.schemas.validate_output_schema import ValidateAssignmentsOutputSchema
from app.solver.constraints import (
    add_level_1_hard_constraints,
    add_time_window_constraints,
    add_travel_departage_penalty,
    add_travel_time_penalty,
    add_venue_minimum_constraints,
    diagnose_locked_slot_violations,
    parse_v2_constraints,
    resolve_implicit_rules,
)
from app.solver.constraints.common import _locked_team_days, _max_sessions_per_day_by_team
from app.solver.constraints.diagnostics import RESERVED_BLOCK_ALERT_ID_PREFIX
from app.solver.match_placement import solve_match_placement
from app.solver.model import DEFAULT_SESSION_MINUTES, ScheduleCpModel, _time_to_minutes, build_model
from app.solver.objective import (
    CHAINING_STABILITY_MULTIPLIER,
    LEVEL_2_OBJECTIVE_WEIGHTS,
    PLACEMENT_PROXIMITY_WEIGHT,
    add_coach_day_cap_penalty,
    add_level_2_objective,
    add_match_day_rest_bonus,
    add_missing_session_penalty,
    add_preferred_day_bonus,
    add_preferred_time_bonus,
    add_same_day_gap_penalty,
    add_same_day_penalty,
    add_socle_reference_bonus,
    add_spacing_penalty,
    add_team_link_penalty,
    add_venue_preference_bonus,
    build_stability_terms,
    is_team_satisfied_by_hard_locks,
    season_reference_keys,
)
from app.solver.result_builder import build_result
from app.solver.validate_assignments import validate_assignment

ENGINE_ROOT = Path(__file__).resolve().parents[1]
CONTRACT_VERSION_PATH = ENGINE_ROOT / "CONTRACT_VERSION"

settings = get_settings()
# Structured JSON logs carrying the correlation id (P5-11). force=True: uvicorn
# installs root handlers first, which would make a plain config a silent no-op.
configure_logging(settings.log_level)
logger = logging.getLogger("engine")

# Correlation id (X-Request-Id) form — same UUID shape the backend validates, so
# a client header is never echoed/logged verbatim (anti log-injection): a
# malformed value is replaced by a generated one.
_REQUEST_ID_RE = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$", re.IGNORECASE)

# Sentry ERROR capture only (no APM/tracing — solver perf lives in solver_metrics).
# Empty DSN = disabled no-op init: wired now, activated by setting ENGINE_SENTRY_DSN.
# Initialised BEFORE the app so the FastAPI integration hooks unhandled exceptions.
# NEVER let observability take the solver down: a malformed DSN (BadDsn at init)
# degrades to a logged warning, the engine boots without Sentry (#258 review).
if settings.sentry_dsn:
    try:
        import sentry_sdk

        # sentry-sdk 3 drops send_default_pii and its data_collection defaults collect more
        # (identity, bodies, cookies, headers, locals): the engine receives club schedules,
        # so everything is switched off explicitly — lock pinned by test_sentry_data_collection.
        sentry_sdk.init(
            dsn=settings.sentry_dsn,
            environment=settings.environment,
            traces_sample_rate=0.0,
            data_collection={
                "user_info": False,
                "http_bodies": [],
                "cookies": {"mode": "off"},
                "http_headers": {"request": {"mode": "off"}},
                "url_query_params": {"mode": "off"},
                "stack_frame_variables": False,
                "graphql": {"document": False, "variables": False},
                "gen_ai": {"inputs": False, "outputs": False},
                "mcp": {"inputs": False, "outputs": False},
                "database_query_data": False,
                "queues": False,
            },
        )
    except Exception as sentry_error:  # any init failure must not kill the engine
        logger.warning("Sentry init failed (engine runs WITHOUT error capture): %s", sentry_error)

app = FastAPI(title=settings.app_name, version=settings.app_version)


@app.middleware("http")
async def _request_id_middleware(
    request: Request,
    call_next: Callable[[Request], Awaitable[Response]],
) -> Response:
    """P5-11 — correlation id across the stack. Reads X-Request-Id (validated),
    generates one when absent/malformed, exposes it on the contextvar for the
    JSON logs (the solve thread inherits it via to_thread) and echoes it on the
    response so the caller — and its own logs — share the SAME id."""
    incoming = request.headers.get("X-Request-Id")
    # fullmatch : `$` seul matche aussi avant un \n final — un « uuid\n »
    # passerait (revue sécurité du lot).
    request_id = incoming if incoming is not None and _REQUEST_ID_RE.fullmatch(incoming) else str(uuid.uuid4())
    token = request_id_var.set(request_id)
    if settings.sentry_dsn:
        import sentry_sdk

        sentry_sdk.set_tag("request_id", request_id)
    try:
        response = await call_next(request)
    finally:
        request_id_var.reset(token)
    response.headers["X-Request-Id"] = request_id
    return response


@app.exception_handler(Exception)
async def _unhandled_exception_handler(request: Request, exc: Exception) -> JSONResponse:
    """ENG-06: last-resort handler so an unexpected solver/runtime error is
    logged with its traceback server-side and returns a clean JSON 500 instead
    of leaking internals. HTTPException and request-validation errors keep their
    own dedicated handlers (this only catches the truly unhandled)."""
    # Log the exception we were handed (exc_info=exc), not the ambient
    # sys.exc_info() — robust whether called in an except context or directly.
    logger.error("Unhandled error on %s %s", request.method, request.url.path, exc_info=exc)

    return JSONResponse(
        status_code=status.HTTP_500_INTERNAL_SERVER_ERROR,
        content={"status": "error", "detail": "Internal solver error."},
    )


_club_locks: dict[str, asyncio.Lock] = {}
_club_locks_guard = asyncio.Lock()
_MAX_CLUB_LOCKS = 256
_solve_semaphore = asyncio.Semaphore(settings.max_concurrent_solves)
# AUD-ENG-30 — le rail matchs a son PROPRE budget : un placement synchrone de 3 s ne doit
# pas attendre derrière un solve hebdomadaire de 600 s. Deux sémaphores distincts, pas un
# sémaphore plus large : élargir le partagé aurait aussi autorisé deux GÉNÉRATIONS
# simultanées, ce que `max_concurrent_solves` borne délibérément.
_placement_semaphore = asyncio.Semaphore(settings.max_concurrent_placements)
# AUD-ENG-33 — et le rail VERDICT a le sien, pour la même raison d'un cran : un placement de
# 30 s tenait le jeton pendant qu'un verdict, qui abandonne à 20 s côté client, attendait. Le
# détail des budgets et le résidu assumé vivent dans `core/config.py`, à côté du réglage.
_verdict_semaphore = asyncio.Semaphore(settings.max_concurrent_verdicts)

# ── ENG-49 — mémoire du placement : solve de /place-matches dans un PROCESSUS FILS ──
# Constat mesuré : `solve_match_placement` (CP-SAT) tournait dans CE processus uvicorn
# via `asyncio.to_thread`. CP-SAT libère bien sa mémoire native en fin de solve, mais
# glibc garde les arènes : le conteneur engine restait à ~474-539 Mio au repos après
# quelques placements (limite prod `mem_limit: 1g`, `docker-compose.prod.yml` — un filet, pas
# une cible : le correctif est ce fils jetable).
# Un processus fils JETABLE rend 100 % de cette mémoire à sa mort ; `malloc_trim(0)` en
# ceinture côté parent rend le reste (les arènes de l'orchestration FastAPI elle-même).
#
# Choix : `ProcessPoolExecutor(max_workers=1, max_tasks_per_child=1, mp_context=spawn)`,
# plutôt qu'un `multiprocessing.Process` fabriqué à la main, parce que c'est le PLUS SIMPLE
# qui soit robuste :
#   * `max_tasks_per_child=1` ⇒ un fils NEUF par placement, puis il meurt — l'isolation
#     mémoire visée est obtenue sans gérer nous-mêmes spawn/join/sérialisation ;
#   * l'executor sérialise déjà result-dict et exceptions par pickle, et RELÈVE dans le
#     parent l'exception du fils telle quelle ⇒ même remontée qu'avant (→ handler 500) ;
#   * `spawn` (pas `fork`) est OBLIGATOIRE : uvicorn a des threads, un `fork` hériterait
#     d'un état verrouillé. Le fils ré-importe `app.solver.match_placement` (donc ortools)
#     pour dépickler la cible : c'est le COÛT DU SPAWN, payé à chaque placement (mesuré
#     dans le rapport de PR ; `_placement_semaphore`/verrou club sérialisent déjà les
#     placements, un worker unique suffit).
# Un fils tué (OOM `mem_limit`) casse le pool (`BrokenProcessPool`) : on le RECRÉE pour que
# les placements suivants repartent sur un pool sain, et on remonte une erreur claire.
_PLACEMENT_MP_CONTEXT = multiprocessing.get_context("spawn")
HOLD_SETTLE_MAX_SECONDS = 5.0
_placement_executor: ProcessPoolExecutor | None = None


def _get_placement_executor() -> ProcessPoolExecutor:
    """L'executor à fils jetable du rail /place-matches (créé paresseusement).

    Partagé par l'endpoint ET son test de non-régression : si on le remplaçait un jour par
    un ThreadPoolExecutor (solve de retour dans le processus parent), le test du fils rougirait.
    """
    global _placement_executor
    if _placement_executor is None:
        _placement_executor = ProcessPoolExecutor(
            max_workers=1,
            max_tasks_per_child=1,
            mp_context=_PLACEMENT_MP_CONTEXT,
        )
    return _placement_executor


def _reset_placement_executor() -> None:
    """Jette l'executor courant (fils mort/OOM) ; le prochain placement en recrée un sain."""
    global _placement_executor
    broken = _placement_executor
    _placement_executor = None
    if broken is not None:
        with contextlib.suppress(Exception):
            broken.shutdown(wait=False, cancel_futures=True)


def _resolve_malloc_trim() -> Callable[[int], int] | None:
    """`libc.malloc_trim` via ctypes, ou None quand indisponible (musl, non-Linux).

    Tolérant : une libc introuvable ou sans `malloc_trim` rend None ⇒ `_malloc_trim` est
    un no-op, jamais une erreur (le solve reste correct, on perd juste la ceinture)."""
    try:
        libc = ctypes.CDLL(ctypes.util.find_library("c") or "libc.so.6")
        trim = libc.malloc_trim  # AttributeError sur une libc sans ce symbole (musl)
    except OSError, AttributeError:
        return None
    trim.argtypes = [ctypes.c_size_t]
    trim.restype = ctypes.c_int
    return cast("Callable[[int], int]", trim)


_MALLOC_TRIM = _resolve_malloc_trim()


def _malloc_trim() -> None:
    """ENG-49 — rend au système la mémoire retenue par glibc côté PARENT après un placement.

    Le solve lui-même vit dans un fils jetable (toute sa mémoire meurt avec lui) ; cette
    ceinture ne concerne que les arènes du parent (désérialisation du résultat, etc.).
    No-op si `malloc_trim` est absent."""
    if _MALLOC_TRIM is not None:
        with contextlib.suppress(OSError):
            _MALLOC_TRIM(0)


async def _run_match_placement(input_data: MatchPlacementInputSchema) -> dict[str, Any]:
    """Exécute `solve_match_placement` dans un fils jetable, puis `malloc_trim(0)`.

    Remontée d'erreur IDENTIQUE à l'ancien `asyncio.to_thread` : l'executor relève dans le
    parent l'exception levée par le fils (→ handler 500). Un fils TUÉ (OOM) donne un
    `BrokenProcessPool` : on recrée l'executor (pool sain pour la suite) et on remonte une
    erreur claire plutôt qu'un pool cassé en cascade."""
    loop = asyncio.get_running_loop()
    try:
        return await loop.run_in_executor(_get_placement_executor(), solve_match_placement, input_data)
    except BrokenProcessPool as exc:
        _reset_placement_executor()
        logger.error("match placement child died (OOM?) club=%s", input_data.club_id, exc_info=exc)
        raise RuntimeError("Le placement des matchs a épuisé la mémoire disponible du moteur.") from exc
    finally:
        _malloc_trim()


def read_contract_version() -> str:
    """Version du contrat parlée par CE build — le fichier `engine/CONTRACT_VERSION` fait foi.

    ⚑ AUD-ENG-35 — ce fichier manquant est une ERREUR DE BUILD, pas un cas courant : le
    Dockerfile le copie explicitement (`docker/engine/Dockerfile:12`). L'ancien repli rendait
    `settings.contract_version` (défaut "2.0") et l'engine annonçait alors tranquillement « 2.0 »
    au lieu de refuser de servir. Or le garde de contrat est **MAJOR-only** : « 2.0 » et « 2.12 »
    partagent la même majeure, donc un build amputé de son fichier de version passait le
    handshake — et resolvait des payloads 2.12 en se croyant d'accord.

    Les trois endpoints échouent BRUYAMMENT quand les majeures divergent, avec ce motif écrit
    juste au-dessus d'eux : « a major bump on one side must fail loud rather than produce a
    subtly wrong plan ». Être bruyant sur le désaccord mais silencieux sur « je ne connais pas
    ma propre version » était la contradiction. On échoue donc ici aussi.
    """
    try:
        return CONTRACT_VERSION_PATH.read_text(encoding="utf-8").strip()
    except FileNotFoundError as exc:  # pragma: no cover - build cassé, pas un chemin courant
        raise RuntimeError(
            f"CONTRACT_VERSION introuvable ({CONTRACT_VERSION_PATH}) : ce build est incomplet. "
            "Ce fichier EST la version que l'engine parle au backend ; sans lui, aucune version "
            "ne peut être annoncée honnêtement. Vérifier le COPY du Dockerfile."
        ) from exc


def _lock_is_idle(lock: asyncio.Lock) -> bool:
    # Idle = neither held NOR awaited. Checking locked() alone is not enough:
    # during release, asyncio sets _locked=False before the woken waiter runs,
    # so a lock with a pending waiter can momentarily report not-locked. Deleting
    # it then would orphan the waiter and let a fresh request create a second
    # lock for the same club, breaking per-club serialisation (audit review).
    waiters = getattr(lock, "_waiters", None)
    return not lock.locked() and not waiters


async def get_club_lock(club_id: str) -> asyncio.Lock:
    async with _club_locks_guard:
        # Bound the dict: drop only genuinely idle locks (not held, no waiter).
        if len(_club_locks) > _MAX_CLUB_LOCKS:
            for cid in [c for c, lk in _club_locks.items() if c != club_id and _lock_is_idle(lk)]:
                del _club_locks[cid]
        lock = _club_locks.get(club_id)
        if lock is None:
            lock = asyncio.Lock()
            _club_locks[club_id] = lock
        return lock


# P5-10 — map a CP-SAT status int to the name the backend persists as
# solver_status_detail. A small explicit table (rather than solver.StatusName)
# keeps the value deterministic and mypy-clean; unknown ints degrade to UNKNOWN.
_STATUS_NAMES: dict[cp_model.CpSolverStatus, str] = {
    cp_model.OPTIMAL: "OPTIMAL",
    cp_model.FEASIBLE: "FEASIBLE",
    cp_model.INFEASIBLE: "INFEASIBLE",
    cp_model.MODEL_INVALID: "MODEL_INVALID",
    cp_model.UNKNOWN: "UNKNOWN",
}


def _read_vmrss_mb() -> float | None:
    """Process resident set size (MB) from /proc/self/status, or None off Linux.

    A module function (not inlined) so the RSS-sampler test can monkeypatch it and
    stay deterministic — no real memory has to grow on cue. Reading a fixed proc
    path is not a security-sensitive operation (no user input, no shell)."""
    try:
        with open("/proc/self/status", encoding="utf-8") as status_file:
            for line in status_file:
                if line.startswith("VmRSS:"):
                    return int(line.split()[1]) / 1024  # kB → MB
    except OSError:
        return None
    return None


class _RssSampler:
    """Poll VmRSS while the solve runs in a worker thread — the event loop is free.

    Assumed limits (documented decisions, not defects):
      1. A memory spike SHORTER than the sampling period can be missed. A long
         solve is a plateau, not a spike, so the peak we care about is well sampled.
      2. It is the WHOLE process RSS (FastAPI baseline included), not the solve's
         marginal cost — DELIBERATE: that is exactly what the container cgroup caps.
      3. A concurrent /place-matches shares the process and can inflate it a little.

    Future avenue, rejected: /sys/fs/cgroup/memory.peak is cumulative in practice
    (never reset between solves) — the same defect as ru_maxrss — so it is not used.
    """

    def __init__(self, interval_seconds: float = 0.25) -> None:
        self._interval = interval_seconds
        self.first_mb: float | None = None
        self.peak_mb: float | None = None

    async def run(self) -> None:
        # Cadence sampling only. The baseline and end-of-solve samples are taken
        # synchronously by build_schedule (sample() before the task starts, again
        # when the solve returns): an instant solve may finish before this task
        # ever runs, so run() alone guarantees nothing.
        while True:
            self.sample()
            await asyncio.sleep(self._interval)

    def sample(self) -> None:
        rss = _read_vmrss_mb()
        if rss is None:
            return
        if self.first_mb is None:
            self.first_mb = rss
        self.peak_mb = rss if self.peak_mb is None else max(self.peak_mb, rss)


async def build_schedule(
    input_data: ScheduleInputSchema,
    received_at: float | None = None,
) -> ScheduleOutputSchema:
    # Convert Pydantic input to a plain dict for the solver pipeline.
    data: dict[str, Any] = input_data.model_dump(by_alias=True)

    # received_at = perf_counter() at request reception (endpoint entry). It lets
    # us charge engine_wait_ms = queue/lock/semaphore wait BEFORE the solve. Direct
    # callers (tests) omit it → wait ≈ 0, measured from here.
    if received_at is None:
        received_at = time.perf_counter()

    # Single pass with all HARD constraints (including coach rest day; the salarié
    # distribution is an objective at every setting).  If the solver returns INFEASIBLE, build_result produces
    # status="failed" with conflict diagnostics — no silent constraint dropping.
    # Decision: docs/architecture/adr-0001-single-pass-solve.md
    #
    # _solve is CPU-bound (up to 650 s of CP-SAT). Run it in a worker thread so
    # the event loop stays responsive (/health answers during a solve). Solve()
    # releases the GIL and each request builds its own model/solver, so this is
    # thread-safe. A global semaphore bounds how many solves run at once.
    async with _solve_semaphore:
        logger.info("solve start club=%s teams=%d", input_data.club_id, len(input_data.teams))
        # Metrics AROUND the solve: total wall clock (both phases — see the schema
        # note), process CPU delta (honest because max_concurrent_solves=1), and an
        # RSS sampler running on the free event loop while _solve holds the thread.
        solve_start = time.perf_counter()
        engine_wait_ms = round((solve_start - received_at) * 1000)
        rusage_before = resource.getrusage(resource.RUSAGE_SELF)
        sampler = _RssSampler()
        sampler.sample()
        sampler_task = asyncio.create_task(sampler.run())
        try:
            solver_status, solver, model, conflicts, solve_stats = await asyncio.to_thread(_solve, data, input_data)
            sampler.sample()
        finally:
            sampler_task.cancel()
            with contextlib.suppress(asyncio.CancelledError):
                await sampler_task
        total_wall_time_ms = round((time.perf_counter() - solve_start) * 1000)
        rusage_after = resource.getrusage(resource.RUSAGE_SELF)
        cpu_time_ms = round(
            ((rusage_after.ru_utime + rusage_after.ru_stime) - (rusage_before.ru_utime + rusage_before.ru_stime)) * 1000
        )

        # P4-96 (repli D4) — SECOND solve, DIAGNOSTIQUE, UNIQUEMENT sur INFEASIBLE : le modèle
        # NOMINAL ci-dessus ne porte aucune hypothèse (il est byte-identique à `main`). On rebâtit
        # ici un modèle INSTRUMENTÉ (hypothèses CP-SAT armées) sous un budget COURT pour lire le
        # noyau de règles en conflit. Il reste dans le sémaphore (séquentiel, même requête) ; borné,
        # rare (INFEASIBLE seul). S'il n'aboutit pas à INFEASIBLE dans le budget (UNKNOWN/timeout),
        # on ne passe RIEN au builder → le message dit que la recherche de la cause n'a pas abouti.
        # Jamais un solve relaxé : aucune contrainte retirée.
        diagnostic_model: ScheduleCpModel | None = None
        diagnostic_solver: cp_model.CpSolver | None = None
        # Réservation souveraine — clés des règles sacrifiées par le best-effort (vide hors ce cas).
        sacrificed_source_keys: frozenset[str] = frozenset()
        if solver_status == cp_model.INFEASIBLE:
            diag_start = time.perf_counter()
            diag_status, diag_solver, diag_model, _diag_conflicts, _diag_stats = await asyncio.to_thread(
                _solve,
                data,
                input_data,
                assumptions_enabled=True,
                budget_override=DIAGNOSTIC_SOLVE_MAX_SECONDS,
            )
            diag_seconds = round(time.perf_counter() - diag_start, 2)
            diag_ran_to_infeasible = diag_status == cp_model.INFEASIBLE
            if diag_ran_to_infeasible:
                diagnostic_model, diagnostic_solver = diag_model, diag_solver
            logger.info(
                "infeasibility diagnostic solve club=%s ran=True status=%s seconds=%.2f named=%s",
                input_data.club_id,
                _STATUS_NAMES.get(cast("cp_model.CpSolverStatus", diag_status), "UNKNOWN"),
                diag_seconds,
                diag_ran_to_infeasible,
            )

            # Réservation souveraine (besoin fondateur 2026-10-30, amendement ADR-0001) — 3ᵉ solve
            # « best-effort », SEULEMENT après un INFEASIBLE et SEULEMENT si des verrous sont présents.
            # Détail et garde-fous : `_best_effort_solve`. Reste dans le sémaphore, borné.
            if diag_ran_to_infeasible and model.locked_slots:
                best_effort = await _best_effort_solve(data, input_data, diag_model, diag_solver)
                if best_effort is not None:
                    # Le best-effort a abouti : il DEVIENT le résultat. Statut completed, verrous tenus,
                    # écarts nommés par le builder. Le message d'infaisabilité n'a plus lieu d'être.
                    solver_status, solver, model, conflicts, solve_stats, sacrificed_source_keys = best_effort
                    diagnostic_model = diagnostic_solver = None
                    logger.info(
                        "sovereign reservation best-effort produced a schedule club=%s relaxed=%d",
                        input_data.club_id,
                        len(sacrificed_source_keys),
                    )

    # Aucun planning produit : rien n'a été « sacrifié », le signal historique reste (une réservation
    # qui contredit une règle sur un échec est une information, pas un écart du planning).
    if solver_status not in (cp_model.OPTIMAL, cp_model.FEASIBLE):
        conflicts = [
            _as_not_honored_info(conflict)
            for conflict in conflicts
            if not str(conflict.get("id")).startswith(RESERVED_BLOCK_ALERT_ID_PREFIX)
        ]

    result_dict = build_result(
        data,
        solver,
        model,
        status=solver_status,
        constraint_version=read_contract_version(),
        # P4-96 — le noyau nommé (D1) vient du SECOND solve diagnostique. Absents ⇒ D1 vide, et le
        # message dit que la recherche de la cause n'a pas abouti.
        diagnostic_model=diagnostic_model,
        diagnostic_solver=diagnostic_solver,
        # Réservation souveraine — les règles que le best-effort a sacrifiées (NOMMÉES en
        # ``rule_sacrificed`` WARNING par le builder) ; vide ⇒ chemin inchangé.
        sacrificed_source_keys=sacrificed_source_keys,
    )
    if conflicts:
        result_dict.setdefault("diagnostics", []).extend(conflicts)

    # Merge the capacity metrics into the metrics dict before schema validation
    # (all optional fields; snake_case keys validate via populate_by_name). solve_stats
    # carries workers/budget_seconds/solver_status_detail/nb_conflicts from _solve.
    result_dict["metrics"].update(
        {
            "total_wall_time_ms": total_wall_time_ms,
            "cpu_time_ms": cpu_time_ms,
            "engine_wait_ms": engine_wait_ms,
            "peak_rss_mb": sampler.peak_mb,
            "rss_before_mb": sampler.first_mb,
            **solve_stats,
        }
    )

    logger.info(
        "solve done club=%s status=%s slots=%d",
        input_data.club_id,
        result_dict.get("status"),
        len(result_dict.get("slots", [])),
    )
    # Validate and return.
    return ScheduleOutputSchema.model_validate(result_dict)


# Hard cap (seconds) on the phase-2 chaining optimisation. Placement is already
# optimal and locked by then, so this only bounds how long we polish the small
# back-to-back bonus — best-effort, never at the expense of placement or budget.
CHAINING_PHASE_MAX_SECONDS = 10

# P4-96 (repli D4) — SHORT, fixed ceiling for the EXPLICIT diagnostic second solve run
# ONLY after a first INFEASIBLE (the instrumented model with assumption literals, built
# to name the conflicting rules). Kept well under the nominal 60/180/600 s budget: the
# diagnostic never produces a plan, it only reads the unsat core, so a tight bound is
# right — if it does not prove INFEASIBLE in time (UNKNOWN/timeout) the message says the
# search for the cause did not finish.
DIAGNOSTIC_SOLVE_MAX_SECONDS = 15

# Réservation souveraine (besoin fondateur 2026-10-30, amendement ADR-0001) — budget du 3ᵉ solve
# « best-effort » : quand un VERROU HARD rend une règle dure insatisfiable, ce solve lève cette
# règle (et elle seule), tient le verrou, et PRODUIT le planning. Décision fondateur Q2 : 60 s.
# S'il n'aboutit pas dans ce budget, le chemin ``failed`` reste inchangé (jamais un demi-planning).
BEST_EFFORT_SOLVE_MAX_SECONDS = 60

# Sonde de CAUSALITÉ (gate court) du best-effort : on rejoue le modèle AVEC les verrous LIBÉRÉS.
# S'il devient faisable, les verrous sont bien la cause DIRECTE de l'infaisabilité → on relâche.
# S'il reste infaisable, le conflit est règle-contre-règle / règle-contre-grille (pas un verrou) →
# on NE relâche RIEN : « la réservation est la SEULE exception » (garde-fou
# ``test_a_rule_conflict_not_caused_by_a_lock_stays_failed_even_with_reservations_elsewhere``).
BEST_EFFORT_PROBE_MAX_SECONDS = 15

# Plancher de gymnase levé par le best-effort : devant toute préférence de confort, derrière le remplissage.
RELAXED_FLOOR_PLACEMENT_WEIGHT = 500


def _adaptive_timeout(n_teams: int, n_venues: int, payload_cap: int) -> int:
    """Scale the solve budget to problem size, capped by the payload budget.

    complexity = n_teams * n_venues → small problems return fast instead of
    burning the full 650 s ceiling. Tiers: ≤50 → 60 s · ≤200 → 180 s · else
    600 s. ``payload_cap`` (``solver_timeout_seconds``) is the hard ceiling:
    the manager can never be made to wait longer than they asked for.
    """
    complexity = n_teams * n_venues
    if complexity <= 50:
        adaptive = 60
    elif complexity <= 200:
        adaptive = 180
    else:
        adaptive = 600
    return min(adaptive, payload_cap)


# The single default worker's objective bound stays hopelessly loose on dense,
# soft-preference-rich problems (e.g. 49 teams with 55 soft venue preferences):
# it FINDS the optimal placement in ~2 s but then fails to PROVE it, burning the
# whole adaptive budget (measured: 612 s, gap never closes). CP-SAT's 8-worker
# portfolio includes the bound-tightening worker that closes the proof in ~2 s
# with an identical objective. Small problems keep 1 worker so their solve stays
# bit-for-bit reproducible (the golden fixtures depend on it); only the top
# complexity tier — where the stall lives and speed matters — pays the
# multi-worker cost (the optimal *value* is stable run-to-run; the exact
# equally-optimal assignment may differ, which is why the large golden fixtures
# assert score + slot count, not exact placement).
LARGE_PROBLEM_WORKERS = 8


def _adaptive_workers(n_teams: int, n_venues: int) -> int:
    """Number of CP-SAT search workers, scaled to problem size (see above).

    Mirrors the ``_adaptive_timeout`` tiers: ≤200 complexity → 1 (deterministic,
    already fast), else → 8 (fast optimality proof on the stall-prone tier).
    """
    return 1 if n_teams * n_venues <= 200 else LARGE_PROBLEM_WORKERS


def _solve(
    data: dict[str, Any],
    input_data: ScheduleInputSchema,
    *,
    assumptions_enabled: bool = False,
    budget_override: int | None = None,
    relax_source_keys: frozenset[str] | None = None,
    placement_only: bool = False,
) -> tuple[int, cp_model.CpSolver, ScheduleCpModel, list[dict[str, Any]], dict[str, Any]]:
    """Run the solver pipeline: build model, add constraints, solve.

    Returns (status, solver, model, conflicts, solve_stats).  All HARD constraints
    are active — no fallback pass that silently drops rest-day or distribution
    constraints.  Uses the full ``solver_timeout_seconds``. ``solve_stats`` carries
    the P5-10 capacity metrics known here: the workers/budget actually posted, and
    the PHASE-1 (real solve) status + conflict count.

    P4-96 (repli D4) — two knobs, BOTH off on the nominal path so it stays
    byte-identical to ``main``:
      * ``assumptions_enabled`` arms the CP-SAT assumption literals (``_assume``) that
        name the conflicting rules on INFEASIBLE. FALSE for the nominal solve (no
        literals, no ``AddAssumption``, no ``OnlyEnforceIf`` — presolve unbridled);
        TRUE only for the explicit diagnostic second solve built after a first
        INFEASIBLE.
      * ``budget_override`` replaces the adaptive 60/180/600 s budget with a fixed
        ceiling — the SHORT budget of that diagnostic solve. ``None`` ⇒ the adaptive
        budget (nominal). Neither knob touches ``_adaptive_workers``/the tiers.

    Réservation souveraine (besoin fondateur 2026-10-30, amendement ADR-0001) — un TROISIÈME knob :
      * ``relax_source_keys`` nomme les règles dures SOURCE que le 3ᵉ solve « best-effort » relâche
        parce qu'un VERROU les rend insatisfiables. Posé sur ``model.relaxed_source_keys`` AVANT la
        pose : ``_assume`` leur crée bien leur littérale et leur ``OnlyEnforceIf`` mais SANS
        ``AddAssumption`` → libre, elle tombe à faux et la règle est désactivée (le verrou reste dur).
        ``None`` ⇒ aucune relaxation (nominal + diagnostique). Combiné à ``assumptions_enabled=True``.
    """
    model: ScheduleCpModel = build_model(data)
    # Armé AVANT la pose des contraintes (``_assume`` lit cet interrupteur à chaque site de pose).
    model.assumptions_enabled = assumptions_enabled
    # Réservation souveraine — les règles SOURCE que le best-effort relâche (littérale LIBRE, non
    # assumée). Posé AVANT la pose, comme l'interrupteur ci-dessus. Vide ⇒ aucune relaxation.
    model.relaxed_source_keys = relax_source_keys or frozenset()

    parsed = parse_v2_constraints(data.get("constraints", []))
    team_coach_map: dict[str, list[str]] = parsed.get("team_coach_map", {})
    # ENG-17 — le builder de résultat en a besoin pour nommer le coach des séances
    # GÉNÉRÉES : on la POSE sur le modèle (idiome `locked_slots`/`slot_durations`)
    # plutôt que de re-parser les contraintes une seconde fois.
    model.team_coach_map = team_coach_map
    # Chantier H — la carte des adjoints (role ASSISTANT) sur le modèle, pour que le relais
    # d'arrivée tardive de `_locked_person_day_occupations` sache qui peut ouvrir une séance
    # tolérante. Les adjoints NE sont PAS une ressource exclusive (hors `team_coach_map`).
    model.team_assistant_map = parsed["team_assistant_map"]
    team_player_map: dict[str, list[str]] = parsed.get("team_player_map", {})
    # ENG-17 idiome : le builder de résultat lit ces cartes ET le réglage implicite depuis
    # le MODÈLE pour diagnostiquer au MÊME grain que la pose (coachs/joueurs des contraintes,
    # jamais slot.coachId). Résoudre ici = source unique du réglage pose ⇄ diagnostic.
    model.team_player_map = team_player_map
    resolved_implicit_rules = resolve_implicit_rules(data.get("implicitRules"))
    model.implicit_rules = resolved_implicit_rules
    # P4-99 — les sources de contraintes (gymnase forcé, indispo coach) sur le MODÈLE, pour que
    # les sites de pose nomment la contrainte fermant un candidat sans re-parser (décision B).
    model.forced_venue_sources = parsed.get("forced_venue_sources", {})
    model.coach_unavailability_sources = parsed.get("coach_unavailability_sources", {})
    # Lot 3B PR B — l'algèbre d'indispo coach sur le MODÈLE, pour que le diagnostic de bloc rejoue
    # à l'échec la MÊME question « un coach de l'union est-il libre ici ? » que la pose (helper
    # UNIQUE `constraints.availability`), sans re-parser les contraintes.
    model.coach_unavailability = parsed["coach_unavailability"]
    model.parsed_rules = parsed
    model.team_names = {str(t.get("id")): str(t.get("name") or t.get("id")) for t in data.get("teams", [])}
    model.venue_names = {str(v.get("id")): str(v.get("name") or v.get("id")) for v in data.get("venues", [])}

    # (La famille FACILITY_CAPACITY rabotait ici la capacité d'un gymnase entier
    # à `maxTeams`. RETIRÉE le 2026-08-08 : aucun chemin UI ne la créait, zéro
    # ligne en base. La capacité se règle par CRÉNEAU — `trainingSlots.capacity`,
    # que le backend borne déjà à 1 pour un gymnase non divisible.)

    locked_slots_by_team: dict[str, int] = {}
    for locked_slot in model.locked_slots:
        locked_team_id: str | None = locked_slot.get("team_id")
        if locked_team_id:
            locked_slots_by_team[locked_team_id] = locked_slots_by_team.get(locked_team_id, 0) + 1

    # Identify teams whose sessionsPerWeek is fully covered by HARD locks.
    # These teams must NOT receive the -UNPLACED_PENALTY term in the objective
    # because their solver variables are forced to 0 by remaining_sessions,
    # not because they are genuinely unplaced.
    hard_satisfied_team_ids: set[str] = set()
    for team in data.get("teams", []):
        team_id = team.get("id")
        sessions_per_week = team.get("sessions_per_week") or team.get("sessionsPerWeek")
        if (
            team_id
            and sessions_per_week
            and is_team_satisfied_by_hard_locks(str(team_id), model.locked_slots, int(sessions_per_week))
        ):
            hard_satisfied_team_ids.add(str(team_id))

    # Le minimum de séances par équipe est SOFT-ONLY (porté par l'objectif, bonus
    # session_count + diagnostics WARNING), jamais un plancher dur : ce dict de ZÉROS
    # n'existe que pour la parité de SOURCE avec le verdict (`_apply_hard`), qui construit
    # exactement la même expression — le registre `test_hard_layer_parity_registry` compare
    # les deux textes. Le jour où MIN_SESSIONS deviendrait un plancher dur, changer cette
    # expression fera rougir le registre (et c'est voulu).
    min_by_team: dict[str, int] = {str(t.get("id")): 0 for t in data.get("teams", []) if t.get("id")}

    # Build assignments from model.x with start/end for consecutive-session constraints.
    # Each (team, venue, day, slot) appears exactly ONCE — no per-coach duplication.
    # Player info is passed separately via team_player_map. The team's MAIN coach
    # (first entry of team_coach_map after the role filter) is attached so the
    # chaining bonus can reward back-to-back sessions of the same coach.
    assignments: list[dict[str, Any]] = []
    for slot_key, var in model.x.items():
        team_id_str = str(slot_key[0])
        venue_id_str = str(slot_key[1])
        day_of_week = slot_key[2]
        slot_start = slot_key[3]
        slot_id = f"{day_of_week}:{slot_start}"

        vsk = (venue_id_str, day_of_week, slot_start)
        duration = model.slot_durations.get(vsk, DEFAULT_SESSION_MINUTES)
        start_minutes = _time_to_minutes(slot_start)
        end_minutes = start_minutes + duration

        team_coaches = team_coach_map.get(team_id_str) or []
        main_coach_id = team_coaches[0] if team_coaches else None

        assignments.append(
            {
                "var": var,
                "team_id": team_id_str,
                "venue_id": venue_id_str,
                "slot_id": slot_id,
                "start": start_minutes,
                "end": end_minutes,
                "coach_id": main_coach_id,
            }
        )

    hard_stats = add_level_1_hard_constraints(
        model,
        assignments,
        teams=data.get("teams", []),
        coaches=data.get("coaches", []),
        forbidden_assignments=parsed["forbidden_assignments"],
        coach_unavailability=parsed["coach_unavailability"],
        forced_venues=parsed["forced_venues"],
        priority_tiers=parsed.get("priority_tiers", {}),
        min_sessions_by_team=min_by_team or None,
        implicit_rules=resolved_implicit_rules,
        team_coach_map=team_coach_map,
        team_player_map=team_player_map,
        shared_blocks=data.get("sharedBlocks", []),
        team_links=data.get("teamLinks", []),
        venue_travel_times=data.get("venueTravelTimes", []),
    )

    _time_window_added, conflicts = add_time_window_constraints(model, model.x, parsed["time_windows"])
    _vm_added, vm_conflicts = add_venue_minimum_constraints(
        model,
        model.x,
        parsed.get("venue_minimums", []),
        max_sessions_per_day=_max_sessions_per_day_by_team(data.get("teams", [])),
    )
    # Parse-time "constraint not honored" warnings (target-less scope, coach
    # ruleType coerced…) ride the same diagnostics channel as hard conflicts.
    conflicts = [*conflicts, *vm_conflicts, *parsed.get("parse_warnings", [])]

    # P2-9 — dire ce qu'un verrou HARD a écrasé. Le créneau verrouillé n'a PAS de
    # variable (model.py), donc aucune des contraintes ci-dessus ne pouvait le
    # toucher : sans ce diagnostic, le solveur renvoyait `completed` sans un mot
    # sur une réservation posée le jour de congé du coach.
    conflicts = [
        *conflicts,
        *diagnose_locked_slot_violations(
            model.locked_slots,
            parsed,
            team_names={str(t.get("id")): str(t.get("name") or t.get("id")) for t in data.get("teams", [])},
            coach_names={str(c.get("id")): _coach_label(c) for c in data.get("coaches", [])},
            venue_names={str(v.get("id")): str(v.get("name") or v.get("id")) for v in data.get("venues", [])},
            shared_blocks=data.get("sharedBlocks", []),
        ),
    ]

    assignments_by_team: dict[str, list[Any]] = {}
    for slot_key, var in model.x.items():
        team_id = slot_key[0]
        assignments_by_team.setdefault(team_id, []).append(var)

    # « Combien de séances reste-t-il à placer pour cette équipe ? » — SOURCE UNIQUE :
    # max(0, spw − verrous HARD). Elle BORNE le nombre de séances placées (ci-dessous) ET
    # calibre le malus missing_session (add_missing_session_penalty, V10) ; les deux doivent
    # parler du même reste, sinon le solveur optimise une définition et est borné par une autre.
    remaining_by_team: dict[str, int] = {}
    for team in data.get("teams", []):
        team_id = team.get("id")
        max_sessions = team.get("sessions_per_week") or team.get("sessionsPerWeek")
        if team_id and max_sessions:
            remaining_by_team[str(team_id)] = max(0, int(max_sessions) - locked_slots_by_team.get(team_id, 0))
    # Réservation souveraine — une règle de demande levée : la séance qu'elle exigeait reste non placée,
    # elle ne part jamais ailleurs. Vide hors best-effort (chemin byte-identique).
    for demand in model.relaxed_demands:
        demand_team = str(demand["teamId"])
        if demand_team in remaining_by_team:
            remaining_by_team[demand_team] = max(0, remaining_by_team[demand_team] - int(demand["sessions"]))

    for team_id, team_vars in assignments_by_team.items():
        remaining = remaining_by_team.get(str(team_id))
        if remaining is not None and team_vars:
            cast(Any, model).Add(sum(team_vars) <= remaining)

    # Add objective function.
    # PR B — SET of preferred venues per team + soft "avoid this venue" MALUS (ENG-11) : le sens
    # vit désormais dans une MAISON UNIQUE (D-6, P2-32) partagée avec l'évaluation des compromis.
    soft_terms = add_venue_preference_bonus(model.x, parsed)

    soft_terms.extend(add_preferred_day_bonus(model, model.x, parsed["time_windows"], LEVEL_2_OBJECTIVE_WEIGHTS))
    soft_terms.extend(add_preferred_time_bonus(model, model.x, parsed["time_windows"], LEVEL_2_OBJECTIVE_WEIGHTS))
    soft_terms.extend(add_match_day_rest_bonus(model, model.x, data.get("teams", []), LEVEL_2_OBJECTIVE_WEIGHTS))
    soft_terms.extend(add_spacing_penalty(model, model.x, data.get("teams", []), LEVEL_2_OBJECTIVE_WEIGHTS))
    # PR 1a — plafond de séances par jour : « même jour » (−10 par rang) et « moins de 2 h d'écart »
    # (−50), équipes à plafond ≥ 2 seulement (plafond 1 : aucun terme, chemin byte-identique). Une
    # paire aux deux horaires de saison d'une équipe qui garde ses créneaux (références ``keep``)
    # ne coûte ni l'un ni l'autre : la génération d'une période la garde.
    season_keys = season_reference_keys(data.get("socleReferenceAssignments"))
    soft_terms.extend(
        add_same_day_penalty(
            model,
            model.x,
            data.get("teams", []),
            LEVEL_2_OBJECTIVE_WEIGHTS,
            locked_team_days=_locked_team_days(model),
            season_reference_keys=season_keys,
        )
    )
    soft_terms.extend(
        add_same_day_gap_penalty(
            model,
            assignments,
            data.get("teams", []),
            LEVEL_2_OBJECTIVE_WEIGHTS,
            season_reference_keys=season_keys,
        )
    )
    # P4-51 — le plafond de jours d'un coach (préféré, jamais dur) : voir add_coach_day_cap_penalty.
    soft_terms.extend(
        add_coach_day_cap_penalty(model, model.x, data.get("coaches", []), team_coach_map, LEVEL_2_OBJECTIVE_WEIGHTS)
    )
    # Littéraux de violation des règles implicites passées PREFERRED (poids −6). Vide quand
    # tout est HARD (défaut) : objectif byte-identique à l'ancien contrat dans ce cas.
    soft_terms.extend(hard_stats.implicit_soft_terms)
    # V10 — LE REMPLISSAGE PRIME SUR LE CONFORT : un malus −1000 par séance sous le quota
    # (remaining_by_team = même reste que la borne ci-dessus). Les équipes satisfaites par
    # verrous HARD n'en reçoivent pas (comme pour UNPLACED_PENALTY).
    soft_terms.extend(
        add_missing_session_penalty(
            model,
            assignments_by_team,
            remaining_by_team,
            LEVEL_2_OBJECTIVE_WEIGHTS,
            hard_satisfied_team_ids=hard_satisfied_team_ids,
        )
    )

    # Lot PASSERELLES PR-2 — malus des passerelles PREFERRED (poids dérivé du tier), termes déjà
    # pondérés repliés dans le PLACEMENT (phase 1). Vide/tout MANDATORY ⇒ [] (chemin byte-identique).
    team_link_penalty_terms = add_team_link_penalty(
        model,
        assignments,
        team_links=data.get("teamLinks", []),
        shared_blocks=data.get("sharedBlocks", []),
        teams=data.get("teams", []),
    )

    # P2-53 RMM-8 PR-2 — battement de trajet PREFERRED : malus SOFT (−6) par enchaînement au
    # battement trop court, plié dans le PLACEMENT (phase 1, patron passerelle PREFERRED). Ne
    # produit des termes QUE si la règle est active ET PREFERRED (le MANDATORY est dur ci-dessus).
    # Matrice absente / règle inactive / MANDATORY ⇒ [] (chemin byte-identique).
    travel_battement_terms: list[Any] = []
    if resolved_implicit_rules.travel_time_active and resolved_implicit_rules.travel_time_intensity != "MANDATORY":
        travel_battement_terms = add_travel_time_penalty(
            model,
            assignments,
            coaches=data.get("coaches", []),
            team_links=data.get("teamLinks", []),
            team_coach_map=team_coach_map,
            venue_travel_times=data.get("venueTravelTimes", []),
            default_minutes=resolved_implicit_rules.travel_time_default_minutes,
            tolerance_minutes=resolved_implicit_rules.travel_time_tolerance_minutes,
        )

    # PR-3 (comblement) — BONUS de référence socle (poids par tier), plié dans le PLACEMENT
    # (phase 1, patron du malus passerelle) : une séance comblée qui retrouve le jour+heure de la
    # version pointée du socle (gymnase libre) porte +poids. N'oriente que des séances réellement
    # à placer (un HARD n'a pas de variable). ``socleReferenceAssignments`` absent/vide ⇒ []
    # (chemin byte-identique) — le backend ne l'émet QU'en comblement.
    socle_reference_terms = add_socle_reference_bonus(
        model.x,
        data.get("socleReferenceAssignments", []),
        teams=data.get("teams", []),
    )

    # P3-21 + P2-61 — termes de STABILITÉ dérivés de ``previousAssignments`` (clé (team, venue,
    # day, start), builder unique). Une clé absente de model.x (créneau HARD, ou qu'aucune
    # training-slot ne porte) est ignorée : jamais de double paiement d'un pin. Vide/absent ⇒ []
    # ⇒ proximité vide ET phase 2 inchangée (chemin byte-identique). Construits AVANT l'objectif de
    # placement car P2-61 en dérive les termes de PROXIMITÉ (phase 1) ; la stabilité elle-même reste
    # réservée à la SOUS-BANDE de phase 2 (placement déjà verrouillé, voir plus bas).
    stability_terms = build_stability_terms(model.x, data.get("previousAssignments", []))

    # P2-61 — PROXIMITÉ AU PRÉCÉDENT dans le PLACEMENT (phase 1) : +PLACEMENT_PROXIMITY_WEIGHT (9)
    # par séance retrouvée à sa clé précédente, repliée dans ``extra_placement_terms`` (patron du
    # malus passerelle). Elle fait tenir une séance à sa place même quand la version source score
    # SOUS l'optimum ; une règle saisie ≥ 10 prime (preuve d'empilement sur
    # PLACEMENT_PROXIMITY_WEIGHT). Invariant : ``proximity_terms != [] ⇔ stability_terms != []``.
    proximity_terms = [(var, PLACEMENT_PROXIMITY_WEIGHT) for var, _ in stability_terms]

    # Phase 1 installs the PLACEMENT objective only; the chaining terms are built
    # into the model but kept out of the objective (apply_chaining=False) so their
    # tiny coefficients never wreck the placement optimality proof.
    objective_stats = add_level_2_objective(
        model,
        assignments,
        teams=data.get("teams", []),
        soft_terms=soft_terms,
        hard_satisfied_team_ids=hard_satisfied_team_ids,
        apply_chaining=False,
        extra_placement_terms=[
            *team_link_penalty_terms,
            *travel_battement_terms,
            *socle_reference_terms,
            *proximity_terms,
            # Plancher levé : l'équipe s'approche de son minimum tant qu'une case le permet.
            *((var, RELAXED_FLOOR_PLACEMENT_WEIGHT) for var in model.relaxed_floor_vars),
            *model.lock_hold_penalties,
        ],
        # A person chains a back-to-back pair as coach OR as player of the team;
        # the map is built once from the constraint links (l.446) and the chaining
        # terms are built once here, so phase 2 (which reuses chaining_terms) is
        # covered too.
        team_player_map=team_player_map,
    )

    # P2-53 RMM-8 PR-2 — DÉPARTAGE « moindre trajet » : malus FAIBLE (−1×palier) par enchaînement
    # cross-gymnase réalisé, quel que soit le cran. Il vit dans la SOUS-BANDE de PHASE 2 (comme la
    # stabilité, SOUS le chaînage ×4096) : le placement est verrouillé à son optimum de phase 1, le
    # départage n'ordonne donc QUE des ex æquo exacts (arbitrage fondateur « en cas d'égalité,
    # jamais dominant »). Matrice absente / règle inactive ⇒ [] ⇒ phase 2 byte-identique.
    travel_departage_terms: list[Any] = []
    if resolved_implicit_rules.travel_time_active:
        travel_departage_terms = add_travel_departage_penalty(
            model,
            assignments,
            coaches=data.get("coaches", []),
            team_links=data.get("teamLinks", []),
            team_coach_map=team_coach_map,
            venue_travel_times=data.get("venueTravelTimes", []),
            default_minutes=resolved_implicit_rules.travel_time_default_minutes,
        )

    # Adaptive timeout capped by the payload budget — or the fixed diagnostic ceiling
    # (``budget_override``) for the P4-96 second solve, which must stay short.
    n_teams = len(data.get("teams") or [])
    n_venues = len(data.get("venues") or [])
    timeout_seconds = (
        budget_override
        if budget_override is not None
        else _adaptive_timeout(n_teams, n_venues, input_data.solver_timeout_seconds)
    )
    workers = _adaptive_workers(n_teams, n_venues)

    # --- Phase 1: solve for the optimal placement (fast, chaining excluded). ---
    solver = cp_model.CpSolver()
    solver.parameters.max_time_in_seconds = timeout_seconds
    solver.parameters.random_seed = input_data.solver_seed
    solver.parameters.num_search_workers = workers
    status = solver.Solve(model)

    # P5-10 — snapshot the PHASE-1 diagnostics NOW, before phase 2 chaining may
    # reassign solver/status: nb_conflicts and the status detail must describe the
    # real placement solve, not the tiny back-to-back polish (which caps at 10 s).
    solve_stats: dict[str, Any] = {
        "workers": workers,
        "budget_seconds": timeout_seconds,
        "solver_status_detail": _STATUS_NAMES.get(status, "UNKNOWN"),
        "nb_conflicts": int(solver.NumConflicts()),
    }

    # --- Phase 2: lock the placement quality, then optimise the chaining bonus
    # under a hard time cap. Proving chaining-optimality can be slow, so we bound
    # it and keep the best-effort result — placement stays optimal either way.
    # P3-21 — phase 2 is now ALSO entered when only stability terms exist (chaining
    # empty): `chaining_terms OR stability_terms`. Without previousAssignments this
    # reduces to the historical `chaining_terms` condition (byte-identical). ---
    # P2-53 RMM-8 PR-2 — la phase 2 s'ouvre AUSSI quand seul le départage de trajet existe (comme
    # pour la stabilité). Sans trajet ni stabilité, la condition se réduit à l'historique
    # `chaining_terms` (byte-identique).
    low_band_terms = [*stability_terms, *travel_departage_terms]
    # `placement_only` : la sonde de causalité ne demande que « faisable ? », un seul solve suffit.
    if (
        not placement_only
        and status in (cp_model.OPTIMAL, cp_model.FEASIBLE)
        and (objective_stats.chaining_terms or low_band_terms)
    ):
        placement_optimum = int(solver.ObjectiveValue())
        cast(Any, model).Add(objective_stats.placement_expression >= placement_optimum)
        # Warm-start phase 2 with the placement-optimal solution so it always has
        # at least that (chaining ≥ 0) to return, even if the cap fires early.
        for phase1_var in model.x.values():
            cast(Any, model).AddHint(phase1_var, solver.Value(phase1_var))
        chaining_expr = sum(weight * var for var, weight in objective_stats.chaining_terms)
        if low_band_terms:
            # Séparation LEXICOGRAPHIQUE : placement (verrouillé ci-dessus) > chaînage (×K) >
            # SOUS-BANDE (stabilité de convergence + départage de trajet). K =
            # CHAINING_STABILITY_MULTIPLIER > masse max de la sous-bande (voir la preuve dans
            # objective.py ; le départage y ajoute un terme de grain 1 borné, sous la même barre) :
            # la sous-bande ne départage QUE les ex æquo exacts de placement ET de chaînage.
            low_band_expr = sum(weight * var for var, weight in low_band_terms)
            cast(Any, model).Maximize(
                objective_stats.placement_expression + CHAINING_STABILITY_MULTIPLIER * chaining_expr + low_band_expr
            )
        else:
            # previousAssignments + trajet vides/absents ⇒ objectif phase 2 STRICTEMENT historique.
            cast(Any, model).Maximize(objective_stats.placement_expression + chaining_expr)
        phase2_solver = cp_model.CpSolver()
        phase2_solver.parameters.max_time_in_seconds = min(timeout_seconds, CHAINING_PHASE_MAX_SECONDS)
        phase2_solver.parameters.random_seed = input_data.solver_seed
        phase2_solver.parameters.num_search_workers = workers
        phase2_status = phase2_solver.Solve(model)
        if phase2_status in (cp_model.OPTIMAL, cp_model.FEASIBLE):
            solver, status = phase2_solver, phase2_status
        if low_band_terms:
            # Score RAPPORTÉ aux poids d'ORIGINE, TERMES DE CONVERGENCE EXCLUS. Deux retraits :
            #  * la PROXIMITÉ P2-61 est repliée dans `placement_optimum` (phase 1) → on la SOUSTRAIT
            #    ici (Σ poids 9 × valeur finale) pour que le placement rapporté reste aux poids
            #    d'origine, bonus de proximité exclu ;
            #  * la SOUS-BANDE de phase 2 (stabilité de convergence + départage de trajet) n'est pas
            #    ajoutée. Le chaînage se lit aux poids naturels sur le solveur FINAL. C'est
            # exactement ce qu'aurait rapporté un solve SANS proximité NI sous-bande. Cas trajet seul
            # (previousAssignments absent) : `proximity_terms == []`, la soustraction vaut 0. Sans
            # sous-bande on ne touche à rien : `result_builder` lit `ObjectiveValue()` tel quel.
            model.reported_score_override = (
                placement_optimum
                - sum(int(w) * int(solver.Value(var)) for var, w in proximity_terms)
                + sum(int(weight) * int(solver.Value(var)) for var, weight in objective_stats.chaining_terms)
            )

    if status in (cp_model.OPTIMAL, cp_model.FEASIBLE):
        _settle_holds(model, solver, objective_stats.placement_expression, input_data.solver_seed)

    return status, solver, model, conflicts, solve_stats


def _settle_holds(model: ScheduleCpModel, solver: cp_model.CpSolver, placement: Any, seed: int) -> None:
    """Le coach stocké est STABLE : le premier coach de l'équipe, sauf si une règle dure en impose un
    autre. Le placement est figé ; une courte résolution sur une COPIE du modèle choisit les tenues, sans
    toucher à l'objectif ni au score. Rien à choisir (aucun co-coach) : aucun solve, chemin byte-identique.
    Sans réponse dans le budget, les tenues du solve principal restent."""
    groups = [*model.hold_vars.values(), *(hold["vars"] for hold in model.lock_holds.values())]
    ranked = {
        literal.Index(): (literal, len(holders) - rank)
        for holders in groups
        if len(holders) > 1
        for rank, literal in enumerate(holders.values())
    }
    if ranked:
        clone = cast(Any, model).clone()
        for var in model.x.values():
            clone.Add(var == solver.Value(var))
        for hold in model.lock_holds.values():
            clone.Add(hold["unheld"] == solver.Value(hold["unheld"]))
        if not isinstance(placement, int):
            clone.Add(placement >= solver.Value(placement))
        clone.Maximize(sum(weight * literal for literal, weight in ranked.values()))
        settler = cp_model.CpSolver()
        settler.parameters.max_time_in_seconds = HOLD_SETTLE_MAX_SECONDS
        settler.parameters.random_seed = seed
        settler.parameters.num_search_workers = 1
        if settler.Solve(clone) in (cp_model.OPTIMAL, cp_model.FEASIBLE):
            model.settled_holds = {index: int(settler.Value(literal)) for index, (literal, _w) in ranked.items()}


# Les règles de DEMANDE (« il faut une séance ICI ») que le best-effort peut lever. Les règles de
# FERMETURE (indisponibilité, fenêtre, jour interdit…) ne sont JAMAIS levées : une séance ne se place
# jamais hors de sa règle, elle reste non placée. Le jour imposé et le plancher retirent la séance
# correspondante du quota de l'équipe à la pose (`relaxed_demands`).
_RELAXABLE_KEY_PREFIXES = ("shared_block:", "forced_day:", "session_floor:")


async def _best_effort_solve(
    data: dict[str, Any],
    input_data: ScheduleInputSchema,
    diagnostic_model: ScheduleCpModel,
    diagnostic_solver: cp_model.CpSolver,
) -> tuple[int, cp_model.CpSolver, ScheduleCpModel, list[dict[str, Any]], dict[str, Any], frozenset[str]] | None:
    """Réservation souveraine : lève les règles de demande du noyau d'infaisabilité et PRODUIT le
    planning, ou rend ``None`` (le chemin ``failed`` reste inchangé, jamais un demi-planning).

    La SONDE DE CAUSALITÉ (verrous libérés → faisable ?) passe d'abord : sinon le conflit est
    règle-contre-règle ou règle-contre-grille, on ne touche à rien. Le noyau rendu par CP-SAT n'est
    qu'UN sous-ensemble suffisant : si le solve reste infaisable, son propre noyau désigne les règles
    suivantes. S'il ne désigne plus aucune règle de demande, l'impossibilité ne tient pas à une
    réservation et le résultat reste ``failed``. Budget total : ``BEST_EFFORT_SOLVE_MAX_SECONDS``."""
    started = time.perf_counter()
    relax_keys: frozenset[str] = frozenset()
    core_model, core_solver = diagnostic_model, diagnostic_solver
    while True:
        new_keys = _lock_caused_relax_keys(core_model, core_solver, data) - relax_keys
        if not new_keys:
            return None
        if not relax_keys and not await _locks_are_the_cause(data, input_data):
            return None
        # Une seule règle à la fois : deux planchers qui se disputent la dernière case forment un noyau,
        # n'en lever qu'un laisse la case à l'autre équipe. Les lever ensemble gâcherait une case permise.
        relax_keys |= {min(new_keys)}
        remaining = BEST_EFFORT_SOLVE_MAX_SECONDS - (time.perf_counter() - started)
        if remaining <= 0:
            return None
        status, solver, model, conflicts, stats = await asyncio.to_thread(
            _solve,
            data,
            input_data,
            assumptions_enabled=True,
            relax_source_keys=relax_keys,
            budget_override=math.ceil(remaining),
        )
        if status in (cp_model.OPTIMAL, cp_model.FEASIBLE):
            return status, solver, model, conflicts, stats, relax_keys
        if status != cp_model.INFEASIBLE:
            return None
        core_model, core_solver = model, solver


def _as_not_honored_info(conflict: dict[str, Any]) -> dict[str, Any]:
    """Le signal historique d'une réservation qui contredit une règle, quand aucun planning ne sort."""
    if conflict.get("type") != "rule_sacrificed":
        return conflict
    # Ce type n'affiche pas ses causes : la règle revient dans le message.
    causes = conflict.get("causes") or [{}]
    label = causes[0].get("label")
    message = f"{conflict['message']} (contrainte « {label} »)" if label else conflict["message"]
    return {**conflict, "type": "constraint_not_honored", "severity": "INFO", "message": message}


def _lock_caused_relax_keys(
    diagnostic_model: ScheduleCpModel,
    diagnostic_solver: cp_model.CpSolver,
    data: dict[str, Any],
) -> frozenset[str]:
    """Les règles de DEMANDE du NOYAU d'infaisabilité que le best-effort lèvera (réservation
    souveraine) : blocs de mutualisation, jours imposés, planchers de gymnase. Jamais une règle de
    fermeture, jamais une règle hors du noyau.

    Le solve diagnostique a instrumenté chaque règle source d'une littérale d'hypothèse (registre
    ``assumption_literals`` : clé SOURCE → littérale). ``SufficientAssumptionsForInfeasibility()``
    rend les INDEX des littérales d'un sous-ensemble SUFFISANT : les retirer rend le modèle faisable.
    On inverse index → clé, on garde ces familles, et on EXCLUT tout bloc SUR-ÉPINGLÉ par ses
    PROPRES verrous (``exclusives > commonSessions``) : celui-là n'est pas PRIVÉ d'une case par une
    réservation, ses verrous se contredisent — il reste un échec NOMMÉ (``shared_block_not_honored``),
    jamais un sacrifice. Vide ⇒ pas de best-effort (le planning reste ``failed`` et expliqué)."""
    try:
        core_indices = diagnostic_solver.SufficientAssumptionsForInfeasibility()
    except AttributeError, TypeError:  # pragma: no cover - solveur sans hypothèses
        return frozenset()
    index_to_key = {int(lit.Index()): key for key, lit in diagnostic_model.assumption_literals.items()}
    core_keys = {index_to_key[idx] for idx in core_indices if idx in index_to_key}
    overpinned = _overpinned_block_ids(data)
    return frozenset(
        key
        for key in core_keys
        if key.startswith(_RELAXABLE_KEY_PREFIXES)
        and not (key.startswith("shared_block:") and key.split(":", 1)[1] in overpinned)
    )


def _overpinned_block_ids(data: dict[str, Any]) -> set[str]:
    """Les ids des blocs SUR-ÉPINGLÉS par leurs PROPRES verrous : plus de cases où TOUS leurs membres
    sont épinglés ENSEMBLE, et de façon EXCLUSIVE (aucun autre bloc toute-épinglé là), que de séances
    communes demandées (``exclusives > commonSessions``). Miroir du motif ``shared-block-overpinned``
    de ``_diagnose_shared_blocks`` : un tel bloc n'est pas PRIVÉ d'une case par une réservation tierce,
    ses verrous se contredisent — on ne le sacrifie JAMAIS (il reste un échec de configuration nommé)."""
    blocks = data.get("sharedBlocks") or data.get("shared_blocks") or []
    valid: list[tuple[str, set[str], int]] = []
    for index, block in enumerate(blocks):
        members = {str(t) for t in (block.get("teamIds") or block.get("team_ids") or [])}
        if len(members) < 2:
            continue
        block_id = str(block.get("id") if block.get("id") is not None else index)
        common_sessions = int(block.get("commonSessions") or block.get("common_sessions") or 0)
        valid.append((block_id, members, common_sessions))

    pinned_teams_by_case: dict[tuple[str, str, str], set[str]] = {}
    for pin in data.get("slotTemplates") or data.get("slot_templates") or []:
        if str(pin.get("lockLevel") or pin.get("lock_level") or "").upper() != "HARD":
            continue
        team = str(pin.get("teamId") or pin.get("team_id") or "")
        if not team:
            continue
        case = (
            str(pin.get("venueId") or pin.get("venue_id") or ""),
            str(pin.get("dayOfWeek") or pin.get("day_of_week") or ""),
            str(pin.get("startTime") or pin.get("start_time") or "")[:5],
        )
        pinned_teams_by_case.setdefault(case, set()).add(team)

    # Une case est EXCLUSIVE à un bloc si elle ne liste QUE lui (blocs imbriqués partageant une case
    # ⇒ exclusive à aucun, jamais sur-épinglés).
    fully_pinned_here: dict[tuple[str, str, str], list[int]] = {}
    for case, teams in pinned_teams_by_case.items():
        positions = [pos for pos, (_bid, members, _cs) in enumerate(valid) if members <= teams]
        if positions:
            fully_pinned_here[case] = positions

    overpinned: set[str] = set()
    for pos, (block_id, _members, common_sessions) in enumerate(valid):
        exclusives = sum(1 for these in fully_pinned_here.values() if these == [pos])
        if exclusives > common_sessions:
            overpinned.add(block_id)
    return overpinned


async def _locks_are_the_cause(data: dict[str, Any], input_data: ScheduleInputSchema) -> bool:
    """Sonde de CAUSALITÉ du best-effort : les VERROUS sont-ils la cause DIRECTE de l'infaisabilité ?

    On rejoue le MÊME problème mais avec les verrous HARD LIBÉRÉS (grille rendue à sa capacité
    pleine). S'il devient faisable, l'infaisabilité tenait aux verrous → on peut relâcher la règle
    qu'ils bloquent (réservation souveraine). S'il reste infaisable (ou ne tranche pas dans le
    budget court), le conflit est règle-contre-règle / règle-contre-grille — « la réservation est la
    SEULE exception » — et on NE relâche RIEN : le planning reste ``failed`` et expliqué.

    Deux sondes au plus : la première garde les verrous d'un groupe réservé entier (leur case redevenue
    libre serait sans coach). Seulement si elle a gardé au moins un verrou ET prouvé l'infaisabilité, la
    seconde libère TOUS les verrous, car ce groupe peut être lui-même la cause (un jour imposé dont il
    occupe la case). Elle ne lui redemande pas ce que ses réservations servent déjà : sans ces cases,
    il ne faut pas qu'il réclame une case sans coach pour une séance qui existe. « Ne tranche pas »
    n'en lance aucune autre. Chacune a le budget court."""

    async def probe(payload: dict[str, Any]) -> Any:
        status, *_ = await asyncio.to_thread(
            _solve,
            payload,
            input_data,
            budget_override=BEST_EFFORT_PROBE_MAX_SECONDS,
            placement_only=True,
        )
        return status

    kept = _reserved_group_locks(data)
    status = await probe(_without_hard_locks(data, keep=kept))
    if kept and status == cp_model.INFEASIBLE:
        status = await probe(_without_served_groups(_without_hard_locks(data), data))
    return status in (cp_model.OPTIMAL, cp_model.FEASIBLE)


def _lock_identity(template: Mapping[str, Any]) -> tuple[str, str, int, str]:
    """Un verrou : ``(équipe, gymnase, jour, HH:MM)``."""
    return (
        str(template.get("teamId") or template.get("team_id") or ""),
        str(template.get("venueId") or template.get("venue_id") or ""),
        int(template.get("dayOfWeek") or template.get("day_of_week") or 0),
        str(template.get("startTime") or template.get("start_time") or "")[:5],
    )


def _reserved_group_locks(data: dict[str, Any]) -> frozenset[tuple[str, str, int, str]]:
    """Les verrous des cases où un groupe entier est réservé : ils sont la séance du groupe, pas la cause
    de son infaisabilité, le plus souvent. La première sonde les garde, sinon la case redevient une pose libre,
    sans coach ; la seconde les libère, pour le cas où ce groupe prend la case d'un jour imposé."""
    teams_by_case: dict[tuple[str, int, str], set[str]] = {}
    for pin in data.get("slotTemplates") or data.get("slot_templates") or []:
        if str(pin.get("lockLevel") or pin.get("lock_level") or "").upper() == "HARD":
            team, venue, day, start = _lock_identity(pin)
            teams_by_case.setdefault((venue, day, start), set()).add(team)
    kept: set[tuple[str, str, int, str]] = set()
    for block in data.get("sharedBlocks") or data.get("shared_blocks") or []:
        members = {str(t) for t in (block.get("teamIds") or block.get("team_ids") or [])}
        if len(members) >= 2:
            for (venue, day, start), teams in teams_by_case.items():
                if members <= teams:
                    kept.update((team, venue, day, start) for team in members)
    return frozenset(kept)


def _without_served_groups(probe: dict[str, Any], data: dict[str, Any]) -> dict[str, Any]:
    """La sonde sans les groupes que leurs réservations servent entièrement (autant de cases réservées
    réunissant tout le groupe que de séances communes) : le groupe sort, et ses membres ne réclament plus
    que les séances que ces cases ne couvrent pas. Un groupe servi en partie reste tel quel : ce qui lui
    manque peut être impossible, et cela reste un échec."""
    cases_by_team: dict[str, set[tuple[str, int, str]]] = {}
    for pin in data.get("slotTemplates") or data.get("slot_templates") or []:
        if str(pin.get("lockLevel") or pin.get("lock_level") or "").upper() == "HARD":
            team, venue, day, start = _lock_identity(pin)
            cases_by_team.setdefault(team, set()).add((venue, day, start))

    blocks = data.get("sharedBlocks") or data.get("shared_blocks") or []
    members_of = [[str(t) for t in (b.get("teamIds") or b.get("team_ids") or [])] for b in blocks]
    together = [set.intersection(*(cases_by_team.get(m, set()) for m in ms)) if ms else set() for ms in members_of]
    kept_blocks: list[Any] = []
    served: dict[str, int] = {}
    for index, block in enumerate(blocks):
        members = members_of[index]
        common = int(block.get("commonSessions") or block.get("common_sessions") or 0)
        # Une case qu'un autre groupe réservé y réunit aussi ne sert aucun des deux (miroir de ``_overpinned_block_ids``).
        others = [cases for other, cases in enumerate(together) if other != index]
        exclusive = {case for case in together[index] if not any(case in cases for cases in others)}
        if len(members) >= 2 and common > 0 and len(exclusive) >= common:
            for member in members:
                served[member] = max(served.get(member, 0), len(cases_by_team.get(member, set())))
        else:
            kept_blocks.append(block)
    if not served:
        return probe

    teams: list[Any] = []
    for team in probe.get("teams") or []:
        team_id = str(team.get("id"))
        sessions = int(team.get("sessionsPerWeek") or team.get("sessions_per_week") or 0) - served.get(team_id, 0)
        if team_id not in served:
            teams.append(team)
        elif sessions > 0:
            teams.append({**team, "sessionsPerWeek": sessions})
    key = "sharedBlocks" if "sharedBlocks" in probe else "shared_blocks"
    return {**probe, "teams": teams, key: kept_blocks}


def _without_hard_locks(
    data: dict[str, Any], *, keep: frozenset[tuple[str, str, int, str]] = frozenset()
) -> dict[str, Any]:
    """Copie de ``data`` SANS ses verrous HARD (``lockLevel`` == HARD retiré de chaque collection de
    gabarits que ``build_model`` lit), hors ``keep``. Les gabarits non-HARD et le reste du payload sont
    intacts. Sert la sonde de causalité (grille rendue à sa capacité pleine). Le plancher garde son crédit :
    une équipe servie par ses propres verrous ne réclame pas ces séances une seconde fois (P4-97) ; un
    verrou gardé reste crédité par le modèle lui-même."""
    template_keys = (
        "slotTemplates",
        "scheduleSlotTemplates",
        "slot_templates",
        "schedule_slot_templates",
        "lockedSlots",
        "locked_slots",
        "slots",
    )
    probe = dict(data)
    locked_days: dict[tuple[str, str], set[int]] = {}
    for key in template_keys:
        for template in probe.get(key) or []:
            if (
                isinstance(template, Mapping)
                and str(template.get("lockLevel") or template.get("lock_level") or "").upper() == "HARD"
                and _lock_identity(template) not in keep
            ):
                where = (
                    str(template.get("teamId") or template.get("team_id") or ""),
                    str(template.get("venueId") or template.get("venue_id") or ""),
                )
                locked_days.setdefault(where, set()).add(
                    int(template.get("dayOfWeek") or template.get("day_of_week") or 0)
                )
    probe["constraints"] = [
        credited
        for c in probe.get("constraints") or []
        if (credited := _floor_with_lock_credit(c, locked_days)) is not None
    ]
    for key in template_keys:
        templates = probe.get(key)
        if isinstance(templates, list):
            probe[key] = [
                t
                for t in templates
                if not (
                    isinstance(t, Mapping)
                    and str(t.get("lockLevel") or t.get("lock_level") or "").upper() == "HARD"
                    and _lock_identity(t) not in keep
                )
            ]
    return probe


def _floor_with_lock_credit(constraint: Any, locked_days: dict[tuple[str, str], set[int]]) -> Any:
    """La contrainte telle que la sonde la voit : un plancher, moins les jours déjà verrouillés par son
    équipe à ce gymnase (``None`` si tous sont servis). Toute autre contrainte passe telle quelle."""
    config = constraint.get("config") if isinstance(constraint, Mapping) else None
    if not isinstance(config, Mapping) or not config.get("minAtVenueId"):
        return constraint
    team_id = str(constraint.get("scopeTargetId") or constraint.get("scope_target_id") or "")
    credit = len(locked_days.get((team_id, str(config["minAtVenueId"])), ()))
    remaining = int(config.get("minAtVenueCount") or 1) - credit
    if credit == 0:
        return constraint
    return None if remaining <= 0 else {**constraint, "config": {**config, "minAtVenueCount": remaining}}


@app.get("/health")
async def health() -> dict[str, str]:
    return {"status": "ok"}


@app.post("/generate", response_model=ScheduleOutputSchema)
async def generate_schedule(input_data: ScheduleInputSchema) -> ScheduleOutputSchema:
    # P5-10 — stamp reception NOW so engine_wait_ms captures the club-lock +
    # semaphore wait that follows (queued-behind-a-600 s-solve is the case we want).
    received_at = time.perf_counter()
    # ENG-14: reject a payload whose contract MAJOR the engine does not speak,
    # instead of silently solving against a schema it may misread. The contract
    # is manually synced (no codegen), so a major bump on one side must fail
    # loud rather than produce a subtly wrong plan.
    contract_version = read_contract_version()
    if input_data.version.split(".")[0] != contract_version.split(".")[0]:
        raise HTTPException(
            status_code=status.HTTP_422_UNPROCESSABLE_CONTENT,
            detail=f"Unsupported contract version {input_data.version!r}; engine speaks {contract_version}.",
        )

    lock = await get_club_lock(input_data.club_id)
    async with lock:
        return await build_schedule(input_data, received_at)


@app.post("/place-matches", response_model=MatchPlacementOutputSchema)
async def place_matches(input_data: MatchPlacementInputSchema) -> MatchPlacementOutputSchema:
    """P1-4 PR D (ADR-0003) — the dated match-placement solve, SEPARATE from the
    weekly /generate problem. Same MAJOR-only contract check; the club lock is
    prefixed so a long weekly solve never blocks a 3-second placement — et depuis
    AUD-ENG-30 le SÉMAPHORE l'est aussi, sans quoi le verrou préfixé ne servait à rien."""
    contract_version = read_contract_version()
    if input_data.version.split(".")[0] != contract_version.split(".")[0]:
        raise HTTPException(
            status_code=status.HTTP_422_UNPROCESSABLE_CONTENT,
            detail=f"Unsupported contract version {input_data.version!r}; engine speaks {contract_version}.",
        )

    lock = await get_club_lock(f"matches:{input_data.club_id}")
    async with lock, _placement_semaphore:
        logger.info("match placement start club=%s matches=%d", input_data.club_id, len(input_data.matches))
        # ENG-49 — le solve tourne dans un fils JETABLE (mémoire rendue à sa mort) + malloc_trim(0)
        # en ceinture côté parent ; le verrou club et le sémaphore ci-dessus restent inchangés.
        result = await _run_match_placement(input_data)
    return MatchPlacementOutputSchema.model_validate(result)


@app.post("/validate-assignments", response_model=ValidateAssignmentsOutputSchema)
async def validate_assignments(input_data: ValidateAssignmentsInputSchema) -> ValidateAssignmentsOutputSchema:
    """P2-2 F2a / P2-51 PR-5b — verdict moteur sur N déplacements sous UN verdict.

    Le reste du planning est FIGÉ via ``add_fixed_slots`` ; on épingle les N candidats
    (une liste à 1 élément = un déplacement simple ; N = un déplacement de bloc atomique)
    et on demande au solveur si le modèle HARD reste faisable. Réponse booléenne du
    MOTEUR + règles cassées NOMMÉES pour l'UI. Même garde de version MAJOR-only que
    les deux autres endpoints (un seul contrat). Le verrou club est préfixé pour ne
    jamais s'asseoir derrière un solve hebdomadaire, et depuis AUD-ENG-33 le rail a son
    PROPRE sémaphore (l'appel est court — baseline figée, un seul candidat — mais il abandonne
    à 20 s côté client : le faire attendre derrière un placement de 30 s le condamnait)."""
    contract_version = read_contract_version()
    if input_data.version.split(".")[0] != contract_version.split(".")[0]:
        raise HTTPException(
            status_code=status.HTTP_422_UNPROCESSABLE_CONTENT,
            detail=f"Unsupported contract version {input_data.version!r}; engine speaks {contract_version}.",
        )

    lock = await get_club_lock(f"validate:{input_data.club_id}")
    async with lock, _verdict_semaphore:
        result = await asyncio.to_thread(validate_assignment, input_data, contract_version=contract_version)
    return ValidateAssignmentsOutputSchema.model_validate(result)


@app.get("/")
async def root() -> dict[str, str]:
    return {"status": "ok", "contract_version": read_contract_version()}


def _coach_label(coach: dict[str, Any]) -> str:
    """Prénom + nom pour un message lisible ; à défaut, l'identifiant (P2-9)."""
    first = str(coach.get("first_name") or coach.get("firstName") or "").strip()
    last = str(coach.get("last_name") or coach.get("lastName") or "").strip()
    full = f"{first} {last}".strip()
    return full or str(coach.get("id"))
