<?php

declare(strict_types=1);

namespace App\Tests\Integration\Migration;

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
 * Promesse (lot 9, plan §6) : la copie du froid d'une version (`schedule_state.data`) suit les conversions du lot, si
 * bien qu'une version sans différence avec l'état vivant avant la migration n'en a pas après, et que « Charger » ne
 * réécrit jamais un mot que le code ne lit plus.
 *
 * PR 2, un seul vocabulaire d'intensité (ligne 8 du plan) : dans chaque copie, la passerelle obligatoire
 * (`TeamLink.trainingIntensity`) et le trajet obligatoire (`VenueTravelRuleSetting.intensity`) passent de `MANDATORY`
 * à `HARD`, comme leurs lignes vivantes ; tout le reste de la copie est intact (cran souhaité ou éteint, minutes,
 * autres familles, ligne d'une passerelle supprimée depuis).
 *
 * PR 3, le trajet rejoint les réglages de règles (ligne 14 du plan) : la règle de trajet de chaque copie devient la ligne
 * `travelTime` des réglages de règles du plan de sa version (`ImplicitRuleSetting`), la famille du réglage par saison
 * disparaît des copies.
 *
 * PR 6, jour de match et gymnase imposé : un seul porteur (ligne 41 du plan) : la clé `forcedVenueId` quitte les lignes
 * d'équipe de chaque copie, comme sa colonne quitte l'équipe.
 *
 * Base dédiée née du schéma figé d'avant la PR 3b du lot 7 (`tests/Fixtures/lot-7/schema-avant.sql`, qui porte déjà
 * `schedule_state`), décor de la référence 16 (une version, une passerelle souhaitée), copies écrites à la main dans
 * ce schéma, puis `doctrine:migrations:migrate`. La conversion des lignes vivantes et le refus d'une valeur hors liste :
 * `Lot4MigrationChainTest`. NR de migration de données : obligatoire jusqu'à l'application en production (charte des
 * tests, §2 PHPUnit).
 */
#[Group('integration')]
#[SkipDatabaseRollback]
final class Lot9CopiesConversionTest extends KernelTestCase
{
    use FrozenSchemaDatabaseTrait;

    private const string FROZEN_SCHEMA_FILE = __DIR__ . '/../../Fixtures/lot-7/schema-avant.sql';

    private const string FROZEN_DECOR_FILE = __DIR__ . '/../../Fixtures/lot-7/decor-avant.sql';

    private const string FROZEN_DATABASE_SUFFIX = 'lot9_copies';

    private const string DECOR = 'placement-16-deux-equipes-une-division';

    private const string CLUB = 'c10b0000-0000-4000-8000-000000000001';

    private const string SEASON = '5ea50000-0000-4000-8000-000000000001';

    /** La version du décor. */
    private const string VERSION = '5c4e0000-0000-4000-8000-000000000001';

    /** La passerelle du décor, U13 F – U15 M. */
    private const string LINK = '11c00000-0000-4000-8000-000000000001';

    /** Une passerelle que seule la copie porte (supprimée depuis). */
    private const string GONE_LINK = '11c00000-0000-4000-8000-0000000000d1';

    private const string TRAVEL_RULE = '7a7e5e70-0000-4000-8000-0000000000c1';

    /** Un plan de vacances ajouté au décor (PR 3), et sa règle de bien-être. */
    private const string HOLIDAY_PLAN = 'e1a50000-0000-4000-8000-0000000000c3';

    private const string HOLIDAY_RULE = '1a1e0000-0000-4000-8000-0000000000c4';

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function canonical(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, \SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (\is_array($item)) {
                $value[$key] = self::canonical($item);
            }
        }

        return $value;
    }

    /**
     * Cas « passerelle » : la passerelle obligatoire, vivante et dans la copie, passe à `HARD` des deux côtés — la copie
     * reste égale à l'état vivant ; la passerelle souhaitée et celle que seule la copie porte gardent leur cran et leurs
     * autres champs.
     */
    public function testABridgeCopyFollowsItsLiveRowFromMandatoryToHard(): void
    {
        $admin = self::frozenCaseConnection();
        $admin->executeStatement('UPDATE team_link SET training_intensity = \'MANDATORY\' WHERE id = ?', [self::LINK]);
        $copy = ['TeamLink' => [
            self::LINK => ['linkType' => 'NOT_SIMULTANEOUS', 'teamAId' => '7ea00000-0000-4000-8000-000000000001', 'teamBId' => '7ea00000-0000-4000-8000-000000000002', 'trainingIntensity' => 'MANDATORY'],
            self::GONE_LINK => ['linkType' => 'BACK_TO_BACK', 'teamAId' => '7ea00000-0000-4000-8000-000000000002', 'teamBId' => '7ea00000-0000-4000-8000-000000000003', 'trainingIntensity' => 'PREFERRED'],
        ]];
        $this->writeCopy($admin, self::VERSION, $copy);

        $this->migrateOrFail();

        $expected = $copy;
        $expected['TeamLink'][self::LINK]['trainingIntensity'] = 'HARD';
        self::assertSame(self::canonical($expected), $this->copyOf($admin, self::VERSION), 'dans la copie, seule la passerelle obligatoire change : MANDATORY → HARD');
        self::assertSame('HARD', $admin->fetchOne('SELECT training_intensity FROM team_link WHERE id = ?', [self::LINK]), 'la ligne vivante est rangée HARD, comme sa copie : aucune différence née de la conversion');
    }

    /**
     * Cas « trajet » : le trajet obligatoire de la copie passe à `HARD`, battement et temps par défaut gardés ; un
     * trajet éteint dans une autre copie reste `OFF` ; la contrainte `HARD` de la même copie ne bouge pas.
     */
    public function testATravelRuleCopyGoesFromMandatoryToHardAndNothingElseMoves(): void
    {
        $admin = self::frozenCaseConnection();
        $other = $this->addVersion($admin);
        $mandatory = [
            'VenueTravelRuleSetting' => [self::TRAVEL_RULE => ['defaultMinutes' => 15, 'intensity' => 'MANDATORY', 'toleranceMinutes' => 10]],
            'Constraint' => ['c0570000-0000-4000-8000-0000000000c1' => ['config' => ['minStartTime' => '20:30'], 'family' => 'TIME', 'isActive' => true, 'ruleType' => 'HARD', 'scope' => 'TEAM', 'scopeTargetId' => '7ea00000-0000-4000-8000-000000000003']],
        ];
        $off = ['VenueTravelRuleSetting' => [self::TRAVEL_RULE => ['defaultMinutes' => 20, 'intensity' => 'OFF', 'toleranceMinutes' => 20]]];
        $this->writeCopy($admin, self::VERSION, $mandatory);
        $this->writeCopy($admin, $other, $off);

        $this->migrateOrFail();

        // Depuis la PR 3, la règle de trajet de la copie est sa ligne `travelTime` des réglages de règles (même identifiant).
        $copy = $this->copyOf($admin, self::VERSION);
        self::assertSame([self::TRAVEL_RULE => ['intensity' => 'HARD', 'toleranceMinutes' => 10, 'defaultMinutes' => 15]], $this->travelRowsOf($copy), 'le trajet obligatoire passe à HARD, ses minutes ne bougent pas');
        self::assertSame(self::canonical(['Constraint' => $mandatory['Constraint']]), array_diff_key($copy, array_flip(['ImplicitRuleSetting'])), 'la contrainte de la copie ne bouge pas, rien d\'autre n\'y entre');
        self::assertSame([self::TRAVEL_RULE => ['intensity' => 'OFF', 'toleranceMinutes' => 20, 'defaultMinutes' => 20]], $this->travelRowsOf($this->copyOf($admin, $other)), 'un trajet éteint reste OFF');
    }

    /**
     * Lot 9, PR 3, cas « trajet par plan » (ligne 14 du plan) : la règle de trajet de chaque copie devient la ligne
     * `travelTime` du plan de sa version, à l'identifiant de la ligne vivante de ce plan et aux valeurs que la copie
     * portait. Une version du planning de saison garde l'identifiant de la ligne de la saison ; une version de vacances
     * prend celui de la ligne née pour leur plan. Une copie égale à l'état vivant avant la migration l'est donc après ;
     * la famille du réglage par saison n'y est plus ; les règles de bien-être de la copie des vacances ne bougent pas.
     */
    public function testEachCopyGetsTheTravelLineOfItsOwnPlan(): void
    {
        $admin = self::frozenCaseConnection();
        $admin->executeStatement(
            'INSERT INTO venue_travel_rule_setting (id, version, created_at, updated_at, club_id, season_id, intensity, tolerance_minutes, default_minutes) VALUES (?, 1, now(), now(), ?, ?, \'MANDATORY\', 10, 15)',
            [self::TRAVEL_RULE, self::CLUB, self::SEASON],
        );
        $holidayVersion = $this->addHolidayPlanWithAVersion($admin);
        $travel = ['defaultMinutes' => 15, 'intensity' => 'MANDATORY', 'toleranceMinutes' => 10];
        $holidayWellbeing = [self::HOLIDAY_RULE => ['intensity' => 'HARD', 'params' => null, 'ruleKey' => 'coachRestDay']];
        $this->writeCopy($admin, self::VERSION, ['VenueTravelRuleSetting' => [self::TRAVEL_RULE => $travel]]);
        $this->writeCopy($admin, $holidayVersion, ['ImplicitRuleSetting' => $holidayWellbeing, 'VenueTravelRuleSetting' => [self::TRAVEL_RULE => $travel]]);

        $this->migrateOrFail();

        $hard = ['intensity' => 'HARD', 'toleranceMinutes' => 10, 'defaultMinutes' => 15];
        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = \'SEASON\'', [self::SEASON]);
        $holidayLine = (string) $admin->fetchOne('SELECT id FROM implicit_rule_setting WHERE schedule_plan_id = ? AND rule_key = \'travelTime\'', [self::HOLIDAY_PLAN]);
        self::assertNotSame('', $holidayLine, 'témoin : le plan des vacances a reçu sa ligne de trajet');
        self::assertSame(self::TRAVEL_RULE, $admin->fetchOne('SELECT id FROM implicit_rule_setting WHERE schedule_plan_id = ? AND rule_key = \'travelTime\'', [$seasonPlan]), 'témoin : la ligne de la saison garde son identifiant');

        $seasonCopy = $this->copyOf($admin, self::VERSION);
        self::assertArrayNotHasKey('VenueTravelRuleSetting', $seasonCopy, 'la copie du planning de saison ne porte plus le réglage par saison');
        self::assertSame([self::TRAVEL_RULE => $hard], $this->travelRowsOf($seasonCopy), 'la copie du planning de saison porte la ligne de la saison, à son identifiant');

        $holidayCopy = $this->copyOf($admin, $holidayVersion);
        self::assertArrayNotHasKey('VenueTravelRuleSetting', $holidayCopy, 'la copie des vacances ne porte plus le réglage par saison');
        self::assertSame([$holidayLine => $hard], $this->travelRowsOf($holidayCopy), 'la copie des vacances porte la ligne de leur plan, à son identifiant, aux valeurs de la copie');
        self::assertSame(self::canonical($holidayWellbeing), array_diff_key($holidayCopy['ImplicitRuleSetting'] ?? [], [$holidayLine => true]), 'les règles de bien-être de la copie des vacances ne bougent pas');
    }

    /**
     * Lot 9, PR 3 (plan §6, règle « une version sans différence avant la conversion n'en a pas après ») : la copie d'une
     * version du planning de saison, égale à l'état de son plan juste avant la conversion du trajet (prise par la
     * capture, la règle de trajet de la saison ajoutée comme le code d'avant la rangeait), n'annonce aucun changement
     * une fois la conversion jouée : ni la règle de trajet, ni une famille dont la conversion aurait réordonné les clés.
     *
     * La capture d'aujourd'hui lit les règles et les passerelles par leur plan (chantier « bulle », PR 3a), colonne que le
     * schéma d'avant la conversion n'a pas : le test la pose à la main pour la seule capture, remplie du planning de saison
     * comme la PR 3a la remplira, puis la retire avant de jouer la suite de la chaîne. La colonne n'est jamais du froid
     * (`PlanStates::NEVER_COLD`) : la copie écrite n'en porte rien.
     */
    public function testAVersionEqualToItsPlanBeforeTheConversionAnnouncesNothingAfter(): void
    {
        $admin = self::frozenCaseConnection();
        $admin->executeStatement(
            'INSERT INTO venue_travel_rule_setting (id, version, created_at, updated_at, club_id, season_id, intensity, tolerance_minutes, default_minutes) VALUES (?, 1, now(), now(), ?, ?, \'MANDATORY\', 10, 15)',
            [self::TRAVEL_RULE, self::CLUB, self::SEASON],
        );
        $console = new Application(self::$kernel ?? throw new LogicException('noyau non démarré'));
        $console->setAutoExit(false);
        $output = new BufferedOutput;
        self::assertSame(0, $console->run(new ArrayInput(['command' => 'doctrine:migrations:migrate', 'version' => 'DoctrineMigrations\Version20261207120000', '--no-interaction' => true]), $output), 'la chaîne se joue jusqu\'à la PR 2 : ' . $output->fetch());

        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = \'SEASON\'', [self::SEASON]);
        foreach (['"constraint"', 'team_link'] as $table) {
            $admin->executeStatement(\sprintf('ALTER TABLE %s ADD COLUMN schedule_plan_id uuid', $table));
            $admin->executeStatement(\sprintf('UPDATE %s r SET schedule_plan_id = p.id FROM schedule_plan p WHERE p.season_id = r.season_id AND p.type = \'SEASON\'', $table));
        }
        self::getContainer()->get(TenantConnectionContext::class)->setClubId(self::CLUB);
        $states = self::getContainer()->get(PlanStates::class);
        // Lot 11, PR 1 : la capture d'aujourd'hui lit aussi les cases de passerelle, posées vides pour la seule capture ;
        // la passerelle est rangée comme le code d'avant la rangeait (famille `TeamLink`).
        $admin->executeStatement('CREATE TABLE plan_team_link (id uuid, schedule_plan_id uuid, team_link_id uuid, team_a_id uuid, team_b_id uuid, participates boolean, training_intensity varchar(20))');
        $before = $states->capture($seasonPlan)->toArray();
        $admin->executeStatement('DROP TABLE plan_team_link');
        unset($before['PlanTeamLink']);
        foreach ($admin->fetchAllAssociative('SELECT id, link_type, team_a_id, team_b_id, training_intensity FROM team_link WHERE schedule_plan_id = ? ORDER BY id', [$seasonPlan]) as $link) {
            $before['TeamLink'][(string) $link['id']] = ['linkType' => $link['link_type'], 'teamAId' => $link['team_a_id'], 'teamBId' => $link['team_b_id'], 'trainingIntensity' => $link['training_intensity']];
        }
        foreach (['"constraint"', 'team_link'] as $table) {
            $admin->executeStatement(\sprintf('ALTER TABLE %s DROP COLUMN schedule_plan_id', $table));
        }
        self::assertNotSame([], array_filter($before), 'témoin : la copie porte des lignes froides');
        self::assertNotSame([], $before['TeamLink'] ?? [], 'témoin : la copie porte la passerelle du décor, lue par son plan');
        $before['VenueTravelRuleSetting'] = [self::TRAVEL_RULE => ['defaultMinutes' => 15, 'intensity' => 'HARD', 'toleranceMinutes' => 10]];
        ksort($before);
        $this->writeCopy($admin, self::VERSION, $before);

        $this->migrateOrFail();
        // Lot 11, PR 1 : la procédure convertit la passerelle de la copie en case (plan §4, ordre de mise en production).
        self::assertSame(0, $this->console(['command' => 'app:plans:convert-structure-links']), 'la conversion des passerelles des copies se joue');

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $changes = $states->of(self::VERSION)->changesTo($states->capture($seasonPlan));
        self::assertSame([], $changes->lines(), 'la version égale à son plan avant la conversion n\'annonce aucun changement après : ' . json_encode($changes->rows(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * Cas « gymnase imposé » (lot 9, PR 6, ligne 41 du plan) : la clé `forcedVenueId` quitte chaque ligne d'équipe de
     * chaque copie, qu'elle désigne un gymnase (limite 14 : une copie d'une base de travail le perd) ou qu'elle soit
     * nulle ; les autres champs froids de l'équipe et les autres familles restent tels quels.
     */
    public function testEachTeamCopyLosesItsForcedVenue(): void
    {
        $admin = self::frozenCaseConnection();
        $team = ['gender' => 'F', 'level' => 'DEPARTEMENTAL', 'priorityTierId' => 1, 'sportCategoryId' => 'ca7e0000-0000-4000-8000-000000000013'];
        $copy = [
            'Team' => [
                '7ea00000-0000-4000-8000-000000000001' => $team + ['forcedVenueId' => 'be0e0000-0000-4000-8000-000000000001'],
                '7ea00000-0000-4000-8000-000000000002' => $team + ['forcedVenueId' => null],
            ],
            'TeamLink' => [
                self::LINK => ['linkType' => 'NOT_SIMULTANEOUS', 'teamAId' => '7ea00000-0000-4000-8000-000000000001', 'teamBId' => '7ea00000-0000-4000-8000-000000000002', 'trainingIntensity' => 'PREFERRED'],
            ],
        ];
        $this->writeCopy($admin, self::VERSION, $copy);

        $this->migrateOrFail();

        $expected = $copy;
        unset($expected['Team']['7ea00000-0000-4000-8000-000000000001']['forcedVenueId'], $expected['Team']['7ea00000-0000-4000-8000-000000000002']['forcedVenueId']);
        self::assertSame(self::canonical($expected), $this->copyOf($admin, self::VERSION), 'seule la clé du gymnase imposé quitte les équipes de la copie');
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

    /**
     * Un plan de vacances de la saison du décor, avec sa règle de bien-être (la mesure 5 n'en attend aucun sans) et une
     * version ; rend la version.
     */
    private function addHolidayPlanWithAVersion(Connection $admin): string
    {
        $admin->executeStatement(
            'INSERT INTO schedule_plan SELECT * FROM json_populate_record(NULL::schedule_plan, (SELECT (row_to_json(p)::jsonb || jsonb_build_object(\'id\', ?::text, \'type\', \'HOLIDAY\', \'name\', \'Vacances de Noël\', \'calendar_entry_id\', NULL, \'chosen_schedule_id\', NULL, \'lock_source_schedule_id\', NULL, \'last_version_number\', 1))::json FROM schedule_plan p WHERE p.season_id = ? AND p.type = \'SEASON\'))',
            [self::HOLIDAY_PLAN, self::SEASON],
        );
        $admin->executeStatement(
            'INSERT INTO implicit_rule_setting (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, rule_key, intensity, params) VALUES (?, 1, now(), now(), ?, ?, ?, \'coachRestDay\', \'HARD\', NULL)',
            [self::HOLIDAY_RULE, self::CLUB, self::SEASON, self::HOLIDAY_PLAN],
        );
        $id = '5c4e0000-0000-4000-8000-0000000000c3';
        $admin->executeStatement(
            'INSERT INTO schedule SELECT * FROM json_populate_record(NULL::schedule, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'schedule_plan_id\', ?::text, \'version_number\', 1))::json FROM schedule s WHERE s.id = ?))',
            [$id, self::HOLIDAY_PLAN, self::VERSION],
        );

        return $id;
    }

    /**
     * Les lignes de trajet d'une copie (la ligne `travelTime` des réglages de règles), par identifiant, valeurs
     * résolues (clé absente = 20).
     *
     * @param array<mixed> $copy
     *
     * @return array<string, array{intensity: string, toleranceMinutes: int, defaultMinutes: int}>
     */
    private function travelRowsOf(array $copy): array
    {
        $rows = [];
        foreach ($copy['ImplicitRuleSetting'] ?? [] as $id => $row) {
            if (!\is_array($row) || 'travelTime' !== ($row['ruleKey'] ?? null)) {
                continue;
            }
            $params = \is_array($row['params'] ?? null) ? $row['params'] : [];
            $rows[(string) $id] = ['intensity' => (string) $row['intensity'], 'toleranceMinutes' => (int) ($params['toleranceMinutes'] ?? 20), 'defaultMinutes' => (int) ($params['defaultMinutes'] ?? 20)];
        }

        return $rows;
    }

    /** @param array<string, mixed> $input */
    private function console(array $input): int
    {
        $console = new Application(self::$kernel ?? throw new LogicException('noyau non démarré'));
        $console->setAutoExit(false);

        return $console->run(new ArrayInput([...$input, '--no-interaction' => true]), new BufferedOutput);
    }

    private function migrateOrFail(): void
    {
        [$code, $output] = $this->runFrozenMigrations();
        self::assertSame(0, $code, 'les migrations se jouent sur le décor d\'avant : ' . $output);
    }

    /** Une seconde version du plan de la première, pour porter une seconde copie. */
    private function addVersion(Connection $admin): string
    {
        $id = '5c4e0000-0000-4000-8000-0000000000c2';
        $admin->executeStatement(
            'INSERT INTO schedule SELECT * FROM json_populate_record(NULL::schedule, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'version_number\', 2))::json FROM schedule s WHERE s.id = ?))',
            [$id, self::VERSION],
        );

        return $id;
    }

    /** @param array<string, array<string, array<string, mixed>>> $data */
    private function writeCopy(Connection $admin, string $versionId, array $data): void
    {
        $admin->executeStatement(
            'INSERT INTO schedule_state (id, created_at, updated_at, club_id, season_id, schedule_id, data) VALUES (gen_random_uuid(), now(), now(), ?, ?, ?, ?)',
            [self::CLUB, self::SEASON, $versionId, json_encode($data, \JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * La copie de la version, décodée, clés triées (une conversion en `jsonb` les réordonne), sans la famille `PlanVenue` :
     * la chaîne joue aussi la conversion du lot 6 (PR 4), qui donne à la copie d'une version de planning de saison la ligne
     * de chaque gymnase — prouvé par `Lot6CopiesConversionTest`, hors du sujet de ce test.
     *
     * @return array<mixed>
     */
    private function copyOf(Connection $admin, string $versionId): array
    {
        $data = $admin->fetchOne('SELECT data FROM schedule_state WHERE schedule_id = ?', [$versionId]);
        self::assertIsString($data, \sprintf('la version %s n\'a plus de copie', $versionId));
        $decoded = json_decode($data, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        unset($decoded['PlanVenue']);

        return self::canonical($decoded);
    }
}
