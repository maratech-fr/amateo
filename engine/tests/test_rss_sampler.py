"""P5-10 — deterministic tests for the RSS sampler used to fill peak_rss_mb.

The sampler reads VmRSS from /proc while the solve holds a worker thread. We
monkeypatch the proc read (``_read_vmrss_mb``) so the test never depends on real
memory or on sleep timing: ``_sample()`` is driven directly, one call per stubbed
reading, which pins first/peak exactly.
"""

from __future__ import annotations

import asyncio
from typing import Any

import pytest

from app import main
from app.schemas.input_schema import ScheduleInputSchema


def test_sampler_tracks_first_reading_and_running_peak(monkeypatch: pytest.MonkeyPatch) -> None:
    readings = iter([100.0, 150.0, 120.0, 200.0, 180.0])
    monkeypatch.setattr(main, "_read_vmrss_mb", lambda: next(readings))

    sampler = main._RssSampler()
    for _ in range(5):
        sampler._sample()

    # first_mb is the BASELINE (first sample), never overwritten by later readings.
    assert sampler.first_mb == 100.0
    # peak_mb is the MAX across all samples — it grew above the baseline.
    assert sampler.peak_mb == 200.0
    assert sampler.peak_mb > sampler.first_mb


def test_flat_readings_give_peak_equal_to_baseline(monkeypatch: pytest.MonkeyPatch) -> None:
    # Falsification of the growth assertion above: with a stub that does NOT grow,
    # peak == first. If the sampler wrongly always reported growth this would fail.
    monkeypatch.setattr(main, "_read_vmrss_mb", lambda: 128.0)

    sampler = main._RssSampler()
    for _ in range(4):
        sampler._sample()

    assert sampler.first_mb == 128.0
    assert sampler.peak_mb == 128.0


def test_sampler_ignores_unreadable_proc(monkeypatch: pytest.MonkeyPatch) -> None:
    # Off Linux / no /proc: _read_vmrss_mb returns None → the fields stay None
    # (the schema keeps them optional), never a crash and never a bogus 0.
    monkeypatch.setattr(main, "_read_vmrss_mb", lambda: None)

    sampler = main._RssSampler()
    sampler._sample()

    assert sampler.first_mb is None
    assert sampler.peak_mb is None


# --- Through build_schedule: the measure must not depend on the event loop's timing ---
#
# The sampler task only runs when the event loop gets a turn while the solve holds the
# worker thread. A solve that returns before that turn (empty input, fast machine) left
# rss_before_mb / peak_rss_mb at None at random — the known flake of
# test_generate_contract.py::test_build_schedule_minimal_input_returns_valid_contract.
# Below, asyncio.to_thread is replaced by a coroutine that runs the solve WITHOUT ever
# yielding: the "instant solve" is forced on every run, never left to chance.

_MINIMAL_INPUT = {"clubId": "club-minimal", "seasonId": "season-minimal", "slotTemplates": []}


def _force_instant_solve(monkeypatch: pytest.MonkeyPatch) -> None:
    async def _run_inline_without_yielding(func: Any, /, *args: Any, **kwargs: Any) -> Any:
        return func(*args, **kwargs)

    monkeypatch.setattr(main.asyncio, "to_thread", _run_inline_without_yielding)


def test_instant_solve_still_reports_a_baseline_memory(monkeypatch: pytest.MonkeyPatch) -> None:
    """Promise: every generation reports a starting memory measure, even when the solve is instant."""
    monkeypatch.setattr(main, "_read_vmrss_mb", lambda: 128.0)
    _force_instant_solve(monkeypatch)

    result = asyncio.run(main.build_schedule(ScheduleInputSchema.model_validate(_MINIMAL_INPUT)))

    assert result.metrics is not None
    assert result.metrics.rss_before_mb is not None, "instant solve left rss_before_mb unset"


def test_peak_is_at_least_the_memory_at_end_of_solve(monkeypatch: pytest.MonkeyPatch) -> None:
    """Promise: the reported peak is never below the memory measured when the solve ends."""
    readings = [100.0, 300.0]  # before the solve, then at its end; later reads repeat the last

    def _next_reading() -> float:
        return readings.pop(0) if len(readings) > 1 else readings[0]

    monkeypatch.setattr(main, "_read_vmrss_mb", _next_reading)
    _force_instant_solve(monkeypatch)

    result = asyncio.run(main.build_schedule(ScheduleInputSchema.model_validate(_MINIMAL_INPUT)))

    assert result.metrics is not None
    assert result.metrics.rss_before_mb == 100.0
    assert result.metrics.peak_rss_mb == 300.0
