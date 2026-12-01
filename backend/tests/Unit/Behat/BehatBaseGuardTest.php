<?php

declare(strict_types=1);

namespace App\Tests\Unit\Behat;

use App\Tests\Behat\BaseContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Promesse : Behat ne mute jamais que SA base, `amateo_behat` — ni le bac à sable `amateo_dev`, ni
 * la base de jeu du fondateur `amateo_local`, ni la base de PHPUnit `amateo_test`, ni la prod.
 *
 * Test d'abus sur la fonction pure de la garde de début de scénario (`BaseContext::guardSandbox`,
 * qui lit `current_database()` puis lève le refus rendu ici). Le côté shell (les scripts mutateurs
 * refusent `amateo_behat` ; `with-behat-base.sh` n'écrit rien hors de `amateo_behat`) :
 * `backend/scripts/lib/stack-resolve-test.sh`, section G.
 */
final class BehatBaseGuardTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string}>
     */
    public static function foreignBases(): iterable
    {
        yield 'bac à sable' => ['amateo_dev'];
        yield 'base de jeu du fondateur' => ['amateo_local'];
        yield 'base de PHPUnit' => ['amateo_test'];
        yield 'prod' => ['amateo'];
        yield 'cible non résolue' => [''];
    }

    public function testBehatRunsOnItsOwnBase(): void
    {
        self::assertNull(BaseContext::refusalFor('amateo_behat'));
    }

    #[DataProvider('foreignBases')]
    public function testEveryOtherBaseIsRefused(string $db): void
    {
        self::assertNotNull(BaseContext::refusalFor($db), \sprintf('Behat ne doit jamais tourner sur « %s ».', $db));
    }

    public function testTheRefusalNamesTheBaseAndTheWayBack(): void
    {
        self::assertSame(
            'garde Behat : cible refusée « amateo_local » — Behat ne tourne que sur sa base amateo_behat. Lance « make -C backend behat ».',
            BaseContext::refusalFor('amateo_local'),
        );
    }
}
