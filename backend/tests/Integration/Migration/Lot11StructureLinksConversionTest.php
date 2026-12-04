<?php

declare(strict_types=1);

namespace App\Tests\Integration\Migration;

use App\Entity\PlanTeamLink;
use App\Tests\FrozenSchemaDatabaseTrait;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Promesse (lot 11 de la conception, PR 1, plan §4) : le jour de la conversion, chaque passerelle devient une passerelle
 * de la structure de sa saison et chaque planning reçoit sa case, cochée ou non selon ce qu'il portait — rien ne se perd,
 * rien n'apparaît que le planning ne respectait déjà, aucune marque « à revoir » n'est posée ; puis la commande
 * `app:plans:convert-structure-links` range la passerelle de chaque copie de version en case, rejouable sans rien écrire,
 * club par club sous la RLS, et `--check` dit ce qui reste à faire. `--preview`, jouée avant la migration, nomme ce que la
 * migration fera, sans un identifiant et sans rien écrire.
 *
 * Base dédiée née du schéma figé d'avant la PR 3b du lot 7 (`tests/Fixtures/lot-7/schema-avant.sql`), décor de la
 * référence 16, chaîne jouée jusqu'à la migration d'avant celle du lot 11 ; le décor des copies de passerelle (ce que le
 * code des lots 4 à 10 a pu écrire) est posé en SQL, puis la migration du lot 11. Le schéma seul de la table des cases et
 * son unicité par couple : `Lot4MigrationChainTest::testTheConversionGivesEveryRuleAndLinkItsSeasonPlan` (règle (b) sur
 * deux décors des références) ; la RLS de la table : `RlsIsolationTest::testEveryClubIdTableIsUnderForcedRls`.
 *
 * Le décor du club 1 (dates : planning de saison et passerelle U13 F – U15 M nés le 26/11, deux vacances nées le 01/12) :
 *  - planning de saison S, version en vigueur : L1 U13 F – U15 M (souhaitée), L2 U15 M – U13 M (obligatoire, née le 10/12) ;
 *  - Toussaint, validée : copie de L1 à « obligatoire » ; L4 U13 M – U16, copie dont l'origine a été supprimée ;
 *  - Février, en préparation : copie de L1 supprimée ; L3 U13 F – U13 M créée dans la période ; L5 U13 M – U16, créée
 *    dans la période, doublon du couple de L4 (type et intensité différents).
 * Le club 2 n'a jamais eu de copie : vacances validées nées avant sa passerelle.
 *
 * NR de migration de données, axe *planning lifecycle* : obligatoire jusqu'à l'application en production (charte des tests,
 * §2 PHPUnit).
 */
#[Group('phase1')]
#[Group('integration')]
#[SkipDatabaseRollback]
final class Lot11StructureLinksConversionTest extends KernelTestCase
{
    use FrozenSchemaDatabaseTrait;

    private const string FROZEN_SCHEMA_FILE = __DIR__ . '/../../Fixtures/lot-7/schema-avant.sql';

    private const string FROZEN_DECOR_FILE = __DIR__ . '/../../Fixtures/lot-7/decor-avant.sql';

    private const string FROZEN_DATABASE_SUFFIX = 'lot11_links';

    private const string DECOR = 'placement-16-deux-equipes-une-division';

    private const string COMMAND = 'app:plans:convert-structure-links';

    /** La migration d'avant celle du lot 11 : le schéma des copies de passerelle. */
    private const string BEFORE_LOT_11 = 'DoctrineMigrations\Version20261216120000';

    private const string CLUB = 'c10b0000-0000-4000-8000-000000000001';

    private const string SEASON = '5ea50000-0000-4000-8000-000000000001';

    /** La version du planning de saison, en vigueur. */
    private const string VERSION = '5c4e0000-0000-4000-8000-000000000001';

    private const string T1 = '7ea00000-0000-4000-8000-000000000001';

    private const string T2 = '7ea00000-0000-4000-8000-000000000002';

    private const string T3 = '7ea00000-0000-4000-8000-000000000003';

    private const string T16 = '7ea00000-0000-4000-8000-000000000016';

    /** Les vacances de la Toussaint (validées) et leur version. */
    private const string PV = 'e1a50000-0000-4000-8000-0000000000f1';

    private const string PV_VERSION = '5c4e0000-0000-4000-8000-0000000000f1';

    /** Les vacances de février (en préparation) et leur version. */
    private const string PP = 'e1a50000-0000-4000-8000-0000000000f2';

    private const string PP_VERSION = '5c4e0000-0000-4000-8000-0000000000f2';

    /** La passerelle du décor, U13 F – U15 M, du planning de saison. */
    private const string L1 = '11c00000-0000-4000-8000-000000000001';

    /** U15 M – U13 M, du planning de saison, née après les deux vacances. */
    private const string L2 = '11c00000-0000-4000-8000-0000000000f2';

    /** La copie de L1 dans la Toussaint. */
    private const string L1_COPY = '11c00000-0000-4000-8000-0000000000f3';

    /** U13 F – U13 M, créée dans février. */
    private const string L3 = '11c00000-0000-4000-8000-0000000000f4';

    /** U13 M – U16, copie orpheline de la Toussaint (origine supprimée). */
    private const string L4 = '11c00000-0000-4000-8000-0000000000f5';

    /** U13 M – U16, créée dans février : doublon du couple de L4, à l'identifiant plus grand. */
    private const string L5 = '11c00000-0000-4000-8000-0000000000f6';

    /** Une copie de L1 dans février dont le couple a été changé après sa naissance (U15 M – U16). */
    private const string DRIFTED_COPY = '11c00000-0000-4000-8000-0000000000f7';

    private const string CLUB_2 = 'c10b0000-0000-4000-8000-000000000002';

    private const string SEASON_2 = '5ea50000-0000-4000-8000-000000000002';

    private const string S2 = 'a1a90000-0000-4000-8000-000000000002';

    private const string S2_VERSION = '5c4e0000-0000-4000-8000-0000000000a2';

    private const string P2 = 'e1a50000-0000-4000-8000-0000000000a2';

    private const string C2_T1 = '7ea00000-0000-4000-8000-0000000000a1';

    private const string C2_T2 = '7ea00000-0000-4000-8000-0000000000a2';

    private const string C2_LINK = '11c00000-0000-4000-8000-0000000000a2';

    /** Une passerelle de la copie de la version en vigueur du planning de saison dont le couple a quitté la structure. */
    private const string GONE_KEPT = '11c00000-0000-4000-8000-0000000000e1';

    /** Idem, mais une de ses équipes n'existe plus. */
    private const string GONE_TEAMLESS = '11c00000-0000-4000-8000-0000000000e2';

    /** Une passerelle disparue portée par la copie des vacances de la Toussaint. */
    private const string GONE_IN_PERIOD = '11c00000-0000-4000-8000-0000000000e3';

    private const string MISSING_TEAM = '7ea00000-0000-4000-8000-0000000000ee';

    /**
     * Une ligne par cas de la règle des cases (plan §4, étape 3) : planning, passerelle de structure, case attendue.
     *
     * @return iterable<string, array{0: string, 1: string, 2: bool, 3: string}>
     */
    public static function cases(): iterable
    {
        yield '(a) S porte L1 : cochée, son intensité' => ['S', self::L1, true, 'PREFERRED'];
        yield '(a) S porte L2 : cochée, son intensité' => ['S', self::L2, true, 'HARD'];
        yield '(d) S, passerelle créée dans une période et promue : décochée' => ['S', self::L3, false, 'PREFERRED'];
        yield '(d) S, copie orpheline promue : décochée' => ['S', self::L4, false, 'PREFERRED'];
        yield '(a) Toussaint porte la copie de L1 : cochée, l\'intensité de la copie' => ['PV', self::L1, true, 'HARD'];
        yield '(c) Toussaint validée, L2 née après elle : décochée' => ['PV', self::L2, false, 'HARD'];
        yield '(d) Toussaint, passerelle créée dans une autre période : décochée' => ['PV', self::L3, false, 'PREFERRED'];
        yield '(a) Toussaint porte la copie orpheline, promue sous son identifiant : cochée' => ['PV', self::L4, true, 'PREFERRED'];
        yield '(d) février a supprimé la copie de L1, née avant lui : décochée' => ['PP', self::L1, false, 'PREFERRED'];
        yield '(c) février en préparation, L2 née après lui (ou ramenée par « Charger ») : cochée' => ['PP', self::L2, true, 'HARD'];
        yield '(a) février porte sa création, promue sous son identifiant : cochée' => ['PP', self::L3, true, 'PREFERRED'];
        yield '(a) février porte le doublon fusionné dans L4 : cochée, l\'intensité de son doublon' => ['PP', self::L4, true, 'HARD'];
        yield '(b) club 2 sans copie, planning de saison : cochée' => ['S2', self::C2_LINK, true, 'PREFERRED'];
        yield '(b) club 2 sans copie, vacances validées nées avant la passerelle : cochée' => ['P2', self::C2_LINK, true, 'PREFERRED'];
    }

    /**
     * `--check` rend 1 pour chacun de ses motifs, sur une base convertie par ailleurs : une copie sans famille
     * `PlanTeamLink`, une case manquante, une saison au-dessus de 50 passerelles.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function checkFaults(): iterable
    {
        yield 'une copie sans famille PlanTeamLink' => ['UPDATE schedule_state SET data = (data::jsonb - \'PlanTeamLink\')::json WHERE schedule_id = \'' . self::PP_VERSION . '\''];
        yield 'une case manquante' => ['DELETE FROM plan_team_link WHERE schedule_plan_id = \'' . self::PV . '\' AND team_link_id = \'' . self::L3 . '\''];
        yield 'une saison au-dessus de 50 passerelles' => ['INSERT INTO team_link (id, version, created_at, updated_at, club_id, season_id, team_a_id, team_b_id, link_type, training_intensity) SELECT gen_random_uuid(), 1, now(), now(), \'' . self::CLUB_2 . '\', \'5ea50000-0000-4000-8000-0000000000a9\', gen_random_uuid(), gen_random_uuid(), \'NOT_SIMULTANEOUS\', \'PREFERRED\' FROM generate_series(1, 51)'];
    }

    /** Chaque cas de la règle des cases donne la case attendue, sous l'identifiant calculé, avec le couple de la passerelle. */
    #[DataProvider('cases')]
    public function testEachPlanGetsTheBoxOfItsCase(string $plan, string $link, bool $participates, string $intensity): void
    {
        $admin = $this->seededBeforeLot11();

        $this->migrateOrFail();

        $planId = $this->plan($admin, $plan);
        $box = $admin->fetchAssociative('SELECT id, participates, training_intensity, team_a_id, team_b_id, season_id FROM plan_team_link WHERE schedule_plan_id = ? AND team_link_id = ?', [$planId, $link]);
        self::assertIsArray($box, 'le planning a la case de la passerelle');
        $structure = $admin->fetchAssociative('SELECT team_a_id, team_b_id, season_id FROM team_link WHERE id = ?', [$link]);
        self::assertIsArray($structure, 'la passerelle de structure existe');
        self::assertSame(
            ['id' => PlanTeamLink::lineId($planId, $link), 'participates' => $participates, 'training_intensity' => $intensity, 'team_a_id' => $structure['team_a_id'], 'team_b_id' => $structure['team_b_id'], 'season_id' => $structure['season_id']],
            $box,
        );
    }

    /**
     * La structure après la migration : chaque couple garde une passerelle (celle du planning de saison, à défaut le plus
     * petit identifiant, avec son type), les copies partent, chaque planning a une case par passerelle de sa saison, et
     * aucune marque « à revoir » n'est posée.
     */
    public function testTheMigrationKeepsOneLinkPerCoupleAndPostsNoMark(): void
    {
        $admin = $this->seededBeforeLot11();

        $this->migrateOrFail();

        $links = [];
        foreach ($admin->fetchAllAssociative('SELECT id, team_a_id, team_b_id, link_type FROM team_link WHERE season_id = ? ORDER BY id', [self::SEASON]) as $row) {
            $links[(string) $row['id']] = $row['team_a_id'] . '|' . $row['team_b_id'] . '|' . $row['link_type'];
        }
        self::assertSame([
            self::L1 => self::T1 . '|' . self::T2 . '|NOT_SIMULTANEOUS',
            self::L2 => self::T2 . '|' . self::T3 . '|NOT_SIMULTANEOUS',
            self::L3 => self::T1 . '|' . self::T3 . '|NOT_SIMULTANEOUS',
            self::L4 => self::T3 . '|' . self::T16 . '|NOT_SIMULTANEOUS',
        ], $links, 'une passerelle par couple : les copies partent, l\'orpheline et la création sont promues, le doublon fusionne dans la ligne gardée avec son type');
        self::assertSame(12, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_team_link WHERE season_id = ?', [self::SEASON]), 'trois plannings × quatre passerelles : une case chacun');
        self::assertSame(2, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_team_link WHERE season_id = ?', [self::SEASON_2]), 'le club 2 : deux plannings, une passerelle');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_plan WHERE structure_changed_at IS NOT NULL'), 'aucune marque « à revoir » n\'est posée');
    }

    /**
     * Rien ne se perd, même pour une copie de période dont le couple a été changé après sa naissance (`PUT
     * /api/team_links/{id}` d'avant le lot 11 réécrivait le couple de n'importe quelle ligne, copie comprise ; aucun écran
     * ne l'envoyait) : son origine existe encore, mais son couple n'est porté par aucune autre ligne. Le planning qui la
     * portait garde ce couple, coché, à l'intensité de la copie. Ce que devient l'identifiant de la passerelle de structure
     * est une décision du plan : le test juge par le couple.
     */
    public function testAPeriodCopyWhoseCoupleDriftedFromItsOriginKeepsItsCouple(): void
    {
        $admin = $this->seededBeforeLot11();
        // Février : la copie de L1, née avec le couple U13 F – U15 M, déplacée vers U15 M – U16 (aucune autre ligne).
        $this->addLink($admin, self::DRIFTED_COPY, self::PP, self::L1, self::T2, self::T16, 'NOT_SIMULTANEOUS', 'HARD', '2026-12-01 10:00:00+00');

        $this->migrateOrFail();

        $link = $admin->fetchOne('SELECT id FROM team_link WHERE season_id = ? AND team_a_id = ? AND team_b_id = ?', [self::SEASON, self::T2, self::T16]);
        self::assertIsString($link, 'le couple de la copie déplacée a sa passerelle de structure');
        self::assertSame(
            ['participates' => true, 'training_intensity' => 'HARD'],
            $admin->fetchAssociative('SELECT participates, training_intensity FROM plan_team_link WHERE schedule_plan_id = ? AND team_link_id = ?', [self::PP, $link]),
            'février garde le couple qu\'il portait, coché, à l\'intensité de sa copie',
        );
    }

    /**
     * La commande range la passerelle de chaque copie de version en case : la famille `TeamLink` part de toute copie, la
     * famille `PlanTeamLink` naît dans toute copie, même vide ; une case cochée par couple présent, à l'intensité de la
     * copie, sous l'identifiant de la passerelle de structure du même couple. Un couple disparu n'est écrit que dans la
     * version en vigueur du planning de saison, si ses deux équipes existent encore, sous l'identifiant de l'ancienne
     * ligne. Le club 2 est converti aussi : la commande se place dans chaque club (la RLS cache le reste).
     */
    public function testTheCommandTurnsEveryCopiedLinkIntoABox(): void
    {
        $admin = $this->seededBeforeLot11();
        $this->migrateOrFail();
        $this->writeOldCopies($admin);
        $seasonPlan = $this->plan($admin, 'S');

        [$code, $output] = $this->console(['command' => self::COMMAND]);

        self::assertSame(0, $code, 'la conversion des copies réussit : ' . $output);
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_state WHERE (data::jsonb -> \'TeamLink\') IS NOT NULL'), 'aucune copie ne garde la famille TeamLink');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_state WHERE (data::jsonb -> \'PlanTeamLink\') IS NULL'), 'toute copie porte la famille PlanTeamLink, même vide');
        self::assertSame($this->sortedById([
            PlanTeamLink::lineId($seasonPlan, self::GONE_KEPT) => $this->box(self::T2, self::T16, self::GONE_KEPT, 'HARD'),
            PlanTeamLink::lineId($seasonPlan, self::L1) => $this->box(self::T1, self::T2, self::L1, 'PREFERRED'),
        ]), $this->boxesOf($admin, self::VERSION), 'version en vigueur du planning de saison : la case du couple présent, et celle du couple disparu aux deux équipes vivantes, rien pour celui dont une équipe a disparu');
        self::assertSame([
            PlanTeamLink::lineId(self::PV, self::L1) => $this->box(self::T1, self::T2, self::L1, 'HARD'),
        ], $this->boxesOf($admin, self::PV_VERSION), 'version de la Toussaint : la copie devient la case de la passerelle de structure du couple, à l\'intensité de la copie ; le couple disparu n\'est pas écrit');
        self::assertSame([], $this->boxesOf($admin, self::PP_VERSION), 'version de février, sans passerelle : une famille vide');
        self::assertSame([
            PlanTeamLink::lineId(self::S2, self::C2_LINK) => $this->box(self::C2_T1, self::C2_T2, self::C2_LINK, 'PREFERRED'),
        ], $this->boxesOf($admin, self::S2_VERSION), 'le club 2 est converti, sous sa propre identité');
    }

    /** Rejouée, la commande n'écrit rien ; `--check` rend 1 avant la conversion des copies et 0 après. */
    public function testTheCommandReplayedWritesNothingAndCheckFollowsIt(): void
    {
        $admin = $this->seededBeforeLot11();
        $this->migrateOrFail();
        $this->writeOldCopies($admin);
        self::assertSame(1, $this->console(['command' => self::COMMAND, '--check' => true])[0], '--check rend 1 tant qu\'une copie porte la famille TeamLink');

        self::assertSame(0, $this->console(['command' => self::COMMAND])[0], 'la conversion réussit');
        $after = $this->footprint($admin);
        [$code, $output] = $this->console(['command' => self::COMMAND]);

        self::assertSame(0, $code, 'rejouée, la commande réussit : ' . $output);
        self::assertSame($after, $this->footprint($admin), 'rejouée, la commande n\'écrit rien');
        self::assertSame(0, $this->console(['command' => self::COMMAND, '--check' => true])[0], '--check rend 0 sur une base convertie');
    }

    #[DataProvider('checkFaults')]
    public function testCheckGivesOneOnEachFault(string $fault): void
    {
        $admin = $this->seededBeforeLot11();
        $this->migrateOrFail();
        $this->writeOldCopies($admin);
        self::assertSame(0, $this->console(['command' => self::COMMAND])[0], 'la conversion réussit');
        self::assertSame(0, $this->console(['command' => self::COMMAND, '--check' => true])[0], 'témoin : --check rend 0 sur la base convertie');

        // Une saison sans planning et des équipes absentes : les clés sont suspendues le temps de poser le défaut.
        $admin->executeStatement('SET session_replication_role = replica');
        $admin->executeStatement($fault);
        $admin->executeStatement('SET session_replication_role = DEFAULT');

        self::assertSame(1, $this->console(['command' => self::COMMAND, '--check' => true])[0], '--check rend 1');
    }

    /**
     * `--preview`, jouée sur l'ancien schéma, n'écrit rien et nomme ce que la migration fera : les plannings et les
     * équipes par leur nom, jamais un identifiant ; la date de création de chaque ligne (c) ; la phrase des passerelles
     * promues.
     */
    public function testThePreviewNamesWhatTheMigrationWillDoWithoutWriting(): void
    {
        $admin = $this->seededBeforeLot11();
        $before = $this->footprint($admin);

        [$code, $output] = $this->console(['command' => self::COMMAND, '--preview' => true]);

        self::assertSame(0, $code, 'l\'aperçu se joue sur l\'ancien schéma : ' . $output);
        self::assertSame($before, $this->footprint($admin), 'l\'aperçu n\'écrit rien');
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $output, 'aucun identifiant');
        foreach ([self::PV, self::PP] as $plan) {
            self::assertStringContainsString((string) $admin->fetchOne('SELECT name FROM schedule_plan WHERE id = ?', [$plan]), $output, 'le planning est nommé');
        }
        foreach ([self::T2, self::T3, self::T16] as $team) {
            self::assertStringContainsString((string) $admin->fetchOne('SELECT name FROM team WHERE id = ?', [$team]), $output, 'l\'équipe est nommée');
        }
        self::assertStringContainsString('10/12', $output, 'la date de création de la passerelle des lignes (c)');
        self::assertStringContainsString('comptera pour les matchs de toute la saison dès la conversion', $output, 'la phrase des passerelles promues');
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

    /** La chaîne jouée jusqu'à la migration d'avant le lot 11, puis le décor des copies (docblock de la classe). */
    private function seededBeforeLot11(): Connection
    {
        [$code, $output] = $this->console(['command' => 'doctrine:migrations:migrate', 'version' => self::BEFORE_LOT_11]);
        self::assertSame(0, $code, 'la chaîne se joue jusqu\'à la migration d\'avant le lot 11 : ' . $output);
        $admin = self::frozenCaseConnection();
        $seasonPlan = $this->plan($admin, 'S');

        $admin->executeStatement('UPDATE schedule_plan SET chosen_schedule_id = ?, structure_changed_at = NULL WHERE id = ?', [self::VERSION, $seasonPlan]);
        $admin->executeStatement('UPDATE team_link SET link_type = \'NOT_SIMULTANEOUS\', training_intensity = \'PREFERRED\', schedule_plan_id = ?, copied_from_id = NULL, created_at = \'2026-11-26 23:12:58+00\' WHERE id = ?', [$seasonPlan, self::L1]);
        $this->addPeriod($admin, self::PV, self::PV_VERSION, 'Vacances de la Toussaint', true);
        $this->addPeriod($admin, self::PP, self::PP_VERSION, 'Vacances de février', false);
        $this->addLink($admin, self::L2, $seasonPlan, null, self::T2, self::T3, 'NOT_SIMULTANEOUS', 'HARD', '2026-12-10 10:00:00+00');
        $this->addLink($admin, self::L1_COPY, self::PV, self::L1, self::T1, self::T2, 'NOT_SIMULTANEOUS', 'HARD', '2026-12-01 10:00:00+00');
        $this->addLink($admin, self::L4, self::PV, '11c00000-0000-4000-8000-0000000000ff', self::T3, self::T16, 'NOT_SIMULTANEOUS', 'PREFERRED', '2026-12-01 10:00:00+00');
        $this->addLink($admin, self::L3, self::PP, null, self::T1, self::T3, 'NOT_SIMULTANEOUS', 'PREFERRED', '2026-12-05 10:00:00+00');
        $this->addLink($admin, self::L5, self::PP, null, self::T3, self::T16, 'BACK_TO_BACK', 'HARD', '2026-12-05 10:00:00+00');
        $this->addSecondClub($admin, $seasonPlan);

        return $admin;
    }

    /** Un plan de vacances de la saison, né le 01/12, et sa version ; validé = sa version choisie. */
    private function addPeriod(Connection $admin, string $plan, string $version, string $name, bool $validated): void
    {
        $admin->executeStatement(
            'INSERT INTO schedule_plan SELECT * FROM json_populate_record(NULL::schedule_plan, (SELECT (row_to_json(p)::jsonb || jsonb_build_object(\'id\', ?::text, \'type\', \'HOLIDAY\', \'name\', ?::text, \'calendar_entry_id\', NULL, \'chosen_schedule_id\', NULL, \'lock_source_schedule_id\', NULL, \'structure_changed_at\', NULL, \'last_version_number\', 1, \'created_at\', \'2026-12-01T09:00:00+00:00\'))::json FROM schedule_plan p WHERE p.season_id = ? AND p.type = \'SEASON\'))',
            [$plan, $name, self::SEASON],
        );
        $admin->executeStatement(
            'INSERT INTO schedule SELECT * FROM json_populate_record(NULL::schedule, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'schedule_plan_id\', ?::text, \'version_number\', 1))::json FROM schedule s WHERE s.id = ?))',
            [$version, $plan, self::VERSION],
        );
        if ($validated) {
            $admin->executeStatement('UPDATE schedule_plan SET chosen_schedule_id = ? WHERE id = ?', [$version, $plan]);
        }
    }

    private function addLink(Connection $admin, string $id, string $plan, ?string $copiedFrom, string $teamA, string $teamB, string $type, string $intensity, string $createdAt): void
    {
        $admin->executeStatement(
            'INSERT INTO team_link SELECT * FROM json_populate_record(NULL::team_link, (SELECT (row_to_json(l)::jsonb || jsonb_build_object(\'id\', ?::text, \'schedule_plan_id\', ?::text, \'copied_from_id\', ?::text, \'team_a_id\', ?::text, \'team_b_id\', ?::text, \'link_type\', ?::text, \'training_intensity\', ?::text, \'created_at\', ?::text))::json FROM team_link l WHERE l.id = ?))',
            [$id, $plan, $copiedFrom, $teamA, $teamB, $type, $intensity, $createdAt, self::L1],
        );
    }

    /**
     * Le club 2, cloné du club 1 sans ses copies : une saison, deux équipes, son planning de saison (une version) et des
     * vacances validées nées le 01/12, une passerelle née le 10/12. Clés suspendues le temps du clonage (les lignes que
     * les clones désignent, catégories et autres, restent celles du club 1 : la migration ne les lit pas).
     */
    private function addSecondClub(Connection $admin, string $seasonPlan): void
    {
        $admin->executeStatement('SET session_replication_role = replica');
        $admin->executeStatement(
            'INSERT INTO club SELECT * FROM json_populate_record(NULL::club, (SELECT (row_to_json(c)::jsonb || jsonb_build_object(\'id\', ?::text, \'name\', \'Club deux\', \'slug\', \'club-deux\', \'ffbb_club_code\', NULL))::json FROM club c WHERE c.id = ?))',
            [self::CLUB_2, self::CLUB],
        );
        $admin->executeStatement(
            'INSERT INTO season SELECT * FROM json_populate_record(NULL::season, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'club_id\', ?::text))::json FROM season s WHERE s.id = ?))',
            [self::SEASON_2, self::CLUB_2, self::SEASON],
        );
        foreach ([self::C2_T1 => self::T1, self::C2_T2 => self::T2] as $team => $source) {
            $admin->executeStatement(
                'INSERT INTO team SELECT * FROM json_populate_record(NULL::team, (SELECT (row_to_json(t)::jsonb || jsonb_build_object(\'id\', ?::text, \'club_id\', ?::text, \'season_id\', ?::text))::json FROM team t WHERE t.id = ?))',
                [$team, self::CLUB_2, self::SEASON_2, $source],
            );
        }
        foreach ([self::S2 => $seasonPlan, self::P2 => self::PV] as $plan => $source) {
            $admin->executeStatement(
                'INSERT INTO schedule_plan SELECT * FROM json_populate_record(NULL::schedule_plan, (SELECT (row_to_json(p)::jsonb || jsonb_build_object(\'id\', ?::text, \'club_id\', ?::text, \'season_id\', ?::text, \'chosen_schedule_id\', NULL))::json FROM schedule_plan p WHERE p.id = ?))',
                [$plan, self::CLUB_2, self::SEASON_2, $source],
            );
        }
        $admin->executeStatement(
            'INSERT INTO schedule SELECT * FROM json_populate_record(NULL::schedule, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'club_id\', ?::text, \'season_id\', ?::text, \'schedule_plan_id\', ?::text))::json FROM schedule s WHERE s.id = ?))',
            [self::S2_VERSION, self::CLUB_2, self::SEASON_2, self::S2, self::VERSION],
        );
        $p2Version = '5c4e0000-0000-4000-8000-0000000000a3';
        $admin->executeStatement(
            'INSERT INTO schedule SELECT * FROM json_populate_record(NULL::schedule, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'club_id\', ?::text, \'season_id\', ?::text, \'schedule_plan_id\', ?::text))::json FROM schedule s WHERE s.id = ?))',
            [$p2Version, self::CLUB_2, self::SEASON_2, self::P2, self::VERSION],
        );
        $admin->executeStatement('UPDATE schedule_plan SET chosen_schedule_id = ? WHERE id = ?', [self::S2_VERSION, self::S2]);
        $admin->executeStatement('UPDATE schedule_plan SET chosen_schedule_id = ? WHERE id = ?', [$p2Version, self::P2]);
        $admin->executeStatement(
            'INSERT INTO team_link SELECT * FROM json_populate_record(NULL::team_link, (SELECT (row_to_json(l)::jsonb || jsonb_build_object(\'id\', ?::text, \'club_id\', ?::text, \'season_id\', ?::text, \'schedule_plan_id\', ?::text, \'copied_from_id\', NULL, \'team_a_id\', ?::text, \'team_b_id\', ?::text, \'training_intensity\', \'PREFERRED\', \'created_at\', \'2026-12-10T10:00:00+00:00\'))::json FROM team_link l WHERE l.id = ?))',
            [self::C2_LINK, self::CLUB_2, self::SEASON_2, self::S2, self::C2_T1, self::C2_T2, self::L1],
        );
        $admin->executeStatement('SET session_replication_role = DEFAULT');
    }

    /** Les copies de version telles que le code d'avant les écrivait (famille `TeamLink`), après la migration. */
    private function writeOldCopies(Connection $admin): void
    {
        $link = static fn (string $a, string $b, string $intensity): array => ['linkType' => 'NOT_SIMULTANEOUS', 'teamAId' => $a, 'teamBId' => $b, 'trainingIntensity' => $intensity];
        $this->writeCopy($admin, self::CLUB, self::SEASON, self::VERSION, ['TeamLink' => [
            self::L1 => $link(self::T1, self::T2, 'PREFERRED'),
            self::GONE_KEPT => $link(self::T2, self::T16, 'HARD'),
            self::GONE_TEAMLESS => $link(self::T1, self::MISSING_TEAM, 'HARD'),
        ]]);
        $this->writeCopy($admin, self::CLUB, self::SEASON, self::PV_VERSION, ['TeamLink' => [
            self::L1_COPY => $link(self::T1, self::T2, 'HARD'),
            self::GONE_IN_PERIOD => $link(self::T2, self::T16, 'PREFERRED'),
        ]]);
        $this->writeCopy($admin, self::CLUB, self::SEASON, self::PP_VERSION, ['Team' => []]);
        $this->writeCopy($admin, self::CLUB_2, self::SEASON_2, self::S2_VERSION, ['TeamLink' => [
            self::C2_LINK => $link(self::C2_T1, self::C2_T2, 'PREFERRED'),
        ]]);
    }

    /** @param array<string, array<string, mixed>> $data */
    private function writeCopy(Connection $admin, string $club, string $season, string $versionId, array $data): void
    {
        $admin->executeStatement(
            'INSERT INTO schedule_state (id, created_at, updated_at, club_id, season_id, schedule_id, data) VALUES (gen_random_uuid(), now(), now(), ?, ?, ?, ?)',
            [$club, $season, $versionId, json_encode($data, \JSON_THROW_ON_ERROR)],
        );
    }

    /** @return array<string, array<string, mixed>> la famille `PlanTeamLink` de la copie, clés triées */
    private function boxesOf(Connection $admin, string $versionId): array
    {
        $data = $admin->fetchOne('SELECT data FROM schedule_state WHERE schedule_id = ?', [$versionId]);
        self::assertIsString($data, \sprintf('la version %s a sa copie', $versionId));
        $decoded = json_decode($data, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('PlanTeamLink', $decoded, \sprintf('la copie de %s porte la famille PlanTeamLink', $versionId));
        self::assertIsArray($decoded['PlanTeamLink']);
        $boxes = [];
        foreach ($decoded['PlanTeamLink'] as $id => $box) {
            self::assertIsArray($box);
            ksort($box);
            $boxes[(string) $id] = $box;
        }
        ksort($boxes);

        return $boxes;
    }

    /**
     * L'attendu trié par identifiant de case, comme `boxesOf()` trie le constaté : l'ordre de la famille ne compte pas,
     * chaque case et chacun de ses champs restent comparés à l'identique.
     *
     * @param array<string, array<string, mixed>> $boxes
     *
     * @return array<string, array<string, mixed>>
     */
    private function sortedById(array $boxes): array
    {
        ksort($boxes);

        return $boxes;
    }

    /** @return array<string, mixed> une case cochée, champs froids triés */
    private function box(string $teamA, string $teamB, string $link, string $intensity): array
    {
        return ['participates' => true, 'teamAId' => $teamA, 'teamBId' => $teamB, 'teamLinkId' => $link, 'trainingIntensity' => $intensity];
    }

    private function plan(Connection $admin, string $key): string
    {
        return match ($key) {
            'S' => (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = \'SEASON\'', [self::SEASON]),
            'PV' => self::PV,
            'PP' => self::PP,
            'S2' => self::S2,
            'P2' => self::P2,
            default => throw new LogicException($key),
        };
    }

    /** L'empreinte de tout ce que la migration et la commande peuvent écrire : rien écrit = empreinte égale. */
    private function footprint(Connection $admin): string
    {
        $parts = [];
        foreach (['team_link', 'schedule_state', 'schedule_plan', 'doctrine_migration_versions'] as $table) {
            $parts[] = (string) $admin->fetchOne(\sprintf('SELECT COALESCE(md5(string_agg(t::text, \'|\' ORDER BY t::text)), \'\') FROM %s t', $table));
        }
        if ((bool) $admin->fetchOne('SELECT to_regclass(\'public.plan_team_link\') IS NOT NULL')) {
            $parts[] = (string) $admin->fetchOne('SELECT COALESCE(md5(string_agg(t::text, \'|\' ORDER BY t.id)), \'\') FROM plan_team_link t');
        }

        return implode(',', $parts);
    }

    private function migrateOrFail(): void
    {
        [$code, $output] = $this->runFrozenMigrations();
        self::assertSame(0, $code, 'la migration du lot 11 se joue sur le décor des copies : ' . $output);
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
}
