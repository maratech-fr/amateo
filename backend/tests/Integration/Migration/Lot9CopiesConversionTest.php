<?php

declare(strict_types=1);

namespace App\Tests\Integration\Migration;

use App\Tests\FrozenSchemaDatabaseTrait;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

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

        $expected = $mandatory;
        $expected['VenueTravelRuleSetting'][self::TRAVEL_RULE]['intensity'] = 'HARD';
        self::assertSame(self::canonical($expected), $this->copyOf($admin, self::VERSION), 'le trajet obligatoire passe à HARD, ses minutes et la contrainte de la copie ne bougent pas');
        self::assertSame(self::canonical($off), $this->copyOf($admin, $other), 'un trajet éteint reste OFF');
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

    /** @return array<mixed> la copie de la version, décodée, clés triées (une conversion en `jsonb` les réordonne) */
    private function copyOf(Connection $admin, string $versionId): array
    {
        $data = $admin->fetchOne('SELECT data FROM schedule_state WHERE schedule_id = ?', [$versionId]);
        self::assertIsString($data, \sprintf('la version %s n\'a plus de copie', $versionId));
        $decoded = json_decode($data, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return self::canonical($decoded);
    }
}
