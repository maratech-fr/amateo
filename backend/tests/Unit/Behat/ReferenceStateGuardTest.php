<?php

declare(strict_types=1);

namespace App\Tests\Unit\Behat;

use App\Tests\Behat\ReferenceState;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Promesse : l'état de référence de Behat (copie, suppression, renommage de bases, en
 * superutilisateur) n'efface et ne remplace jamais que la base de Behat et ses quatre copies —
 * jamais `amateo_local`, `amateo_dev`, `postgres` ni la prod — et rien dans l'application ne sait
 * le faire.
 *
 * Tests d'abus sans stack, sur les gardes pures de `App\Tests\Behat\ReferenceState` :
 * - Abus 1 : `refusal()` (les deux connexions, lues en direct) et `serverRefusal()` (la connexion
 *   de maintenance vise le serveur de l'application) ;
 * - Abus 2 : les quatre fabriques de DDL, seul chemin d'un DDL, refusent tout nom hors liste ;
 * - Abus 3 : ni `backend/src` ni `backend/config` ne référencent l'état de référence.
 * Garde jumelle (base de Behat en début de scénario) : `BehatBaseGuardTest`.
 */
final class ReferenceStateGuardTest extends TestCase
{
    private const array NAMES = [
        'amateo_behat',
        'amateo_behat_neuve',
        'amateo_behat_ref_sans_club',
        'amateo_behat_ref_nu',
        'amateo_behat_ref_valide',
    ];

    /** @return iterable<string, array{0: string}> */
    public static function allowedNames(): iterable
    {
        foreach (self::NAMES as $name) {
            yield $name => [$name];
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function forbiddenNames(): iterable
    {
        yield 'base de jeu du fondateur' => ['amateo_local'];
        yield 'bac à sable' => ['amateo_dev'];
        yield 'base de maintenance' => ['postgres'];
        yield 'injection SQL' => ['amateo_behat"; DROP DATABASE amateo_local; --'];
        yield 'modèle hors liste' => ['amateo_behat_ref_autre'];
        yield 'nom vide' => [''];
    }

    /** @return iterable<string, array{0: string}> */
    public static function foreignBases(): iterable
    {
        yield 'bac à sable' => ['amateo_dev'];
        yield 'base de jeu du fondateur' => ['amateo_local'];
        yield 'base de PHPUnit' => ['amateo_test'];
        yield 'prod' => ['amateo'];
        yield 'cible non résolue' => [''];
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function differentServers(): iterable
    {
        yield 'démarrages différents' => ['2026-12-01 08:00:00.123+00', '2026-12-01 09:30:00.456+00'];
        yield 'marque de maintenance vide' => ['2026-12-01 08:00:00.123+00', ''];
        yield 'marque de l\'application vide' => ['', '2026-12-01 08:00:00.123+00'];
        yield 'deux marques vides' => ['', ''];
    }

    /** @return iterable<string, array{0: string}> */
    public static function referenceStateMotifs(): iterable
    {
        yield 'classe' => ['ReferenceState'];
        yield 'modèles' => ['amateo_behat_ref'];
        yield 'copie de restauration' => ['amateo_behat_neuve'];
    }

    // --- Abus 1 : seule amateo_behat se restaure ------------------------------------------------

    public function testTheReferenceStateRunsWhenBothConnectionsAreBehatsBase(): void
    {
        self::assertNull(ReferenceState::refusal('amateo_behat', 'amateo_behat'));
    }

    #[DataProvider('foreignBases')]
    public function testTheDefaultConnectionElsewhereIsRefused(string $db): void
    {
        self::assertSame($this->baseRefusal($db), ReferenceState::refusal($db, 'amateo_behat'));
    }

    #[DataProvider('foreignBases')]
    public function testTheAdminConnectionElsewhereIsRefused(string $db): void
    {
        self::assertSame($this->baseRefusal($db), ReferenceState::refusal('amateo_behat', $db));
    }

    public function testTheMaintenanceConnectionOnTheApplicationsServerIsAccepted(): void
    {
        self::assertNull(ReferenceState::serverRefusal('2026-12-01 08:00:00.123+00', '2026-12-01 08:00:00.123+00'));
    }

    #[DataProvider('differentServers')]
    public function testTheMaintenanceConnectionOnAnotherServerIsRefused(string $appServer, string $maintenanceServer): void
    {
        self::assertSame(
            'état de référence refusé : la connexion de maintenance ne vise pas le serveur de l\'application',
            ReferenceState::serverRefusal($appServer, $maintenanceServer),
        );
    }

    // --- Abus 2 : aucun DDL hors liste ----------------------------------------------------------

    public function testTheClosedListIsExactlyBehatsFiveBases(): void
    {
        self::assertSame(self::NAMES, ReferenceState::NAMES);
    }

    #[DataProvider('allowedNames')]
    public function testEveryFactoryAcceptsBehatsBases(string $name): void
    {
        $other = 'amateo_behat_neuve' === $name ? 'amateo_behat_ref_nu' : 'amateo_behat_neuve';

        foreach ([
            'dropStatement' => ReferenceState::dropStatement($name),
            'terminateStatement' => ReferenceState::terminateStatement($name),
            'createFromTemplateStatement (cible)' => ReferenceState::createFromTemplateStatement($name, $other),
            'createFromTemplateStatement (modèle)' => ReferenceState::createFromTemplateStatement($other, $name),
            'renameStatement (source)' => ReferenceState::renameStatement($name, $other),
            'renameStatement (cible)' => ReferenceState::renameStatement($other, $name),
        ] as $factory => $statement) {
            self::assertStringContainsString($name, $statement, \sprintf('%s doit viser « %s ».', $factory, $name));
        }
    }

    #[DataProvider('forbiddenNames')]
    public function testDropRefusesAnyOtherBase(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReferenceState::dropStatement($name);
    }

    #[DataProvider('forbiddenNames')]
    public function testTerminateRefusesAnyOtherBase(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReferenceState::terminateStatement($name);
    }

    #[DataProvider('forbiddenNames')]
    public function testCreateRefusesAnyOtherTarget(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReferenceState::createFromTemplateStatement($name, 'amateo_behat_ref_nu');
    }

    #[DataProvider('forbiddenNames')]
    public function testCreateRefusesAnyOtherTemplate(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReferenceState::createFromTemplateStatement('amateo_behat_neuve', $name);
    }

    #[DataProvider('forbiddenNames')]
    public function testRenameRefusesAnyOtherSource(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReferenceState::renameStatement($name, 'amateo_behat');
    }

    #[DataProvider('forbiddenNames')]
    public function testRenameRefusesAnyOtherTarget(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReferenceState::renameStatement('amateo_behat_neuve', $name);
    }

    // --- Abus 3 : rien dans l'application ne restaure -------------------------------------------

    #[DataProvider('referenceStateMotifs')]
    public function testTheApplicationNeverReferencesTheReferenceState(string $motif): void
    {
        $backend = \dirname(__DIR__, 3);

        self::assertSame([], $this->filesMentioning($backend . '/src', $motif));
        self::assertSame([], $this->filesMentioning($backend . '/config', $motif));
    }

    /** Témoin positif : le balayage trouve bien chaque motif là où il est (ce fichier). */
    #[DataProvider('referenceStateMotifs')]
    public function testTheScanFindsEachMotifWhereItIs(string $motif): void
    {
        self::assertContains(__FILE__, $this->filesMentioning(__DIR__, $motif));
    }

    private function baseRefusal(string $db): string
    {
        return \sprintf('état de référence refusé : la base visée est « %s », seule amateo_behat peut être restaurée', $db);
    }

    /** @return list<string> fichiers sous $dir qui contiennent $motif */
    private function filesMentioning(string $dir, string $motif): array
    {
        self::assertDirectoryExists($dir);
        $hits = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $motif)) {
                $hits[] = $file->getPathname();
            }
        }

        return $hits;
    }
}
