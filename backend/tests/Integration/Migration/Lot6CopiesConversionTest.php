<?php

declare(strict_types=1);

namespace App\Tests\Integration\Migration;

use App\Entity\PlanVenue;
use App\Plans\PendingChanges;
use App\Plans\PlanStates;
use App\Service\TenantConnectionContext;
use App\Tests\FrozenSchemaDatabaseTrait;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Promesse (lot 6, PR 4, ligne 15 du plan) : après la conversion qui donne au planning de saison une ligne cochée par
 * gymnase, le planning de saison n'annonce aucune modification en attente — la copie de chaque version du planning de
 * saison (`schedule_state.data`) reçoit la même ligne, au même identifiant (`PlanVenue::socleLineId`), et perd la clé
 * `isActive` de ses gymnases (annexe de la v4, point 4 : le gymnase n'a plus que `canSplit` de froid).
 *
 * Cinq cas, tous sur des copies prises AVANT la conversion par la capture d'aujourd'hui, sur la base migrée jusqu'à la
 * PR 3 du lot 6, puis remises à la forme d'avant (`isActive` sur chaque gymnase, comme le code d'avant la rangeait) :
 * la version validée ; la version de travail ; une copie qui porte un gymnase supprimé depuis ; « Charger » une version
 * d'avant ; la comparaison d'une version d'avant avec une version née après. Règle (§6 du plan) : une version sans
 * différence avec l'état vivant avant la conversion n'en a pas après.
 *
 * Base dédiée née du schéma figé d'avant la PR 3b du lot 7 (`tests/Fixtures/lot-7/schema-avant.sql`), décor de la
 * référence 16 (un planning de saison, deux gymnases, une version validée et chargée). Les lignes vivantes, le compte
 * et le cas faussé (un `is_active` faux) : `Lot4MigrationChainTest`. NR de migration de données : obligatoire jusqu'à
 * l'application en production (charte des tests, §2 PHPUnit).
 *
 * Bloquant (step `Blocking suite` de `ci.yml`, `docs/testing/blocking-tests.md`) : le groupe `phase1` est requis.
 */
#[Group('phase1')]
#[Group('integration')]
#[SkipDatabaseRollback]
final class Lot6CopiesConversionTest extends KernelTestCase
{
    use FrozenSchemaDatabaseTrait;

    private const string FROZEN_SCHEMA_FILE = __DIR__ . '/../../Fixtures/lot-7/schema-avant.sql';

    private const string FROZEN_DECOR_FILE = __DIR__ . '/../../Fixtures/lot-7/decor-avant.sql';

    private const string FROZEN_DATABASE_SUFFIX = 'lot6_copies';

    private const string DECOR = 'placement-16-deux-equipes-une-division';

    private const string CLUB = 'c10b0000-0000-4000-8000-000000000001';

    private const string SEASON = '5ea50000-0000-4000-8000-000000000001';

    /** La version du décor : validée (en vigueur) et chargée. */
    private const string VERSION = '5c4e0000-0000-4000-8000-000000000001';

    /** La dernière migration d'avant la PR 4 du lot 6 (les clés étrangères, PR 3). */
    private const string BEFORE_THE_CONVERSION = 'DoctrineMigrations\Version20261213120000';

    /** Un gymnase que seule une copie porte : supprimé depuis la version. */
    private const string GONE_VENUE = 'be0e0000-0000-4000-8000-0000000000d6';

    /**
     * Cas « validé avant » : la version en vigueur, égale à l'état de son plan avant la conversion, n'annonce rien
     * après ; le planning de saison a une ligne cochée par gymnase, la copie la porte au même identifiant, sans
     * `isActive`.
     */
    public function testAVersionValidatedBeforeTheConversionAnnouncesNothingAfter(): void
    {
        $seasonPlan = $this->copiesTakenBeforeTheConversion([self::VERSION]);

        $this->migrateOrFail();

        $lines = $this->assertTheSeasonPlanHasACheckedLinePerVenue($seasonPlan);
        $this->assertTheCopyCarriesTheLines(self::VERSION, $lines);
        $pending = self::getContainer()->get(PendingChanges::class)->of($seasonPlan);
        self::assertSame(['pending' => false, 'hasWorkVersion' => false, 'changes' => [], 'review' => null, 'canApply' => false, 'canRework' => true], $pending, 'après la conversion, le planning de saison n\'annonce aucune modification en attente');
    }

    /**
     * Cas « version de travail d'avant » : une version chargée, non validée, garde sa copie égale à l'état de travail ;
     * après la conversion, rien ne diffère entre elle et le plan, et l'annonce ne compte que la copie de travail.
     */
    public function testAWorkVersionFromBeforeTheConversionAnnouncesNoChangeAfter(): void
    {
        $admin = self::frozenCaseConnection();
        $work = $this->addVersion($admin, '5c4e0000-0000-4000-8000-0000000000e2', 2);
        $admin->executeStatement('UPDATE schedule_plan SET lock_source_schedule_id = ? WHERE season_id = ? AND type = \'SEASON\'', [$work, self::SEASON]);
        $seasonPlan = $this->copiesTakenBeforeTheConversion([self::VERSION, $work]);

        $this->migrateOrFail(thenStripTheStructure: true);

        $lines = $this->assertTheSeasonPlanHasACheckedLinePerVenue($seasonPlan);
        $this->assertTheCopyCarriesTheLines($work, $lines);
        $states = self::getContainer()->get(PlanStates::class);
        self::assertSame([], $states->of($work)->changesTo($states->capture($seasonPlan))->lines(), 'la version de travail d\'avant est égale à son plan après la conversion');
        self::assertSame(['pending' => true, 'hasWorkVersion' => true, 'changes' => [], 'review' => null, 'canApply' => false, 'canRework' => false], self::getContainer()->get(PendingChanges::class)->of($seasonPlan), 'seule la copie de travail est annoncée, aucune famille ne change');
    }

    /**
     * Cas « gymnase supprimé depuis » : une copie qui porte un gymnase disparu se convertit sans s'annuler ; la clé
     * `isActive` quitte aussi la ligne de ce gymnase ; le planning de saison n'annonce rien de plus qu'avant (une
     * ligne dont le gymnase n'existe plus ne compte pas, `PlanStates::withoutDeadReferences`).
     */
    public function testACopyCarryingAVenueDeletedSinceIsConvertedAndAnnouncesNothing(): void
    {
        $seasonPlan = $this->copiesTakenBeforeTheConversion([self::VERSION], withAGoneVenue: true);

        $this->migrateOrFail();

        $lines = $this->assertTheSeasonPlanHasACheckedLinePerVenue($seasonPlan);
        self::assertArrayNotHasKey(self::GONE_VENUE, $lines, 'aucune ligne vivante pour un gymnase qui n\'existe plus');
        $copy = $this->copyOf(self::VERSION);
        self::assertArrayHasKey(self::GONE_VENUE, $copy['Venue'] ?? [], 'témoin : la copie porte toujours le gymnase supprimé depuis');
        self::assertArrayNotHasKey('isActive', $copy['Venue'][self::GONE_VENUE], 'la clé isActive quitte aussi la ligne du gymnase supprimé depuis');
        $this->assertTheCopyCarriesTheLines(self::VERSION, $lines);
        self::assertSame(['pending' => false, 'hasWorkVersion' => false, 'changes' => [], 'review' => null, 'canApply' => false, 'canRework' => true], self::getContainer()->get(PendingChanges::class)->of($seasonPlan), 'le gymnase supprimé depuis n\'est pas une modification en attente');
    }

    /**
     * « Charger » une version d'avant la conversion ne lève pas, et chaque gymnase reste coché au planning de saison.
     */
    public function testLoadingAVersionFromBeforeTheConversionDoesNotFail(): void
    {
        $seasonPlan = $this->copiesTakenBeforeTheConversion([self::VERSION]);
        $this->migrateOrFail();
        $before = $this->assertTheSeasonPlanHasACheckedLinePerVenue($seasonPlan);

        $states = self::getContainer()->get(PlanStates::class);
        $states->restore($seasonPlan, $states->of(self::VERSION));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame($before, $this->assertTheSeasonPlanHasACheckedLinePerVenue($seasonPlan), 'charger la version d\'avant garde chaque ligne de gymnase, cochée, au même identifiant');
    }

    /**
     * La comparaison d'une version d'avant la conversion avec une version née après, sur le même état, est vide.
     */
    public function testComparingAVersionFromBeforeWithOneFromAfterIsEmpty(): void
    {
        $seasonPlan = $this->copiesTakenBeforeTheConversion([self::VERSION]);
        $this->migrateOrFail(thenStripTheStructure: true);
        $lines = $this->assertTheSeasonPlanHasACheckedLinePerVenue($seasonPlan);

        $admin = self::frozenCaseConnection();
        $after = $this->addVersion($admin, '5c4e0000-0000-4000-8000-0000000000e3', 3);
        $states = self::getContainer()->get(PlanStates::class);
        $this->writeCopy($admin, $after, $states->capture($seasonPlan)->toArray());
        $this->assertTheCopyCarriesTheLines($after, $lines);

        $changes = $states->of(self::VERSION)->changesTo($states->of($after));
        self::assertSame([], $changes->lines(), 'une version d\'avant et une version née après, sur le même état, ne diffèrent en rien : ' . json_encode($changes->rows(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    protected function setUp(): void
    {
        $this->setUpFrozenCase(self::DECOR);
    }

    protected function tearDown(): void
    {
        $this->tearDownFrozenCase();
        parent::tearDown();
    }

    /** L'identifiant calculé de la ligne d'un gymnase au planning de saison, écrit ici sans le code (contrat §5). */
    private function expectedLineId(string $seasonPlan, string $venueId): string
    {
        $hash = md5('plan_venue|' . $seasonPlan . '|' . $venueId);

        return \sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
    }

    /**
     * Joue la chaîne jusqu'à la dernière migration d'avant la conversion, capture l'état du planning de saison et
     * l'écrit comme copie de chaque version nommée, dans la forme d'avant : chaque gymnase porte `isActive` (vrai, la
     * mesure 1 du §6 n'en attend aucun faux), aucune ligne de gymnase au planning de saison. Rend le plan de saison.
     *
     * @param list<string> $versions
     */
    private function copiesTakenBeforeTheConversion(array $versions, bool $withAGoneVenue = false): string
    {
        $admin = self::frozenCaseConnection();
        $console = new Application(self::$kernel ?? throw new LogicException('noyau non démarré'));
        $console->setAutoExit(false);
        $output = new BufferedOutput;
        self::assertSame(0, $console->run(new ArrayInput(['command' => 'doctrine:migrations:migrate', 'version' => self::BEFORE_THE_CONVERSION, '--no-interaction' => true]), $output), 'la chaîne se joue jusqu\'à la PR 3 du lot 6 : ' . $output->fetch());

        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = \'SEASON\'', [self::SEASON]);
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_venue WHERE schedule_plan_id = ?', [$seasonPlan]), 'témoin : avant la conversion, aucune ligne de gymnase au planning de saison');
        self::assertSame(2, (int) $admin->fetchOne('SELECT COUNT(*) FROM venue WHERE season_id = ? AND is_active', [self::SEASON]), 'témoin : deux gymnases, actifs');

        self::getContainer()->get(TenantConnectionContext::class)->setClubId(self::CLUB);
        // Lot 11, PR 1 : la capture d'aujourd'hui lit les cases de passerelle, table que ce schéma n'a pas. Le test la pose
        // vide pour la seule capture, puis la retire, et range la passerelle comme le code d'avant la rangeait (famille
        // `TeamLink`, lue par son plan) ; la procédure la convertit (`app:plans:convert-structure-links`, migrateOrFail).
        $admin->executeStatement('CREATE TABLE plan_team_link (id uuid, schedule_plan_id uuid, team_link_id uuid, team_a_id uuid, team_b_id uuid, participates boolean, training_intensity varchar(20))');
        $state = self::getContainer()->get(PlanStates::class)->capture($seasonPlan)->toArray();
        $admin->executeStatement('DROP TABLE plan_team_link');
        unset($state['PlanTeamLink']);
        foreach ($admin->fetchAllAssociative('SELECT id, link_type, team_a_id, team_b_id, training_intensity FROM team_link WHERE schedule_plan_id = ? ORDER BY id', [$seasonPlan]) as $link) {
            $state['TeamLink'][(string) $link['id']] = ['linkType' => $link['link_type'], 'teamAId' => $link['team_a_id'], 'teamBId' => $link['team_b_id'], 'trainingIntensity' => $link['training_intensity']];
        }
        self::assertNotSame([], $state['TeamLink'] ?? [], 'témoin : la copie porte la passerelle du décor, dans la forme d\'avant');
        // Lot 12 : la capture d'aujourd'hui ne porte plus la structure ; le test range les gymnases comme le code d'avant.
        foreach ($admin->fetchAllAssociative('SELECT id, can_split FROM venue WHERE season_id = ? ORDER BY id', [self::SEASON]) as $venue) {
            $state['Venue'][(string) $venue['id']] = ['canSplit' => (bool) $venue['can_split']];
        }
        ksort($state);
        self::assertNotSame([], $state['Venue'] ?? [], 'témoin : la copie porte les gymnases');
        self::assertSame([], $state['PlanVenue'] ?? [], 'témoin : la copie ne porte aucune ligne de gymnase');
        foreach (array_keys($state['Venue']) as $venueId) {
            $state['Venue'][$venueId]['isActive'] = true;
        }
        if ($withAGoneVenue) {
            $state['Venue'][self::GONE_VENUE] = ['canSplit' => false, 'isActive' => true];
        }
        ksort($state['Venue']);
        foreach ($versions as $version) {
            $this->writeCopy($admin, $version, $state);
        }

        return $seasonPlan;
    }

    private function migrateOrFail(bool $thenStripTheStructure = false): void
    {
        [$code, $output] = $this->runFrozenMigrations();
        self::assertSame(0, $code, 'la conversion se joue sur les copies d\'avant : ' . $output);
        // Lot 11, PR 1 : la procédure de mise en production convertit ensuite les passerelles des copies en cases.
        $console = new Application(self::$kernel ?? throw new LogicException('noyau non démarré'));
        $console->setAutoExit(false);
        $converted = new BufferedOutput;
        self::assertSame(0, $console->run(new ArrayInput(['command' => 'app:plans:convert-structure-links', '--no-interaction' => true]), $converted), 'la conversion des passerelles des copies se joue : ' . $converted->fetch());
        // Lot 12, PR 2 : puis elle ôte la structure des copies (la structure se lit en direct, la copie ne garde que le
        // planning). Jouée là seulement où le test compare une copie d'avant à l'état d'aujourd'hui ; les autres cas
        // regardent la copie telle que le lot 6 la laisse.
        if ($thenStripTheStructure) {
            self::assertSame(0, $console->run(new ArrayInput(['command' => 'app:plans:convert-structure-copies', '--no-interaction' => true]), $converted), 'la conversion de la structure des copies se joue : ' . $converted->fetch());
        }
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * Chaque gymnase vivant de la saison a sa ligne au planning de saison, cochée, sans réglage de fermeture, à
     * l'identifiant calculé — le même en SQL et en PHP. Rend les lignes, par gymnase.
     *
     * @return array<string, string> gymnase => identifiant de sa ligne
     */
    private function assertTheSeasonPlanHasACheckedLinePerVenue(string $seasonPlan): array
    {
        $admin = self::frozenCaseConnection();
        $venues = array_map(strval(...), $admin->fetchFirstColumn('SELECT id FROM venue WHERE season_id = ? ORDER BY id', [self::SEASON]));
        $lines = [];
        foreach ($admin->fetchAllAssociative('SELECT id, venue_id, participates, closure_lifted, day_overrides FROM plan_venue WHERE schedule_plan_id = ? ORDER BY venue_id', [$seasonPlan]) as $row) {
            self::assertTrue((bool) $row['participates'], 'chaque ligne du planning de saison naît cochée');
            self::assertFalse((bool) $row['closure_lifted'], 'sans fermeture levée');
            self::assertNull($row['day_overrides'], 'sans masque de jours');
            $lines[(string) $row['venue_id']] = (string) $row['id'];
        }
        self::assertSame($venues, array_keys($lines), 'une ligne par gymnase de la saison au planning de saison, ni plus ni moins');
        foreach ($lines as $venueId => $lineId) {
            self::assertSame($this->expectedLineId($seasonPlan, $venueId), $lineId, 'l\'identifiant de la ligne est calculé : md5 de « plan_venue|<plan>|<gymnase> »');
            self::assertSame($lineId, PlanVenue::socleLineId($seasonPlan, $venueId), 'le même identifiant en PHP');
        }

        return $lines;
    }

    /**
     * La copie de la version porte la ligne de chaque gymnase vivant, au même identifiant, cochée et au défaut ; aucune
     * ligne de gymnase de la copie ne porte plus `isActive`.
     *
     * @param array<string, string> $lines gymnase => identifiant de sa ligne
     */
    private function assertTheCopyCarriesTheLines(string $version, array $lines): void
    {
        $copy = $this->copyOf($version);
        foreach ($lines as $venueId => $lineId) {
            $line = $copy['PlanVenue'][$lineId] ?? null;
            if (\is_array($line)) {
                ksort($line); // l'ordre des clés n'est pas une promesse : la conversion du lot 12 réécrit la copie
            }
            self::assertSame(['closureLifted' => false, 'dayOverrides' => null, 'participates' => true, 'venueId' => $venueId], $line, \sprintf('la copie de %s porte la ligne du gymnase %s, au même identifiant que la ligne vivante', $version, $venueId));
        }
        foreach ($copy['Venue'] ?? [] as $venueId => $row) {
            self::assertIsArray($row);
            self::assertArrayNotHasKey('isActive', $row, \sprintf('la clé isActive quitte le gymnase %s de la copie', $venueId));
        }
    }

    /** Une version du planning de saison, copiée de celle du décor. */
    private function addVersion(Connection $admin, string $id, int $number): string
    {
        $admin->executeStatement(
            'INSERT INTO schedule SELECT * FROM json_populate_record(NULL::schedule, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'version_number\', ?::int))::json FROM schedule s WHERE s.id = ?))',
            [$id, $number, self::VERSION],
        );
        $admin->executeStatement('UPDATE schedule_plan SET last_version_number = GREATEST(last_version_number, ?) WHERE season_id = ? AND type = \'SEASON\'', [$number, self::SEASON]);

        return $id;
    }

    /** @param array<string, mixed> $data */
    private function writeCopy(Connection $admin, string $versionId, array $data): void
    {
        $admin->executeStatement(
            'INSERT INTO schedule_state (id, created_at, updated_at, club_id, season_id, schedule_id, data) VALUES (gen_random_uuid(), now(), now(), ?, ?, ?, ?)'
            . ' ON CONFLICT (schedule_id) DO UPDATE SET data = EXCLUDED.data',
            [self::CLUB, self::SEASON, $versionId, json_encode($data, \JSON_THROW_ON_ERROR)],
        );
    }

    /** @return array<string, mixed> la copie de la version, décodée */
    private function copyOf(string $versionId): array
    {
        $data = self::frozenCaseConnection()->fetchOne('SELECT data FROM schedule_state WHERE schedule_id = ?', [$versionId]);
        self::assertIsString($data, \sprintf('la version %s n\'a plus de copie', $versionId));
        $decoded = json_decode($data, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
