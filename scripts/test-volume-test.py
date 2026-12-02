"""Promesse : aucune PR n'ajoute des exécutions chères (scénario Behat, test e2e) sans que leur
coût soit écrit et accepté — chaque volume a un plafond versionné dans `test-volume-ceiling.json`,
dépassé il rougit `lint` et le Lot Gate avec son prix en secondes de CI, et ce plafond ne monte ni
ne naît JAMAIS sans la ligne de décision du fondateur, datée, dans le corps de la PR (lot
`ci-stable`, PR 10, plan v1 § 3 et § 4).

Lancé tel quel : `python3 -I scripts/test-volume-test.py` (stdlib seule, aucun réseau, aucun
Docker ; `git` pour les seuls cas de bout en bout de `--never-rises`). `test-volume.py` porte un
tiret : le module est chargé PAR SON CHEMIN (importlib), jamais par `import`.

Contrat lu ici (plan § 3 ; les points marqués « couture » sont des choix de test, à respecter par
`neo`) :
- `count(root: Path) -> dict[str, int]` — les cinq clés, comptées sous `root` (racine d'un dépôt) ;
  couture : un dossier absent compte 0 ; une classe abstraite n'est pas une exécution et ne compte
  pas dans `backend-noyau` (l'héritage indirect passe par elle) ;
- `verdict(key, count, entry) -> tuple[bool, str]` — `entry` = `{"ceiling", "seconds", "verdict"}` ;
  messages mot pour mot du plan ; clé à `verdict` faux : toujours vert ;
- `never_rises(before: dict, after: dict, body: str) -> list[str]` — les refus (clés à verdict
  seulement), vide si la PR passe ; `before` = `{}` quand le fichier manque à la référence ;
  couture : l'ordre des refus est libre ;
- CLI `--count` : un message par clé, fichier lu à la RACINE du dépôt (parent de `scripts/`, quel
  que soit le dossier courant) ; code 1 si une clé à verdict dépasse, 0 sinon ;
- CLI `--never-rises <réf git>` : `--count` plus les refus ; corps de PR dans `PR_BODY` ; code 1 sur
  un refus ou un dépassement, 2 si la référence est introuvable.

Limite écrite (plan § 4, C8) : un `test(` dans une boucle compte 1, une boucle dans un pas Behat
n'est vue par aucun script. Ce test NE prouve PAS l'appel du script dans `ci.yml` (`CiWorkflowRegimeTest`),
ni la valeur des plafonds, ni que le compte du dépôt réel égale le fichier (cas retiré du plan :
il rougirait une PR qui retire un test).
"""

from __future__ import annotations

import importlib.util
import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SCRIPT = ROOT / "scripts" / "test-volume.py"
CEILING_FILE = ROOT / "test-volume-ceiling.json"
KEYS = ("behat-petit-club", "behat-autre", "e2e", "backend-noyau", "frontend-ecran")
VERDICT_KEYS = ("behat-petit-club", "behat-autre", "e2e")


def _load():
    if not SCRIPT.is_file():
        return None, f"{SCRIPT} absent"
    spec = importlib.util.spec_from_file_location("test_volume", SCRIPT)
    if spec is None or spec.loader is None:
        return None, f"{SCRIPT} illisible"
    module = importlib.util.module_from_spec(spec)
    sys.modules["test_volume"] = module
    spec.loader.exec_module(module)
    return module, None


M, LOAD_ERROR = _load()

RULE = "Un plafond de volume ne remonte que sur décision du fondateur, écrite et datée dans le corps de la PR."
MSG_OVER = (
    "Volume de tests : behat-petit-club compte 26 exécutions (plafond 14, + 12, soit environ + 60 s de CI à 5 s l'exécution). " + RULE
)
MSG_ONE_MORE = (
    "Volume de tests : behat-petit-club compte 15 exécutions (plafond 14, + 1, soit environ + 5 s de CI à 5 s l'exécution). " + RULE
)
MSG_UNDER = "Volume de tests : e2e compte 39 exécutions (plafond 42). Abaisse le plafond à 39 dans cette PR ou au prochain bilan de lot."
MSG_AT = "Volume de tests : e2e compte 42 exécutions (plafond 42)."
MSG_AT_ONE = "Volume de tests : e2e compte 1 exécution (plafond 1)."
MSG_INDICATIVE = "Volume de tests : backend-noyau compte 410 classes (repère 403, + 7, soit environ + 14 s) : indicatif."
MSG_RISE = (
    "Volume de tests : le plafond de behat-autre monte de 117 à 120 exécutions sans la ligne "
    "« Volume behat-autre remonté de 117 à 120 exécutions : décision du fondateur du AAAA-MM-JJ. » dans le corps de la PR."
)


def msg_new(key: str, n: int) -> str:
    unit = "exécution" if n == 1 else "exécutions"
    return (
        f"Volume de tests : la clé {key} est créée à {n} {unit} sans la ligne "
        f"« Volume {key} créé à {n} {unit} : décision du fondateur du AAAA-MM-JJ. » dans le corps de la PR."
    )


def msg_gone(key: str) -> str:
    return f"Volume de tests : la clé {key} ne peut ni quitter test-volume-ceiling.json ni perdre son verdict."


RISE_LINE = "Volume behat-autre remonté de 117 à 120 exécutions : décision du fondateur du 2026-12-01."


def new_line(key: str, n: int) -> str:
    unit = "exécution" if n == 1 else "exécutions"
    return f"Volume {key} créé à {n} {unit} : décision du fondateur du 2026-12-01."


def entries(**ceilings):
    """Un `test-volume-ceiling.json` décodé, valeurs du plan § 3 ; `ceilings` surcharge un plafond (clé en `_`)."""
    base = {
        "behat-petit-club": {"ceiling": 14, "seconds": 5, "verdict": True},
        "behat-autre": {"ceiling": 117, "seconds": 5, "verdict": True},
        "e2e": {"ceiling": 42, "seconds": 11, "verdict": True},
        "backend-noyau": {"ceiling": 403, "seconds": 2, "verdict": False},
        "frontend-ecran": {"ceiling": 293, "seconds": 1, "verdict": False},
    }
    for name, value in ceilings.items():
        base[name.replace("_", "-")]["ceiling"] = value
    return base


def write_tree(root: Path, files: dict[str, str]) -> None:
    for relative, content in files.items():
        path = root / relative
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content, encoding="utf-8")


class VolumeCase(unittest.TestCase):
    def setUp(self):
        if M is None:
            self.fail(f"scripts/test-volume.py introuvable : {LOAD_ERROR}")

    def count_of(self, files: dict[str, str]) -> dict[str, int]:
        with tempfile.TemporaryDirectory() as tmp:
            write_tree(Path(tmp), files)
            return M.count(Path(tmp))


# --- Comptage Behat -------------------------------------------------------------------------

AUTRE_SCENARIO_AND_ALIAS = """# language: fr
Fonctionnalité: Un scénario et son alias
  Scénario: un scénario simple
    Étant donné le club complet du décor
    Quand je génère
    Alors le planning existe

  Exemple: l'alias Gherkin d'un scénario
    Étant donné le club complet du décor
    Quand je génère
    Alors le planning existe
"""

OUTLINE_TWO_BLOCKS = """# language: fr
Fonctionnalité: Un plan de scénario rejoue sa mise en place par ligne d'exemples
  @verrou
  Plan du Scénario: un verrou <cas> tient
    Étant donné le club complet du décor
    Quand je pose un verrou <cas>
    Alors il tient

    Exemples:
      | cas     |
      | réservé |
      | libre   |

    Exemples:
      | cas     |
      | période |
"""

COMMENTED = """# language: fr
Fonctionnalité: Ce qui est commenté ne se joue pas
  Scénario: le seul joué
    Étant donné le club complet du décor
    Quand je génère
    Alors le planning existe

  # Scénario: retiré, jamais joué
  #   Étant donné le club complet du décor

  Plan du Scénario: une variante <cas>
    Étant donné le club complet du décor
    Quand je pose un verrou <cas>
    Alors il tient

    Exemples:
      | cas     |
      | réservé |
      # | libre   |
"""

CONTEXT_SMALL_CLUB = """# language: fr
Fonctionnalité: Le Contexte bâtit le petit club pour tous
  Contexte:
    Étant donné un petit club réaliste bâti par l'API, pas encore généré

  Scénario: premier
    Étant donné une équipe U13 sans créneau
    Quand je génère
    Alors le planning existe

  Scénario: second
    Quand je génère
    Alors le planning existe
"""

FIRST_GIVEN_DECIDES = """# language: fr
Fonctionnalité: Le premier « Étant donné » décide, pas le texte libre
  Ce texte cite un petit club sans en bâtir un.

  Scénario: un petit club en second pas ne compte pas
    Étant donné le club complet du décor
    Et un petit club voisin
    Quand je génère
    Alors le planning existe

  Scénario: sur le petit club
    Étant donné un petit club réaliste bâti par l'API, pas encore généré
    Quand je génère
    Alors le planning existe

  Plan du Scénario: sur le petit club, une variante <cas>
    Étant donné un petit club réaliste bâti par l'API, pas encore généré
    Quand je pose un verrou <cas>
    Alors il tient

    Exemples:
      | cas     |
      | réservé |
      | période |
"""


DOC_BLOCKS = '''# language: fr
Fonctionnalité: Un bloc de texte ou de code dans un pas n'est pas du Gherkin
  Scénario: un pas porte un corps
    Étant donné le club complet du décor
    Quand j'envoie le corps
      """
      Scénario: ce texte n'est pas un scénario
      Étant donné un petit club cité dans un corps
      """
    Alors le planning existe

  Plan du Scénario: une variante <cas>
    Étant donné le club complet du décor
    Quand j'envoie le gabarit
      ```
      Exemples:
      | cas  |
      | faux |
      ```
    Alors il tient

    Exemples:
      | cas     |
      | réservé |
'''


class CountBehat(VolumeCase):
    def test_doc_strings_and_code_blocks_are_not_counted(self):
        """Ce qu'un bloc « \"\"\" » ou « ``` » contient est une donnée du pas : ni scénario, ni « Étant donné », ni ligne d'exemples."""
        counted = self.count_of({"backend/features/blocs.feature": DOC_BLOCKS})
        self.assertEqual(2, counted["behat-autre"])
        self.assertEqual(0, counted["behat-petit-club"])

    def test_a_scenario_and_its_example_alias_count_one_each(self):
        """« Scénario: » et son alias « Exemple: » sont une exécution chacun."""
        counted = self.count_of({"backend/features/simple.feature": AUTRE_SCENARIO_AND_ALIAS})
        self.assertEqual(2, counted["behat-autre"])
        self.assertEqual(0, counted["behat-petit-club"])

    def test_an_outline_counts_its_example_rows_across_every_block_header_excluded(self):
        """Une ligne d'« Exemples » rejoue mise en place et nettoyage : elle coûte un scénario ; en-têtes exclus, blocs additionnés."""
        self.assertEqual(3, self.count_of({"backend/features/plan.feature": OUTLINE_TWO_BLOCKS})["behat-autre"])

    def test_a_commented_scenario_or_example_row_is_not_counted(self):
        """Une ligne commentée ne se joue pas : ni scénario, ni ligne d'exemples."""
        self.assertEqual(2, self.count_of({"backend/features/commente.feature": COMMENTED})["behat-autre"])

    def test_a_background_building_the_small_club_makes_every_scenario_a_small_club_one(self):
        """Le « Contexte » joue avant chaque scénario : son premier « Étant donné » est celui du scénario."""
        counted = self.count_of({"backend/features/contexte.feature": CONTEXT_SMALL_CLUB})
        self.assertEqual(2, counted["behat-petit-club"])
        self.assertEqual(0, counted["behat-autre"])

    def test_only_the_first_given_step_decides_the_small_club(self):
        """Ni la description de la fonctionnalité ni un « Et » ne font un scénario sur petit club ; un plan sur petit club y compte ses lignes."""
        counted = self.count_of({"backend/features/premier-pas.feature": FIRST_GIVEN_DECIDES})
        self.assertEqual(3, counted["behat-petit-club"])
        self.assertEqual(1, counted["behat-autre"])

    def test_features_in_a_subfolder_count_and_other_files_do_not(self):
        """`backend/features/**/*.feature` : un sous-dossier compte, un fichier d'une autre extension non."""
        counted = self.count_of(
            {
                "backend/features/sous/dossier/simple.feature": AUTRE_SCENARIO_AND_ALIAS,
                "backend/features/notes.md": AUTRE_SCENARIO_AND_ALIAS,
            }
        )
        self.assertEqual(2, counted["behat-autre"])


# --- Comptage e2e ---------------------------------------------------------------------------

SPEC_PLAIN = """import { test, expect } from '@playwright/test';

test.describe('le planning', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/');
  });

  test('affiche la grille', async ({ page }) => {
    await test.step('ouvre la grille', async () => {
      await expect(page.getByRole('grid')).toBeVisible();
    });
  });

  test("ouvre une séance", async ({ page }) => {
    await expect(page.getByRole('dialog')).toBeVisible();
  });
});
"""

SPEC_SKIPS = """import { test, expect } from '@playwright/test';

test('saut conditionnel dans un test', async ({ page }) => {
  test.skip(!process.env.ADMIN_URL, 'pas de console admin ici');
  test.skip(true, 'toujours sauté');
  await expect(page).toHaveTitle(/Amateo/);
});

test.skip('déclaré sauté', async ({ page }) => {
  await expect(page).toHaveTitle(/Amateo/);
});

test.fixme("déclaré à réparer", async ({ page }) => {
  await expect(page).toHaveTitle(/Amateo/);
});
"""

SPEC_LOOP = """import { test, expect } from '@playwright/test';

for (const mode of ['clair', 'sombre', 'contraste']) {
  test(`contraste en mode ${mode}`, async ({ page }) => {
    await expect(page).toHaveTitle(/Amateo/);
  });
}
"""


class CountE2e(VolumeCase):
    def test_tests_count_and_describe_hooks_and_steps_do_not(self):
        """`test(` en début d'instruction compte ; `test.describe(`, `test.beforeEach(`, `test.step(` non."""
        self.assertEqual(2, self.count_of({"frontend/tests/e2e/planning.spec.ts": SPEC_PLAIN})["e2e"])

    def test_a_conditional_skip_is_not_a_test_but_a_declared_skip_or_fixme_is(self):
        """`test.skip(condition, …)` dans un test n'est pas une déclaration ; `test.skip('titre', …)` et `test.fixme("titre", …)` en sont."""
        self.assertEqual(3, self.count_of({"frontend/tests/e2e/sauts.spec.ts": SPEC_SKIPS})["e2e"])

    def test_a_test_declared_in_a_loop_counts_one(self):
        """Limite écrite (plan § 4, C8) : un `test(` dans une boucle compte 1, même s'il en joue trois."""
        self.assertEqual(1, self.count_of({"frontend/tests/e2e/boucle.spec.ts": SPEC_LOOP})["e2e"])

    def test_specs_in_a_subfolder_count_and_helpers_do_not(self):
        """`frontend/tests/e2e/**/*.spec.ts` : un sous-dossier compte, un fichier d'aide non."""
        counted = self.count_of(
            {
                "frontend/tests/e2e/sous/dossier/planning.spec.ts": SPEC_PLAIN,
                "frontend/tests/e2e/helpers/fixtures.ts": SPEC_PLAIN,
            }
        )
        self.assertEqual(2, counted["e2e"])


# --- Comptage indicatif ---------------------------------------------------------------------

PHP_DIRECT = """<?php
namespace App\\Tests\\Functional;

use ApiPlatform\\Symfony\\Bundle\\Test\\ApiTestCase;
use Symfony\\Bundle\\FrameworkBundle\\Test\\KernelTestCase;
use Symfony\\Bundle\\FrameworkBundle\\Test\\WebTestCase;

final class WebTest extends WebTestCase {}
"""

PHP_FILES = {
    "backend/tests/Functional/WebTest.php": PHP_DIRECT,
    "backend/tests/Functional/ApiTest.php": "<?php\nuse ApiPlatform\\Symfony\\Bundle\\Test\\ApiTestCase;\n\nfinal class ApiTest extends ApiTestCase {}\n",
    "backend/tests/Integration/KernelTest.php": "<?php\nuse Symfony\\Bundle\\FrameworkBundle\\Test\\KernelTestCase;\n\nclass KernelTest extends KernelTestCase {}\n",
    "backend/tests/Support/ClubApiCase.php": "<?php\nuse ApiPlatform\\Symfony\\Bundle\\Test\\ApiTestCase;\n\nabstract class ClubApiCase extends ApiTestCase {}\n",
    "backend/tests/Functional/Deep/Sous/IndirectTest.php": "<?php\nuse App\\Tests\\Support\\ClubApiCase;\n\nfinal class IndirectTest extends ClubApiCase {}\n",
    "backend/tests/Unit/PureTest.php": "<?php\nuse PHPUnit\\Framework\\TestCase;\n\nfinal class PureTest extends TestCase {}\n",
}


class CountIndicative(VolumeCase):
    def test_backend_core_counts_kernel_classes_direct_or_indirect(self):
        """Classes héritant de `WebTestCase`, `ApiTestCase`, `KernelTestCase`, directement ou par une base abstraite (non comptée) ; un `TestCase` pur non."""
        self.assertEqual(4, self.count_of(PHP_FILES)["backend-noyau"])

    def test_frontend_screen_counts_tsx_test_files_only(self):
        """`frontend/src/**/*.test.tsx` (`frontend/vitest.config.ts`) : un sous-dossier compte, un `.test.ts` non."""
        counted = self.count_of(
            {
                "frontend/src/App.test.tsx": "it('rend', () => {});\n",
                "frontend/src/features/planning/sous/Grid.test.tsx": "it('rend', () => {});\n",
                "frontend/src/lib/date.test.ts": "it('calcule', () => {});\n",
            }
        )
        self.assertEqual(2, counted["frontend-ecran"])

    def test_an_empty_tree_gives_the_five_keys_at_zero(self):
        """Toujours les cinq clés, un dossier absent compte 0 (couture)."""
        self.assertEqual({key: 0 for key in KEYS}, self.count_of({}))


# --- Verdict par clé ------------------------------------------------------------------------


class Verdict(VolumeCase):
    def test_over_the_ceiling_is_red_with_its_price_in_seconds(self):
        """Dépassement d'une clé à verdict : rouge, l'excès et son prix en secondes de CI, la règle de la ligne datée."""
        self.assertEqual((False, MSG_OVER), M.verdict("behat-petit-club", 26, entries()["behat-petit-club"]))

    def test_one_more_execution_is_already_red(self):
        """Une seule exécution de plus suffit : le cliquet n'a pas de marge."""
        self.assertEqual((False, MSG_ONE_MORE), M.verdict("behat-petit-club", 15, entries()["behat-petit-club"]))

    def test_under_the_ceiling_is_green_and_asks_to_lower_it(self):
        """Sous le plafond : vert, et l'invitation à l'abaisser (le cliquet ne descend jamais seul)."""
        self.assertEqual((True, MSG_UNDER), M.verdict("e2e", 39, entries()["e2e"]))

    def test_at_the_ceiling_is_green(self):
        """Le plafond est atteignable : dépasser, c'est strictement au-dessus."""
        self.assertEqual((True, MSG_AT), M.verdict("e2e", 42, entries()["e2e"]))

    def test_one_execution_is_singular(self):
        self.assertEqual((True, MSG_AT_ONE), M.verdict("e2e", 1, entries(e2e=1)["e2e"]))

    def test_an_indicative_key_says_its_price_and_stays_green(self):
        """Clé à `verdict` faux : un repère et un prix, jamais un rouge."""
        self.assertEqual((True, MSG_INDICATIVE), M.verdict("backend-noyau", 410, entries()["backend-noyau"]))

    def test_an_indicative_key_is_green_whatever_its_count(self):
        for count in (0, 293, 2000):
            with self.subTest(count=count):
                ok, message = M.verdict("frontend-ecran", count, entries()["frontend-ecran"])
                self.assertTrue(ok, message)


# --- Le plafond ne monte pas seul (abus) ----------------------------------------------------


class NeverRises(VolumeCase):
    def test_a_rise_without_the_line_is_refused(self):
        self.assertEqual([MSG_RISE], M.never_rises(entries(), entries(behat_autre=120), "Corps de PR sans décision."))

    def test_a_rise_with_the_dated_line_passes(self):
        """La ligne datée, valeurs exactes, au milieu du corps, fins de ligne CRLF de GitHub comprises."""
        body = "## Résumé\r\nUne PR.\r\n\r\n" + RISE_LINE + "\r\n\r\nFin."
        self.assertEqual([], M.never_rises(entries(), entries(behat_autre=120), body))

    def test_a_line_without_date_is_refused(self):
        undated = "Volume behat-autre remonté de 117 à 120 exécutions : décision du fondateur."
        self.assertEqual([MSG_RISE], M.never_rises(entries(), entries(behat_autre=120), undated))

    def test_a_line_whose_values_do_not_match_the_file_is_refused(self):
        """La ligne autorise UNE montée précise : autre départ, autre arrivée, autre clé ou forme « créé » ne l'autorisent pas."""
        for label, line in (
            ("arrivée différente", "Volume behat-autre remonté de 117 à 130 exécutions : décision du fondateur du 2026-12-01."),
            ("départ différent", "Volume behat-autre remonté de 110 à 120 exécutions : décision du fondateur du 2026-12-01."),
            ("autre clé", "Volume behat-petit-club remonté de 117 à 120 exécutions : décision du fondateur du 2026-12-01."),
            ("forme de création", "Volume behat-autre créé à 120 exécutions : décision du fondateur du 2026-12-01."),
        ):
            with self.subTest(cas=label):
                self.assertEqual([MSG_RISE], M.never_rises(entries(), entries(behat_autre=120), line))

    def test_a_new_key_without_its_line_is_refused_and_with_it_passes(self):
        """Une clé à verdict qui naît demande sa ligne « créé à N », datée."""
        before = entries()
        del before["e2e"]

        self.assertEqual([msg_new("e2e", 42)], M.never_rises(before, entries(), "Corps de PR sans décision."))
        self.assertEqual([msg_new("e2e", 42)], M.never_rises(before, entries(), "Volume e2e créé à 42 exécutions : décision du fondateur."))
        self.assertEqual([], M.never_rises(before, entries(), "Résumé.\r\n" + new_line("e2e", 42) + "\r\n"))

    def test_a_new_key_at_one_execution_is_singular(self):
        before = entries()
        del before["e2e"]

        self.assertEqual([msg_new("e2e", 1)], M.never_rises(before, entries(e2e=1), ""))
        self.assertEqual([], M.never_rises(before, entries(e2e=1), new_line("e2e", 1)))

    def test_a_file_missing_at_the_reference_makes_every_verdict_key_new(self):
        """Fichier absent à la référence (PR finale vers `main`) : les trois clés à verdict demandent leur ligne ; les indicatives non."""
        refused = M.never_rises({}, entries(), "")
        self.assertCountEqual([msg_new("behat-petit-club", 14), msg_new("behat-autre", 117), msg_new("e2e", 42)], refused)

        body = "\r\n".join(new_line(key, entries()[key]["ceiling"]) for key in VERDICT_KEYS)
        self.assertEqual([], M.never_rises({}, entries(), body))

    def test_a_removed_key_is_refused_without_escape_line(self):
        """Retirer une clé à verdict, c'est retirer son plafond : refusé, aucune ligne ne l'autorise."""
        after = entries()
        del after["e2e"]
        self.assertEqual([msg_gone("e2e")], M.never_rises(entries(), after, new_line("e2e", 42)))

    def test_a_key_losing_its_verdict_is_refused_like_a_removal(self):
        """Passer `verdict` de vrai à faux rend la clé indicative : c'est un retrait déguisé."""
        after = entries()
        after["e2e"]["verdict"] = False
        self.assertEqual([msg_gone("e2e")], M.never_rises(entries(), after, ""))

    def test_an_indicative_key_rises_or_is_born_without_a_line(self):
        """Une clé indicative ne gate rien : elle monte ou naît sans ligne."""
        before = entries()
        del before["frontend-ecran"]
        self.assertEqual([], M.never_rises(before, entries(backend_noyau=500), ""))

    def test_an_indicative_key_turned_verdict_is_born_and_asks_its_creation_line(self):
        """Une clé indicative qui prend `verdict` vrai devient un plafond : c'est une naissance, elle demande sa ligne « créé à N »."""
        after = entries()
        after["backend-noyau"]["verdict"] = True
        refused = (
            "Volume de tests : la clé backend-noyau est créée à 403 classes sans la ligne "
            "« Volume backend-noyau créé à 403 classes : décision du fondateur du AAAA-MM-JJ. » dans le corps de la PR."
        )

        self.assertEqual([refused], M.never_rises(entries(), after, "Corps de PR sans décision."))
        self.assertEqual([], M.never_rises(entries(), after, "Volume backend-noyau créé à 403 classes : décision du fondateur du 2026-12-01."))

    def test_a_lowered_or_unchanged_ceiling_passes_without_any_line(self):
        """Baisser (bilan de lot) ou ne rien changer ne demande aucune décision."""
        self.assertEqual([], M.never_rises(entries(), entries(behat_autre=100, e2e=39), ""))
        self.assertEqual([], M.never_rises(entries(), entries(), ""))


# --- Le vrai fichier ------------------------------------------------------------------------


class TheRealCeilingFile(VolumeCase):
    def test_the_file_holds_the_five_keys_each_with_ceiling_seconds_verdict(self):
        """Contrat du plan § 3 : cinq clés, trois champs ; les trois chères à verdict, les deux indicatives sans. Valeurs sans test."""
        self.assertTrue(CEILING_FILE.is_file(), f"{CEILING_FILE} absent")
        data = json.loads(CEILING_FILE.read_text(encoding="utf-8"))

        self.assertEqual(sorted(KEYS), sorted(data))
        for key in KEYS:
            with self.subTest(key=key):
                self.assertEqual({"ceiling", "seconds", "verdict"}, set(data[key]))
                self.assertIsInstance(data[key]["ceiling"], int)
                self.assertIsInstance(data[key]["seconds"], int)
                self.assertGreater(data[key]["seconds"], 0)
                self.assertIs(key in VERDICT_KEYS, data[key]["verdict"])

    def test_count_on_the_real_repository_gives_the_same_five_keys(self):
        """`count` et `--count` sur le dépôt réel parlent des mêmes cinq clés que le fichier (pas des mêmes valeurs)."""
        self.assertEqual(sorted(KEYS), sorted(M.count(ROOT)))

        done = subprocess.run(
            [sys.executable, "-I", str(SCRIPT), "--count"],
            capture_output=True,
            text=True,
            env={"PATH": os.environ.get("PATH", ""), "LANG": "C.UTF-8", "PYTHONIOENCODING": "utf-8"},
            cwd=str(ROOT),
            timeout=120,
            check=False,
        )
        self.assertIn(done.returncode, (0, 1), done.stdout + done.stderr)
        for key in KEYS:
            with self.subTest(key=key):
                self.assertIn(f"Volume de tests : {key} compte ", done.stdout)


# --- Bout en bout CLI -----------------------------------------------------------------------

FAKE_TREE = {
    "backend/features/petit.feature": CONTEXT_SMALL_CLUB,
    "backend/features/autre.feature": AUTRE_SCENARIO_AND_ALIAS,
    "frontend/tests/e2e/planning.spec.ts": SPEC_PLAIN,
    "backend/tests/Functional/WebTest.php": PHP_DIRECT,
    "frontend/src/App.test.tsx": "it('rend', () => {});\n",
}
FAKE_CEILINGS = {
    "behat-petit-club": {"ceiling": 2, "seconds": 5, "verdict": True},
    "behat-autre": {"ceiling": 2, "seconds": 5, "verdict": True},
    "e2e": {"ceiling": 2, "seconds": 11, "verdict": True},
    "backend-noyau": {"ceiling": 1, "seconds": 2, "verdict": False},
    "frontend-ecran": {"ceiling": 1, "seconds": 1, "verdict": False},
}
ONE_MORE_SPEC = "import { test } from '@playwright/test';\n\ntest('un de plus', async () => {});\n"
MSG_CLI_OVER = "Volume de tests : e2e compte 3 exécutions (plafond 2, + 1, soit environ + 11 s de CI à 11 s l'exécution). " + RULE
MSG_CLI_RISE = (
    "Volume de tests : le plafond de e2e monte de 2 à 3 exécutions sans la ligne "
    "« Volume e2e remonté de 2 à 3 exécutions : décision du fondateur du AAAA-MM-JJ. » dans le corps de la PR."
)
CLI_RISE_LINE = "Volume e2e remonté de 2 à 3 exécutions : décision du fondateur du 2026-12-01."


class Cli(VolumeCase):
    """Le script copié dans un faux dépôt : il compte et lit le plafond à SA racine, jamais au dossier courant."""

    def setUp(self):
        super().setUp()
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.repo = Path(self.tmp.name) / "depot"
        (self.repo / "scripts").mkdir(parents=True)
        shutil.copy(SCRIPT, self.repo / "scripts" / "test-volume.py")
        write_tree(self.repo, FAKE_TREE)
        self.write(FAKE_CEILINGS)

    def write(self, data):
        (self.repo / "test-volume-ceiling.json").write_text(json.dumps(data, indent=2) + "\n", encoding="utf-8")

    def run_cli(self, *args, body=None, cwd=None):
        env = {"PATH": os.environ.get("PATH", ""), "LANG": "C.UTF-8", "PYTHONIOENCODING": "utf-8", "HOME": self.tmp.name}
        if body is not None:
            env["PR_BODY"] = body
        return subprocess.run(
            [sys.executable, "-I", str(self.repo / "scripts" / "test-volume.py"), *args],
            capture_output=True,
            text=True,
            env=env,
            cwd=str(cwd or self.repo / "frontend"),
            timeout=60,
            check=False,
        )

    def git(self, *args):
        done = subprocess.run(
            ["git", "-c", "user.name=essai", "-c", "user.email=essai@example.invalid", "-c", "commit.gpgsign=false", *args],
            capture_output=True,
            text=True,
            cwd=str(self.repo),
            timeout=60,
            check=False,
        )
        self.assertEqual(0, done.returncode, done.stderr)
        return done.stdout.strip()

    def base_ref(self, *paths):
        """Commite `paths` et les expose sous `origin/lot/x`, comme le checkout complet de la CI."""
        self.git("init", "-q", "-b", "main")
        self.git("add", *paths)
        self.git("commit", "-q", "-m", "base")
        self.git("update-ref", "refs/remotes/origin/lot/x", "HEAD")

    def test_count_at_the_ceiling_exits_zero_with_one_message_per_key(self):
        """`make test-volume` : un message par clé, code 0 — lancé depuis `frontend/`."""
        done = self.run_cli("--count")

        self.assertEqual(0, done.returncode, done.stdout + done.stderr)
        for key in KEYS:
            with self.subTest(key=key):
                self.assertEqual(1, done.stdout.count(f"Volume de tests : {key} compte "), done.stdout)

    def test_count_over_a_verdict_ceiling_exits_one(self):
        write_tree(self.repo, {"frontend/tests/e2e/plus.spec.ts": ONE_MORE_SPEC})

        done = self.run_cli("--count")

        self.assertEqual(1, done.returncode, done.stdout + done.stderr)
        self.assertIn(MSG_CLI_OVER, done.stdout)

    def test_count_over_an_indicative_reference_exits_zero(self):
        write_tree(self.repo, {"frontend/src/Autre.test.tsx": "it('rend', () => {});\n"})

        done = self.run_cli("--count")

        self.assertEqual(0, done.returncode, done.stdout + done.stderr)

    def test_never_rises_against_a_lot_reference(self):
        """De bout en bout contre `origin/lot/x` : test ajouté sans plafond monté = 1 ; plafond monté sans ligne = 1 ; avec la ligne = 0."""
        self.base_ref(".")
        write_tree(self.repo, {"frontend/tests/e2e/plus.spec.ts": ONE_MORE_SPEC})

        silent = self.run_cli("--never-rises", "origin/lot/x", body="Pas de décision.", cwd=self.repo)
        self.assertEqual(1, silent.returncode, silent.stdout + silent.stderr)
        self.assertIn(MSG_CLI_OVER, silent.stdout)

        raised = dict(FAKE_CEILINGS, e2e={"ceiling": 3, "seconds": 11, "verdict": True})
        self.write(raised)
        refused = self.run_cli("--never-rises", "origin/lot/x", body="Pas de décision.", cwd=self.repo)
        self.assertEqual(1, refused.returncode, refused.stdout + refused.stderr)
        self.assertIn(MSG_CLI_RISE, refused.stdout)

        allowed = self.run_cli("--never-rises", "origin/lot/x", body="Résumé.\r\n" + CLI_RISE_LINE + "\r\n", cwd=self.repo)
        self.assertEqual(0, allowed.returncode, allowed.stdout + allowed.stderr)

    def test_never_rises_with_the_file_missing_at_the_reference_asks_every_creation_line(self):
        """PR finale vers `main`, où le fichier n'existe pas : les trois lignes « créé à N » sont exigées."""
        self.base_ref("backend", "frontend")

        refused = self.run_cli("--never-rises", "origin/lot/x", body="", cwd=self.repo)
        self.assertEqual(1, refused.returncode, refused.stdout + refused.stderr)
        for key in VERDICT_KEYS:
            with self.subTest(key=key):
                self.assertIn(msg_new(key, 2), refused.stdout)

        body = "\r\n".join(new_line(key, 2) for key in VERDICT_KEYS)
        allowed = self.run_cli("--never-rises", "origin/lot/x", body=body, cwd=self.repo)
        self.assertEqual(0, allowed.returncode, allowed.stdout + allowed.stderr)

    def test_count_with_a_counted_key_missing_from_the_file_says_it_and_exits_two(self):
        """Une clé comptée mais absente du fichier n'a pas de plafond : un message la nomme, code 2, jamais un vert silencieux."""
        partial = dict(FAKE_CEILINGS)
        del partial["e2e"]
        self.write(partial)

        done = self.run_cli("--count")

        self.assertEqual(2, done.returncode, done.stdout + done.stderr)
        self.assertIn("Volume de tests : e2e compte 2 exécutions, clé absente de test-volume-ceiling.json.", done.stdout)

    def test_an_unknown_reference_exits_two(self):
        """Référence introuvable (checkout incomplet) : code 2, jamais un vert sans comparaison."""
        self.base_ref(".")

        done = self.run_cli("--never-rises", "origin/lot/absente", body="", cwd=self.repo)

        self.assertEqual(2, done.returncode, done.stdout + done.stderr)


if __name__ == "__main__":
    unittest.main(verbosity=1)
