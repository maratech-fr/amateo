<?php

declare(strict_types=1);

namespace App\Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Promesse : les recettes de la stack d'épreuve et des worktrees nus ne peuvent atteindre ni la
 * stack ni la base du fondateur, et le rail existant (base de test, confirmations) n'a pas bougé.
 *
 * Grep statique de ce qu'un faux docker ne voit pas : le texte des recettes. Le comportement
 * (qui est routé où, qui est refusé) : `backend/scripts/lib/stack-resolve-test.sh`.
 */
#[Group('phase1')]
final class WorktreeTestRoutingTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function confirmedTargets(): iterable
    {
        yield 'db-empty' => ['db-empty'];
        yield 'seed-demo' => ['seed-demo'];
        yield 'seed-bccl' => ['seed-bccl'];
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function epreuveTeardownTargets(): iterable
    {
        yield 'epreuve-down' => ['epreuve-down'];
        yield 'epreuve-destroy' => ['epreuve-destroy'];
    }

    /** Deux runs e2e parallèles se liraient leur clé TOTP dans un fichier /tmp au nom fixe. */
    public function testE2eSuperadminFileIsPrivateToTheRun(): void
    {
        $recipe = $this->recipe('frontend/Makefile', 'e2e');

        self::assertStringContainsString('$$(mktemp)', $recipe);
        self::assertStringNotContainsString('/tmp/amateo-e2e-sa.txt', $recipe);
    }

    /**
     * `make -C frontend e2e` reconstruit l'image e2e à CHAQUE lancement (cache de couches : rien
     * à refaire si le verrou n'a pas bougé), avant tout `run` : sinon le message de la garde de
     * fraîcheur « image périmée, relance make -C frontend e2e » mentirait, la relance rejouant la
     * même image. Et le run ne réinstalle rien : ni `npm ci`, ni chown, `npx --no-install`.
     */
    public function testE2eRebuildsItsImageOnEveryRunAndNeverReinstalls(): void
    {
        // Commentaires de recette retirés : seules les commandes comptent.
        $recipe = (string) preg_replace('/^\t\s*#.*$/m', '', $this->recipe('frontend/Makefile', 'e2e'));

        self::assertSame(1, preg_match('/^.*\bbuild\b.*\be2e\b.*$/m', $recipe, $build, \PREG_OFFSET_CAPTURE), 'La recette `e2e` joue `docker compose … build … e2e` à chaque lancement.');
        self::assertSame(1, preg_match('/^.*\brun\b.*\be2e\b.*$/m', $recipe, $run, \PREG_OFFSET_CAPTURE), 'La recette `e2e` lance le conteneur e2e par `run`.');
        self::assertLessThan($run[0][1], $build[0][1], 'La recette `e2e` construit l\'image AVANT son premier `run … e2e`.');

        self::assertStringNotContainsString('npm ci', $recipe, 'La recette `e2e` ne réinstalle plus ses paquets : ils sont cuits dans l\'image (docker/e2e/Dockerfile).');
        self::assertStringNotContainsString('chown', $recipe, 'La recette `e2e` ne rend plus de volume node_modules à l\'uid hôte : le volume anonyme est rempli depuis l\'image.');
        self::assertStringContainsString('npx --no-install playwright test', $recipe, 'La recette `e2e` lance `npx --no-install playwright test` (jamais de téléchargement silencieux).');
    }

    /**
     * `epreuve-dev` lève `frontend-dev`, service du profil `dev` : un `down` sans ce profil le laisse
     * tourner, le réseau reste occupé et `epreuve-status` annonce encore la stack occupée.
     */
    #[DataProvider('epreuveTeardownTargets')]
    public function testEpreuveTeardownAlsoStopsTheDevProfile(string $target): void
    {
        self::assertMatchesRegularExpression(
            '/-p amateo-epreuve\b[^;]*--profile dev\b[^;]* down\b/',
            $this->recipe('Makefile', $target),
        );
    }

    /** Sinon le `.env` d'épreuve survit, et le worktree ne repasse jamais proprement en nu. */
    public function testEpreuveDestroyRemovesTheWorktreeEnv(): void
    {
        self::assertMatchesRegularExpression('/rm -f \S*\.env\b/', $this->recipe('Makefile', 'epreuve-destroy'));
    }

    /** `seed-demo` et `seed-bccl` se volent les catégories dans une même base. */
    public function testEpreuveNeverSeedsTheDemoClub(): void
    {
        $recipes = $this->epreuveRecipes();

        self::assertStringNotContainsString('seed-demo', $recipes);
        self::assertStringNotContainsString('app:demo:seed', $recipes);
    }

    /** `$(DOCKER_COMPOSE)` (Makefile:3) vise la stack de la copie appelante : le principal. */
    public function testEpreuveRecipesNameTheirProjectLiterally(): void
    {
        $recipes = $this->epreuveRecipes();

        self::assertStringContainsString('-p amateo-epreuve', $recipes);
        self::assertStringNotContainsString('$(DOCKER_COMPOSE)', $recipes);
    }

    /**
     * `test-sweep` délègue à `stack-sweep.sh`, qui balaie les deux familles (amateo-test-*, agent-*)
     * contre la liste des worktrees, chemin physique compris. Angle nommé : le texte ; le
     * comportement (qui est retiré, qui survit) est prouvé par la section F de
     * `backend/scripts/lib/stack-resolve-test.sh`.
     */
    public function testSweepTargetRetiresProjectsWithoutAWorktree(): void
    {
        self::assertStringContainsString('stack-sweep.sh', $this->recipe('backend/Makefile', 'test-sweep'));

        $script = $this->read('backend/scripts/lib/stack-sweep.sh');
        self::assertStringContainsString('amateo-test-', $script);
        self::assertStringContainsString('agent-', $script);
        self::assertStringContainsString('worktree list', $script);
        self::assertStringContainsString('pwd -P', $script);
    }

    /**
     * Le balayage est le PREMIER prérequis de `tests-complete`, dans toute copie : un oubli de
     * `test-destroy` se rattrape au prochain run. Exécution réelle dans les trois modes : section
     * F11 de `backend/scripts/lib/stack-resolve-test.sh`.
     */
    public function testTestsCompleteSweepsFirst(): void
    {
        preg_match('/^tests-complete:(?!\s*APP_ENV)(.*)$/m', $this->read('backend/Makefile'), $prerequisites);

        self::assertMatchesRegularExpression('/^ test-sweep /', $prerequisites[1] ?? '', 'Premier prérequis de tests-complete.');
    }

    /**
     * `make -C backend behat` joue Behat sur SA base, amateo_behat, par `with-behat-base.sh` — et
     * n'appelle plus `sandbox-guard.sh`, qui refuse amateo_behat (seuls amateo_dev et *_test y
     * passent) : la recette mourrait au départ. Et un second `make behat`, refusé par le verrou du
     * script, ne touche à rien du premier : la recette ne fait AUCUN geste Docker avant le script
     * (un `cache:clear` ou un `restart` de worker et cron joué avant le verrou viderait le cache du
     * run en cours et relancerait les services qu'il vient d'arrêter). Angle nommé : le texte de la
     * recette ; le comportement du script (bascule, `cache:clear` sous verrou, remise du mode jeu,
     * refus) : section G de `backend/scripts/lib/stack-resolve-test.sh` (G12, G24).
     */
    public function testBehatRecipeRunsOnItsOwnBase(): void
    {
        $recipe = $this->recipe('backend/Makefile', 'behat');

        self::assertStringContainsString('with-behat-base.sh', $recipe, 'La recette `behat` passe par `scripts/with-behat-base.sh`.');
        self::assertStringNotContainsString('sandbox-guard.sh', $recipe, 'La recette `behat` n\'appelle plus `sandbox-guard.sh` (il refuse amateo_behat).');

        $before = [];
        foreach (explode("\n", $recipe) as $line) {
            if (str_contains($line, 'with-behat-base.sh')) {
                break;
            }
            if (!str_starts_with(ltrim($line), '#') && !str_starts_with(ltrim($line), '@#')) {
                $before[] = $line;
            }
        }
        self::assertDoesNotMatchRegularExpression(
            '/\$\((EXEC|EXECROOT|FIG|COMPOSE|STACK_COMPOSE)\)|\bdocker\b/',
            implode("\n", $before),
            'La recette `behat` ne fait aucun geste Docker avant `with-behat-base.sh` : un second lancement, refusé par le verrou, ne doit rien toucher du premier.',
        );
    }

    /**
     * `make behat` n'affiche pas ses commentaires à chaque lancement : make écho chaque ligne de
     * recette avant de la passer au shell, une ligne `\t# …` comprise. Un commentaire du corps de
     * la recette est donc muet (`@#`) ou vit hors de la recette (au-dessus du target).
     */
    public function testBehatRecipeEchoesNoComment(): void
    {
        $recipe = $this->recipe('backend/Makefile', 'behat');

        self::assertStringContainsString('with-behat-base.sh', $recipe, 'Témoin : la recette `behat` lue est la bonne.');
        $echoed = array_values(array_filter(
            explode("\n", $recipe),
            static fn (string $line): bool => str_starts_with(ltrim($line), '#'),
        ));
        self::assertSame([], $echoed, 'La recette `behat` n\'a aucune ligne `# …` : make l\'afficherait à chaque lancement (`@#`, ou le commentaire au-dessus du target).');
    }

    /**
     * L'image de dev et de CI a de quoi arrêter Behat : `with-behat-base.sh` tue Behat dans php-fpm
     * par `pkill`/`pgrep` avant de rendre le mode jeu ; sans `procps`, chaque run finirait sur
     * « mode jeu non rendu ». `procps` vit dans l'étage FINAL de `docker/php/Dockerfile` (le
     * `FROM base` sans cible, celui de php-fpm, worker et cron en dev et en CI), jamais dans `base`
     * ni `prod` : l'image de prod ne change pas. Angle nommé : le texte du Dockerfile ; le refus
     * d'une image périmée au départ du script : section G de `backend/scripts/lib/stack-resolve-test.sh` (G25).
     */
    public function testDevImageCanStopBehatWithoutTouchingProd(): void
    {
        $stages = $this->dockerStages('docker/php/Dockerfile');

        self::assertArrayHasKey('base', $stages, 'Témoin : étage `base` introuvable dans docker/php/Dockerfile.');
        self::assertArrayHasKey('prod', $stages, 'Témoin : étage `prod` introuvable dans docker/php/Dockerfile.');
        $final = $stages[array_key_last($stages)];
        self::assertMatchesRegularExpression('/^FROM\s+base\s*$/m', $final, 'Témoin : le dernier étage de docker/php/Dockerfile est le `FROM base` sans nom (image de dev et de CI).');

        self::assertSame(1, preg_match('/\bapt-get\s+install\b[^\n]*(?:\\\\\n[^\n]*)*\bprocps\b/', $final), '`procps` (pgrep, pkill) est installé par apt-get install dans l\'étage final de docker/php/Dockerfile : with-behat-base.sh arrête Behat avec.');
        self::assertSame(0, preg_match('/\bprocps\b/', $stages['base']), '`procps` n\'est pas dans l\'étage `base` : `prod` en hérite.');
        self::assertSame(0, preg_match('/\bprocps\b/', $stages['prod']), '`procps` n\'est pas dans l\'étage `prod` : l\'image de prod ne change pas.');
    }

    /** La purge des transactions zombies et la cible amateo_test restent le rail de la base de test. */
    public function testDbInitTestIsUnchanged(): void
    {
        $recipe = $this->recipe('backend/Makefile', 'db-init-test');

        self::assertStringContainsString('doctrine:database:create --if-not-exists --connection admin -e test', $recipe);
        self::assertStringContainsString('doctrine:migrations:migrate --no-interaction -e test', $recipe);
        self::assertStringContainsString('psql -U amateo_owner -d postgres', $recipe);
        self::assertStringContainsString('ALTER DATABASE amateo_test SET idle_in_transaction_session_timeout = \'60s\'', $recipe);
    }

    /** Un nu reste sur amateo_test : c'est sa compose qui change, jamais le nom de sa base. */
    public function testDotEnvTestStillPointsAtTheTestDatabase(): void
    {
        $env = $this->read('backend/.env.test');

        self::assertStringContainsString('DATABASE_URL="postgresql://amateo_app:app_user_password@postgres:5432/amateo_test?serverVersion=16&charset=utf8"', $env);
        self::assertStringContainsString('DATABASE_ADMIN_URL="postgresql://amateo_owner:clubscheduler_dev_password@postgres:5432/amateo_test?serverVersion=16&charset=utf8"', $env);
    }

    /**
     * Doublon assumé, angle nommé : MutationTargetsAreGuardedTest lit la recette écrite à plat ;
     * ici on verrouille que le ROUTAGE ne déporte pas la confirmation hors de la recette (dans un
     * `define`, un include), ce qui rendrait ce test jumeau rouge pour une raison trompeuse.
     */
    #[DataProvider('confirmedTargets')]
    public function testConfirmationStaysInTheRecipeOfEveryDestructiveTarget(string $target): void
    {
        self::assertStringContainsString('mutation-confirm.sh', $this->recipe('backend/Makefile', $target));
    }

    /** Patron PlayTargetIsNonDestructiveTest : `play` reste lisible comme règle de premier niveau. */
    public function testPlayRecipeKeepsItsNonDestructiveShape(): void
    {
        $recipe = $this->recipe('Makefile', 'play');

        self::assertStringContainsString('IF_ABSENT=1 seed-demo', $recipe);
        self::assertDoesNotMatchRegularExpression('/(?<!IF_ABSENT=1 )seed-demo/', $recipe);
    }

    private function epreuveRecipes(): string
    {
        $contents = $this->read('Makefile');
        $recipes = '';
        foreach ($this->targets($contents) as $target) {
            if (str_starts_with($target, 'epreuve-')) {
                $recipes .= $this->extractRecipe($contents, $target) . "\n";
            }
        }
        self::assertStringContainsString('epreuve', $contents);
        self::assertNotSame('', trim($recipes), 'Témoin : aucune cible epreuve-* dans le Makefile racine.');

        return $recipes;
    }

    /**
     * Étages d'un Dockerfile, commentaires retirés : nom (`AS <nom>`, sinon `#<rang>`) → texte, ligne
     * `FROM` comprise, dans l'ordre du fichier.
     *
     * @return array<string, string>
     */
    private function dockerStages(string $file): array
    {
        $stages = [];
        $key = null;
        foreach (explode("\n", $this->read($file)) as $line) {
            if (str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if (1 === preg_match('/^FROM\s+\S+(?:\s+AS\s+(\S+))?\s*$/i', $line, $m)) {
                $key = $m[1] ?? '#' . \count($stages);
                $stages[$key] = '';
            }
            if (null !== $key) {
                $stages[$key] .= $line . "\n";
            }
        }

        return $stages;
    }

    private function recipe(string $file, string $target): string
    {
        $recipe = $this->extractRecipe($this->read($file), $target);
        self::assertNotSame('', $recipe, \sprintf('Le target `%s` doit exister dans %s.', $target, $file));

        return $recipe;
    }

    private function read(string $file): string
    {
        self::assertFileExists(self::ROOT . '/' . $file);
        $contents = file_get_contents(self::ROOT . '/' . $file);
        self::assertIsString($contents);

        return $contents;
    }

    /**
     * @return list<string>
     */
    private function targets(string $makefile): array
    {
        preg_match_all('/^([a-zA-Z0-9][a-zA-Z0-9_-]*):/m', $makefile, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Patron MutationTargetsAreGuardedTest::extractRecipe (lignes indentées du target, y compris
     * après une ligne `<target>: APP_ENV = …`), en concaténant TOUTES ses règles.
     */
    private function extractRecipe(string $makefile, string $target): string
    {
        $recipe = [];
        $inTarget = false;

        foreach (explode("\n", $makefile) as $line) {
            if (1 === preg_match('/^' . preg_quote($target, '/') . ':/', $line)) {
                $inTarget = true;

                continue;
            }

            if ($inTarget) {
                if (str_starts_with($line, "\t")) {
                    $recipe[] = $line;

                    continue;
                }

                if ('' === trim($line)) {
                    continue;
                }

                $inTarget = false;
            }
        }

        return implode("\n", $recipe);
    }
}
