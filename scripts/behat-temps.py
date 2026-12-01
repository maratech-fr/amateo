"""Où part le temps d'un run Behat : par feature et par scénario, en mise en place, geste et nettoyage.

Lit un journal dont chaque ligne est horodatée au format GitHub (`2026-11-30T23:36:04.0516106Z `) :
le journal d'un job de CI, ou une sortie locale passée par `horodater`. Règles et coutures : docblock
de `scripts/behat-temps-test.py`. Bibliothèque standard seule, lecture seule.

    vendor/bin/behat … | python3 -I scripts/behat-temps.py horodater > behat.log
    python3 -I scripts/behat-temps.py rapport behat.log      # code 2 si le run n'est pas allé au bout
"""

from __future__ import annotations

import re
import sys
from datetime import datetime, timezone

HORODATAGE = re.compile(r"^\ufeff?(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(\.\d+)Z ?(.*)$")
FIN = re.compile(r"^\d+ scenarios? ")
TITRE = re.compile(r"^\s+(Scénario|Plan du [sS]cénario):.*# features/(?:\S*/)?(\S+?):(\d+)\s*$")
PAS = re.compile(r"^\s+(Étant donné|Et|Quand|Alors|Mais|Soit) .*# App\\")
LIGNE_EXEMPLE = re.compile(r"^\s+\|.*\|\s*$")
GENERATION = re.compile(r"\[SmallClubFixture\] solve COMPLETED en ([\d.]+)s")
PHASES = ("mise_en_place", "geste", "nettoyage", "non_reparti")


class JournalIncomplet(ValueError):
    """Le journal n'a pas de ligne finale de Behat (`N scenarios (…)`) : run coupé ou mauvais journal."""


def _secondes(date: str, fraction: str) -> float:
    return datetime.strptime(date, "%Y-%m-%dT%H:%M:%S").replace(tzinfo=timezone.utc).timestamp() + float(fraction)


def _famille(etant_donne: str) -> str:
    if "petit club" in etant_donne:
        return "petit club"
    return "démonstration" if "démonstration" in etant_donne else "autre"


def _execution(feature: str, ligne: int, exemple: int | None) -> dict:
    return {"feature": feature, "ligne": ligne, "exemple": exemple, "famille": "autre", "duree": 0.0} | dict.fromkeys(PHASES, 0.0)


def analyser(lignes: list[str]) -> dict:
    horodatees = [(_secondes(m[1], m[2]), m[3]) for m in map(HORODATAGE.match, lignes) if m]
    lancement = [i for i, (_, texte) in enumerate(horodatees) if "vendor/bin/behat" in texte]
    horodatees = horodatees[lancement[0] if lancement else 0 :]
    executions: list[dict] = []
    generations: list[float] = []
    scenario = None  # scénario simple en cours : son exécution, l'heure de son titre, ses pas (mot, heure)
    plan = None  # plan du scénario en cours : feature, ligne, famille, heure de la ligne d'exemples précédente, rang
    precedente = horodatees[0][0] if horodatees else 0.0  # heure de la dernière ligne lue

    def clore(heure: float) -> None:
        """Termine l'exécution en cours à `heure` : son nettoyage s'arrête là."""
        if scenario is not None:
            e, titre, pas = scenario
            dernier = pas[-1][1] if pas else titre
            avant_geste = [h for _, h in pas[: next((i for i, (mot, _) in enumerate(pas) if mot == "Quand"), len(pas))]]
            e["mise_en_place"] = (avant_geste[-1] if avant_geste else titre) - titre
            e["geste"] = dernier - titre - e["mise_en_place"]
            e["nettoyage"] = heure - dernier
        elif plan is not None and executions and executions[-1]["exemple"]:
            executions[-1]["nettoyage"] = heure - plan["heure"]
        else:
            return
        e = executions[-1]
        e["duree"] = sum(e[p] for p in PHASES)

    for heure, texte in horodatees:
        if FIN.match(texte):
            clore(heure)
            break
        if titre := TITRE.match(texte):
            simple = titre[1] == "Scénario"
            # Behat n'imprime le titre d'un plan qu'après son premier exemple : la ligne d'avant borne.
            clore(heure if simple else precedente)
            if simple:
                executions.append(_execution(titre[2], int(titre[3]), None))
                scenario, plan = (executions[-1], heure, []), None
            else:
                scenario = None
                plan = {"feature": titre[2], "ligne": int(titre[3]), "famille": None, "heure": precedente, "rang": -1}
        elif pas := PAS.match(texte):
            if scenario is not None:
                if not scenario[2] and pas[1] == "Étant donné":
                    scenario[0]["famille"] = _famille(texte)
                scenario[2].append((pas[1], heure))
            elif plan is not None and plan["famille"] is None and pas[1] == "Étant donné":
                plan["famille"] = _famille(texte)
        elif plan is not None and LIGNE_EXEMPLE.match(texte):
            plan["rang"] += 1  # rang 0 = ligne d'en-tête du tableau, imprimée avec le titre
            if plan["rang"]:
                e = _execution(plan["feature"], plan["ligne"], plan["rang"])
                e["famille"] = plan["famille"] or "autre"
                e["non_reparti"] = e["duree"] = heure - plan["heure"]
                executions.append(e)
                plan["heure"] = heure
        elif generation := GENERATION.search(texte):
            generations.append(float(generation[1]))
        precedente = heure
    else:
        raise JournalIncomplet("aucune ligne finale de Behat (« N scenarios (…) ») : run coupé ou mauvais journal")

    return {"total": heure - horodatees[0][0], "executions": executions, "generations": generations} | {
        p: sum(e[p] for e in executions) for p in PHASES
    }


def par_feature(executions: list[dict]) -> dict[str, tuple[float, int]]:
    resultat: dict[str, tuple[float, int]] = {}
    for e in executions:
        duree, nombre = resultat.get(e["feature"], (0.0, 0))
        resultat[e["feature"]] = (duree + e["duree"], nombre + 1)
    return resultat


def par_famille(executions: list[dict]) -> dict[str, float]:
    resultat = dict.fromkeys(("petit club", "démonstration", "autre"), 0.0)
    for e in executions:
        resultat[e["famille"]] += e["duree"]
    return resultat


def rapport(r: dict) -> str:
    ex = r["executions"]
    n = len(ex)
    lignes = [
        f"Total : {round(r['total'])} s — mise en place {round(r['mise_en_place'])} s, geste {round(r['geste'])} s, "
        f"nettoyage {round(r['nettoyage'])} s — {n} scénario{'s' if n > 1 else ''}",
        f"Non réparti (lignes d'« Exemples », indécoupables) : {round(r['non_reparti'])} s sur "
        f"{sum(1 for e in ex if e['exemple'])} exécutions",
        "",
        "Par feature (durée, exécutions) :",
    ]
    for feature, (duree, nombre) in sorted(par_feature(ex).items(), key=lambda x: -x[1][0]):
        lignes.append(f"  {duree:7.1f} s  {nombre:3d}  {feature}")
    lignes += ["", "Les 15 exécutions les plus longues (durée = mise en place + geste + nettoyage + non réparti) :"]
    for e in sorted(ex, key=lambda e: -e["duree"])[:15]:
        exemple = f" exemple {e['exemple']}" if e["exemple"] else ""
        lignes.append(
            f"  {e['duree']:6.1f} s = {e['mise_en_place']:5.1f} + {e['geste']:5.1f} + {e['nettoyage']:5.1f} + "
            f"{e['non_reparti']:5.1f}  {e['feature']}:{e['ligne']}{exemple}"
        )
    lignes += ["", "Par famille de décor :"]
    lignes += [f"  {duree:7.1f} s  {famille}" for famille, duree in par_famille(ex).items()]
    lignes += ["", f"Générations du petit club : {len(r['generations'])}, {sum(r['generations']):.1f} s de solve"]
    return "\n".join(lignes)


def main(args: list[str]) -> int:
    sys.stdout.reconfigure(encoding="utf-8")
    if args == ["horodater"]:
        sys.stdin.reconfigure(encoding="utf-8", errors="replace")
        for ligne in sys.stdin:
            heure = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%S.%f")
            print(f"{heure}0Z {ligne.rstrip(chr(10))}", flush=True)
        return 0
    if len(args) == 2 and args[0] == "rapport":
        with open(args[1], encoding="utf-8-sig", errors="replace") as journal:
            lignes = journal.read().splitlines()
        try:
            print(rapport(analyser(lignes)))
        except JournalIncomplet as erreur:
            print(f"{args[1]} : {erreur}", file=sys.stderr)
            return 2
        return 0
    print("usage : behat-temps.py horodater | rapport <journal>", file=sys.stderr)
    return 64


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
