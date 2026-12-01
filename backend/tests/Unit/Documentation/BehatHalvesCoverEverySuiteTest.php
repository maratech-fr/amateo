<?php

declare(strict_types=1);

namespace App\Tests\Unit\Documentation;

use Behat\Config\Config;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;
use Throwable;

/**
 * Promesse : la CI joue Behat en deux moitiés (`BEHAT_MOITIE=a|b`, `--config behat-moitie.php`)
 * et ces deux moitiés rejouent TOUTE la suite de `behat.dist.php`, chaque suite une seule fois,
 * sans rien changer d'autre à la config — une suite ajoutée ou renommée ne sort jamais du gate
 * en silence.
 *
 * Le test ne fige pas le CONTENU de la liste b (`behatMoitieB()`) : rééquilibrer les moitiés
 * reste un geste d'une ligne. La preuve que Behat accepte réellement `--config behat-moitie.php`
 * et que les deux moitiés jouent autant de scénarios que la suite entière se fait en épreuve.
 */
#[Group('phase1')]
final class BehatHalvesCoverEverySuiteTest extends TestCase
{
    private const string HALVES = __DIR__ . '/../../../behat-moitie.php';
    private const string DIST = __DIR__ . '/../../../behat.dist.php';
    private const string VAR = 'BEHAT_MOITIE';

    private string|false $savedEnv = false;

    private bool $hadEnvKey = false;

    private mixed $savedEnvValue = null;

    private bool $hadServerKey = false;

    private mixed $savedServerValue = null;

    /** Promesse : chaque suite de `behat.dist.php` est dans exactement une moitié, et aucune moitié n'est vide. */
    public function testTheTwoHalvesPartitionEverySuite(): void
    {
        $all = array_keys($this->distSuites());
        $a = array_keys($this->halfSuites('a'));
        $b = array_keys($this->halfSuites('b'));

        self::assertNotSame([], $a, 'La moitié a ne joue aucune suite.');
        self::assertNotSame([], $b, 'La moitié b ne joue aucune suite.');
        self::assertSame([], array_values(array_intersect($a, $b)), 'Une suite est jouée par les DEUX moitiés.');

        $union = array_merge($a, $b);
        sort($union);
        sort($all);
        self::assertSame($all, $union, 'Les deux moitiés ensemble doivent rejouer exactement les suites de behat.dist.php.');
    }

    /** Promesse : la liste b ne nomme que des suites qui existent, une fois chacune, et c'est elle que joue la moitié b. */
    public function testTheListOfHalfBNamesExistingSuitesOnce(): void
    {
        $this->halfSuites('b');
        $listB = $this->listB();

        self::assertSame(array_values(array_unique($listB)), $listB, 'behatMoitieB() nomme une suite deux fois.');
        $unknown = array_values(array_diff($listB, array_keys($this->distSuites())));
        self::assertSame([], $unknown, 'behatMoitieB() nomme une suite absente de behat.dist.php (renommée ?).');

        $played = array_keys($this->halfSuites('b'));
        sort($played);
        sort($listB);
        self::assertSame($listB, $played, 'La moitié b doit jouer exactement les suites de behatMoitieB().');
    }

    /** Promesse : une moitié ne retire que des suites — le reste de la config, et chaque suite gardée, sont ceux de behat.dist.php. */
    public function testAHalfChangesNothingButTheListOfSuites(): void
    {
        $dist = $this->distConfig();
        $distSuites = $this->distSuites();
        unset($dist['default']['suites']);

        foreach (['a', 'b'] as $moitie) {
            $config = $this->load($moitie);
            self::assertIsArray($config['default'] ?? null);
            $suites = $config['default']['suites'] ?? null;
            self::assertIsArray($suites);
            foreach ($suites as $name => $suite) {
                self::assertSame($distSuites[$name] ?? null, $suite, \sprintf('La moitié %s a modifié la suite « %s ».', $moitie, $name));
            }
            unset($config['default']['suites']);
            self::assertSame($dist, $config, \sprintf('Hors suites, la moitié %s doit rendre la config de behat.dist.php à l\'identique.', $moitie));
        }
    }

    /** Promesse : inclure behat-moitie.php deux fois dans le même processus ne casse rien (fonction protégée, aucun état global). */
    public function testTheFileCanBeIncludedTwiceInOneProcess(): void
    {
        $first = $this->load('a');
        $second = $this->load('a');

        self::assertSame($first, $second);
    }

    /** Promesse : sans moitié valide, behat-moitie.php refuse de tourner et dit comment lancer la suite entière. */
    public function testAMissingEmptyOrUnknownHalfIsRefusedWithItsMessage(): void
    {
        self::assertFileExists(self::HALVES, 'backend/behat-moitie.php manque : la CI ne peut pas jouer Behat en deux moitiés.');

        foreach ([[null, ''], ['', ''], ['c', 'c']] as [$value, $shown]) {
            $this->setHalf($value);
            $message = null;
            try {
                require self::HALVES;
            } catch (Throwable $e) {
                $message = $e->getMessage();
            }
            self::assertSame(
                'BEHAT_MOITIE doit valoir « a » ou « b » (reçu : « ' . $shown . ' »). Ce fichier ne joue qu\'une moitié de Behat ; la suite entière se lance sans --config.',
                $message,
                \sprintf('BEHAT_MOITIE %s doit être refusée avec le message exact.', null === $value ? 'absente' : '« ' . $value . ' »'),
            );
        }
    }

    protected function setUp(): void
    {
        $this->savedEnv = getenv(self::VAR);
        $this->hadEnvKey = \array_key_exists(self::VAR, $_ENV);
        $this->savedEnvValue = $_ENV[self::VAR] ?? null;
        $this->hadServerKey = \array_key_exists(self::VAR, $_SERVER);
        $this->savedServerValue = $_SERVER[self::VAR] ?? null;
    }

    protected function tearDown(): void
    {
        putenv(false === $this->savedEnv ? self::VAR : self::VAR . '=' . $this->savedEnv);
        if ($this->hadEnvKey) {
            $_ENV[self::VAR] = $this->savedEnvValue;
        } else {
            unset($_ENV[self::VAR]);
        }
        if ($this->hadServerKey) {
            $_SERVER[self::VAR] = $this->savedServerValue;
        } else {
            unset($_SERVER[self::VAR]);
        }
    }

    /** @return array<string, mixed> */
    private function halfSuites(string $moitie): array
    {
        $config = $this->load($moitie);
        $suites = $config['default']['suites'] ?? null;
        self::assertIsArray($suites, \sprintf('La moitié %s ne rend aucune clé default.suites.', $moitie));

        /* @var array<string, mixed> $suites */
        return $suites;
    }

    /** @return array<mixed> */
    private function load(string $moitie): array
    {
        $this->setHalf($moitie);
        $config = $this->requireHalves();
        self::assertInstanceOf(Config::class, $config, 'behat-moitie.php doit rendre un Behat\Config\Config.');

        return $config->toArray();
    }

    private function requireHalves(): mixed
    {
        self::assertFileExists(self::HALVES, 'backend/behat-moitie.php manque : la CI ne peut pas jouer Behat en deux moitiés.');

        return require self::HALVES;
    }

    /** @return list<string> */
    private function listB(): array
    {
        self::assertTrue(\function_exists('behatMoitieB'), 'behat-moitie.php doit déclarer behatMoitieB(): array.');
        $list = new ReflectionFunction('behatMoitieB')->invoke();
        self::assertIsArray($list);
        self::assertTrue(array_is_list($list), 'behatMoitieB() rend une liste.');
        foreach ($list as $name) {
            self::assertIsString($name);
        }

        /* @var list<string> $list */
        return $list;
    }

    /** @return array<string, mixed> */
    private function distSuites(): array
    {
        $suites = $this->distConfig()['default']['suites'] ?? null;
        self::assertIsArray($suites);

        /* @var array<string, mixed> $suites */
        return $suites;
    }

    /** @return array<mixed> */
    private function distConfig(): array
    {
        $config = require self::DIST;
        self::assertInstanceOf(Config::class, $config);

        return $config->toArray();
    }

    private function setHalf(?string $value): void
    {
        if (null === $value) {
            putenv(self::VAR);
            unset($_ENV[self::VAR], $_SERVER[self::VAR]);

            return;
        }
        putenv(self::VAR . '=' . $value);
        $_ENV[self::VAR] = $value;
        $_SERVER[self::VAR] = $value;
    }
}
