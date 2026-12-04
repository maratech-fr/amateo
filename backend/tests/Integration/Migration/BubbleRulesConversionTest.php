<?php

declare(strict_types=1);

namespace App\Tests\Integration\Migration;

use App\Entity\Constraint;
use App\Plans\PlanComposition;
use App\Plans\PlanStates;
use App\Service\PeriodConstraintSelector;
use App\Tests\EngineRequestDecorTrait;
use App\Tests\EngineRequestRunnerTrait;
use App\Tests\FrozenSchemaDatabaseTrait;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Promesse (chantier « Les plannings dans leur bulle », PR 3b, lignes 21 et 35 du plan, ADR-0008) : le jour de la
 * conversion, chaque plan de période reçoit sa copie des règles permanentes et des passerelles en vigueur, avec la coche
 * qu'il portait, et chaque règle « garder ses créneaux de saison » reçoit la photo du jour ; la demande de chaque période
 * est identique ; une base non convertie lève au lieu de se générer sans règles ; la commande s'arrête sans rien écrire
 * sur une base qu'elle ne sait pas convertir.
 *
 * Base dédiée née du schéma figé d'avant le lot 4 (`tests/Fixtures/lot-4/schema-avant.sql`) et du décor des références
 * écrit dans ce schéma (`tests/Fixtures/lot-4/decor-avant.sql`), puis toutes les migrations : l'état d'une base d'avant la
 * PR 3b (lignes `plan_constraint`, règles et passerelles au seul planning de saison, règle « garder » sans photo). Les
 * écarts propres à un cas (règle modifiée ou supprimée en attente, ligne manquante…) sont posés en SQL de pointage, comme
 * une base réelle les porterait. Puis la procédure : `app:plans:capture-version-states`, `app:plans:convert-period-rules`.
 * La chaîne complète des références (migrations, capture, commande) : `Lot4MigrationChainTest`.
 *
 * NR de migration de données : obligatoire jusqu'à l'application en production (charte des tests, §2 PHPUnit).
 * Non bloquant (le plan le dit, §12).
 */
#[Group('integration')]
#[SkipDatabaseRollback]
final class BubbleRulesConversionTest extends KernelTestCase
{
    use EngineRequestDecorTrait;
    use EngineRequestRunnerTrait;
    use FrozenSchemaDatabaseTrait;

    private const string FROZEN_SCHEMA_FILE = __DIR__ . '/../../Fixtures/lot-4/schema-avant.sql';

    private const string FROZEN_DECOR_FILE = __DIR__ . '/../../Fixtures/lot-4/decor-avant.sql';

    private const string FROZEN_DATABASE_SUFFIX = 'bulle_conversion';

    private const string COMMAND = 'app:plans:convert-period-rules';

    /** Une fermeture née du socle (version de période 11), la règle datée « garder ses créneaux » des U13 (5). */
    private const string CLOSURE_DECOR = 'periode-3-generation-sur-place-verrou-garder-creneaux';

    /** Des vacances réglées (version 31) : la règle de club 31 décochée, la règle 2 cochée. */
    private const string HOLIDAY_DECOR = 'periode-12-vacances-reglages';

    private const string HOLIDAY_VERSION = '5c4e0000-0000-4000-8000-000000000031';

    private const string RULE_TIME_U13 = 'c0570000-0000-4000-8000-000000000001';

    private const string RULE_DAY_U15 = 'c0570000-0000-4000-8000-000000000002';

    /** La règle datée « garder ses créneaux de saison » des U13, sur la fermeture. */
    private const string RULE_KEEP_U13 = 'c0570000-0000-4000-8000-000000000005';

    /** Une règle datée de jours (U15), sur la fermeture. */
    private const string RULE_DATED_DAY = 'c0570000-0000-4000-8000-000000000006';

    private const string RULE_CLUB_31 = 'c0570000-0000-4000-8000-000000000031';

    /** Le jour du club à l'horloge épinglée du décor (`ER_TODAY`). */
    private const string CONVERSION_DAY = '2026-01-05';

    private bool $opened = false;

    /**
     * Ligne 21, cas 1 : une règle modifiée dans le planning de saison et pas encore validée est copiée avec son contenu
     * en vigueur, pas avec la modification en attente.
     */
    public function testARuleModifiedPendingValidationIsCopiedWithItsContentInForce(): void
    {
        $admin = $this->openMigratedAndCaptured(self::CLOSURE_DECOR);
        $inForce = (string) $admin->fetchOne('SELECT config FROM "constraint" WHERE id = ?', [self::RULE_TIME_U13]);
        $admin->executeStatement('UPDATE "constraint" SET config = ? WHERE id = ?', ['{"minStartTime":"21:45"}', self::RULE_TIME_U13]);
        self::assertNotSame($this->decoded($inForce), $this->decoded((string) $admin->fetchOne('SELECT config FROM "constraint" WHERE id = ?', [self::RULE_TIME_U13])), 'témoin : la règle vivante diffère de la règle en vigueur');

        [$code, $output] = $this->convert();

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        $copy = $this->copiesOf($admin, $this->closurePlan($admin))[self::RULE_TIME_U13] ?? null;
        self::assertNotNull($copy, 'la règle modifiée en attente est copiée dans la fermeture');
        self::assertSame($this->decoded($inForce), $this->decoded((string) $copy['config']), 'la copie porte le contenu en vigueur, pas la modification en attente');
    }

    /**
     * Ligne 21, cas 2 : une règle supprimée du planning de saison et pas encore validée reste en vigueur ; elle est copiée
     * sous le nom de sa nature (la copie de la version ne porte pas son nom), avec son contenu en vigueur.
     */
    public function testARuleDeletedPendingValidationIsCopiedUnderTheNameOfItsNature(): void
    {
        $admin = $this->openMigratedAndCaptured(self::CLOSURE_DECOR);
        $config = (string) $admin->fetchOne('SELECT config FROM "constraint" WHERE id = ?', [self::RULE_DAY_U15]);
        $admin->executeStatement('DELETE FROM "constraint" WHERE id = ?', [self::RULE_DAY_U15]);
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_constraint WHERE schedule_plan_id = ? AND constraint_id = ?', [$this->closurePlan($admin), self::RULE_DAY_U15]), 'témoin : la ligne de la fermeture attend la validation');

        [$code, $output] = $this->convert();

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        $copy = $this->copiesOf($admin, $this->closurePlan($admin))[self::RULE_DAY_U15] ?? null;
        self::assertNotNull($copy, 'la règle supprimée en attente est copiée dans la fermeture');
        self::assertSame('Règle de jours', $copy['name'], 'la copie porte le nom de sa nature');
        self::assertSame($this->decoded($config), $this->decoded((string) $copy['config']), 'la copie porte le contenu en vigueur');
    }

    /**
     * Ligne 21, cas 3 : une règle vivante sur une équipe créée depuis la validation est en vigueur (elle se lit avec son
     * équipe) ; elle est copiée, avec la coche de sa ligne (décochée : posée après la naissance de la fermeture).
     */
    public function testALiveRuleOnATeamCreatedSinceIsCopied(): void
    {
        $admin = $this->openMigratedAndCaptured(self::CLOSURE_DECOR);
        $plan = $this->closurePlan($admin);
        $team = '7ea00000-0000-4000-8000-0000000000b3';
        $rule = 'c0570000-0000-4000-8000-0000000000b3';
        $admin->executeStatement(
            'INSERT INTO team SELECT * FROM json_populate_record(NULL::team, (SELECT (row_to_json(t)::jsonb || jsonb_build_object(\'id\', ?::text, \'name\', \'U11 M\', \'created_at\', now()))::json FROM team t WHERE t.id = ?))',
            [$team, self::ER_TEAM_U13],
        );
        $admin->executeStatement(
            'INSERT INTO plan_team SELECT (json_populate_record(NULL::plan_team, (row_to_json(l)::jsonb || jsonb_build_object(\'id\', gen_random_uuid()::text, \'team_id\', ?::text, \'participates\', l.schedule_plan_id = ?))::json)).* FROM plan_team l WHERE l.team_id = ?',
            [$team, $this->seasonPlan($admin), self::ER_TEAM_U13],
        );
        $admin->executeStatement(
            'INSERT INTO "constraint" SELECT * FROM json_populate_record(NULL::"constraint", (SELECT (row_to_json(c)::jsonb || jsonb_build_object(\'id\', ?::text, \'scope_target_id\', ?::text, \'created_at\', now()))::json FROM "constraint" c WHERE c.id = ?))',
            [$rule, $team, self::RULE_TIME_U13],
        );
        $admin->executeStatement(
            'INSERT INTO plan_constraint (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, constraint_id, applies) VALUES (gen_random_uuid(), 1, now(), now(), ?, ?, ?, ?, false)',
            [self::ER_CLUB, self::ER_SEASON, $plan, $rule],
        );

        [$code, $output] = $this->convert();

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        $copy = $this->copiesOf($admin, $plan)[$rule] ?? null;
        self::assertNotNull($copy, 'la règle vivante sur une équipe créée depuis est copiée');
        self::assertSame($team, $copy['scope_target_id'], 'la copie vise la nouvelle équipe');
        self::assertFalse((bool) $copy['is_active'], 'la copie porte la coche de sa ligne : décochée');
    }

    /**
     * Ligne 21, cas 4 : une règle éteinte dans le planning de saison mais cochée dans une période est copiée décochée
     * (coche = la ligne ET la case de la règle) ; la demande de la période ne l'émet plus.
     */
    public function testARuleSwitchedOffButTickedInThePeriodIsCopiedUnticked(): void
    {
        $admin = $this->openMigrated(self::HOLIDAY_DECOR);
        $admin->executeStatement('UPDATE "constraint" SET is_active = false WHERE id = ?', [self::RULE_DAY_U15]);
        $this->captureOrFail();
        $plan = $this->holidayPlan($admin);
        self::assertTrue((bool) $admin->fetchOne('SELECT applies FROM plan_constraint WHERE schedule_plan_id = ? AND constraint_id = ?', [$plan, self::RULE_DAY_U15]), 'témoin : la règle éteinte est cochée dans les vacances');

        [$code, $output] = $this->convert();

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        $copy = $this->copiesOf($admin, $plan)[self::RULE_DAY_U15] ?? null;
        self::assertNotNull($copy, 'la règle éteinte est copiée');
        self::assertFalse((bool) $copy['is_active'], 'sa copie est décochée : la case de la règle est éteinte');
    }

    /**
     * Ligne 21, cas 5 : après la conversion, chaque règle permanente en vigueur a sa copie dans le plan de période
     * (identifiant `Constraint::copyId`, source dans `copied_from_id`, coche = la ligne ET la case de la règle), les lignes
     * converties sont supprimées, et le planning de saison n'annonce aucune modification.
     *
     * Lot 11, PR 1 (plan §4, retrait dans `ConvertPeriodRulesCommand`) : la conversion des règles ne lit ni n'écrit plus
     * de passerelle — ni ligne `team_link`, ni case `plan_team_link` (les cases sont celles de la migration), ni famille
     * `TeamLink` dans une copie de version. Les cases des passerelles : `Lot11StructureLinksConversionTest`.
     */
    public function testEveryRuleInForceIsCopiedNoLinkIsTouchedAndTheSeasonPlanAnnouncesNothing(): void
    {
        $admin = $this->openMigratedAndCaptured(self::HOLIDAY_DECOR);
        $plan = $this->holidayPlan($admin);
        $seasonPlan = $this->seasonPlan($admin);
        $expected = [];
        foreach ($admin->fetchAllAssociative('SELECT l.constraint_id, l.applies, c.is_active FROM plan_constraint l JOIN "constraint" c ON c.id = l.constraint_id WHERE l.schedule_plan_id = ? ORDER BY l.constraint_id', [$plan]) as $row) {
            $expected[(string) $row['constraint_id']] = (bool) $row['applies'] && (bool) $row['is_active'];
        }
        self::assertFalse($expected[self::RULE_CLUB_31] ?? null, 'témoin : la règle de club 31 est décochée dans les vacances');
        self::assertTrue($expected[self::RULE_DAY_U15] ?? null, 'témoin : la règle 2 y est cochée');
        self::assertGreaterThan(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_team_link WHERE schedule_plan_id = ?', [$plan]), 'témoin : les vacances portent la case d\'une passerelle');
        $linksBefore = $this->linkFootprint($admin);
        self::assertSame([], $this->seasonPlanChanges($seasonPlan), 'témoin : avant la conversion, le planning de saison n\'annonce rien');

        [$code, $output] = $this->convert();

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        $copies = $this->copiesOf($admin, $plan);
        self::assertSame(array_keys($expected), array_keys($copies), 'une copie par règle permanente en vigueur, ni plus ni moins');
        foreach ($expected as $source => $active) {
            self::assertSame(Constraint::copyId($plan, $source), $copies[$source]['id'], \sprintf('la copie de %s porte l\'identifiant de copie', $source));
            self::assertSame($active, (bool) $copies[$source]['is_active'], \sprintf('la copie de %s porte la coche de sa ligne et la case de la règle', $source));
        }
        self::assertSame($linksBefore, $this->linkFootprint($admin), 'la conversion des règles n\'écrit ni passerelle ni case');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_state WHERE (data::jsonb -> \'TeamLink\') IS NOT NULL'), 'aucune copie de version ne reçoit de famille TeamLink');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_constraint WHERE schedule_plan_id = ?', [$plan]), 'les lignes converties sont supprimées');
        self::assertSame([], $this->seasonPlanChanges($seasonPlan), 'après la conversion, le planning de saison n\'annonce aucune modification');
    }

    /**
     * Ligne 21, cas 6 : la copie d'une version de période gardée (ici validée) est convertie : elle porte les copies des
     * règles avec la coche qu'elle avait, et ne montre aucune différence avec son plan converti.
     */
    public function testAKeptPeriodVersionKeepsItsTicksAndShowsNoDifference(): void
    {
        $admin = $this->openMigrated(self::HOLIDAY_DECOR);
        $plan = $this->holidayPlan($admin);
        $admin->executeStatement('UPDATE schedule SET status = \'COMPLETED\' WHERE id = ?', [self::HOLIDAY_VERSION]);
        $admin->executeStatement('UPDATE schedule_plan SET chosen_schedule_id = ? WHERE id = ?', [self::HOLIDAY_VERSION, $plan]);
        $this->captureOrFail();
        $this->scopeGucToClub(self::ER_CLUB);
        self::assertTrue(self::getContainer()->get(PlanStates::class)->has(self::HOLIDAY_VERSION), 'témoin : la version de vacances a sa copie');

        [$code, $output] = $this->convert();

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        $this->erEm()->clear();
        $this->scopeGucToClub(self::ER_CLUB);
        $states = self::getContainer()->get(PlanStates::class);
        $version = $states->of(self::HOLIDAY_VERSION);
        $kept = $version->toArray()['Constraint'] ?? [];
        $copies = $this->copiesOf($admin, $plan);
        self::assertEqualsCanonicalizing(array_column($copies, 'id'), array_map(strval(...), array_keys($kept)), 'la copie de la version porte les copies des règles du plan');
        $club31 = $kept[$copies[self::RULE_CLUB_31]['id'] ?? ''] ?? null;
        self::assertIsArray($club31, 'la copie de la version porte la règle de club 31');
        self::assertFalse($club31['isActive'] ?? null, 'avec la coche qu\'elle avait : décochée');
        $changes = $version->changesTo($states->capture($plan));
        self::assertSame([], $changes->lines(), 'la version gardée ne montre aucune différence avec son plan converti : ' . json_encode($changes->rows(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    /** Ligne 21, cas 7 : une règle en vigueur sans sa ligne dans un plan de période arrête la conversion, en la nommant, sans rien écrire. */
    public function testAMissingLineStopsTheConversionWithoutWriting(): void
    {
        $admin = $this->openMigratedAndCaptured(self::CLOSURE_DECOR);
        self::assertSame(1, $admin->executeStatement('DELETE FROM plan_constraint WHERE schedule_plan_id = ? AND constraint_id = ?', [$this->closurePlan($admin), self::RULE_TIME_U13]), 'témoin : la ligne est retirée');
        $before = $this->footprint($admin);

        [$code, $output] = $this->convert();

        self::assertSame(1, $code, 'la conversion s\'arrête : ' . $output);
        self::assertStringContainsString(self::RULE_TIME_U13, $output, 'le message nomme la règle sans ligne');
        self::assertSame($before, $this->footprint($admin), 'rien n\'est écrit');
    }

    /** Ligne 21, cas 8 : une ligne de période qui ne correspond à aucune règle en vigueur arrête la conversion, en la nommant, sans rien écrire. */
    public function testALineWithoutAnyRuleInForceStopsTheConversion(): void
    {
        $admin = $this->openMigratedAndCaptured(self::CLOSURE_DECOR);
        $admin->executeStatement(
            'INSERT INTO plan_constraint (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, constraint_id, applies) VALUES (gen_random_uuid(), 1, now(), now(), ?, ?, ?, ?, true)',
            [self::ER_CLUB, self::ER_SEASON, $this->closurePlan($admin), self::RULE_DATED_DAY],
        );
        $before = $this->footprint($admin);

        [$code, $output] = $this->convert();

        self::assertSame(1, $code, 'la conversion s\'arrête : ' . $output);
        self::assertStringContainsString(self::RULE_DATED_DAY, $output, 'le message nomme la ligne en trop');
        self::assertSame($before, $this->footprint($admin), 'rien n\'est écrit');
    }

    /**
     * Ligne 21, cas 9 : avant la commande, lire les règles d'un plan de période qui porte encore ses lignes lève en nommant
     * la commande (la porte `assertRulesCopied`, et la sélection des règles de la demande), et `--check` rend 1.
     */
    public function testBeforeTheCommandReadingAPeriodsRulesFailsNamingTheCommand(): void
    {
        $admin = $this->openMigratedAndCaptured(self::CLOSURE_DECOR);
        $plan = $this->closurePlan($admin);

        self::assertSame(1, $this->convert(check: true)[0], '--check rend 1 tant qu\'une ligne plan_constraint reste');
        $this->scopeGucToClub(self::ER_CLUB);
        foreach ([
            'la porte des règles copiées' => static fn () => self::getContainer()->get(PlanComposition::class)->assertRulesCopied($plan),
            'la sélection des règles de la demande' => static fn () => self::getContainer()->get(PeriodConstraintSelector::class)->selectForPlan($plan),
        ] as $reader => $read) {
            $message = null;
            try {
                $read();
            } catch (Throwable $e) {
                $message = $e->getMessage();
            }
            self::assertNotNull($message, \sprintf('%s lève sur un plan de période non converti', $reader));
            self::assertStringContainsString(self::COMMAND, $message, \sprintf('%s nomme la commande de conversion', $reader));
        }
    }

    /**
     * Ligne 21, cas 10 : la commande rejouée n'écrit rien et `--check` rend 0 ; la photo de la règle « garder ses créneaux »
     * est celle du jour de la conversion : les séances de l'équipe dans la version en vigueur du planning de saison, une par
     * (jour, heure), dans l'ordre de leur identifiant, avec leur gymnase.
     */
    public function testTheCommandReplayedWritesNothingAndCheckGivesZero(): void
    {
        $admin = $this->openMigratedAndCaptured(self::CLOSURE_DECOR);

        [$code, $output] = $this->convert();
        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        $after = $this->footprint($admin);
        [$code, $output] = $this->convert();

        self::assertSame(0, $code, 'la commande rejouée réussit : ' . $output);
        self::assertSame($after, $this->footprint($admin), 'la commande rejouée n\'écrit rien');
        self::assertSame(0, $this->convert(check: true)[0], '--check rend 0 sur une base convertie');
        $photo = $this->decoded((string) $admin->fetchOne('SELECT config FROM "constraint" WHERE id = ?', [self::RULE_KEEP_U13]));
        self::assertSame(['seasonSlots', 'takenOn'], $this->sortedKeys($photo), 'la photo est tout le réglage de la règle');
        self::assertSame(self::CONVERSION_DAY, $photo['takenOn'], 'la photo porte le jour du club de la conversion');
        $expected = $this->seasonSlotsOf($admin, [self::ER_TEAM_U13]);
        self::assertNotSame([], $expected, 'témoin : les U13 ont des séances dans la version en vigueur');
        self::assertIsArray($photo['seasonSlots']);
        self::assertSame(
            array_map(fn (array $slot): array => $this->sortedByKey(['slotId' => $slot['slotId'], 'dayOfWeek' => $slot['dayOfWeek'], 'startTime' => $slot['startTime'], 'venueId' => $slot['venueId']]), $expected),
            array_map(fn (mixed $entry): array => $this->sortedByKey(\is_array($entry) ? $entry : []), $photo['seasonSlots']),
            'la photo vaut les séances en vigueur du jour, une par (jour, heure), dans l\'ordre de leur identifiant',
        );
    }

    /**
     * Ligne 35, cas 1 : deux équipes qui gardent leurs créneaux de saison dans la même période : après la conversion, la
     * demande émet leurs créneaux dans le même ordre qu'avant (l'identifiant de séance du socle), un par (équipe, jour, heure).
     */
    public function testTwoTeamsKeepingTheirSlotsInOnePeriodKeepTheOrder(): void
    {
        $admin = $this->openMigratedAndCaptured(self::CLOSURE_DECOR);
        $admin->executeStatement(
            'INSERT INTO "constraint" SELECT * FROM json_populate_record(NULL::"constraint", (SELECT (row_to_json(c)::jsonb || jsonb_build_object(\'id\', ?::text, \'scope_target_id\', ?::text, \'name\', \'Contrainte U15\'))::json FROM "constraint" c WHERE c.id = ?))',
            ['c0570000-0000-4000-8000-0000000000b5', self::ER_TEAM_U15, self::RULE_KEEP_U13],
        );
        $expected = $this->seasonSlotsOf($admin, [self::ER_TEAM_U13, self::ER_TEAM_U15]);
        self::assertGreaterThan(0, \count(array_filter($expected, static fn (array $slot): bool => self::ER_TEAM_U15 === $slot['teamId'])), 'témoin : les U15 ont des séances dans la version en vigueur');

        [$code, $output] = $this->convert();
        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        $this->scopeGucToClub(self::ER_CLUB);
        $body = $this->runGeneration(self::ER_PERIOD_P1)['body'];

        self::assertSame(
            array_map(static fn (array $slot): array => ['teamId' => $slot['teamId'], 'dayOfWeek' => $slot['dayOfWeek'], 'startTime' => $slot['startTime'], 'venueId' => $slot['venueId'], 'keep' => true], $expected),
            $body['socleReferenceAssignments'] ?? null,
            'les deux équipes gardent leurs créneaux, dans l\'ordre des séances du socle',
        );
    }

    /** Ligne 35, cas 2 : `--check` rend 1 tant qu'une règle « garder ses créneaux » n'a pas sa photo ; la commande la lui donne. */
    public function testCheckGivesOneWhileAKeepRuleHasNoPhoto(): void
    {
        $admin = $this->openMigratedAndCaptured(self::CLOSURE_DECOR);
        self::assertSame(0, $this->convert()[0], 'la conversion réussit');
        self::assertSame(0, $this->convert(check: true)[0], 'témoin : --check rend 0 sur une base convertie');
        $admin->executeStatement('UPDATE "constraint" SET config = \'[]\' WHERE id = ?', [self::RULE_KEEP_U13]);
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_constraint'), 'témoin : aucune ligne plan_constraint ne reste');

        self::assertSame(1, $this->convert(check: true)[0], '--check rend 1 : une règle « garder ses créneaux » n\'a pas sa photo');
        self::assertSame(0, $this->convert()[0], 'la commande rejouée lui donne sa photo');
        self::assertSame(0, $this->convert(check: true)[0], '--check rend 0 ensuite');
        self::assertArrayHasKey('seasonSlots', $this->decoded((string) $admin->fetchOne('SELECT config FROM "constraint" WHERE id = ?', [self::RULE_KEEP_U13])), 'la règle a sa photo');
    }

    /**
     * Contre-revue A : une règle « garder ses créneaux » d'une saison dont le planning de saison n'a aucune version en
     * vigueur le jour de la conversion reçoit une photo vide, sans lever.
     */
    public function testAKeepRuleOfASeasonWithoutSeasonPlanInForceGetsAnEmptyPhoto(): void
    {
        $admin = $this->openMigratedAndCaptured(self::CLOSURE_DECOR);
        $season = '5ea50000-0000-4000-8000-0000000000a2';
        $plan = '1df10000-0000-4000-8000-0000000000a2';
        $entry = 'e0770000-0000-4000-8000-0000000000a2';
        $rule = 'c0570000-0000-4000-8000-0000000000a2';
        $admin->executeStatement(
            'INSERT INTO season SELECT * FROM json_populate_record(NULL::season, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'name\', \'2026-2027\', \'status\', \'draft\', \'start_date\', \'2026-08-01\', \'end_date\', \'2027-07-15\'))::json FROM season s WHERE s.id = ?))',
            [$season, self::ER_SEASON],
        );
        $admin->executeStatement(
            'INSERT INTO schedule_plan SELECT * FROM json_populate_record(NULL::schedule_plan, (SELECT (row_to_json(p)::jsonb || jsonb_build_object(\'id\', ?::text, \'season_id\', ?::text, \'name\', \'Planning de la saison 2026-2027\', \'chosen_schedule_id\', NULL, \'lock_source_schedule_id\', NULL, \'last_version_number\', 0))::json FROM schedule_plan p WHERE p.id = ?))',
            [$plan, $season, $this->seasonPlan($admin)],
        );
        $admin->executeStatement(
            'INSERT INTO calendar_entry SELECT * FROM json_populate_record(NULL::calendar_entry, (SELECT (row_to_json(e)::jsonb || jsonb_build_object(\'id\', ?::text, \'season_id\', ?::text, \'start_date\', \'2026-10-19\', \'end_date\', \'2026-10-25\'))::json FROM calendar_entry e WHERE e.id = ?))',
            [$entry, $season, self::ER_ENTRY],
        );
        $admin->executeStatement(
            'INSERT INTO "constraint" SELECT * FROM json_populate_record(NULL::"constraint", (SELECT (row_to_json(c)::jsonb || jsonb_build_object(\'id\', ?::text, \'season_id\', ?::text, \'schedule_plan_id\', ?::text, \'calendar_entry_id\', ?::text))::json FROM "constraint" c WHERE c.id = ?))',
            [$rule, $season, $plan, $entry, self::RULE_KEEP_U13],
        );
        self::assertNull($admin->fetchOne('SELECT chosen_schedule_id FROM schedule_plan WHERE id = ?', [$plan]), 'témoin : la seconde saison n\'a aucun planning en vigueur');

        [$code, $output] = $this->convert();

        self::assertSame(0, $code, 'la conversion réussit, sans lever : ' . $output);
        self::assertSame(['seasonSlots' => [], 'takenOn' => self::CONVERSION_DAY], $this->sortedByKey($this->decoded((string) $admin->fetchOne('SELECT config FROM "constraint" WHERE id = ?', [$rule]))), 'la photo est vide : rien à garder');
        self::assertSame(0, $this->convert(check: true)[0], '--check rend 0 : la règle a sa photo, vide');
    }

    /**
     * Contre-revue B : une règle « garder ses créneaux » permanente (sans entrée de calendrier) n'existe pas dans un état
     * sain ; la conversion s'arrête en la nommant, sans rien écrire.
     */
    public function testAPermanentKeepRuleStopsTheConversionNamingIt(): void
    {
        $admin = $this->openMigrated(self::CLOSURE_DECOR);
        $admin->executeStatement('UPDATE "constraint" SET calendar_entry_id = NULL WHERE id = ?', [self::RULE_KEEP_U13]);
        $this->captureOrFail();
        $admin->executeStatement(
            'INSERT INTO plan_constraint (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, constraint_id, applies) VALUES (gen_random_uuid(), 1, now(), now(), ?, ?, ?, ?, true)'
            . ' ON CONFLICT DO NOTHING',
            [self::ER_CLUB, self::ER_SEASON, $this->closurePlan($admin), self::RULE_KEEP_U13],
        );
        $before = $this->footprint($admin);

        [$code, $output] = $this->convert();

        self::assertSame(1, $code, 'la conversion s\'arrête : ' . $output);
        self::assertStringContainsString(self::RULE_KEEP_U13, $output, 'le message nomme la règle « garder ses créneaux » permanente');
        self::assertSame($before, $this->footprint($admin), 'rien n\'est écrit');
    }

    /**
     * Ligne 21, cas d'une période sans aucune ligne de règle : une saison sans règle permanente mais avec une passerelle,
     * une fermeture née avant la PR 3b. Après la conversion, `--check` rend 0 et la demande de la fermeture émet toujours
     * la passerelle, sous l'identifiant de la passerelle de structure.
     *
     * Lot 11, PR 1 : la fermeture ne reçoit plus de copie de passerelle ; elle porte la case que la migration lui a posée
     * (cochée, règle (b) : la base n'a jamais eu de copie), et la conversion des règles n'en écrit aucune.
     */
    public function testAPeriodWithoutAnyRuleLineKeepsEmittingItsLinks(): void
    {
        $admin = $this->openMigrated(self::CLOSURE_DECOR);
        $admin->executeStatement('DELETE FROM plan_constraint');
        $admin->executeStatement('DELETE FROM "constraint" WHERE season_id = ? AND calendar_entry_id IS NULL', [self::ER_SEASON]);
        $this->captureOrFail();
        $plan = $this->closurePlan($admin);
        $seasonPlan = $this->seasonPlan($admin);
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_constraint WHERE schedule_plan_id = ?', [$plan]), 'témoin : la fermeture ne porte aucune ligne de règle');
        $links = $admin->fetchAllAssociative('SELECT id, team_a_id, team_b_id, training_intensity FROM team_link WHERE season_id = ? ORDER BY id', [self::ER_SEASON]);
        self::assertNotSame([], $links, 'témoin : la saison porte une passerelle');
        self::assertSame(\count($links), (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_team_link WHERE schedule_plan_id = ? AND participates', [$plan]), 'témoin : la fermeture porte une case cochée par passerelle');
        self::assertNotSame('', $seasonPlan, 'témoin : la saison a son planning de saison');
        $linksBefore = $this->linkFootprint($admin);

        [$code, $output] = $this->convert();
        self::assertSame(0, $code, 'la conversion réussit : ' . $output);

        self::assertSame($linksBefore, $this->linkFootprint($admin), 'la conversion des règles n\'écrit ni passerelle ni case');
        self::assertSame(0, $this->convert(check: true)[0], '`--check` rend 0 : rien ne reste à convertir');

        $this->scopeGucToClub(self::ER_CLUB);
        $body = $this->runGeneration(self::ER_PERIOD_P1)['body'];
        self::assertSame(
            array_map(static fn (array $link): array => ['id' => (string) $link['id'], 'teamAId' => (string) $link['team_a_id'], 'teamBId' => (string) $link['team_b_id'], 'intensity' => (string) $link['training_intensity']], $links),
            $body['teamLinks'] ?? null,
            'la demande de la fermeture émet toujours la passerelle, sous l\'identifiant de sa source',
        );
    }

    protected function tearDown(): void
    {
        if ($this->opened) {
            if (self::$booted) {
                $this->unpinEngineRequestClock();
            }
            $this->tearDownFrozenCase();
            $this->opened = false;
        }
        parent::tearDown();
    }

    /** La base du cas, décor écrit dans le schéma d'avant le lot 4, toutes les migrations jouées ; l'horloge du décor. */
    private function openMigrated(string $decor): Connection
    {
        $this->setUpFrozenCase($decor);
        $this->opened = true;
        $this->pinEngineRequestClock();
        [$code, $output] = $this->runFrozenMigrations();
        self::assertSame(0, $code, 'les migrations se jouent sur le décor d\'avant : ' . $output);

        return self::frozenCaseConnection();
    }

    /** La base migrée, puis la capture des copies des versions (étape 2 de la procédure). */
    private function openMigratedAndCaptured(string $decor): Connection
    {
        $admin = $this->openMigrated($decor);
        $this->captureOrFail();

        return $admin;
    }

    private function captureOrFail(): void
    {
        [$code, $output] = $this->console(['command' => 'app:plans:capture-version-states']);
        self::assertSame(0, $code, 'la capture réussit : ' . $output);
    }

    /** @return array{0: int, 1: string} */
    private function convert(bool $check = false): array
    {
        $this->erEm()->clear();

        return $this->console(['command' => self::COMMAND, ...($check ? ['--check' => true] : [])]);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: int, 1: string}
     */
    private function console(array $input): array
    {
        $console = new Application(self::$kernel ?? throw new LogicException('noyau non démarré'));
        $console->setAutoExit(false);
        $output = new BufferedOutput;
        $code = $console->run(new ArrayInput([...$input, '--no-interaction' => true]), $output);

        return [$code, $output->fetch()];
    }

    private function seasonPlan(Connection $admin): string
    {
        return (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = \'SEASON\'', [self::ER_SEASON]);
    }

    private function closurePlan(Connection $admin): string
    {
        return (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = \'CLOSURE\'', [self::ER_SEASON]);
    }

    private function holidayPlan(Connection $admin): string
    {
        return (string) $admin->fetchOne('SELECT schedule_plan_id FROM schedule WHERE id = ?', [self::HOLIDAY_VERSION]);
    }

    /** @return array<string, array<string, mixed>> les règles d'un plan, par source (`copied_from_id`, à défaut l'identifiant) */
    private function copiesOf(Connection $admin, string $planId): array
    {
        $copies = [];
        foreach ($admin->fetchAllAssociative('SELECT id, copied_from_id, name, scope_target_id, config, is_active FROM "constraint" WHERE schedule_plan_id = ? ORDER BY COALESCE(copied_from_id, id)', [$planId]) as $row) {
            $copies[(string) ($row['copied_from_id'] ?? $row['id'])] = $row;
        }

        return $copies;
    }

    /** @return list<string> les modifications que le planning de saison annoncerait (version en vigueur → état vivant) */
    private function seasonPlanChanges(string $seasonPlanId): array
    {
        $this->erEm()->clear();
        $this->scopeGucToClub(self::ER_CLUB);
        $states = self::getContainer()->get(PlanStates::class);

        return array_values(array_map(strval(...), $states->of(self::ER_SOCLE_V1)->changesTo($states->capture($seasonPlanId))->lines()));
    }

    /**
     * Les séances des équipes dans la version en vigueur du planning de saison, dans l'ordre de leur identifiant, une par
     * (équipe, jour, heure) : ce que la génération lisait avant la PR 3b.
     *
     * @param list<string> $teamIds
     *
     * @return list<array{slotId: string, teamId: string, dayOfWeek: int, startTime: string, venueId: string}>
     */
    private function seasonSlotsOf(Connection $admin, array $teamIds): array
    {
        $seen = [];
        $slots = [];
        foreach ($admin->fetchAllAssociative(
            'SELECT id, team_id, day_of_week, start_time, venue_id FROM schedule_slot_template WHERE schedule_id = ? AND team_id IN (?) ORDER BY id',
            [self::ER_SOCLE_V1, $teamIds],
            [1 => ArrayParameterType::STRING],
        ) as $row) {
            $startTime = substr((string) $row['start_time'], 0, 8);
            $key = $row['team_id'] . '|' . $row['day_of_week'] . '|' . substr($startTime, 0, 5);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $slots[] = ['slotId' => (string) $row['id'], 'teamId' => (string) $row['team_id'], 'dayOfWeek' => (int) $row['day_of_week'], 'startTime' => $startTime, 'venueId' => (string) $row['venue_id']];
        }

        return $slots;
    }

    /** L'empreinte de tout ce que la conversion peut écrire : rien écrit = empreinte égale. */
    private function footprint(Connection $admin): string
    {
        $parts = [];
        foreach (['"constraint"', 'team_link', 'plan_team_link', 'plan_constraint', 'schedule_state'] as $table) {
            $parts[] = (string) $admin->fetchOne(\sprintf('SELECT COALESCE(md5(string_agg(t::text, \'|\' ORDER BY t.id)), \'\') FROM %s t', $table));
        }

        return implode(',', $parts);
    }

    /** L'empreinte des passerelles et de leurs cases : rien écrit = empreinte égale. */
    private function linkFootprint(Connection $admin): string
    {
        $parts = [];
        foreach (['team_link', 'plan_team_link'] as $table) {
            $parts[] = (string) $admin->fetchOne(\sprintf('SELECT COALESCE(md5(string_agg(t::text, \'|\' ORDER BY t.id)), \'\') FROM %s t', $table));
        }

        return implode(',', $parts);
    }

    /** @return array<mixed> */
    private function decoded(string $json): array
    {
        $value = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @param array<mixed> $value
     *
     * @return list<int|string>
     */
    private function sortedKeys(array $value): array
    {
        $keys = array_keys($value);
        sort($keys);

        return $keys;
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private function sortedByKey(array $value): array
    {
        ksort($value);

        return $value;
    }
}
