<?php

declare(strict_types=1);

namespace App\Tests\Unit\Behat;

use App\Tests\Behat\BaseContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Promesse : Behat ne mute jamais que SA base, `amateo_behat` — ni le bac à sable `amateo_dev`, ni
 * la base de jeu du fondateur `amateo_local`, ni la base de PHPUnit `amateo_test`, ni la prod.
 *
 * Test d'abus sur la fonction pure de la garde de début de scénario (`BaseContext::guardSandbox`,
 * qui lit `current_database()` puis lève le refus rendu ici), et sur la garde elle-même, ses deux
 * lectures (connexion par défaut et admin) servies sans stack. Le côté shell (les scripts mutateurs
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

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function foreignConnections(): iterable
    {
        yield 'connexion par défaut ailleurs' => ['amateo_local', 'amateo_behat'];
        yield 'connexion admin ailleurs' => ['amateo_behat', 'amateo_local'];
        yield 'connexion admin non résolue' => ['amateo_behat', ''];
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

    /**
     * La garde de début de scénario lit les DEUX connexions (par défaut et admin, qui traverse la
     * RLS et sert les écritures de mise en place) : une seule hors amateo_behat suffit au refus.
     */
    #[DataProvider('foreignConnections')]
    public function testTheScenarioGuardRefusesWhenEitherConnectionIsElsewhere(string $defaultDb, string $adminDb): void
    {
        $this->expectException(RuntimeException::class);

        $this->contextSeeing($defaultDb, $adminDb)->guardSandbox();
    }

    public function testTheScenarioGuardLetsBehatRunWhenBothConnectionsAreItsOwn(): void
    {
        $this->contextSeeing('amateo_behat', 'amateo_behat')->guardSandbox();

        $this->addToAssertionCount(1);
    }

    public function testTheRefusalNamesTheBaseAndTheWayBack(): void
    {
        self::assertSame(
            'garde Behat : cible refusée « amateo_local » — Behat ne tourne que sur sa base amateo_behat. Lance « make -C backend behat ».',
            BaseContext::refusalFor('amateo_local'),
        );
    }

    /** Un context dont les lectures `current_database()` rendent ces bases, sans stack. */
    private function contextSeeing(string $defaultDb, string $adminDb): BaseContext
    {
        return new class($defaultDb, $adminDb) extends BaseContext {
            public function __construct(private readonly string $defaultDb, private readonly string $adminDb)
            {
                parent::__construct();
            }

            protected function dbalScalar(string $sql, bool $admin = false): string
            {
                return $admin ? $this->adminDb : $this->defaultDb;
            }
        };
    }
}
