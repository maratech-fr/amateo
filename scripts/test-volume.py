"""Cliquet de volume de tests : une exécution chère (scénario Behat, test e2e) ne s'ajoute plus en silence.

Usage :
- `python3 -I scripts/test-volume.py --count` (`make test-volume`) : compte les cinq clés et les
  compare à `test-volume-ceiling.json`, lu à la racine du dépôt (quel que soit le dossier courant).
  Code 1 si une clé à verdict dépasse son plafond ; une clé à `verdict` faux est un repère indicatif.
- `python3 -I scripts/test-volume.py --never-rises <réf git>` : dans `lint` et `lot-gate`. Comme
  `--count`, plus le refus (code 1) d'une clé à verdict retirée ou rendue indicative, d'un plafond
  qui monte ou d'une clé qui naît, sauf la ligne exacte du fondateur, datée, dans `PR_BODY` :
  « Volume <clé> remonté de A à B exécutions : décision du fondateur du AAAA-MM-JJ. »
  « Volume <clé> créé à N exécutions : décision du fondateur du AAAA-MM-JJ. »
  Fichier absent à la réf : toutes les clés sont neuves. Réf introuvable : code 2.

Comptage :
- Behat (`backend/features/**/*.feature`) : un « Scénario: » ou « Exemple: » compte 1, un « Plan du
  Scénario: » compte ses lignes d'« Exemples » hors en-tête ; une ligne commentée ne compte pas.
  `behat-petit-club` : le premier « Étant donné » (celui du « Contexte » s'il en a un) cite « petit club ».
- e2e (`frontend/tests/e2e/**/*.spec.ts`) : `test(` en début de ligne, `test.skip(` / `test.fixme(`
  quand le premier argument est une chaîne. Limite : un `test(` dans une boucle compte 1.
- `backend-noyau` : classes concrètes de `backend/tests` héritant, même indirectement, de
  `WebTestCase`, `ApiTestCase` ou `KernelTestCase`.
- `frontend-ecran` : fichiers `frontend/src/**/*.test.tsx`.

Stdlib seule, lecture seule. Self-test : `scripts/test-volume-test.py`.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
FILE = "test-volume-ceiling.json"
_DATE = r"\d{4}-\d{2}-\d{2}"
RULE = "Un plafond de volume ne remonte que sur décision du fondateur, écrite et datée dans le corps de la PR."
_KERNEL_BASES = {"WebTestCase", "ApiTestCase", "KernelTestCase"}
_UNITS = {"backend-noyau": ("classe", "classes"), "frontend-ecran": ("fichier", "fichiers")}

_GIVEN = re.compile(r"(?:Étant|Etant) donnée?s?\b|Soit\b")
_E2E_TEST = re.compile(r"\s*test\(|\s*test\.(?:skip|fixme)\(\s*['\"`]")
_PHP_CLASS = re.compile(r"^\s*((?:(?:abstract|final|readonly)\s+)*)class\s+(\w+)\s+extends\s+\\?([\w\\]+)", re.MULTILINE)


def _unit(key: str, n: int) -> str:
    singular, plural = _UNITS.get(key, ("exécution", "exécutions"))
    return singular if n == 1 else plural


def _count_feature(text: str) -> tuple[int, int]:
    """(petit club, autre) d'un fichier `.feature`."""
    small = other = 0
    background_given: str | None = None
    in_background = in_docstring = False
    scenario: dict | None = None  # {"outline", "given", "rows", "in_examples", "header"}

    def close() -> None:
        nonlocal small, other
        if scenario is None:
            return
        runs = scenario["rows"] if scenario["outline"] else 1
        given = background_given if background_given is not None else scenario["given"]
        if given is not None and "petit club" in given:
            small += runs
        else:
            other += runs

    for raw in text.splitlines():
        line = raw.strip()
        if line.startswith(('"""', "```")):
            in_docstring = not in_docstring
            continue
        if in_docstring or not line or line.startswith("#"):
            continue
        keyword = line.split(":", 1)[0].strip() if ":" in line else ""
        if keyword == "Contexte":
            close()
            scenario, in_background = None, True
        elif keyword in ("Scénario", "Exemple", "Plan du Scénario", "Plan du scénario"):
            close()
            in_background = False
            scenario = {"outline": keyword.startswith("Plan"), "given": None, "rows": 0, "in_examples": False, "header": False}
        elif keyword == "Exemples" and scenario is not None:
            scenario["in_examples"], scenario["header"] = True, False
        elif line.startswith("|"):
            if scenario is not None and scenario["in_examples"]:
                if scenario["header"]:
                    scenario["rows"] += 1
                scenario["header"] = True
        elif _GIVEN.match(line):
            if in_background:
                if background_given is None:
                    background_given = line
            elif scenario is not None and scenario["given"] is None:
                scenario["given"] = line
    close()
    return small, other


def _count_kernel_classes(tests: Path) -> int:
    classes: dict[str, tuple[str, bool]] = {}
    for path in sorted(tests.rglob("*.php")):
        for modifiers, name, parent in _PHP_CLASS.findall(path.read_text(encoding="utf-8", errors="replace")):
            classes[name] = (parent.rsplit("\\", 1)[-1], "abstract" in modifiers)

    def reaches_kernel(name: str) -> bool:
        seen: set[str] = set()
        while name not in _KERNEL_BASES:
            if name in seen or name not in classes:
                return False
            seen.add(name)
            name = classes[name][0]
        return True

    return sum(1 for name, (parent, abstract) in classes.items() if not abstract and reaches_kernel(parent))


def count(root: Path) -> dict[str, int]:
    small = other = 0
    for path in sorted((root / "backend" / "features").rglob("*.feature")):
        s, o = _count_feature(path.read_text(encoding="utf-8"))
        small, other = small + s, other + o
    e2e = sum(
        1
        for path in sorted((root / "frontend" / "tests" / "e2e").rglob("*.spec.ts"))
        for line in path.read_text(encoding="utf-8").splitlines()
        if _E2E_TEST.match(line)
    )
    return {
        "behat-petit-club": small,
        "behat-autre": other,
        "e2e": e2e,
        "backend-noyau": _count_kernel_classes(root / "backend" / "tests"),
        "frontend-ecran": sum(1 for _ in (root / "frontend" / "src").rglob("*.test.tsx")),
    }


def verdict(key: str, count: int, entry: dict) -> tuple[bool, str]:
    ceiling, seconds = int(entry["ceiling"]), int(entry["seconds"])
    head = f"Volume de tests : {key} compte {count} {_unit(key, count)}"
    excess = count - ceiling
    if not entry["verdict"]:
        if excess > 0:
            return True, f"{head} (repère {ceiling}, + {excess}, soit environ + {excess * seconds} s) : indicatif."
        return True, f"{head} (repère {ceiling}) : indicatif."
    if excess > 0:
        return False, f"{head} (plafond {ceiling}, + {excess}, soit environ + {excess * seconds} s de CI à {seconds} s l'exécution). {RULE}"
    if excess < 0:
        return True, f"{head} (plafond {ceiling}). Abaisse le plafond à {count} dans cette PR ou au prochain bilan de lot."
    return True, f"{head} (plafond {ceiling})."


def _has_line(body: str, pattern: str) -> bool:
    return any(re.fullmatch(pattern, line.strip()) for line in body.splitlines())


def never_rises(before: dict, after: dict, body: str) -> list[str]:
    refused: list[str] = []
    for key, old in before.items():
        if old["verdict"] and not (key in after and after[key]["verdict"]):
            refused.append(f"Volume de tests : la clé {key} ne peut ni quitter {FILE} ni perdre son verdict.")
    for key, new in after.items():
        if not new["verdict"]:
            continue
        name, b = re.escape(key), int(new["ceiling"])
        unit = _unit(key, b)
        if key not in before or not before[key]["verdict"]:
            line = f"Volume {key} créé à {b} {unit} : décision du fondateur du"
            if not _has_line(body, rf"{re.escape(line)} {_DATE}\."):
                refused.append(f"Volume de tests : la clé {key} est créée à {b} {unit} sans la ligne « {line} AAAA-MM-JJ. » dans le corps de la PR.")
            continue
        a = int(before[key]["ceiling"])
        if b > a and not _has_line(body, rf"Volume {name} remonté de {a} à {b} {unit} : décision du fondateur du {_DATE}\."):
            refused.append(
                f"Volume de tests : le plafond de {key} monte de {a} à {b} {unit} sans la ligne "
                f"« Volume {key} remonté de {a} à {b} {unit} : décision du fondateur du AAAA-MM-JJ. » dans le corps de la PR."
            )
    return refused


def _report(current: dict) -> int:
    code = 0
    for key, n in count(ROOT).items():
        if key not in current:
            print(f"Volume de tests : {key} compte {n} {_unit(key, n)}, clé absente de {FILE}.")
            code = max(code, 2)
            continue
        ok, message = verdict(key, n, current[key])
        print(message)
        if not ok:
            code = max(code, 1)
    return code


def _never_rises_cli(ref: str, current: dict) -> int:
    if subprocess.run(["git", "-C", str(ROOT), "rev-parse", "--verify", "--quiet", f"{ref}^{{commit}}"], capture_output=True, check=False).returncode != 0:
        print(f"{FILE} : la référence {ref} est introuvable (checkout complet requis).", file=sys.stderr)
        return 2
    code = _report(current)
    shown = subprocess.run(["git", "-C", str(ROOT), "show", f"{ref}:{FILE}"], capture_output=True, text=True, encoding="utf-8", check=False)
    before = json.loads(shown.stdout) if shown.returncode == 0 else {}
    refused = never_rises(before, current, os.environ.get("PR_BODY", ""))
    for message in refused:
        print(message)
    return max(code, 1) if refused else code


def main(argv: list[str] | None = None) -> int:
    for stream in (sys.stdout, sys.stderr):
        reconfigure = getattr(stream, "reconfigure", None)
        if reconfigure:
            reconfigure(encoding="utf-8", errors="replace")
    parser = argparse.ArgumentParser(prog="test-volume", description="Cliquet de volume de tests.")
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument("--count", action="store_true", help="compte et compare au fichier de plafonds")
    group.add_argument("--never-rises", metavar="REF", help="réf git de la base (ex. origin/main)")
    args = parser.parse_args(argv)

    current = json.loads((ROOT / FILE).read_text(encoding="utf-8"))
    if args.never_rises:
        return _never_rises_cli(args.never_rises, current)
    return _report(current)


if __name__ == "__main__":
    sys.exit(main())
