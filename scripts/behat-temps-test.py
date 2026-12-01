"""Promesse : à partir du journal d'un run Behat, on sait où part le temps — par feature et par
scénario, réparti en mise en place, geste testé et nettoyage — sur la VM de CI (journal GitHub,
chaque ligne horodatée) comme sur la stack d'épreuve (sortie locale horodatée par `horodater`).
Un journal sans ligne finale de Behat n'est jamais un rapport vide vert : code 2.

Lancé À LA MAIN : `python3 -I scripts/behat-temps-test.py` (stdlib seule, aucun réseau, aucun
Docker ; décision fondateur : pas de step dans `ci.yml`). `behat-temps.py` porte un tiret : le
module est chargé PAR SON CHEMIN (importlib), jamais par `import`.

Format lu. Le format `pretty` de Behat n'imprime aucune durée ; chaque ligne d'un journal GitHub
commence par un horodatage UTC `2026-11-30T23:36:04.0516106Z ` (7 décimales, `Z`, une espace), et
chaque étape s'écrit quand elle se TERMINE. Un pas = une ligne `Étant donné|Et|Quand|Alors|Mais|Soit`
qui porte `# App\\…` (une ligne de description qui commence par « Quand » sans ce renvoi n'en est
pas un). Le titre d'un scénario s'écrit après ses hooks d'avant.

Règles (contrat de `neo`) :
- début = la ligne qui lance `vendor/bin/behat` si le journal en porte une, sinon la première
  ligne horodatée ; fin = la première ligne `N scenario` / `N scenarios` ; total = fin − début ;
- durée d'un pas = de la ligne précédente qui compte (titre ou pas) à la sienne ;
- mise en place = du titre au dernier pas qui précède le premier « Quand » du scénario ;
  geste = du premier « Quand » au dernier pas ; nettoyage = du dernier pas au titre suivant (ou à
  la ligne finale) — il porte donc les hooks d'après et ceux d'avant du scénario suivant ;
- un « Plan du scénario » : Behat n'imprime son titre et ses pas qu'APRÈS le premier exemple, puis
  une ligne `| … |` à la fin de chaque exemple (hooks compris) ; aucun pas d'exemple n'est
  horodaté. Chaque ligne d'« Exemples » compte comme UNE exécution entière : sa durée court de la
  ligne d'exemple précédente (pour la première : de la dernière ligne imprimée avant le titre du
  plan, qui clôt aussi le nettoyage du scénario d'avant) jusqu'à la sienne, et va en `non_reparti`
  (mise en place et geste à 0 : le journal ne permet pas de les séparer) ; la dernière ligne
  d'exemple prend le nettoyage jusqu'au titre suivant ;
- famille de décor = lue sur le premier « Étant donné » de l'exécution : « petit club » s'il
  contient « petit club », sinon « démonstration » s'il contient « démonstration », sinon « autre » ;
- générations du petit club = lignes `[SmallClubFixture] solve COMPLETED en 5.2s`.

Coutures de test (brief de `neo`) :
- `analyser(lignes) -> dict` : `total`, `mise_en_place`, `geste`, `nettoyage`, `non_reparti`
  (secondes, float), `executions` (liste ordonnée de dicts : `feature` = nom de fichier
  `x.feature`, `ligne` = ligne du titre, `exemple` = None ou rang 1.. de la ligne d'exemples,
  `famille`, `duree`, `mise_en_place`, `geste`, `nettoyage`, `non_reparti`), `generations` (liste
  des secondes de solve) ; lève `JournalIncomplet` (sous-classe de `ValueError`) sans ligne finale ;
- `par_feature(executions) -> dict[str, tuple[float, int]]` : durée et nombre d'exécutions ;
- `par_famille(executions) -> dict[str, float]` : les trois clés, toujours présentes ;
- CLI `horodater` (entrée standard → sortie standard, chaque ligne préfixée de l'heure UTC au
  format GitHub) ; CLI `rapport <journal>` : code 0, code 2 sans ligne finale ; sa ligne de total,
  en secondes entières arrondies : `Total : 28 s — mise en place 15 s, geste 5 s, nettoyage 8 s —
  3 scénarios` (nombre = exécutions comptées, pas le nombre que Behat imprime) ; puis le tableau
  par feature, les 15 exécutions les plus longues, le total par famille, le nombre et la somme des
  générations du petit club.

Ce que ce test NE prouve PAS : `make behat-temps` (LOG= / JOB= par `gh api`), la mise en page des
tableaux au-delà de la ligne de total, un « Contexte » (aucune feature n'en porte aujourd'hui).
"""

from __future__ import annotations

import importlib.util
import os
import re
import subprocess
import sys
import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SCRIPT = ROOT / "scripts" / "behat-temps.py"


def _load():
    if not SCRIPT.is_file():
        return None, f"{SCRIPT} absent"
    spec = importlib.util.spec_from_file_location("behat_temps", SCRIPT)
    if spec is None or spec.loader is None:
        return None, f"{SCRIPT} illisible"
    module = importlib.util.module_from_spec(spec)
    sys.modules["behat_temps"] = module
    spec.loader.exec_module(module)
    return module, None


M, LOAD_ERROR = _load()

LANCEMENT = "##[group]Run docker compose exec -T -e APP_ENV=dev php-fpm vendor/bin/behat --format=pretty --no-interaction"


def journal(lignes: list[tuple[str, str]]) -> list[str]:
    """Lignes horodatées comme un journal GitHub, à partir de (« HH:MM:SS.fffffff », texte)."""
    return [f"2026-11-30T10:{heure}Z {texte}" for heure, texte in lignes]


# Deux features : un scénario au petit club, puis un « Plan du scénario » à deux lignes d'exemples.
DEUX_FEATURES = journal([
    ("00:00.0000000", LANCEMENT),
    ("00:01.0000000", "Fonctionnalité: Alpha"),
    ("00:01.0000000", ""),
    ("00:02.0000000", "  Scénario: Un petit club génère       # features/alpha.feature:3"),
    ("00:05.0000000", "    Étant donné un petit club réaliste bâti par l'API # App\\Tests\\Behat\\AlphaContext::unPetitClub()"),
    ("00:06.0000000", "    Quand je génère                    # App\\Tests\\Behat\\AlphaContext::jeGenere()"),
    ("00:08.0000000", "    Alors la génération aboutit        # App\\Tests\\Behat\\AlphaContext::ilAboutit()"),
    ("00:10.0000000", ""),
    ("00:10.5000000", "Fonctionnalité: Beta"),
    ("00:10.5000000", "  Quand le gestionnaire relance, le planning suit : description, pas un pas."),
    ("00:10.5000000", ""),
    ("00:30.0000000", "  Plan du scénario: Deux lignes        # features/beta.feature:4"),
    ("00:30.0000000", "    Étant donné le club de démonstration avec <n> équipes # App\\Tests\\Behat\\BetaContext::leClub()"),
    ("00:30.0000000", "    Quand je génère                    # App\\Tests\\Behat\\BetaContext::jeGenere()"),
    ("00:30.0000000", "    Alors le planning compte <n> équipes # App\\Tests\\Behat\\BetaContext::ilCompte()"),
    ("00:30.0000000", ""),
    ("00:30.0000000", "    Exemples:"),
    ("00:30.0000000", "      | n |"),
    ("00:30.0000000", "      | 1 |"),
    ("00:50.0000000", "      | 2 |"),
    ("00:50.0000000", ""),
    ("00:51.0000000", "3 scenarios (3 passed)"),
    ("00:51.0000000", "9 steps (9 passed)"),
])

# Un scénario aux horodatages choisis, avec une génération du petit club au milieu de sa mise en place.
UN_SCENARIO = journal([
    ("00:00.0000000", LANCEMENT),
    ("00:00.5000000", "Fonctionnalité: Gamma"),
    ("00:01.2500000", "  Scénario: Je contrains et je régénère # features/gamma.feature:7"),
    ("00:07.7500000", "    Étant donné un petit club réaliste dont le planning est en vigueur # App\\Tests\\Behat\\GammaContext::unPetitClub()"),
    ("00:12.0000000", ""),
    ("00:12.0000000", "[SmallClubFixture] solve COMPLETED en 5.2s"),
    ("00:12.5000000", "    Et une contrainte posée            # App\\Tests\\Behat\\GammaContext::uneContrainte()"),
    ("00:14.0000000", "    Quand je régénère                  # App\\Tests\\Behat\\GammaContext::jeRegenere()"),
    ("00:14.2500000", "    Alors la contrainte tient          # App\\Tests\\Behat\\GammaContext::elleTient()"),
    ("00:15.0000000", "    Et le verrou aussi                 # App\\Tests\\Behat\\GammaContext::leVerrouTient()"),
    ("00:17.0000000", ""),
    ("00:18.0000000", "1 scenario (1 passed)"),
])

# Trois scénarios, un par famille de décor.
TROIS_FAMILLES = journal([
    ("00:00.0000000", LANCEMENT),
    ("00:00.0000000", "Fonctionnalité: Familles"),
    ("00:01.0000000", "  Scénario: Petit                      # features/familles.feature:3"),
    ("00:03.0000000", "    Étant donné un petit club réaliste bâti par l'API, sans génération # App\\Tests\\Behat\\F::a()"),
    ("00:04.0000000", "    Quand je pose une occupation       # App\\Tests\\Behat\\F::b()"),
    ("00:05.0000000", "  Scénario: Démo                       # features/familles.feature:7"),
    ("00:08.0000000", "    Étant donné le club de démonstration, connecté, avec son planning de saison en vigueur # App\\Tests\\Behat\\F::c()"),
    ("00:09.0000000", "    Et un petit club voisin            # App\\Tests\\Behat\\F::d()"),
    ("00:10.0000000", "    Quand je consulte                  # App\\Tests\\Behat\\F::e()"),
    ("00:11.0000000", "  Scénario: Autre                      # features/familles.feature:12"),
    ("00:15.0000000", "    Étant donné un gestionnaire de club # App\\Tests\\Behat\\F::f()"),
    ("00:16.0000000", "    Quand il invite                    # App\\Tests\\Behat\\F::g()"),
    ("00:20.0000000", "3 scenarios (3 passed)"),
])

# EXTRAIT réel, recopié à l'identique, de la fin du journal GitHub du run vert de référence
# (`functional-tests`, 2026-11-30 : 131 scénarios, 908 s). Il commence sur une ligne
# « Fonctionnalité: » (pas de ligne de lancement : début = première ligne horodatée), porte une
# description qui commence par « Quand » sans être un pas, une ligne finale qui annonce 131
# scénarios pour 3 exécutions lues, et les lignes du job qui suivent Behat.
EXTRAIT_REFERENCE = r"""2026-11-30T23:50:44.7207120Z Fonctionnalité: Le club de démonstration d'un prospect se conserve
2026-11-30T23:50:44.7207782Z   
2026-11-30T23:50:44.7208429Z   Quand un prospect est convaincu en fin de démonstration, le club démo porte déjà son vrai code
2026-11-30T23:50:44.7209438Z   FFBB, sa fiche et ses équipes. Le fondateur le conserve 14 jours : le club est détaché de la
2026-11-30T23:50:44.7210461Z   démonstration mais ses données survivent. Le contact officiel du club peut alors s'inscrire avec
2026-11-30T23:50:44.7211972Z   le même code FFBB : son approbation ne crée pas un club vierge, elle REPREND le club conservé —
2026-11-30T23:50:44.7212901Z   qui redevient un vrai club dont il est gestionnaire, sans jamais un second club.
2026-11-30T23:50:44.7213654Z 
2026-11-30T23:50:44.9430437Z   Scénario: Le contact officiel reprend le club de démonstration conservé                       # features/le-club-demo-d-un-prospect-se-conserve.feature:10
2026-11-30T23:50:48.4278390Z     Étant donné un club de démonstration conservé pour 14 jours                                 # App\Tests\Behat\DemoRetainedContext::unClubDeDemonstrationConservePour14Jours()
2026-11-30T23:50:50.2858439Z     Quand le contact officiel du club s'inscrit avec le même code FFBB et son approbation passe # App\Tests\Behat\DemoRetainedContext::leContactOfficielSInscritEtApprouve()
2026-11-30T23:50:50.8708891Z     Alors il reprend le club conservé, désormais un vrai club dont il est gestionnaire          # App\Tests\Behat\DemoRetainedContext::ilReprendLeClubConserve()
2026-11-30T23:50:53.2522820Z 
2026-11-30T23:50:53.2544751Z Fonctionnalité: Une occupation nomme un moment où le gymnase n'est pas au club
2026-11-30T23:50:53.2545797Z   Dans l'écran Gymnases, le gestionnaire nomme un intervalle où le gymnase sert à
2026-11-30T23:50:53.2546515Z   d'autres (« École », le mardi de 14:00 à 16:15). L'occupation n'informe que le
2026-11-30T23:50:53.2547300Z   lecteur : elle ne change rien au planning. Une occupation et un créneau
2026-11-30T23:50:53.2547878Z   d'entraînement ne se superposent jamais à la saisie, avec les règles de
2026-11-30T23:50:53.2548508Z   chevauchement de deux créneaux ; leurs bornes peuvent se toucher.
2026-11-30T23:50:53.2548737Z 
2026-11-30T23:50:53.4704566Z   Scénario: Je nomme un moment où le gymnase n'est pas au club                                                         # features/une-occupation-nomme-un-moment-ou-le-gymnase-n-est-pas-au-club.feature:9
2026-11-30T23:51:00.3314202Z     Étant donné un petit club réaliste bâti par l'API, sans génération                                                 # App\Tests\Behat\VenueOccupancyContext::unPetitClubSansGeneration()
2026-11-30T23:51:00.4238519Z     Quand je pose l'occupation « École » le mardi de 14:00 à 16:15 dans la grille de saison d'un gymnase               # App\Tests\Behat\VenueOccupancyContext::jePoseLOccupation()
2026-11-30T23:51:00.4985284Z     Alors l'occupation « École » est listée pour ce gymnase le mardi de 14:00 à 16:15                                  # App\Tests\Behat\VenueOccupancyContext::lOccupationEstListee()
2026-11-30T23:51:00.5766504Z     Quand je pose un créneau d'entraînement le mardi à 15:00 dans ce gymnase                                           # App\Tests\Behat\VenueOccupancyContext::jePoseUnCreneau()
2026-11-30T23:51:00.5768144Z     Alors le créneau est refusé : « Ce créneau chevauche l'occupation « École » (mardi 14:00–16:15) du même gymnase. » # App\Tests\Behat\VenueOccupancyContext::leCreneauEstRefuse()
2026-11-30T23:51:00.6549081Z     Quand je pose une occupation sur le créneau d'entraînement du mardi à 18:00 de ce gymnase                          # App\Tests\Behat\VenueOccupancyContext::jePoseUneOccupationSurUnCreneau()
2026-11-30T23:51:00.6551237Z     Alors l'occupation est refusée : « Cette occupation chevauche un créneau du même gymnase (mardi 18:00–19:30). »    # App\Tests\Behat\VenueOccupancyContext::lOccupationEstRefusee()
2026-11-30T23:51:00.7486341Z     Quand je pose un créneau d'entraînement le mardi à 16:15 dans ce gymnase                                           # App\Tests\Behat\VenueOccupancyContext::jePoseUnCreneau()
2026-11-30T23:51:00.7488396Z     Alors le créneau est posé : ses bornes touchent celles de l'occupation                                             # App\Tests\Behat\VenueOccupancyContext::leCreneauEstPose()
2026-11-30T23:51:00.8367229Z     Quand je déplace l'occupation « École » au vendredi de 13:45 à 15:45                                               # App\Tests\Behat\VenueOccupancyContext::jeDeplaceLOccupation()
2026-11-30T23:51:00.9119945Z     Alors l'occupation « École » est listée pour ce gymnase le vendredi de 13:45 à 15:45                               # App\Tests\Behat\VenueOccupancyContext::lOccupationEstListee()
2026-11-30T23:51:00.9863983Z     Quand je supprime l'occupation « École »                                                                           # App\Tests\Behat\VenueOccupancyContext::jeSupprimeLOccupation()
2026-11-30T23:51:01.0543648Z     Alors ce gymnase ne liste plus aucune occupation                                                                   # App\Tests\Behat\VenueOccupancyContext::plusAucuneOccupation()
2026-11-30T23:51:03.0634777Z 
2026-11-30T23:51:03.0655890Z Fonctionnalité: Une invitation fait entrer dans le club
2026-11-30T23:51:03.0656423Z   Un gestionnaire saisit une adresse e-mail et un rôle ; la personne reçoit un lien
2026-11-30T23:51:03.0656948Z   personnel. En le suivant, elle crée son compte et arrive directement membre ACTIF du
2026-11-30T23:51:03.0657435Z   club, sans file d'approbation. On garde ici le seul enchaînement de bout en bout (le
2026-11-30T23:51:03.0657943Z   nouveau venu). L'acceptation en un clic d'un compte existant, l'usage unique et le lien
2026-11-30T23:51:03.0658412Z   mort d'une invitation révoquée/expirée sont prouvés au plus bas par
2026-11-30T23:51:03.0658854Z   Security/ClubInvitationTest (bloquant, chemin d'abus « invitation révoquée »).
2026-11-30T23:51:03.0659109Z 
2026-11-30T23:51:03.3087561Z   Scénario: Un nouveau venu crée son compte et entre membre actif   # features/une-invitation-fait-entrer-dans-le-club.feature:10
2026-11-30T23:51:07.6951113Z     Étant donné un gestionnaire de club                             # App\Tests\Behat\InvitationContext::unGestionnaireDeClub()
2026-11-30T23:51:08.7840331Z     Quand le gestionnaire invite l'adresse e-mail d'un nouveau venu # App\Tests\Behat\InvitationContext::leGestionnaireInviteUnNouveauVenu()
2026-11-30T23:51:09.2288633Z     Et le nouveau venu ouvre son lien et crée son compte            # App\Tests\Behat\InvitationContext::leNouveauVenuCreeSonCompte()
2026-11-30T23:51:09.4598617Z     Alors le nouveau venu est membre actif du club                  # App\Tests\Behat\InvitationContext::leNouveauVenuEstMembreActif()
2026-11-30T23:51:09.5316018Z     Et l'invitation ne figure plus dans la liste du gestionnaire    # App\Tests\Behat\InvitationContext::invitationAbsenteDeLaListe()
2026-11-30T23:51:12.3897879Z 
2026-11-30T23:51:12.3902843Z 131 scenarios (131 passed)
2026-11-30T23:51:12.3903308Z 871 steps (871 passed)
2026-11-30T23:51:12.3903621Z 15m8.04s (28.85Mb)
2026-11-30T23:51:12.4480862Z Plafond de temps : la suite behat a duré 908 s (plafond 950 s).
2026-11-30T23:51:12.4596615Z Prepare all required actions
2026-11-30T23:51:12.4629094Z ##[group]Run ./.github/actions/ci-stack-down
""".splitlines()

HORODATAGE_GITHUB = re.compile(r"^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{7}Z ")


class TempsCase(unittest.TestCase):
    def setUp(self):
        if M is None:
            self.fail(f"scripts/behat-temps.py introuvable : {LOAD_ERROR}")

    def assertSecondes(self, attendu, obtenu, quoi):
        self.assertAlmostEqual(attendu, obtenu, places=3, msg=quoi)


class Executions(TempsCase):
    def test_chaque_ligne_d_exemples_est_une_execution_entiere(self):
        """Deux features, dont un plan à deux lignes d'exemples : trois exécutions, chacune sa durée."""
        r = M.analyser(DEUX_FEATURES)
        ex = r["executions"]
        self.assertEqual(
            [("alpha.feature", 3, None), ("beta.feature", 4, 1), ("beta.feature", 4, 2)],
            [(e["feature"], e["ligne"], e["exemple"]) for e in ex],
        )
        # Le nettoyage du scénario Alpha s'arrête à la dernière ligne imprimée avant le titre du
        # plan (10,5 s), pas au titre lui-même, que Behat n'écrit qu'à la fin du premier exemple ;
        # la description de Beta qui commence par « Quand » n'est pas un pas (sans `# App\`).
        self.assertSecondes(2.5, ex[0]["nettoyage"], "nettoyage d'Alpha")
        self.assertSecondes(8.5, ex[0]["duree"], "durée d'Alpha")
        # Chaque ligne d'exemples porte sa propre exécution, mise en place comprise : 19,5 s puis 20 s.
        self.assertSecondes(19.5, ex[1]["non_reparti"], "première ligne d'exemples")
        self.assertSecondes(19.5, ex[1]["duree"], "première ligne d'exemples")
        self.assertSecondes(0.0, ex[1]["mise_en_place"], "un exemple ne se répartit pas")
        self.assertSecondes(20.0, ex[2]["non_reparti"], "seconde ligne d'exemples")
        self.assertSecondes(1.0, ex[2]["nettoyage"], "la dernière ligne d'exemples prend le nettoyage")
        self.assertSecondes(21.0, ex[2]["duree"], "seconde ligne d'exemples")
        self.assertEqual({"alpha.feature": 1, "beta.feature": 2}, {f: n for f, (_, n) in M.par_feature(ex).items()})
        self.assertSecondes(40.5, M.par_feature(ex)["beta.feature"][0], "durée de la feature Beta")
        self.assertSecondes(51.0, r["total"], "total")
        self.assertSecondes(39.5, r["non_reparti"], "exemples non répartis")


class Repartition(TempsCase):
    def test_mise_en_place_geste_et_nettoyage_d_un_scenario(self):
        """Mise en place jusqu'au premier « Quand », geste ensuite, nettoyage jusqu'à la ligne finale."""
        r = M.analyser(UN_SCENARIO)
        (e,) = r["executions"]
        self.assertSecondes(11.25, e["mise_en_place"], "titre à 1,25 s → dernier pas avant « Quand » à 12,5 s")
        self.assertSecondes(2.5, e["geste"], "12,5 s → dernier pas à 15 s")
        self.assertSecondes(3.0, e["nettoyage"], "15 s → ligne finale à 18 s")
        self.assertSecondes(16.75, e["duree"], "durée de l'exécution")
        self.assertSecondes(18.0, r["total"], "du lancement de Behat à la ligne finale")
        self.assertSecondes(11.25, r["mise_en_place"], "total de mise en place")
        self.assertSecondes(2.5, r["geste"], "total de geste")
        self.assertSecondes(3.0, r["nettoyage"], "total de nettoyage")
        self.assertEqual([5.2], r["generations"])


class FamilleDeDecor(TempsCase):
    def test_la_famille_se_lit_sur_le_premier_etant_donne(self):
        """« petit club », « démonstration » ou « autre », lu sur le premier « Étant donné » seul."""
        r = M.analyser(TROIS_FAMILLES)
        self.assertEqual(["petit club", "démonstration", "autre"], [e["famille"] for e in r["executions"]])
        familles = M.par_famille(r["executions"])
        self.assertEqual({"petit club", "démonstration", "autre"}, set(familles))
        self.assertSecondes(4.0, familles["petit club"], "1 s → 5 s")
        self.assertSecondes(6.0, familles["démonstration"], "5 s → 11 s, malgré un « petit club » dans un « Et »")
        self.assertSecondes(9.0, familles["autre"], "11 s → 20 s")


class CliCase(TempsCase):
    def run_cli(self, *args, entree=None, env=None):
        return subprocess.run(
            [sys.executable, "-I", str(SCRIPT), *args],
            input=entree, capture_output=True, text=True, encoding="utf-8",
            env=env, timeout=60, check=False,
        )

    def ecrire(self, lignes: list[str]) -> str:
        fichier = tempfile.NamedTemporaryFile("w", encoding="utf-8", suffix=".log", delete=False)
        with fichier:
            fichier.write("\n".join(lignes) + "\n")
        self.addCleanup(os.unlink, fichier.name)
        return fichier.name


class JournalIncomplet(CliCase):
    def test_un_journal_sans_ligne_finale_sort_2_sans_rapport(self):
        """Un run coupé n'est jamais un rapport vide vert."""
        coupe = self.ecrire(UN_SCENARIO[:-1])
        res = self.run_cli("rapport", coupe)
        self.assertEqual(2, res.returncode, res.stdout + res.stderr)
        self.assertNotIn("Total", res.stdout)
        with self.assertRaises(ValueError):
            M.analyser(UN_SCENARIO[:-1])

    def test_un_journal_vide_sort_2(self):
        """Un fichier vide (journal non tiré, mauvais chemin de job) n'est pas un rapport vert."""
        res = self.run_cli("rapport", self.ecrire([]))
        self.assertEqual(2, res.returncode, res.stdout + res.stderr)


class Horodater(CliCase):
    PRETTY = [
        "Fonctionnalité: Locale",
        "",
        "  Scénario: Sur la stack d'épreuve     # features/locale.feature:3",
        "    Étant donné un gestionnaire de club # App\\Tests\\Behat\\L::a()",
        "    Quand il invite                    # App\\Tests\\Behat\\L::b()",
        "",
        "1 scenario (1 passed)",
        "2 steps (2 passed)",
    ]

    def test_chaque_ligne_sort_prefixee_de_l_heure_utc_au_format_github(self):
        """Un run local horodaté par `horodater` se lit comme un journal de la VM de CI."""
        # Fuseau à +14 h : une heure locale au lieu de l'heure UTC se voit.
        env = {"PATH": os.environ.get("PATH", ""), "TZ": "Pacific/Kiritimati"}
        avant = datetime.now(timezone.utc) - timedelta(seconds=1)
        res = self.run_cli("horodater", entree="\n".join(self.PRETTY) + "\n", env=env)
        apres = datetime.now(timezone.utc) + timedelta(seconds=1)
        self.assertEqual(0, res.returncode, res.stderr)
        sortie = res.stdout.splitlines()
        self.assertEqual(len(self.PRETTY), len(sortie))
        heures = []
        for ligne, origine in zip(sortie, self.PRETTY):
            self.assertRegex(ligne, HORODATAGE_GITHUB)
            self.assertEqual(origine, ligne[29:])
            heures.append(datetime.strptime(ligne[:26], "%Y-%m-%dT%H:%M:%S.%f").replace(tzinfo=timezone.utc))
        self.assertEqual(sorted(heures), heures)
        self.assertTrue(avant <= heures[0] <= heures[-1] <= apres, f"heure UTC attendue entre {avant} et {apres} : {heures[0]}")

        # Un journal horodaté par `horodater` est relu par `rapport` (cas de la stack d'épreuve).
        relu = self.run_cli("rapport", self.ecrire(sortie))
        self.assertEqual(0, relu.returncode, relu.stdout + relu.stderr)
        self.assertRegex(relu.stdout, r"— 1 scénarios? *$|— 1 scénarios?\n")
        r = M.analyser(sortie)
        self.assertEqual([("locale.feature", 3, "autre")], [(e["feature"], e["ligne"], e["famille"]) for e in r["executions"]])


class ExtraitDeReference(CliCase):
    """Non-régression sur un extrait réel du journal de référence : sommes en littéraux."""

    def test_l_extrait_garde_ses_sommes(self):
        r = M.analyser(EXTRAIT_REFERENCE)
        self.assertSecondes(27.669572, r["total"], "23:50:44.7207120 → 23:51:12.3902843")
        self.assertSecondes(14.732115, r["mise_en_place"], "mise en place")
        self.assertSecondes(5.002484, r["geste"], "geste")
        self.assertSecondes(7.712642, r["nettoyage"], "nettoyage")
        self.assertSecondes(0.0, r["non_reparti"], "aucun plan du scénario")
        self.assertEqual([], r["generations"])
        ex = r["executions"]
        self.assertEqual(
            [
                ("le-club-demo-d-un-prospect-se-conserve.feature", 10, "démonstration"),
                ("une-occupation-nomme-un-moment-ou-le-gymnase-n-est-pas-au-club.feature", 9, "petit club"),
                ("une-invitation-fait-entrer-dans-le-club.feature", 10, "autre"),
            ],
            [(e["feature"], e["ligne"], e["famille"]) for e in ex],
        )
        # Premier scénario : mise en place de son titre à son « Étant donné », geste jusqu'à son
        # « Alors », nettoyage jusqu'au titre du scénario suivant (feature suivante comprise).
        self.assertSecondes(3.484795, ex[0]["mise_en_place"], "44.9430437 → 48.4278390")
        self.assertSecondes(2.443050, ex[0]["geste"], "48.4278390 → 50.8708891")
        self.assertSecondes(2.599567, ex[0]["nettoyage"], "50.8708891 → titre suivant 53.4704566")
        self.assertSecondes(6.860964, ex[1]["mise_en_place"], "un seul pas avant le premier « Quand »")
        self.assertSecondes(2.858683, ex[2]["nettoyage"], "09.5316018 → ligne finale 12.3902843")
        familles = M.par_famille(ex)
        self.assertSecondes(8.527413, familles["démonstration"], "démonstration")
        self.assertSecondes(9.838300, familles["petit club"], "petit club")
        self.assertSecondes(9.081528, familles["autre"], "autre")

        res = self.run_cli("rapport", self.ecrire(EXTRAIT_REFERENCE))
        self.assertEqual(0, res.returncode, res.stdout + res.stderr)
        self.assertIn("Total : 28 s — mise en place 15 s, geste 5 s, nettoyage 8 s — 3 scénarios", res.stdout)
        for e in ex:
            self.assertIn(e["feature"], res.stdout)


if __name__ == "__main__":
    unittest.main()
