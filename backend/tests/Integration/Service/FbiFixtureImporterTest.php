<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Clock\DevClockStore;
use App\Entity\Club;
use App\Entity\Competition;
use App\Entity\FbiCorrection;
use App\Entity\FbiIngestion;
use App\Entity\Fixture;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\Venue;
use App\Enum\CompetitionType;
use App\Enum\FbiCorrectionCloseSource;
use App\Enum\FbiCorrectionField;
use App\Enum\FbiIngestionSource;
use App\Enum\FixtureHomeAway;
use App\Enum\FixturePlacementSource;
use App\Enum\FixtureReviewState;
use App\Enum\FixtureStatus;
use App\Enum\FixtureUnplacedReason;
use App\Enum\SeasonStatus;
use App\Exception\ImportRejectedException;
use App\Matches\CompetitionClassifier;
use App\Matches\CompetitionRegistry;
use App\Matches\FederalFollowUp;
use App\Plans\PlanComposition;
use App\Repository\FbiIngestionRepository;
use App\Service\Basketball\VenueLabelNormalizer;
use App\Service\FbiFixtureImporter;
use App\Service\SeasonResolver;
use App\Tests\CreatesCompetitionsTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\StagesFixturesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

/**
 * FBI club-wide importer (cadrage P1-4 §3, REAL format — the frozen sample
 * tests/Fixtures/fbi/rechercherRencontre.xlsx IS the measured export, 124 rows):
 * analyze() = dry-run mapping table, import() = one-pass create + diff/update.
 *
 * Every PR-4 guard keeps a successor here: derby, unknown club, invalid dates,
 * overlong number, pinned reader, missing columns, word-boundary needle.
 */
#[Group('integration')]
final class FbiFixtureImporterTest extends KernelTestCase
{
    use CreatesCompetitionsTrait;
    use CreatesPeopleAndPlacesTrait;
    use StagesFixturesTrait;
    use TenantGucTrait;

    private const CLUB_NAME = 'BC Testville';

    private const REAL_EXPORT = __DIR__ . '/../../Fixtures/fbi/rechercherRencontre.xlsx';

    private const REAL_CLUB_NAME = 'B CHARPENNES CROIX LUIZET';

    private EntityManagerInterface $em;

    private FbiFixtureImporter $importer;

    private Club $club;

    private Team $team;

    /** @var list<string> */
    private array $tempFiles = [];

    /** Gymnase par défaut (sans alias) pour l'appariement automatique de {@see importMapped}. */
    private ?string $defaultVenueId = null;

    // ── The real export ────────────────────────────────────────────────────

    public function testRealExportAnalyzeGroupsEveryDivision(): void
    {
        [$club] = $this->realClub();

        $result = $this->importer->analyze(self::REAL_EXPORT, $club);

        // 124 data rows, 2 « Exempt » bye rounds (fact F5), zero row errors —
        // every remaining row carries the club needle on exactly one side.
        self::assertSame(124, $result['totalRows']);
        self::assertSame(2, $result['exempted']);
        self::assertSame([], $result['errors']);

        // 14 divisions (fact F1), none mapped yet, sum of rows = 122.
        self::assertCount(14, $result['divisions']);
        self::assertSame(122, array_sum(array_column($result['divisions'], 'rowCount')));
        foreach ($result['divisions'] as $division) {
            self::assertNull($division['teamId']);
            self::assertNull($division['competitionId']);
            // One club team per division in the real file → no label needed.
            self::assertNull($division['fbiTeamLabel']);
        }

        $byName = array_column($result['divisions'], 'rowCount', 'name');
        self::assertSame(22, $byName['DF2'] ?? null);
        self::assertSame(10, $byName['PNM'] ?? null);
        // Fact F8: the trailing-space division is normalized for GROUPING but
        // displayed trimmed-only (mb_substr of the trimmed cell).
        self::assertArrayHasKey('RFU13 Brassage', $byName);
    }

    public function testRealExportImportsMappedDivisionsInOnePass(): void
    {
        [$club, $teamA, $teamB] = $this->realClub();
        // Chantier A — les domiciles DF2+PNM du réel export jouent tous « GYMNASE MATEO » :
        // on apparie ce libellé au gymnase du club au dépôt (sans alias → inerte tant que
        // le serveur n'enforce pas ; couvre les domiciles une fois la règle en vigueur).
        $venueMateo = $this->createVenue('Gymnase Matéo');

        $result = $this->importer->import(self::REAL_EXPORT, $club, [
            ['division' => 'DF2', 'fbiTeamLabel' => null, 'teamId' => $teamA->getId()],
            ['division' => 'PNM', 'fbiTeamLabel' => null, 'teamId' => $teamB->getId()],
        ], [], null, [['label' => 'GYMNASE MATEO', 'venueId' => $venueMateo]]);

        self::assertSame(32, $result['created']); // 22 DF2 + 10 PNM
        self::assertSame(0, $result['updated']);
        self::assertSame(0, $result['unchanged']);
        self::assertSame(2, $result['exempted']);
        self::assertSame([], $result['errors']);
        self::assertSame([], $result['warnings']);
        self::assertCount(12, $result['unmappedDivisions']);

        // Fact F2: « 00:00 » = hour NOT set → null kickoff. DF2 n°169 is away
        // at La Perréonnaise with the venue label carried (fact F3).
        $df2 = $this->em->getRepository(Fixture::class)->findOneBy(['teamId' => $teamA->getId(), 'externalRef' => '169']);
        self::assertNotNull($df2);
        self::assertSame(FixtureHomeAway::AWAY, $df2->getHomeAway());
        self::assertNull($df2->getKickoffTime());
        self::assertSame('SALLE POLYVALENTE', $df2->getFbiVenueLabel());
        self::assertSame('2027-01-30', $df2->getMatchDate()->format('Y-m-d'));
        self::assertSame('LA PERREONNAISE BASKET', $df2->getOpponentLabel());
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($df2));

        // PNM arrives timed (regional matches carry real hours).
        $pnm = $this->em->getRepository(Fixture::class)->findOneBy(['teamId' => $teamB->getId(), 'externalRef' => '101118']);
        self::assertSame(FixtureHomeAway::HOME, $pnm?->getHomeAway());
        self::assertSame('15:30', $pnm?->getKickoffTime()?->format('H:i'));
        self::assertSame('GYMNASE MATEO', $pnm?->getFbiVenueLabel());

        // The mapping persisted (fact F7): the SAME file re-imported without
        // any mapping resolves alone and changes nothing.
        $again = $this->importer->import(self::REAL_EXPORT, $club, []);
        self::assertSame(0, $again['created']);
        self::assertSame(0, $again['updated']);
        self::assertSame(32, $again['unchanged']);
        self::assertCount(12, $again['unmappedDivisions']);
    }

    // ── One-pass mapping mechanics ─────────────────────────────────────────

    public function testUnmappedDivisionRowsAreReportedNotCreatedNotErrors(): void
    {
        $file = $this->xlsx([
            ['D2', 'R1001', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Gymnase X'],
        ]);

        $result = $this->importer->import($file, $this->club, []);

        self::assertSame(0, $result['created']);
        self::assertSame([], $result['errors']);
        self::assertSame([['name' => 'D2', 'fbiTeamLabel' => null, 'rowCount' => 1]], $result['unmappedDivisions']);
        self::assertCount(0, $this->em->getRepository(Fixture::class)->findBy(['teamId' => $this->team->getId()]));
    }

    public function testMappingPersistsACompetitionAndInfersBrassage(): void
    {
        $result = $this->importMapped([
            ['RMU18 Brassage', 'R2001', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '', ''],
        ], [
            ['division' => 'RMU18 Brassage', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId()],
        ]);

        self::assertSame(1, $result['created']);
        $competition = self::getContainer()->get(CompetitionRegistry::class)->competitionsOf($this->team->getId())[0] ?? null;
        self::assertSame('RMU18 Brassage', $competition?->getName());
        self::assertSame(CompetitionType::BRASSAGE, $competition?->getCompetitionType());

        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'R2001']);
        self::assertSame($competition?->getId(), $fixture?->getCompetitionId());
    }

    public function testTwoClubTeamsInOneDivisionResolveByLabel(): void
    {
        $teamTwo = $this->createTeam('U15-2');
        $rows = [
            ['D2', 'A1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', ''],
            ['D2', 'A2', 'BC TESTVILLE - 2', 'AS Y', '03/10/2026', '', ''],
        ];
        $file = $this->xlsx($rows);

        // Analyze splits the division per club-team label (décision fondateur
        // 2026-08-02 : le suffixe « - 2 » appareille la 2ᵉ équipe).
        $analysis = $this->importer->analyze($file, $this->club);
        $labels = array_column($analysis['divisions'], 'fbiTeamLabel');
        sort($labels);
        self::assertSame(['BC TESTVILLE - 1', 'BC TESTVILLE - 2'], $labels);

        $result = $this->importMapped($rows, [
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 1', 'teamId' => $this->team->getId()],
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 2', 'teamId' => $teamTwo->getId()],
        ]);

        self::assertSame(2, $result['created']);
        self::assertSame('AS X', $this->em->getRepository(Fixture::class)->findOneBy(['teamId' => $this->team->getId()])?->getOpponentLabel());
        self::assertSame('AS Y', $this->em->getRepository(Fixture::class)->findOneBy(['teamId' => $teamTwo->getId()])?->getOpponentLabel());

        // The stored labels resolve the re-analyze without any new mapping.
        $again = $this->importer->analyze($file, $this->club);
        foreach ($again['divisions'] as $division) {
            self::assertNotNull($division['teamId']);
        }
    }

    // ── Un dépôt range chaque match sous la bonne équipe (lot 7, PR 3b, ligne 6 du plan) ──────
    // Logique à cas nommée par le plan (résolution d'une division par ses engagements) ; le scénario
    // `une-rencontre-importee-dit-si-elle-est-traitee.feature` (deux équipes dans une division) prouve
    // la promesse de bout en bout.

    /**
     * Une division neuve jouée par deux équipes donne deux compétitions de même nom, chacune avec l'engagement de son
     * équipe et son libellé (Q8) ; le re-dépôt du même fichier, sans correspondance, n'ajoute rien.
     */
    public function testANewDivisionPlayedByTwoTeamsGivesOneCompetitionPerTeamAndARedepositAddsNothing(): void
    {
        $teamTwo = $this->createTeam('U13-2');
        $rows = [
            ['D2', 'A1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', ''],
            ['D2', 'A2', 'BC TESTVILLE - 2', 'AS Y', '03/10/2026', '', ''],
        ];

        $first = $this->importMapped($rows, [
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 1', 'teamId' => $this->team->getId()],
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 2', 'teamId' => $teamTwo->getId()],
        ]);

        self::assertSame(2, $first['created']);
        $engagements = $this->engagementsNamed('D2');
        $expected = [[$this->team->getId(), 'BC TESTVILLE - 1'], [$teamTwo->getId(), 'BC TESTVILLE - 2']];
        $actual = array_values($engagements);
        usort($expected, static fn (array $a, array $b): int => strcmp((string) $a[0], (string) $b[0]));
        usort($actual, static fn (array $a, array $b): int => strcmp((string) $a[0], (string) $b[0]));
        self::assertSame($expected, $actual, 'deux compétitions « D2 », un engagement chacune, celui de son équipe et de son libellé');
        self::assertSame($this->competitionOfTeamNamed($this->team->getId(), 'D2'), $this->fixtureCompetitionAndTeam('A1'), 'le match du libellé « - 1 » est à sa compétition');
        self::assertSame($this->competitionOfTeamNamed($teamTwo->getId(), 'D2'), $this->fixtureCompetitionAndTeam('A2'), 'le match du libellé « - 2 » est à sa compétition');
        $counts = $this->matchesCounts();

        $again = $this->importMapped($rows, []);

        self::assertSame(0, $again['created'], 'le re-dépôt ne crée rien');
        self::assertSame([], $again['unmappedDivisions'], 'chaque libellé retrouve son engagement sans correspondance');
        self::assertSame($counts, $this->matchesCounts(), 'ni compétition, ni engagement, ni match de plus');
    }

    /**
     * Re-dépôt d'un fichier qui ne porte qu'un des deux libellés d'une division jouée par deux engagements de même
     * nom : l'étiquette de la ligne décide (fin de C34, jamais « la première compétition de ce nom »).
     */
    public function testARedepositCarryingOneLabelOfTwoEngagementsGoesToTheEngagementOfThatLabel(): void
    {
        $teamTwo = $this->createTeam('U13-2');
        $this->importMapped([
            ['D2', 'A1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', ''],
            ['D2', 'A2', 'BC TESTVILLE - 2', 'AS Y', '03/10/2026', '', ''],
        ], [
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 1', 'teamId' => $this->team->getId()],
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 2', 'teamId' => $teamTwo->getId()],
        ]);

        $result = $this->importMapped([
            ['D2', 'A2', 'BC TESTVILLE - 2', 'AS Y', '03/10/2026', '', ''],
            ['D2', 'A3', 'BC TESTVILLE - 2', 'AS Z', '10/10/2026', '', ''],
        ], []);

        self::assertSame(1, $result['created'], 'seul le match neuf est créé');
        self::assertSame([], $result['unmappedDivisions']);
        self::assertSame($this->competitionOfTeamNamed($teamTwo->getId(), 'D2'), $this->fixtureCompetitionAndTeam('A3'), 'le match neuf du libellé « - 2 » va à l\'engagement de ce libellé, jamais à la première compétition « D2 »');
        self::assertSame($this->competitionOfTeamNamed($this->team->getId(), 'D2'), $this->fixtureCompetitionAndTeam('A1'), 'le match de l\'autre équipe, absent du fichier, est intact');
    }

    /**
     * Une division connue d'un seul engagement, re-déposée avec deux étiquettes du club (une seconde équipe y entre) :
     * la seule compétition de ce nom ne prend que les lignes de son libellé — celles de l'autre étiquette sont « à faire
     * correspondre », jamais rangées sous l'équipe déjà engagée (le cas (1) de la résolution exige une seule étiquette
     * dans le fichier).
     */
    public function testATwoLabelRedepositOfASingleEngagementDivisionLeavesTheNewLabelToBeMatched(): void
    {
        $this->importMapped([['D2', 'A1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', '']], [
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 1', 'teamId' => $this->team->getId()],
        ]);
        $mine = $this->competitionOfTeamNamed($this->team->getId(), 'D2');

        $result = $this->importMapped([
            ['D2', 'A1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', ''],
            ['D2', 'A2', 'BC TESTVILLE - 2', 'AS Y', '03/10/2026', '', ''],
        ], []);

        self::assertSame(0, $result['created'], 'le match connu ne se recrée pas, celui de la nouvelle étiquette attend sa correspondance');
        self::assertSame(['D2'], array_column($result['unmappedDivisions'], 'name'), 'la nouvelle étiquette est « à faire correspondre »');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture WHERE external_ref = ?', ['A2']), 'aucun match de « - 2 » sous l\'équipe de « - 1 »');
        self::assertSame($mine, $this->fixtureCompetitionAndTeam('A1'), 'le match de « - 1 » reste à son engagement');
    }

    /**
     * La correspondance choisie par le dépôt passe avant la résolution par les engagements : une division que les
     * engagements rangeraient sous une équipe (son libellé y est stocké) va à l'équipe que le gestionnaire désigne dans
     * ce dépôt, dans la compétition de cette équipe.
     */
    public function testTheDepositsOwnMappingWinsOverTheEngagementResolution(): void
    {
        $teamTwo = $this->createTeam('U13-2');
        $this->importMapped([['D2', 'A1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', '']], [
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 1', 'teamId' => $this->team->getId()],
        ]);

        $result = $this->importMapped([['D2', 'A9', 'BC TESTVILLE - 1', 'AS Z', '10/10/2026', '', '']], [
            ['division' => 'D2', 'fbiTeamLabel' => null, 'teamId' => $teamTwo->getId()],
        ]);

        self::assertSame(1, $result['created']);
        self::assertSame($this->competitionOfTeamNamed($teamTwo->getId(), 'D2'), $this->fixtureCompetitionAndTeam('A9'), 'le match va à l\'équipe que le dépôt désigne, jamais à celle que le libellé stocké désignerait');
    }

    /**
     * Deux engagements de même nom sans libellé stocké (données anciennes) : un fichier à une seule étiquette ne sait
     * pas dire laquelle des deux équipes il porte — la division revient « à faire correspondre », rien n'est créé.
     */
    public function testARedepositCarryingOneLabelOfTwoLabelLessEngagementsIsToBeMatched(): void
    {
        $teamTwo = $this->createTeam('U13-2');
        $this->competitionFor($this->team->getId(), 'D2');
        $this->competitionFor($teamTwo->getId(), 'D2');
        $counts = $this->matchesCounts();

        $result = $this->importMapped([['D2', 'A3', 'BC TESTVILLE - 2', 'AS Z', '10/10/2026', '', '']], []);

        self::assertSame(0, $result['created'], 'aucun match n\'est rangé au hasard');
        self::assertSame(['D2'], array_column($result['unmappedDivisions'], 'name'), 'la division est rendue « à faire correspondre »');
        self::assertSame($counts, $this->matchesCounts(), 'rien n\'est écrit');
    }

    /**
     * Le nom ne fait jamais entrer une équipe dans une compétition existante : une division connue pour une autre
     * équipe donne, à la correspondance, une compétition neuve pour l'équipe choisie, et le match y va ; la compétition
     * de l'autre équipe garde son seul engagement.
     */
    public function testADivisionKnownForAnotherTeamGivesANewCompetitionForTheMappedTeam(): void
    {
        $teamTwo = $this->createTeam('U13-2');
        $existing = $this->competitionFor($this->team->getId(), 'D3');

        $result = $this->importMapped([['D3', 'B1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', '']], [
            ['division' => 'D3', 'fbiTeamLabel' => null, 'teamId' => $teamTwo->getId()],
        ]);

        self::assertSame(1, $result['created']);
        $mine = $this->competitionOfTeamNamed($teamTwo->getId(), 'D3');
        self::assertNotSame($existing->getId(), $mine[0], 'une compétition neuve pour l\'équipe choisie');
        self::assertSame($mine, $this->fixtureCompetitionAndTeam('B1'), 'le match est à l\'équipe choisie, dans sa compétition');
        self::assertSame([$existing->getId() => [$this->team->getId(), null]], array_intersect_key($this->engagementsNamed('D3'), [$existing->getId() => true]), 'la compétition de l\'autre équipe garde son seul engagement');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture WHERE competition_id = ?', [$existing->getId()]), 'aucun match n\'entre dans la compétition de l\'autre équipe');
    }

    /**
     * Une seule comparaison de noms, normalisée (fin de C33, §12 du plan) : une division « d2 » mise en correspondance
     * avec une équipe qui a déjà « D2 » réutilise sa compétition, jamais une seconde.
     */
    public function testAMappedDivisionWhoseNameDiffersOnlyByCaseReusesTheTeamsCompetition(): void
    {
        $existing = $this->competitionFor($this->team->getId(), 'D2');

        $result = $this->importMapped([['d2', 'C1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', '']], [
            ['division' => 'd2', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId()],
        ]);

        self::assertSame(1, $result['created']);
        self::assertSame([$existing->getId(), $this->team->getId()], $this->fixtureCompetitionAndTeam('C1'), 'le match va à la compétition existante de l\'équipe');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM engagement WHERE team_id = ?', [$this->team->getId()]), 'aucune seconde compétition pour l\'équipe');
    }

    /**
     * Lot 7, PR 6b : un dépôt qui range ses rencontres dans une compétition créée à la main (MANUAL) la fait FBI — ses
     * matchs, déposés ou posés à la main, sont désormais suivis. « Amicaux », la compétition d'office, reste MANUAL même
     * quand une division amicale y est appariée.
     */
    public function testADepositIntoAHandMadeCompetitionMakesItFbiButNeverAmicaux(): void
    {
        $handMade = $this->competitionFor($this->team->getId(), 'D2');
        $amicaux = $this->friendlyCompetitionIdFor($this->team->getId(), $this->club->getId(), $this->team->getSeasonId());
        $sources = fn (): array => array_map(fn (string $id): string => (string) $this->em->getConnection()->fetchOne('SELECT source FROM competition WHERE id = ?', [$id]), [$handMade->getId(), $amicaux]);
        self::assertSame(['MANUAL', 'MANUAL'], $sources(), 'témoin : les deux naissent hors FBI');

        $result = $this->importMapped([['D2', 'S1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', ''], ['Amical PNF', 'S2', 'BC TESTVILLE - 1', 'AS Y', '10/10/2026', '', '']], [
            ['division' => 'D2', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId(), 'competitionId' => $handMade->getId()],
            ['division' => 'Amical PNF', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId(), 'competitionId' => $amicaux],
        ]);

        self::assertSame(2, $result['created'], 'témoin : les deux rencontres sont déposées');
        self::assertSame([$handMade->getId(), $this->team->getId()], $this->fixtureCompetitionAndTeam('S1'), 'témoin : la rencontre entre dans la compétition créée à la main');
        self::assertSame(['FBI', 'MANUAL'], $sources(), 'la compétition créée à la main devient FBI ; « Amicaux » reste MANUAL');
        // Lot 7, PR 6b — la proposition vers « Amicaux » est ignorée : l'amical fédéral entre dans la compétition de son libellé, suivi.
        $this->assertTrackedFederalMatchOutsideAmicaux('S2', $amicaux, CompetitionType::FRIENDLY);
        self::assertSame('Amicaux', $this->em->getConnection()->fetchOne('SELECT name FROM competition WHERE id = ?', [$amicaux]), '« Amicaux » n\'est pas renommée au libellé de la division');
    }

    /**
     * Lot 7, PR 6b : une division du fichier qui porte le nom « Amicaux » n'entre jamais dans la compétition d'office
     * (MANUAL, non suivie) retrouvée par son nom — elle a sa propre compétition, FBI, et ses matchs sont suivis. Sa nature
     * est celle que le classement donne au libellé (« Amicaux » n'ouvre pas sur « amical » : championnat).
     */
    public function testADivisionNamedAmicauxNeverLandsInTheDefaultFriendly(): void
    {
        $amicaux = $this->friendlyCompetitionIdFor($this->team->getId(), $this->club->getId(), $this->team->getSeasonId());

        $result = $this->importMapped([['Amicaux', 'S3', 'BC TESTVILLE - 1', 'AS Z', '10/10/2026', '', '']]);

        self::assertSame(1, $result['created'], 'témoin : la rencontre est déposée');
        $this->assertTrackedFederalMatchOutsideAmicaux('S3', $amicaux, CompetitionClassifier::classify('Amicaux'));
    }

    /**
     * Lot 7, PR 6b : au re-dépôt sans correspondance, une division « Amicaux » ne se résout jamais vers l'engagement de
     * l'équipe dans la compétition d'office — elle reste « à faire correspondre », aucun match n'y entre non suivi.
     */
    public function testAnUnmappedDivisionNamedAmicauxIsToBeMatchedNeverResolvedIntoTheDefaultFriendly(): void
    {
        $amicaux = $this->friendlyCompetitionIdFor($this->team->getId(), $this->club->getId(), $this->team->getSeasonId());

        $result = $this->importMapped([['Amicaux', 'S4', 'BC TESTVILLE - 1', 'AS Z', '10/10/2026', '', '']], []);

        self::assertSame(0, $result['created'], 'aucun match n\'est rangé d\'office dans « Amicaux »');
        self::assertSame([['name' => 'Amicaux', 'fbiTeamLabel' => null, 'rowCount' => 1]], $result['unmappedDivisions'], 'la division est à faire correspondre');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture WHERE competition_id = ?', [$amicaux]), '« Amicaux » ne reçoit aucun match du fichier');
    }

    // ── Poule guard + completeness + suggestion (P1-4 PR F2) ─────────────────

    public function testWrongFileOnAPairedDivisionIsRefusedNamedAndSkipped(): void
    {
        // The division is paired to a poule whose clubs are known; the file's
        // opponents are ALL foreign (> 50 %) → error NAMED, division SKIPPED,
        // the other division still imports (founder decision 2026-08-03).
        $paired = $this->pairedCompetition('D2', ['AS VOISINS', 'BC RIVAUX', 'ES AILLEURS'], 12);
        $teamTwo = $this->createTeam('U15-2');

        $result = $this->importMapped([
            ['D2', 'X1', 'BC TESTVILLE - 1', 'US INCONNU', '03/10/2026', '', ''],
            ['D2', 'X2', 'BC TESTVILLE - 1', 'CS MYSTERE', '10/10/2026', '', ''],
            ['D3', 'Y1', 'BC TESTVILLE - 1', 'AS Libre', '03/10/2026', '', ''],
        ], [
            ['division' => 'D3', 'fbiTeamLabel' => null, 'teamId' => $teamTwo->getId()],
        ]);

        self::assertSame(1, $result['created'], 'the healthy division imports');
        self::assertNull($this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'X1']), 'the faulty division is skipped');
        $pouleErrors = array_values(array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'hors de la poule')));
        self::assertCount(1, $pouleErrors);
        self::assertStringContainsString('Division « D2 » ignorée', $pouleErrors[0]);
        self::assertStringContainsString('US INCONNU', $pouleErrors[0]);
        self::assertSame($paired->getId(), $this->em->getRepository(Competition::class)->findOneBy(['name' => 'D2'])?->getId());
    }

    public function testMinorPouleDriftIsAWarningNotARefusal(): void
    {
        // 1 unknown out of 3 distinct (≤ 50 %) → POULE_MISMATCH warning, import passes.
        $this->pairedCompetition('D2', ['AS VOISINS', 'BC RIVAUX', 'ES AILLEURS'], 12);

        $result = $this->importMapped([
            ['D2', 'X1', 'BC TESTVILLE - 1', 'AS VOISINS', '03/10/2026', '', ''],
            ['D2', 'X2', 'BC TESTVILLE - 1', 'BC RIVAUX', '10/10/2026', '', ''],
            ['D2', 'X3', 'BC TESTVILLE - 1', 'US INTRUS', '17/10/2026', '', ''],
        ], []);

        self::assertSame(3, $result['created']);
        $mismatch = array_values(array_filter($result['warnings'], static fn (array $w): bool => 'POULE_MISMATCH' === $w['type']));
        self::assertCount(1, $mismatch);
        self::assertStringContainsString('US INTRUS', $mismatch[0]['message']);
    }

    public function testDivisionWithoutPairingIsNeverChecked(): void
    {
        // No FFBB refs on the competition → today's behaviour, zero control.
        $result = $this->importMapped([
            ['D2', 'X1', 'BC TESTVILLE - 1', 'N IMPORTE QUI', '03/10/2026', '', ''],
        ], [
            ['division' => 'D2', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId()],
        ]);

        self::assertSame(1, $result['created']);
        self::assertSame([], array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'poule')));
    }

    public function testCompletenessNamesThePartialFile(): void
    {
        // Expectation frozen at pairing: 22 matchdays; the file brings 2 → named.
        $this->pairedCompetition('D2', ['AS VOISINS', 'BC RIVAUX'], 22);

        $result = $this->importMapped([
            ['D2', 'X1', 'BC TESTVILLE - 1', 'AS VOISINS', '03/10/2026', '', ''],
            ['D2', 'X2', 'BC TESTVILLE - 1', 'BC RIVAUX', '10/10/2026', '', ''],
        ], []);

        self::assertCount(1, $result['completeness']);
        self::assertSame(2, $result['completeness'][0]['imported']);
        self::assertSame(22, $result['completeness'][0]['expected']);
    }

    public function testAnalyzeSuggestsThePairedCompetitionForAnUnmappedDivision(): void
    {
        // The real inter-phase case: the stored competition carries the OLD FBI
        // division label as its name (« RM2 »), the pairing gave it the CANONICAL
        // FFBB name — the NEW phase's file uses the canonical wording. The name
        // resolver misses, the canonical suggester hits → suggestion, never a
        // resolution (teamId stays null, the manager confirms).
        $this->pairedCompetition('RM2', ['AS VOISINS'], 14, canonicalName: 'Pré régionale masculine');
        $file = $this->xlsx([
            ['PRE REGIONALE MASCULINE', 'X1', 'BC TESTVILLE - 1', 'AS VOISINS', '03/10/2026', '', ''],
        ]);

        $analysis = $this->importer->analyze($file, $this->club);

        self::assertNull($analysis['divisions'][0]['teamId']);
        self::assertSame($this->team->getId(), $analysis['divisions'][0]['suggestedTeamId']);
    }

    public function testAnalyzeBridgesAnUnmappedDivisionBySignatureWhenTheCanonicalNameMisses(): void
    {
        // Décision fondateur 2026-10-01 — le nom stocké n'est NI le libellé du fichier
        // (« RM2 ») NI une variante normalisable du nom canonique : seul le PONT SIGNATURE
        // (code FBI « RM2 » → {R, div 2, M, seniors} ⇄ « … - Division 2 ») retrouve la
        // compétition appariée. Suggestion, jamais résolution (teamId reste null).
        $this->pairedCompetition('ANCIEN CODE', ['AS VOISINS'], 14, canonicalName: 'Régionale masculine seniors - Division 2');
        $file = $this->xlsx([
            ['RM2', 'X1', 'BC TESTVILLE - 1', 'AS VOISINS', '03/10/2026', '', ''],
        ]);

        $analysis = $this->importer->analyze($file, $this->club);

        self::assertNull($analysis['divisions'][0]['teamId'], 'a suggestion is never a resolution');
        self::assertSame($this->team->getId(), $analysis['divisions'][0]['suggestedTeamId'], 'the signature bridge finds the paired competition');
    }

    public function testARemapWithADriftedLabelUpdatesTheStoredOne(): void
    {
        // Multi-label division mapped once with « - 1 »… then the FBI export
        // drifts the club label. Re-mapping with the NEW label must update the
        // stored one — otherwise the division stays unmapped forever (the
        // manager re-maps, the import still says unmapped: a dead loop).
        $teamTwo = $this->createTeam('U15-2');
        $this->importMapped([
            ['D2', 'B1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', ''],
            ['D2', 'B2', 'BC TESTVILLE - 2', 'AS Y', '03/10/2026', '', ''],
        ], [
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 1', 'teamId' => $this->team->getId()],
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 2', 'teamId' => $teamTwo->getId()],
        ]);

        $result = $this->importMapped([
            ['D2', 'B3', 'BC TESTVILLE 1B', 'AS Z', '10/10/2026', '', ''],
            ['D2', 'B4', 'BC TESTVILLE - 2', 'AS W', '10/10/2026', '', ''],
        ], [
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE 1B', 'teamId' => $this->team->getId()],
        ]);

        self::assertSame(2, $result['created']);
        self::assertSame([], $result['unmappedDivisions']);
        $competition = self::getContainer()->get(CompetitionRegistry::class)->findForTeam($this->team->getId(), 'D2');
        self::assertSame('BC TESTVILLE 1B', null === $competition ? null : self::getContainer()->get(CompetitionRegistry::class)->engagementsOf($competition)[0]->fbiTeamLabel);
    }

    public function testForeignTeamInMappingIsRejected(): void
    {
        // Tenant+season filters make a foreign teamId invisible → clean 400,
        // no cross-tenant Competition write.
        $file = $this->xlsx([['D2', 'R1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '', '']]);

        $this->expectException(ImportRejectedException::class);
        $this->importer->import($file, $this->club, [
            ['division' => 'D2', 'fbiTeamLabel' => null, 'teamId' => '00000000-0000-4000-8000-000000000000'],
        ]);
    }

    // ── Diff/update semantics ──────────────────────────────────────────────

    /**
     * « Prendre le fichier » sur la DATE d'un match seulement PLACÉ : la date de FBI est écrite,
     * le match reste Placé dans son gymnase et le rapport dit « date du fichier retenue ».
     * Angle de statut jumeau de {@see testTakeFileOnADateKeepsStatusAndVenueAndResolvesTheEcart}
     * (même geste sur un « Déjà dans FBI ») — doublon voulu, point sensible : matchs.
     */
    public function testTakeFileOnTheDateOfAPlacedHomeKeepsItPlacedAndSaysIt(): void
    {
        $this->importMapped([['D2', 'R3001', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $venueId = $this->place('R3001');
        $id = $this->fixtureId('R3001');

        $result = $this->importMapped(
            [['D2', 'R3001', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']],
            null,
            [['fixtureId' => $id, 'field' => 'date', 'choice' => 'take_file']],
        );

        self::assertSame(0, $result['created']);
        self::assertSame(1, $result['updated']);
        self::assertSame([], $result['unresolvedDeviations']);
        self::assertSame('RESCHEDULED', $result['warnings'][0]['type']);
        self::assertSame('D2 n°R3001 : date du fichier retenue (10/10/2026).', $result['warnings'][0]['message']);

        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'R3001']);
        self::assertSame('2026-10-10', $fixture?->getMatchDate()->format('Y-m-d'));
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture), 'le match reste Placé');
        self::assertSame($venueId, $fixture?->getVenueId(), 'il garde son gymnase');
    }

    public function testHomeAwaySwitchUnplacesAndWarns(): void
    {
        $this->importMapped([['D2', 'R3002', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('R3002');

        // La ligue force le switch : mêmes équipes, côtés inversés.
        $result = $this->importMapped([['D2', 'R3002', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', '']]);

        self::assertSame(1, $result['updated']);
        self::assertSame('SWITCHED', $result['warnings'][0]['type']);
        self::assertStringContainsString('EXTÉRIEUR', $result['warnings'][0]['message']);
        self::assertStringContainsString('libéré', $result['warnings'][0]['message']);

        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'R3002']);
        self::assertSame(FixtureHomeAway::AWAY, $fixture?->getHomeAway());
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($fixture));
        self::assertNull($fixture?->getVenueId());
    }

    public function testRealHourChangeUpdatesInPlaceKeepingTheVenue(): void
    {
        // RMM-4: a kickoff écart on a PLACED home is a CHOICE — « take_file »
        // updates the hour IN PLACE (venue kept), the pre-RMM-4 behaviour.
        $this->importMapped([['D2', 'R3003', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $venueId = $this->place('R3003');
        $id = $this->fixtureId('R3003');

        $result = $this->importMapped(
            [['D2', 'R3003', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'take_file']],
        );

        // The hour is the league's; the venue stays the club's choice.
        self::assertSame(1, $result['updated']);
        self::assertSame([], $result['unresolvedDeviations']);
        self::assertSame('RESCHEDULED', $result['warnings'][0]['type']);

        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'R3003']);
        self::assertSame('17:00', $fixture?->getKickoffTime()?->format('H:i'));
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture));
        self::assertSame($venueId, $fixture?->getVenueId());
    }

    public function testZeroZeroNeverErasesAClubSetKickoff(): void
    {
        $this->importMapped([['D2', 'R3004', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '00:00', '']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'R3004']);
        self::assertNull($fixture?->getKickoffTime()); // fact F2: sentinel → not set

        // The club proposes 13:30 (places the match)…
        $fixture?->setKickoffTime(new DateTimeImmutable('1970-01-01 13:30'));
        $this->em->flush();

        // …and the league file still says 00:00: NOT an erasure.
        $result = $this->importMapped([['D2', 'R3004', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '00:00', '']]);

        self::assertSame(1, $result['unchanged']);
        self::assertSame(0, $result['updated']);
        $this->em->refresh($fixture);
        self::assertSame('13:30', $fixture->getKickoffTime()?->format('H:i'));
    }

    public function testVenueLabelDriftUpdatesSilently(): void
    {
        $this->importMapped([['D2', 'R3005', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '', 'Gymnase X']]);

        $result = $this->importMapped([['D2', 'R3005', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '', 'Gymnase Y']]);

        self::assertSame(1, $result['updated']);
        self::assertSame([], $result['warnings']);
        self::assertSame('Gymnase Y', $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'R3005'])?->getFbiVenueLabel());
    }

    public function testSameNumberInTwoDivisionsIsNotADuplicate(): void
    {
        // Fact F6: « 26 » exists in RMU18 Brassage AND DF2 in the real export —
        // the number is only unique within its division (→ its team).
        $teamTwo = $this->createTeam('U15-2');
        $result = $this->importMapped(
            [
                ['D2', '26', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '', ''],
                ['D3', '26', 'BC TESTVILLE - 2', 'AS Autres', '03/10/2026', '', ''],
            ],
            [
                ['division' => 'D2', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId()],
                ['division' => 'D3', 'fbiTeamLabel' => null, 'teamId' => $teamTwo->getId()],
            ],
        );

        self::assertSame(2, $result['created']);
    }

    // ── Identité d'une rencontre = équipe + DIVISION + numéro (D1/D2, M15) ──

    public function testANumberReusedUnderAnotherDivisionOfTheSameTeamCreatesANewMatchAndLeavesTheFirstIntact(): void
    {
        // M15 (retours BCCL 2026-10-27) : l'équipe joue DFU18-3 n°22 (phase 1, placé),
        // puis RFU18-3 n°22 (phase 2) — DEUX championnats de la MÊME équipe réutilisent le
        // n°22. Ce sont DEUX rencontres distinctes ; le dépôt de la phase 2 ne doit JAMAIS
        // réécrire la rencontre de la phase 1. Aujourd'hui la clé « équipe|numéro » les
        // confond → la phase 2 dé-place / dé-phase le match de la phase 1.
        $this->importMapped([['DFU18-3', '22', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $venueId = $this->place('22'); // phase 1 : PLACÉE (venue + statut PLACED)

        $result = $this->importMapped([['RFU18-3', '22', 'BC TESTVILLE - 1', 'AS Voisins', '14/11/2026', '15:30', 'Gymnase Y']]);

        self::assertSame(1, $result['created'], 'le n°22 de la 2ᵉ division est une NOUVELLE rencontre');
        $this->em->clear();

        self::assertCount(2, $this->em->getRepository(Fixture::class)->findBy(['teamId' => $this->team->getId(), 'externalRef' => '22']), 'les deux phases coexistent');

        $phase1 = $this->fixtureUnderDivision('22', 'DFU18-3');
        self::assertNotNull($phase1);
        self::assertSame('2026-10-10', $phase1->getMatchDate()->format('Y-m-d'), 'la phase 1 garde SA date');
        self::assertSame('AS Voisins', $phase1->getOpponentLabel());
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($phase1), 'la phase 1 reste placée');
        self::assertSame($venueId, $phase1->getVenueId(), 'la phase 1 garde son gymnase');
        self::assertSame(FixtureReviewState::REVIEWED, $phase1->getReviewState(), 'la phase 1 n\'est pas dé-phasée par la phase 2');
        self::assertSame([], $this->pendingDeviationsOf($phase1));

        $phase2 = $this->fixtureUnderDivision('22', 'RFU18-3');
        self::assertNotNull($phase2, 'la phase 2 existe bien sous SON championnat');
        self::assertSame('2026-11-14', $phase2->getMatchDate()->format('Y-m-d'));
    }

    public function testBothPhasesInOneFileKeepBothFixturesNeverSilentlySkippingALine(): void
    {
        // U13F3 (prod BCCL) : les deux phases dans le MÊME fichier, même numéro, même équipe,
        // divisions différentes → DEUX matchs. La dédup intra-fichier « équipe|numéro »
        // (seenInFile) saute aujourd'hui la 2ᵉ ligne EN SILENCE ; elle doit porter sur
        // « équipe|division|numéro ».
        $result = $this->importMapped([
            ['DFU13-3', '10', 'BC TESTVILLE - 1', 'AS Un', '03/10/2026', '15:30', 'Gymnase X'],
            ['DFU13-3-P2', '10', 'BC TESTVILLE - 1', 'AS Deux', '14/11/2026', '15:30', 'Gymnase X'],
        ]);

        self::assertSame(2, $result['created'], 'les deux divisions produisent deux matchs — aucune ligne sautée en silence');
        $this->em->clear();
        self::assertNotNull($this->fixtureUnderDivision('10', 'DFU13-3'));
        self::assertNotNull($this->fixtureUnderDivision('10', 'DFU13-3-P2'));
    }

    public function testReDepositingTheSameDivisionAndNumberIsIdempotentNeverASecondFixture(): void
    {
        // « même division (normalisée) + même numéro = même match » : un re-dépôt, même avec
        // une graphie de division qui ne diffère que par la casse/les espaces, ne crée jamais
        // de doublon (la division entre dans la clé NORMALISÉE).
        $first = $this->importMapped([['DFU18-3', '22', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        self::assertSame(1, $first['created']);

        $again = $this->importMapped([['  dfu18-3 ', '22', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        self::assertSame(0, $again['created'], 'même division normalisée + même numéro → aucun nouveau match');
        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(Fixture::class)->findBy(['teamId' => $this->team->getId(), 'externalRef' => '22']));
    }

    public function testADuplicateDivisionAndNumberIsRejectedButTheSameNumberUnderAnotherDivisionCoexists(): void
    {
        // La contrainte d'unicité porte sur (club, saison, équipe, division, ref) : deux
        // rencontres de la même équipe partageant le n°22 sous DEUX divisions coexistent ;
        // un vrai doublon (même équipe, même division, même ref) est refusé par l'index.
        $this->em->persist($this->rawReferencedFixture('22', 'DFU18-3', 'AS Voisins', '2026-10-10'));
        $this->em->persist($this->rawReferencedFixture('22', 'RFU18-3', 'AS Autres', '2026-11-14'));
        $this->em->flush(); // le même numéro sous deux divisions coexiste

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->persist($this->rawReferencedFixture('22', 'DFU18-3', 'AS Encore', '2026-12-05'));
        $this->em->flush();
    }

    // ── Adversaire différent = la ligne de l'application est FAUSSE : le fichier la RÉTABLIT ──
    // Décision fondateur 2026-11-11 (remplace celle du 27/10 « anomalie ignorée ») : un match =
    // numéro + championnat + adversaire. Date, heure, salle et côté peuvent changer, l'adversaire
    // jamais : un adversaire différent sous la même clé (équipe|division|numéro) dit que la ligne
    // de l'application est fausse, et l'import la ré-hydrate d'après le fichier comme à la
    // création. Une inversion de côté avec le même adversaire, ou une simple graphie, n'est
    // JAMAIS un rétablissement.

    /** Un adversaire différent sous la même clé rétablit la rencontre d'après le fichier (tous les champs, compteur `restored`, avertissement nommé). */
    public function testADifferentOpponentUnderTheSameDivisionAndNumberRestoresTheMatchFromTheFile(): void
    {
        $this->importMapped([['D2', '5', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Gymnase X']]);
        $this->place('5');
        $before = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => '5']);
        self::assertNotNull($before);
        $id = $before->getId();
        $createdAt = $before->getCreatedAt()->format(DateTimeImmutable::ATOM);

        $result = $this->importMapped([['D2', '5', 'BC TESTVILLE - 1', 'AS Autres', '10/10/2026', '17:00', 'Gymnase X']]);

        self::assertSame(1, $result['restored'], 'la rencontre est comptée « rétablie »');
        self::assertSame(0, $result['created'], 'un rétablissement ne crée jamais de seconde ligne');
        self::assertSame(0, $result['updated'], 'un rétablissement ne compte pas dans « mis à jour »');
        self::assertSame(0, $result['unchanged']);
        $warnings = $this->warningsFor($result['warnings'], '5');
        self::assertCount(1, $warnings, 'un seul avertissement pour la ligne rétablie (jamais un RESCHEDULED en plus)');
        self::assertSame('OPPONENT_RESTORED', $warnings[0]['type']);
        self::assertSame('D2', $warnings[0]['division']);
        self::assertSame(
            'D2 n°5 : rencontre rétablie d\'après FBI — l\'adversaire de l\'application (AS Voisins) ne correspondait pas ; FBI annonce AS Autres le 10/10/2026 à 17:00 — placement annulé.',
            $warnings[0]['message'],
        );

        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(Fixture::class)->findBy(['teamId' => $this->team->getId(), 'externalRef' => '5']), 'la même ligne, rétablie en place');
        $fixture = $this->em->find(Fixture::class, $id);
        self::assertInstanceOf(Fixture::class, $fixture, 'la rencontre garde son identifiant');
        self::assertSame('AS Autres', $fixture->getOpponentLabel());
        self::assertSame('2026-10-10', $fixture->getMatchDate()->format('Y-m-d'));
        self::assertSame('17:00', $fixture->getKickoffTime()?->format('H:i'));
        self::assertSame(FixtureHomeAway::HOME, $fixture->getHomeAway());
        self::assertSame('Gymnase X', $fixture->getFbiVenueLabel());
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($fixture), 'le placement est annulé');
        self::assertNull($fixture->getPlacementSource());
        self::assertSame($this->defaultVenueId, $fixture->getVenueId(), 'le gymnase vient de l\'alias confirmé de la salle du fichier, jamais de l\'ancien placement');
        self::assertNull($fixture->getUnplacedReason());
        self::assertSame([], $this->pendingDeviationsOf($fixture));
        self::assertSame('D2', $fixture->getExternalDivision(), 'la clé est conservée');
        self::assertSame('5', $fixture->getExternalRef());
        self::assertSame($createdAt, $fixture->getCreatedAt()->format(DateTimeImmutable::ATOM), 'la date de création est conservée');
    }

    /**
     * Correction SMITH 2 — le traitement est REMIS À ZÉRO avant `treatOnArrival` : un domicile
     * PLACÉ (donc REVIEWED) rétabli sur une date FUTURE hors de la semaine en cours redevient
     * « à traiter » (NEW, horodatage effacé). Seul l'adversaire change ici : le NEW ne peut venir
     * d'aucun autre écart.
     */
    public function testARestoredPlacedReviewedHomeOnAFutureDateGoesBackToNew(): void
    {
        $this->importMapped([['D2', 'RN0', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $this->place('RN0');
        self::assertSame(FixtureReviewState::REVIEWED, $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RN0'])?->getReviewState(), 'décor : placer = traiter');

        $result = $this->importMapped([['D2', 'RN0', 'BC TESTVILLE - 1', 'AS Autres', '10/10/2026', '15:30', 'Gymnase X']]);

        self::assertSame(1, $result['restored']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RN0']);
        self::assertSame('AS Autres', $fixture?->getOpponentLabel());
        self::assertSame(FixtureReviewState::NEW, $fixture?->getReviewState(), 'un domicile futur rétabli est de nouveau « à traiter »');
        self::assertNull($fixture?->getReviewedAt(), 'l\'horodatage du traitement précédent est effacé');
    }

    /**
     * R2 — rétablir efface tout ce que l'ancienne ligne portait : écarts (même arbitrables),
     * mémo « FBI affiche », libellé gardé, code de l'ancien adversaire ; ferme par le dépôt
     * les entrées « à corriger dans FBI » ouvertes ; repointe le championnat sur celui de la
     * division du fichier.
     */
    public function testARestoredRowWipesItsTracesClosesOpenCorrectionsAndRepointsTheCompetition(): void
    {
        $this->importMapped([['D2', 'RT1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RT1');
        $id = $this->fixtureId('RT1');
        // « Garder l'appli » sur l'heure → une entrée « à corriger dans FBI » OUVERTE.
        $this->importMapped(
            [['D2', 'RT1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']],
        );
        $d2 = self::getContainer()->get(CompetitionRegistry::class)->findForTeam($this->team->getId(), 'D2');
        self::assertNotNull($d2);
        $d2Id = $d2->getId();
        $other = $this->rawCompetition('Ancien championnat');
        $fixture = $this->em->find(Fixture::class, $id);
        self::assertNotNull($fixture);
        $this->putPendingDeviationOn($fixture, ['field' => 'date', 'appValue' => '2026-10-03', 'sourceValue' => '2026-10-17', 'channel' => 'FBI_XLSX', 'seenAt' => '2026-09-10T00:00:00+00:00', 'autoApplied' => false]);
        $this->followUpOf(null)->trackingFor($fixture)->setFbiEcho(['field' => 'kickoff', 'value' => '17:00', 'at' => '2026-09-10T00:00:00+00:00']);
        $this->followUpOf(null)->keepVenueLabel($fixture, 'ANCIENNE SALLE');
        $fixture->setOpponentOrganismeCode('ARA0069001');
        $fixture->setCompetitionId($other->getId());
        $this->em->flush();
        $openBefore = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::KICKOFF]);
        self::assertTrue($openBefore?->isOpen(), 'décor : une correction ouverte avant le rétablissement');

        $result = $this->importMapped([['D2', 'RT1', 'BC TESTVILLE - 1', 'AS Autres', '03/10/2026', '15:30', '']]);

        self::assertSame(1, $result['restored']);
        $this->em->clear();
        $restored = $this->em->find(Fixture::class, $id);
        self::assertInstanceOf(Fixture::class, $restored);
        self::assertSame('AS Autres', $restored->getOpponentLabel());
        self::assertSame([], $this->pendingDeviationsOf($restored), 'les écarts de l\'ancienne ligne sont vidés, même arbitrables');
        self::assertNull($this->fbiEchoOfFixture($restored));
        self::assertNull($this->keptVenueLabelOfFixture($restored));
        self::assertNull($restored->getOpponentOrganismeCode(), 'le code de l\'ancien adversaire ne survit pas');
        self::assertSame($d2Id, $restored->getCompetitionId(), 'le championnat est celui de la division du fichier');
        self::assertSame($this->defaultVenueId, $restored->getVenueId(), 'un domicile sans salle prend le gymnase choisi pour sa division');
        $entry = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::KICKOFF]);
        self::assertInstanceOf(FbiCorrection::class, $entry);
        self::assertFalse($entry->isOpen(), 'la correction de l\'ancienne ligne n\'a plus d\'objet');
        self::assertSame(FbiCorrectionCloseSource::DEPOSIT, $entry->getClosedBy());
    }

    /**
     * R2 [C2] — un terrain neutre résiduel rétabli en domicile avec une salle appariée (alias
     * confirmé) perd sa raison NEUTRAL_GROUND et prend son gymnase : seul un `setVenueId` non nul
     * efface la raison, la ré-hydratation ne doit pas la laisser survivre.
     */
    public function testARestoredNeutralLeftoverBecomesAHomeWithItsAliasedGymAndLosesTheNeutralReason(): void
    {
        $aliased = $this->createVenueWithAliases('Gymnase Alias', ['gymnase alias']);
        $this->importMapped(
            [['D2', 'RN1', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'TERRAIN ADVERSE']],
            venueMappings: [['label' => 'TERRAIN ADVERSE', 'venueId' => 'NEUTRAL']],
            venueChoices: [],
        );
        self::assertSame(FixtureUnplacedReason::NEUTRAL_GROUND, $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RN1'])?->getUnplacedReason(), 'décor : un terrain neutre');

        $result = $this->importMapped([['D2', 'RN1', 'BC TESTVILLE - 1', 'AS Autres', '10/10/2026', '15:30', 'GYMNASE ALIAS']], null, [], [], []);

        self::assertSame(1, $result['restored']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RN1']);
        self::assertSame('AS Autres', $fixture?->getOpponentLabel());
        self::assertSame($aliased, $fixture?->getVenueId(), 'le gymnase vient de l\'alias confirmé');
        self::assertNull($fixture?->getUnplacedReason(), 'la raison « terrain neutre » ne survit pas à une ligne non neutre');
        self::assertSame('GYMNASE ALIAS', $fixture?->getFbiVenueLabel());
        self::assertSame(FixtureReviewState::NEW, $fixture?->getReviewState(), 'domicile futur non neutre : « à traiter »');
    }

    /** R2/R5 (correction SMITH 1) — un domicile rétabli que le dépôt déclare terrain neutre naît NEUTRAL_GROUND, sans gymnase, et traité. */
    public function testARestoredHomeDeclaredNeutralIsNeutralGroundAndTreated(): void
    {
        $this->importMapped([['D2', 'RN2', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $this->place('RN2');

        $result = $this->importMapped(
            [['D2', 'RN2', 'BC TESTVILLE - 1', 'AS Autres', '10/10/2026', '15:30', 'TERRAIN ADVERSE']],
            venueMappings: [['label' => 'TERRAIN ADVERSE', 'venueId' => 'NEUTRAL']],
            venueChoices: [],
        );

        self::assertSame(1, $result['restored']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RN2']);
        self::assertSame('AS Autres', $fixture?->getOpponentLabel());
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($fixture));
        self::assertNull($fixture?->getVenueId(), 'un terrain neutre n\'a pas de gymnase du club');
        self::assertSame(FixtureUnplacedReason::NEUTRAL_GROUND, $fixture?->getUnplacedReason());
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState(), 'un neutre rétabli est traité, même futur');
        self::assertNotNull($fixture?->getReviewedAt());
    }

    /**
     * R3 + Q7 [C2] + R5 — un match PASSÉ se rétablit aussi (l'ancien adversaire ne survit que
     * dans le message) ; quand le côté change, le message le dit ; un extérieur passé rétabli
     * finit UNPLACED + traité, sans gymnase du club.
     */
    public function testARestoredMatchThatTurnsAwayOnAPastDateSaysTheSideAndEndsTreated(): void
    {
        $this->pinClock(new DateTimeImmutable('2026-11-11 10:00:00'));
        $this->importMapped([['D2', 'RP1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Gymnase X']]);
        $this->place('RP1');

        $result = $this->importMapped([['D2', 'RP1', 'AS Autres', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);

        self::assertSame(1, $result['restored']);
        $warnings = $this->warningsFor($result['warnings'], 'RP1');
        self::assertCount(1, $warnings, 'le changement de côté est dit DANS l\'avertissement de rétablissement, jamais un SWITCHED en plus');
        self::assertSame(
            'D2 n°RP1 : rencontre rétablie d\'après FBI — l\'adversaire de l\'application (AS Voisins) ne correspondait pas ; FBI annonce AS Autres le 03/10/2026 à 15:30, à l\'extérieur — placement annulé.',
            $warnings[0]['message'],
        );
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RP1']);
        self::assertSame('AS Autres', $fixture?->getOpponentLabel());
        self::assertSame(FixtureHomeAway::AWAY, $fixture?->getHomeAway());
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($fixture));
        self::assertNull($fixture?->getVenueId(), 'un extérieur ne garde jamais le gymnase du club');
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState(), 'un extérieur passé rétabli est traité');
    }

    /** Q7 [C2] — le segment de côté « , à domicile » paraît quand un extérieur est rétabli en domicile ; sans placement, pas de « placement annulé ». */
    public function testARestoredAwayThatTurnsHomeSaysAtHomeWithoutPlacementCancelled(): void
    {
        $this->importMapped([['D2', 'RH1', 'AS Voisins', 'BC TESTVILLE - 1', '10/10/2026', '15:30', 'Salle Adverse']]);

        $result = $this->importMapped([['D2', 'RH1', 'BC TESTVILLE - 1', 'AS Autres', '10/10/2026', '15:30', 'Gymnase X']]);

        self::assertSame(1, $result['restored']);
        $warnings = $this->warningsFor($result['warnings'], 'RH1');
        self::assertCount(1, $warnings);
        self::assertSame(
            'D2 n°RH1 : rencontre rétablie d\'après FBI — l\'adversaire de l\'application (AS Voisins) ne correspondait pas ; FBI annonce AS Autres le 10/10/2026 à 15:30, à domicile.',
            $warnings[0]['message'],
        );
    }

    /** R4 — re-déposer le fichier qui a rétabli une rencontre ne la rétablit pas une seconde fois. */
    public function testReDepositingTheFileThatRestoredAMatchIsIdempotent(): void
    {
        $this->importMapped([['D2', 'RI1', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $file = [['D2', 'RI1', 'BC TESTVILLE - 1', 'AS Autres', '10/10/2026', '15:30', 'Gymnase X']];
        self::assertSame(1, $this->importMapped($file)['restored'], 'décor : premier rétablissement');

        $again = $this->importMapped($file);

        self::assertSame(0, $again['restored'], 'rien à rétablir au second passage');
        self::assertSame(0, $again['created']);
        self::assertSame([], $this->warningsFor($again['warnings'], 'RI1'), 'aucun avertissement de rétablissement au second passage');
        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(Fixture::class)->findBy(['externalRef' => 'RI1']));
    }

    /** R6 — rétablir la ligne de la 2ᵉ phase ne touche jamais sa jumelle de 1ʳᵉ phase (même numéro, autre division). */
    public function testRestoringAPhaseTwoRowLeavesItsPhaseOneTwinIntact(): void
    {
        $this->importMapped([['DFU18-3', '22', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $venueId = $this->place('22');
        $this->importMapped([['RFU18-3', '22', 'BC TESTVILLE - 1', 'AS Autres', '14/11/2026', '15:30', 'Gymnase X']]);

        $result = $this->importMapped([['RFU18-3', '22', 'BC TESTVILLE - 1', 'AS Tierce', '14/11/2026', '15:30', 'Gymnase X']]);

        self::assertSame(1, $result['restored'], 'la 2ᵉ phase est rétablie');
        $this->em->clear();
        $phase2 = $this->fixtureUnderDivision('22', 'RFU18-3');
        self::assertSame('AS Tierce', $phase2?->getOpponentLabel());
        $phase1 = $this->fixtureUnderDivision('22', 'DFU18-3');
        self::assertSame('AS Voisins', $phase1?->getOpponentLabel(), 'la jumelle de 1ʳᵉ phase garde son adversaire');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($phase1), 'et son placement');
        self::assertSame($venueId, $phase1?->getVenueId());
        self::assertSame('2026-10-10', $phase1?->getMatchDate()->format('Y-m-d'));
    }

    /** R1 — une simple dérive de graphie du même adversaire (casse, espaces) ne rétablit jamais : la ligne placée reste intacte. */
    public function testASpellingDriftOfTheSameOpponentNeverRestores(): void
    {
        $this->importMapped([['D2', 'RG1', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $venueId = $this->place('RG1');

        $result = $this->importMapped([['D2', 'RG1', 'BC TESTVILLE - 1', 'as  VOISINS', '10/10/2026', '15:30', 'Gymnase X']]);

        self::assertSame(0, $result['restored']);
        self::assertSame([], $this->opponentWarnings($result['warnings']), 'ni rétablissement ni anomalie pour une graphie');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RG1']);
        self::assertSame('AS Voisins', $fixture?->getOpponentLabel(), 'le libellé n\'est pas réécrit');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture));
        self::assertSame($venueId, $fixture?->getVenueId());
    }

    /** R1 — une inversion domicile↔extérieur avec le MÊME adversaire suit SWITCHED, jamais un rétablissement. */
    public function testASideSwapWithTheSameOpponentIsASwitchNeverARestoration(): void
    {
        $this->importMapped([['D2', 'RW1', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $this->place('RW1');

        $result = $this->importMapped([['D2', 'RW1', 'AS Voisins', 'BC TESTVILLE - 1', '10/10/2026', '15:30', 'Salle Adverse']]);

        self::assertSame(0, $result['restored']);
        self::assertSame(1, $result['updated']);
        self::assertSame([], $this->opponentWarnings($result['warnings']));
        self::assertSame(['SWITCHED'], array_column($this->warningsFor($result['warnings'], 'RW1'), 'type'));
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RW1']);
        self::assertSame(FixtureHomeAway::AWAY, $fixture?->getHomeAway());
        self::assertSame('AS Voisins', $fixture?->getOpponentLabel());
    }

    /**
     * R5 — fin de parcours : un domicile d'un championnat COMMENCÉ, rétabli avec une heure et une
     * salle appariée (alias), repasse « Déjà dans FBI » (VALIDATED + MANUAL) par la passe
     * d'auto-validation du même dépôt. Rejoué sur la base réelle après le rebase sur le lot de
     * novembre (la passe y devient `sweepStartedChampionships`, même prédicat). Jumeau de la
     * mécanique d'auto-validation : {@see ImportLeagueAutoValidationTest} ; ici l'angle est
     * qu'une ligne rétablie y entre comme une ligne créée.
     */
    public function testARestoredHomeOfAStartedChampionshipWithTimeAndAliasedGymEndsAlreadyInFbi(): void
    {
        $this->pinClock(new DateTimeImmutable('2026-11-11 10:00:00'));
        $aliased = $this->createVenueWithAliases('Gymnase Alias', ['gymnase alias']);
        $seasonId = $this->team->getSeasonId();
        $mapping = [['division' => 'D2', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId()]];
        $first = $this->importer->import($this->xlsx([['D2', 'RV1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE ALIAS']]), $this->club, $mapping, [], $seasonId, [], []);
        self::assertSame(1, $first['leagueValidated'], 'décor : le domicile du championnat commencé est « Déjà dans FBI »');

        $result = $this->importer->import($this->xlsx([['D2', 'RV1', 'BC TESTVILLE - 1', 'AS Autres', '03/10/2026', '15:30', 'GYMNASE ALIAS']]), $this->club, $mapping, [], $seasonId, [], []);

        self::assertSame(1, $result['restored']);
        $warnings = $this->warningsFor($result['warnings'], 'RV1');
        self::assertCount(1, $warnings);
        self::assertStringEndsWith('— placement annulé.', $warnings[0]['message'], 'une rencontre validée était placée');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RV1']);
        self::assertSame('AS Autres', $fixture?->getOpponentLabel());
        self::assertSame($aliased, $fixture?->getVenueId());
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture), 'rétablie, elle repasse « Déjà dans FBI » au même dépôt');
        self::assertSame(FixturePlacementSource::MANUAL, $fixture?->getPlacementSource());
    }

    /**
     * R5 bis [C1] — une ligne à rétablir compte comme une CRÉATION dans la couverture des salles :
     * un domicile rétabli dont la salle n'a ni alias, ni choix, ni déclaration neutre fait refuser
     * TOUT le dépôt (422 nommant la salle), et rien n'est écrit — la ligne garde son faux
     * adversaire. Opt-out explicite de l'appariement automatique du helper (`[]`, correction SMITH 2).
     */
    public function testARestoredHomeWhoseFileVenueHasNoGymIsRefusedAndNothingIsWritten(): void
    {
        $this->importMapped([['D2', 'RB1', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $venueId = $this->place('RB1');
        $ingestions = $this->em->getRepository(FbiIngestion::class)->count([]);

        try {
            $this->importMapped([['D2', 'RB1', 'BC TESTVILLE - 1', 'AS Autres', '10/10/2026', '15:30', 'SALLE INCONNUE']], null, [], [], []);
            self::fail('un domicile rétabli sans gymnase doit faire refuser le dépôt');
        } catch (ImportRejectedException $e) {
            self::assertSame(422, $e->getStatusCode());
            self::assertStringContainsString('SALLE INCONNUE', $e->getMessage(), 'le refus nomme la salle à apparier');
        }

        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RB1']);
        self::assertSame('AS Voisins', $fixture?->getOpponentLabel(), 'zéro écriture : la ligne garde son faux adversaire');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture));
        self::assertSame($venueId, $fixture?->getVenueId());
        self::assertSame($ingestions, $this->em->getRepository(FbiIngestion::class)->count([]), 'aucun dépôt enregistré');
    }

    /** R5 bis [C1] — la même ligne, salle appariée au dépôt (`venueMappings`), est rétablie avec ce gymnase. */
    public function testARestoredHomeWhoseFileVenueIsPairedAtDepositIsRestoredWithThatGym(): void
    {
        $this->importMapped([['D2', 'RB2', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $this->place('RB2');
        $paired = $this->createVenue('Gymnase Apparié');

        $result = $this->importMapped(
            [['D2', 'RB2', 'BC TESTVILLE - 1', 'AS Autres', '10/10/2026', '15:30', 'SALLE INCONNUE']],
            venueMappings: [['label' => 'SALLE INCONNUE', 'venueId' => $paired]],
            venueChoices: [],
        );

        self::assertSame(1, $result['restored']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RB2']);
        self::assertSame('AS Autres', $fixture?->getOpponentLabel());
        self::assertSame($paired, $fixture?->getVenueId());
    }

    /**
     * R5 bis [C1] — condition de la modale : l'analyse liste la salle à domicile d'une ligne qui
     * correspond à une rencontre EXISTANTE (sinon le 422 serait sans issue depuis l'écran, qui
     * exige l'appariement de chaque libellé listé). Vert à la naissance (l'analyse lit toutes les
     * lignes, FbiFixtureImporter::analyzeHomeVenues) : garde contre un futur saut des existants.
     */
    public function testTheAnalysisListsTheFileVenueOfARowMatchingAnExistingFixture(): void
    {
        $this->importMapped([['D2', 'RA1', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $this->place('RA1');

        $analysis = $this->importer->analyze($this->xlsx([['D2', 'RA1', 'BC TESTVILLE - 1', 'AS Autres', '10/10/2026', '15:30', 'SALLE INCONNUE']]), $this->club);

        $byLabel = array_column($analysis['venues'], null, 'label');
        self::assertArrayHasKey('SALLE INCONNUE', $byLabel, 'la salle de la ligne existante est proposée à l\'appariement');
        self::assertNull($byLabel['SALLE INCONNUE']['confirmedVenueId']);
    }

    // ── D4 : interdire de greffer une 2ᵉ phase sur le championnat de la 1ʳᵉ ──

    public function testMappingADivisionOntoACompetitionAlreadyFilledWithFbiRencontresUnderAnotherLabelIsRefused(): void
    {
        // D4 (M15 / U13F3, décision fondateur « ce sont deux championnats différents ») :
        // rattacher la division de la 2ᵉ phase (« DFU13-3-P2 ») au championnat DÉJÀ peuplé de
        // rencontres FBI de la 1ʳᵉ (« DFU13-3 ») = refus NOMMÉ, division sautée, le championnat
        // d'origine ni renommé ni absorbé. Aujourd'hui le mapping porteur du competitionId
        // RENOMME le championnat (FbiFixtureImporter l.1543-1553) → absorption.
        $this->importMapped([['DFU13-3', '1', 'BC TESTVILLE - 1', 'AS Un', '03/10/2026', '15:30', 'Gymnase X']]);
        $c1 = self::getContainer()->get(CompetitionRegistry::class)->findForTeam($this->team->getId(), 'DFU13-3');
        self::assertNotNull($c1);
        $c1Id = $c1->getId();

        $result = $this->importer->import(
            $this->xlsx([['DFU13-3-P2', '2', 'AS Deux', 'BC TESTVILLE - 1', '14/11/2026', '15:30', '']]),
            $this->club,
            [['division' => 'DFU13-3-P2', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId(), 'competitionId' => $c1Id]],
            [],
            null,
            [],
            [],
        );

        $refusals = array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'DFU13-3') && str_contains($e, 'championnat'));
        self::assertNotSame([], $refusals, 'la 2ᵉ phase refuse de se greffer sur le championnat de la 1ʳᵉ');
        $this->em->clear();
        self::assertSame('DFU13-3', $this->em->getRepository(Competition::class)->find($c1Id)?->getName(), 'le championnat de la 1ʳᵉ phase n\'est ni renommé ni absorbé');
        self::assertNull($this->em->getRepository(Fixture::class)->findOneBy(['teamId' => $this->team->getId(), 'externalRef' => '2']), 'la rencontre de la 2ᵉ phase n\'est pas greffée');
        self::assertNotNull($this->em->getRepository(Fixture::class)->findOneBy(['competitionId' => $c1Id, 'externalRef' => '1']), 'la 1ʳᵉ phase reste intacte');
    }

    public function testMappingOntoACompetitionFilledOnlyByApiRencontresIsAccepted(): void
    {
        // Contre-cas D4 (le garde ne sur-bloque pas) : une compétition peuplée UNIQUEMENT de
        // rencontres du canal API (external_ref NULL, ffbb_rencontre_id posé) n'est PAS un
        // championnat FBI — un mapping de division s'y rattache légitimement.
        $cup = $this->rawCompetition('Coupe API');
        $apiFixture = new Fixture;
        $apiFixture->setClubId($this->club->getId());
        $apiFixture->setSeasonId($this->team->getSeasonId());
        $apiFixture->setTeamId($this->team->getId());
        $apiFixture->setCompetitionId($cup->getId());
        $apiFixture->setMatchDate(new DateTimeImmutable('2026-11-01'));
        $apiFixture->setHomeAway(FixtureHomeAway::AWAY);
        $apiFixture->setOpponentLabel('AS API');
        $apiFixture->setFfbbRencontreId('RENC-API-1'); // canal API, external_ref reste NULL
        $this->em->persist($apiFixture);
        $this->em->flush();

        $result = $this->importer->import(
            $this->xlsx([['Coupe API', '9', 'AS Away', 'BC TESTVILLE - 1', '14/11/2026', '15:30', '']]),
            $this->club,
            [['division' => 'Coupe API', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId(), 'competitionId' => $cup->getId()]],
            [],
            null,
            [],
            [],
        );

        self::assertSame([], array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'championnat')), 'une compétition du canal API seul ne bloque pas');
        self::assertSame(1, $result['created']);
    }

    public function testAForgedCompetitionIdNeverHijacksAChampionshipThroughTheImportOrTheGuard(): void
    {
        // Abus nommé (tenant) : un mapping forgé portant un competitionId qui ne résout PAS sous
        // le filtre tenant (étranger ou inexistant) n'écrit jamais ailleurs — l'import crée le
        // PROPRE championnat du club courant, et le garde D4 (qui lit les rencontres de la cible)
        // n'ouvre aucune porte cross-tenant. L'isolation stricte de bout en bout est prouvée par
        // {@see App\Tests\Security\MatchTenantIsolationTest} + {@see testForeignTeamInMappingIsRejected}.
        $result = $this->importer->import(
            $this->xlsx([['DX', '7', 'AS Away', 'BC TESTVILLE - 1', '14/11/2026', '15:30', '']]),
            $this->club,
            [['division' => 'DX', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId(), 'competitionId' => 'ffffffff-ffff-4fff-8fff-ffffffffffff']],
            [],
            null,
            [],
            [],
        );

        self::assertSame(1, $result['created']);
        $comp = self::getContainer()->get(CompetitionRegistry::class)->findForTeam($this->team->getId(), 'DX');
        self::assertNotNull($comp, 'l\'import crée le championnat du club courant, jamais sur un id forgé');
        self::assertSame($comp?->getId(), $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => '7'])?->getCompetitionId());
    }

    /**
     * Abus par reclassement (lot 7, PR 4a) : une compétition existante ne devient jamais amicale. Une division
     * « Amical PNF » proposée sur un championnat de l'équipe ne le renomme ni ne le reclasse : la proposition est
     * ignorée, la division suit son propre libellé et naît dans une compétition amicale à elle ; le championnat
     * garde son nom, sa nature, et l'équipe reste engagée par lui.
     */
    public function testAFriendlyDivisionProposedOnAChampionshipNeitherRenamesNorReclassesIt(): void
    {
        $championship = $this->rawCompetition('PNF');
        $championshipId = $championship->getId();

        $result = $this->importer->import(
            $this->xlsx([['Amical PNF', '41', 'AS Voisins', 'BC TESTVILLE - 1', '14/11/2026', '15:30', '']]),
            $this->club,
            [['division' => 'Amical PNF', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId(), 'competitionId' => $championshipId]],
            [],
            null,
            [],
            [],
        );

        self::assertSame(1, $result['created'], 'témoin : la rencontre amicale est importée');
        $this->em->clear();
        $reloaded = $this->em->getRepository(Competition::class)->find($championshipId);
        self::assertInstanceOf(Competition::class, $reloaded);
        self::assertSame('PNF', $reloaded->getName(), 'le championnat proposé n\'est pas renommé au libellé amical');
        self::assertSame(CompetitionType::CHAMPIONSHIP, $reloaded->getCompetitionType(), 'ni reclassé en amical');
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['teamId' => $this->team->getId(), 'externalRef' => '41']);
        self::assertInstanceOf(Fixture::class, $fixture);
        self::assertNotSame($championshipId, $fixture->getCompetitionId(), 'la rencontre amicale n\'entre pas dans le championnat proposé');
        $friendly = $this->em->getRepository(Competition::class)->find((string) $fixture->getCompetitionId());
        self::assertInstanceOf(Competition::class, $friendly);
        self::assertSame(['Amical PNF', CompetitionType::FRIENDLY], [$friendly->getName(), $friendly->getCompetitionType()], 'elle suit son propre libellé, dans une compétition amicale née amicale');
    }

    // ── Reconciliation FBI (RMM-4) ─────────────────────────────────────────

    public function testPlacedHomeDateDivergenceIsAReportedDeviationNotWritten(): void
    {
        $this->importMapped([['D2', 'RD01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Gymnase X']]);
        $this->place('RD01');

        // No decision: the écart is NOT applied — reported, app value INTACT.
        $result = $this->importMapped([['D2', 'RD01', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);

        self::assertSame(0, $result['created']);
        self::assertSame(0, $result['updated']);
        self::assertSame(1, $result['unchanged']);
        self::assertCount(1, $result['unresolvedDeviations']);
        $deviation = $result['unresolvedDeviations'][0];
        self::assertSame('RD01', $deviation['externalRef']);
        self::assertFalse($deviation['persisting']);
        self::assertSame(['app' => '2026-10-03', 'file' => '2026-10-10'], $deviation['fields']['date']);

        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RD01']);
        self::assertSame('2026-10-03', $fixture?->getMatchDate()->format('Y-m-d'));
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture));
    }

    public function testUndecidedDivergenceBornsAPersistingTraceThenKeepAppResolvesIt(): void
    {
        // PR-3a — the trace lives on the fixture now : an UNDECIDED perimeter écart
        // borns a pending entry (OUT_OF_SYNC), reappears « persisting » next deposit
        // with the SAME seenAt, and a keep_app DECISION resolves it (REVIEWED, D5).
        // Distinct deposit instants so seenAt preservation is observable.
        $this->pinClock(new DateTimeImmutable('2026-09-01 10:00:00'));
        $this->importMapped([['D2', 'RD02', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RD02');
        $id = $this->fixtureId('RD02');

        // Deposit 1, NO decision: nothing written, an écart is born — not yet persisting.
        $this->pinClock(new DateTimeImmutable('2026-09-08 10:00:00'));
        $r1 = $this->importMapped([['D2', 'RD02', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']]);
        self::assertSame(0, $r1['updated']);
        self::assertCount(1, $r1['unresolvedDeviations']);
        self::assertFalse($r1['unresolvedDeviations'][0]['persisting']);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RD02']);
        self::assertSame('2026-10-03', $fixture?->getMatchDate()->format('Y-m-d'), 'app value intact');
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
        $bornSeenAt = $this->pendingDeviationOf($fixture, 'date')['seenAt'] ?? null;
        self::assertNotNull($bornSeenAt);

        // Deposit 2, still no decision, same divergence: persisting, seenAt conserved.
        $this->pinClock(new DateTimeImmutable('2026-09-15 10:00:00'));
        $r2 = $this->importMapped([['D2', 'RD02', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']]);
        self::assertCount(1, $r2['unresolvedDeviations']);
        self::assertTrue($r2['unresolvedDeviations'][0]['persisting']);
        $this->em->clear();
        $fixture2 = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RD02']);
        self::assertSame($bornSeenAt, $this->pendingDeviationOf($fixture2, 'date')['seenAt'] ?? null, 'seenAt is preserved across deposits');

        // Deposit 3, keep_app: the écart is RETIRED → REVIEWED, app value kept (D5).
        $r3 = $this->importMapped(
            [['D2', 'RD02', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']],
            null,
            [['fixtureId' => $id, 'field' => 'date', 'choice' => 'keep_app']],
        );
        self::assertSame([], $r3['unresolvedDeviations']);
        $this->em->clear();
        $fixture3 = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RD02']);
        self::assertSame(FixtureReviewState::REVIEWED, $fixture3?->getReviewState());
        self::assertSame([], $this->pendingDeviationsOf($fixture3));
        self::assertSame('2026-10-03', $fixture3?->getMatchDate()->format('Y-m-d'), 'keep_app never writes the file value');

        // A conforming re-deposit: no deviation at all.
        $conform = $this->importer->analyze($this->xlsx([['D2', 'RD02', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]), $this->club);
        self::assertSame([], $conform['deviations']);
    }

    /**
     * « Prendre le fichier » sur une DATE écrit la date de FBI et rien d'autre : un match
     * « Déjà dans FBI » le reste et garde son gymnase (une seule sémantique « FBI pris »,
     * jamais un dé-placement) ; le rapport dit « date du fichier retenue ».
     */
    public function testTakeFileOnADateKeepsStatusAndVenueAndResolvesTheEcart(): void
    {
        $this->importMapped([['D2', 'RD03', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $venueId = $this->place('RD03');
        $this->setFixtureStatus('RD03', FixtureStatus::VALIDATED);
        $id = $this->fixtureId('RD03');

        $result = $this->importMapped(
            [['D2', 'RD03', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']],
            null,
            [['fixtureId' => $id, 'field' => 'date', 'choice' => 'take_file']],
        );
        self::assertSame(1, $result['updated']);
        self::assertSame([], $result['unresolvedDeviations']);
        self::assertSame(
            ['D2 n°RD03 : date du fichier retenue (10/10/2026).'],
            array_column($this->warningsFor($result['warnings'], 'RD03'), 'message'),
            'le rapport dit la date retenue, jamais « placement annulé »',
        );

        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RD03']);
        self::assertSame('2026-10-10', $fixture?->getMatchDate()->format('Y-m-d'));
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture), 'le statut est conservé');
        self::assertSame($venueId, $fixture?->getVenueId(), 'le gymnase est conservé');

        // Idempotence : le même fichier redéposé ne montre plus d'écart.
        $after = $this->importer->analyze($this->xlsx([['D2', 'RD03', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']]), $this->club);
        self::assertSame([], $after['deviations']);
    }

    public function testAwayDivergenceNeverProducesADeviationTheFileWinsDirectly(): void
    {
        // Fondateur invariant: an AWAY match is informational only — never a
        // choice. Even forced « placed », an écart on it is written directly.
        $this->importMapped([['D2', 'RA01', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);
        $away = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RA01']);
        self::assertSame(FixtureHomeAway::AWAY, $away?->getHomeAway());
        $this->stageFixture($away, FixtureStatus::PLACED, new DateTimeImmutable);
        $this->em->flush();

        $result = $this->importMapped([['D2', 'RA01', 'AS Voisins', 'BC TESTVILLE - 1', '10/10/2026', '15:30', 'Salle Adverse']]);

        self::assertSame([], $result['unresolvedDeviations']);
        self::assertSame(1, $result['updated']); // the file wrote the new date directly
        self::assertSame('2026-10-10', $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RA01'])?->getMatchDate()->format('Y-m-d'));
    }

    public function testUnplacedHomeDivergenceIsNotADeviationTheFileWins(): void
    {
        // A home match still « à placer » keeps the pre-RMM-4 behaviour: the file
        // wins (reschedule), no deviation to arbitrate.
        $this->importMapped([['D2', 'RH01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);

        $result = $this->importMapped([['D2', 'RH01', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']]);

        self::assertSame([], $result['unresolvedDeviations']);
        self::assertSame(1, $result['updated']);
        self::assertSame('2026-10-10', $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RH01'])?->getMatchDate()->format('Y-m-d'));
    }

    /**
     * « Prendre le fichier » sur l'HEURE d'un match « Saisi dans FBI » écrit l'heure de FBI et
     * le laisse Saisi (FBI montre déjà cette heure, rien à re-saisir) ; « Garder l'appli » ne
     * touche pas non plus au statut.
     */
    public function testSubmittedTakeFileKeepsSubmittedKeepAppStaysSubmitted(): void
    {
        $this->importMapped([['D2', 'RS01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RS01');
        $this->setFixtureStatus('RS01', FixtureStatus::SUBMITTED);
        $id = $this->fixtureId('RS01');

        $take = $this->importMapped(
            [['D2', 'RS01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'take_file']],
        );
        self::assertSame([], $take['unresolvedDeviations']);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RS01']);
        self::assertSame(FixtureStatus::SUBMITTED, $this->stageOfFixture($fixture), 'prendre l\'heure de FBI ne fait pas repasser « Placé »');
        self::assertSame('17:00', $fixture?->getKickoffTime()?->format('H:i'));

        // keep_app sur une nouvelle divergence : statut intact.
        $keep = $this->importMapped(
            [['D2', 'RS01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '18:30', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']],
        );
        self::assertSame([], $keep['unresolvedDeviations']);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RS01']);
        self::assertSame(FixtureStatus::SUBMITTED, $this->stageOfFixture($fixture));
        self::assertSame('17:00', $fixture?->getKickoffTime()?->format('H:i'));
    }

    // ── Registre « à corriger dans FBI » (keep_app crée) + mémo fbiEcho ──────

    public function testKeepAppOpensAnFbiCorrectionEntry(): void
    {
        // « Garder l'appli » sur un écart de DATE d'un domicile placé : FBI est en
        // retard → une entrée OUVERTE « à corriger dans FBI » (app = ce qu'il faut
        // taper, fbi = ce que FBI affiche encore). L'écart pendant, lui, est retiré.
        $this->importMapped([['D2', 'RK01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RK01');
        $id = $this->fixtureId('RK01');

        $this->importMapped(
            [['D2', 'RK01', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']],
            null,
            [['fixtureId' => $id, 'field' => 'date', 'choice' => 'keep_app']],
        );
        $this->em->clear();

        $entries = $this->em->getRepository(FbiCorrection::class)->findBy(['fixtureId' => $id]);
        self::assertCount(1, $entries);
        self::assertTrue($entries[0]->isOpen());
        self::assertSame(FbiCorrectionField::DATE, $entries[0]->getField());
        self::assertSame('2026-10-03', $entries[0]->getAppValue(), 'la valeur de l\'appli — à taper dans FBI');
        self::assertSame('2026-10-10', $entries[0]->getFbiValue(), 'la valeur que FBI affiche encore');
        self::assertNotNull($entries[0]->getLastSeenInFbiAt());
    }

    public function testKeepAppOnVenueServesTheAmateoVenueFbiAlias(): void
    {
        // « Garder l'appli » sur un écart de SALLE d'un domicile placé dans un gymnase
        // qui porte un alias FBI confirmé → l'entrée sert `venueFbiLabel` (le nom FBI
        // du gymnase de l'appli), pour dire quoi sélectionner dans FBI.
        $venueId = $this->createVenueWithAliases('Gymnase Coubertin', ['gymnase pierre de coubertin']);
        $this->importMapped([['D2', 'RK02', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Gymnase Coubertin']]);
        $this->placeAt('RK02', $venueId);
        $id = $this->fixtureId('RK02');

        $this->importMapped(
            [['D2', 'RK02', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']],
            null,
            [['fixtureId' => $id, 'field' => 'venue', 'choice' => 'keep_app']],
        );
        $this->em->clear();

        $entry = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::VENUE]);
        self::assertInstanceOf(FbiCorrection::class, $entry);
        self::assertSame('Gymnase Coubertin', $entry->getAppValue());
        self::assertSame('GYMNASE MATEO', $entry->getFbiValue());
        self::assertSame('gymnase pierre de coubertin', $entry->getVenueFbiLabel(), 'aucune sœur n\'atteste la graphie brute → repli sur le premier alias');
    }

    public function testVenueFbiLabelServesTheRawSpellingASiblingAttests(): void
    {
        // Le registre « à corriger dans FBI » rend la GRAPHIE BRUTE que la source
        // atteste pour ce gymnase — pas le premier alias, stocké NORMALISÉ (minuscules
        // sans accents), illisible à recopier dans un écran fédéral. Une rencontre
        // SŒUR (même saison, même gymnase) dont le libellé normalisé est un alias
        // confirmé en porte la graphie d'origine.
        $venueId = $this->createVenueWithAliases('Gymnase Coubertin', ['gymnase pierre de coubertin']);
        // La sœur, rattachée par cet alias, atteste sa graphie brute « Gymnase Pierre de Coubertin ».
        $this->importMapped([['D2', 'SIB', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Gymnase Pierre de Coubertin']]);
        self::assertSame($venueId, $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'SIB'])?->getVenueId());

        // La rencontre arbitrée est placée dans le MÊME gymnase, mais sous le nom Amateo.
        $this->importMapped([['D2', 'PB1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Gymnase Coubertin']]);
        $this->placeAt('PB1', $venueId);
        $id = $this->fixtureId('PB1');

        // « Garder l'appli » sur un écart salle ouvre l'entrée : elle sert la graphie brute.
        $this->importMapped(
            [['D2', 'PB1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']],
            null,
            [['fixtureId' => $id, 'field' => 'venue', 'choice' => 'keep_app']],
        );
        $this->em->clear();

        $entry = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::VENUE]);
        self::assertInstanceOf(FbiCorrection::class, $entry);
        self::assertSame('Gymnase Pierre de Coubertin', $entry->getVenueFbiLabel(), 'la graphie BRUTE attestée par la sœur, pas l\'alias normalisé');
    }

    public function testTakeFileNeverOpensAnFbiCorrectionEntry(): void
    {
        // « Prendre le fichier » aligne l'appli sur FBI : rien à reporter dans FBI,
        // donc AUCUNE entrée « à corriger » n'est ouverte.
        $this->importMapped([['D2', 'RK03', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RK03');
        $id = $this->fixtureId('RK03');

        $this->importMapped(
            [['D2', 'RK03', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']],
            null,
            [['fixtureId' => $id, 'field' => 'date', 'choice' => 'take_file']],
        );
        $this->em->clear();

        self::assertCount(0, $this->em->getRepository(FbiCorrection::class)->findBy(['fixtureId' => $id]));
    }

    /**
     * « Prendre le fichier » sur l'HEURE d'un match « Saisi dans FBI » n'écrit plus de mémo
     * « FBI affiche … » : le match reste Saisi, il n'y a pas de ligne « à saisir » à annoter,
     * et aucune entrée « à corriger dans FBI » n'est ouverte (l'appli s'aligne sur FBI).
     */
    public function testKickoffTakeFileOnSubmittedWritesNoFbiEcho(): void
    {
        $this->importMapped([['D2', 'RK04', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RK04');
        $this->setFixtureStatus('RK04', FixtureStatus::SUBMITTED);
        $id = $this->fixtureId('RK04');

        $this->importMapped(
            [['D2', 'RK04', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'take_file']],
        );
        $this->em->clear();

        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RK04']);
        self::assertSame('17:00', $fixture?->getKickoffTime()?->format('H:i'));
        self::assertSame(FixtureStatus::SUBMITTED, $this->stageOfFixture($fixture));
        self::assertNull($this->fbiEchoOfFixture($fixture), 'plus aucun mémo « FBI affiche » n\'est écrit');
        self::assertCount(0, $this->em->getRepository(FbiCorrection::class)->findBy(['fixtureId' => $id]));
    }

    /**
     * Invariant d'appel du ledger (index partiel unique) : une rencontre est traitée UNE
     * fois par dépôt (garde $seenInFile sur team|ref) → AU PLUS un `open()` par (rencontre,
     * champ). Une ligne DUPLIQUÉE dans le même fichier n'ouvre donc qu'UNE entrée, sans
     * violer l'index `WHERE closed_at IS NULL` (deux INSERT non flushés ne se voient pas).
     */
    public function testADuplicateRowInOneDepositOpensOnlyOneCorrectionEntry(): void
    {
        $this->importMapped([['D2', 'RDUP', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RDUP');
        $id = $this->fixtureId('RDUP');

        $this->importMapped(
            [
                ['D2', 'RDUP', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', ''],
                ['D2', 'RDUP', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', ''],
            ],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']],
        );
        $this->em->clear();

        self::assertCount(1, $this->em->getRepository(FbiCorrection::class)->findBy(['fixtureId' => $id]));
    }

    // ── Fermeture / idempotence du registre (dépôt) ─────────────────────────

    /**
     * (a) « Garder l'appli » résiste sans se taire : tant que FBI montre encore la valeur
     * gardée, chaque dépôt REPOSE la question (écart à trancher, rencontre déphasée), sans
     * rien appliquer ; l'entrée « à corriger dans FBI » reste ouverte et re-datée « vu dans
     * FBI ». L'écart reposé naît neuf (`persisting` faux, `seenAt` du dépôt) : « depuis quand »
     * est porté par l'entrée du registre. Décor : championnat non commencé, hors semaine.
     */
    public function testReDepositingTheKeptDivergenceAsksAgainAndRefreshesSeen(): void
    {
        $this->pinClock(new DateTimeImmutable('2026-09-01 10:00:00'));
        $this->importMapped([['D2', 'RF01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RF01');
        $id = $this->fixtureId('RF01');
        $this->importMapped(
            [['D2', 'RF01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']],
        );

        // Re-dépôt du MÊME fichier divergent, sans décision : FBI affiche toujours 17:00.
        $this->pinClock(new DateTimeImmutable('2026-09-08 10:00:00'));
        $result = $this->importMapped([['D2', 'RF01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']]);
        self::assertCount(1, $result['unresolvedDeviations'], 'la question est reposée');
        self::assertFalse($result['unresolvedDeviations'][0]['persisting'], 'l\'écart reposé naît neuf');
        self::assertSame(['app' => '15:30', 'file' => '17:00'], $result['unresolvedDeviations'][0]['fields']['kickoff']);
        $this->em->clear();

        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RF01']);
        self::assertSame('15:30', $fixture?->getKickoffTime()?->format('H:i'), 'rien n\'est appliqué');
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState(), 'la rencontre redevient déphasée');
        $pending = $this->pendingDeviationOf($fixture, 'kickoff');
        self::assertNotNull($pending);
        self::assertFalse($pending['autoApplied'], 'un écart à trancher, pas une application d\'office');
        self::assertSame('2026-09-08', new DateTimeImmutable($pending['seenAt'])->format('Y-m-d'), 'seenAt du dépôt qui repose');
        $entry = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::KICKOFF]);
        self::assertInstanceOf(FbiCorrection::class, $entry);
        self::assertTrue($entry->isOpen(), 'l\'entrée reste ouverte — FBI n\'a pas été corrigé');
        self::assertSame('2026-09-08', $entry->getLastSeenInFbiAt()?->format('Y-m-d'), '« vu dans FBI » re-daté');
    }

    /**
     * Le même « Garder l'appli » est reposé dans la SEMAINE en cours : la correction ouverte
     * bloque l'application d'office d'un Placé, la question revient (jumeau de régime de
     * {@see testReDepositingTheKeptDivergenceAsksAgainAndRefreshesSeen}, hors semaine).
     */
    public function testInTheCurrentWeekTheKeptDivergenceIsAskedAgainNeverAppliedAtOnce(): void
    {
        // Semaine ISO du 16/09 : 14/09 → 20/09 ; le match du 19/09 y tombe.
        $this->importMapped([['D2', 'RF05', 'BC TESTVILLE - 1', 'AS Voisins', '19/09/2026', '15:30', '']]);
        $this->place('RF05');
        $id = $this->fixtureId('RF05');
        $this->importMapped(
            [['D2', 'RF05', 'BC TESTVILLE - 1', 'AS Voisins', '19/09/2026', '17:00', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']],
        );

        $result = $this->importMapped([['D2', 'RF05', 'BC TESTVILLE - 1', 'AS Voisins', '19/09/2026', '17:00', '']]);

        self::assertCount(1, $result['unresolvedDeviations'], 'la question est reposée, même dans la semaine');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RF05']);
        self::assertSame('15:30', $fixture?->getKickoffTime()?->format('H:i'), 'une valeur gardée n\'est jamais appliquée d\'office');
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
        self::assertFalse($this->pendingDeviationOf($fixture, 'kickoff')['autoApplied'] ?? true);
    }

    /**
     * G4 — Garder → dépôt (question reposée) → Garder encore : UNE seule entrée « à corriger
     * dans FBI » ouverte, la rencontre redevient traitée.
     */
    public function testKeepingAgainAfterAReposedQuestionLeavesOneOpenEntry(): void
    {
        $this->importMapped([['D2', 'RF06', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RF06');
        $id = $this->fixtureId('RF06');
        $keep = [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']];
        $divergent = [['D2', 'RF06', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']];

        $this->importMapped($divergent, null, $keep);
        $reposed = $this->importMapped($divergent);
        self::assertCount(1, $reposed['unresolvedDeviations'], 'la question est reposée');
        $again = $this->importMapped($divergent, null, $keep);
        self::assertSame([], $again['unresolvedDeviations']);
        $this->em->clear();

        $open = array_filter(
            $this->em->getRepository(FbiCorrection::class)->findBy(['fixtureId' => $id]),
            static fn (FbiCorrection $entry): bool => $entry->isOpen(),
        );
        self::assertCount(1, $open, 'une seule entrée ouverte après deux « Garder »');
        self::assertCount(1, $this->em->getRepository(FbiCorrection::class)->findBy(['fixtureId' => $id]), 'aucune entrée doublée ni fermée en route');
        self::assertSame(FixtureReviewState::REVIEWED, $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RF06'])?->getReviewState());
    }

    /**
     * G5 — « Prendre le fichier » sur un champ qui porte une correction ouverte la FERME (par le
     * dépôt) : l'appli s'aligne sur FBI, il n'y a plus rien à corriger dans FBI.
     */
    public function testTakeFileClosesTheOpenCorrectionOfThatField(): void
    {
        $this->importMapped([['D2', 'RF07', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RF07');
        $id = $this->fixtureId('RF07');
        $divergent = [['D2', 'RF07', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']];
        $this->importMapped($divergent, null, [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']]);
        // FBI montre encore 17:00 : la question reposée est tranchée « Prendre le fichier ».
        $this->importMapped($divergent);

        $this->importMapped($divergent, null, [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'take_file']]);
        $this->em->clear();

        self::assertSame('17:00', $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RF07'])?->getKickoffTime()?->format('H:i'));
        $entry = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::KICKOFF]);
        self::assertInstanceOf(FbiCorrection::class, $entry);
        self::assertFalse($entry->isOpen(), 'prendre le fichier ferme la correction');
        self::assertSame(FbiCorrectionCloseSource::DEPOSIT, $entry->getClosedBy());
    }

    /** (b) FBI corrigé (le fichier montre de nouveau la valeur de l'appli) → entrée fermée par le dépôt. */
    public function testFbiCorrectedClosesTheEntryByDeposit(): void
    {
        $this->importMapped([['D2', 'RF02', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RF02');
        $id = $this->fixtureId('RF02');
        $this->importMapped(
            [['D2', 'RF02', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']],
        );

        // FBI est corrigé : le fichier montre de nouveau 15:30 (la valeur de l'appli).
        $this->importMapped([['D2', 'RF02', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->em->clear();

        $entry = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::KICKOFF]);
        self::assertInstanceOf(FbiCorrection::class, $entry);
        self::assertFalse($entry->isOpen(), 'FBI reflète l\'appli → l\'entrée est faite');
        self::assertSame(FbiCorrectionCloseSource::DEPOSIT, $entry->getClosedBy());
    }

    /** (c) FBI affiche une TROISIÈME valeur → ancienne entrée fermée (dépôt) ET un écart normal à arbitrer. */
    public function testAThirdValueClosesTheOldEntryAndOpensANormalEcart(): void
    {
        $this->importMapped([['D2', 'RF03', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RF03');
        $id = $this->fixtureId('RF03');
        $this->importMapped(
            [['D2', 'RF03', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']],
        );

        // FBI affiche maintenant 18:00 (ni l'appli 15:30 ni le 17:00 mémorisé).
        $result = $this->importMapped([['D2', 'RF03', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '18:00', '']]);
        self::assertCount(1, $result['unresolvedDeviations'], 'un écart normal à arbitrer');
        $this->em->clear();

        $entry = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::KICKOFF]);
        self::assertInstanceOf(FbiCorrection::class, $entry);
        self::assertFalse($entry->isOpen(), 'la correction devient caduque (3ᵉ valeur)');
        self::assertSame(FbiCorrectionCloseSource::DEPOSIT, $entry->getClosedBy());
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RF03']);
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
    }

    /**
     * (d) G1 — dans la semaine en cours (« FBI fait foi »), une correction OUVERTE sur le champ
     * bloque l'application d'office : FBI montre une TROISIÈME valeur, l'entrée est fermée par
     * le dépôt et un écart normal s'ouvre, l'heure de l'appli reste intacte et la rencontre est
     * déphasée (jamais marquée traitée en silence). Décor : Placé, date dans la semaine.
     */
    public function testInTheCurrentWeekAnOpenCorrectionBlocksTheApplicationAndAThirdValueBecomesAnEcart(): void
    {
        $this->pinClock(new DateTimeImmutable('2026-09-01 10:00:00'));
        $this->importMapped([['D2', 'RF04', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RF04');
        $id = $this->fixtureId('RF04');
        $this->importMapped(
            [['D2', 'RF04', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']],
        );

        // La date de match entre dans la semaine ISO en cours → source d'office.
        $this->pinClock(new DateTimeImmutable('2026-10-01 10:00:00'));
        $result = $this->importMapped([['D2', 'RF04', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '18:00', '']]);
        $this->em->clear();

        self::assertCount(1, $result['unresolvedDeviations'], 'la troisième valeur est un écart normal à trancher');
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RF04']);
        self::assertSame('15:30', $fixture?->getKickoffTime()?->format('H:i'), 'pas d\'application d\'office sur un champ gardé');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture));
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState(), 'déphasée, jamais traitée en silence');
        self::assertFalse($this->pendingDeviationOf($fixture, 'kickoff')['autoApplied'] ?? true);
        $entry = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::KICKOFF]);
        self::assertInstanceOf(FbiCorrection::class, $entry);
        self::assertFalse($entry->isOpen(), 'la troisième valeur rend la correction caduque');
        self::assertSame(FbiCorrectionCloseSource::DEPOSIT, $entry->getClosedBy());
    }

    public function testVenueContainmentIsNoDeviationADifferentRoomIs(): void
    {
        $venueId = $this->createVenue('GYMNASE PIERRE DE COUBERTIN');
        $this->importMapped([['D2', 'RV01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE PIERRE DE COUBERTIN']]);
        $this->placeAt('RV01', $venueId);

        // Whole-word containment (« Coubertin » ⊂ the placed venue): no deviation.
        $contained = $this->importMapped([['D2', 'RV01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Coubertin']]);
        self::assertSame([], $contained['unresolvedDeviations']);

        // A genuinely different room: a venue deviation.
        $different = $this->importMapped([['D2', 'RV01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']]);
        self::assertCount(1, $different['unresolvedDeviations']);
        self::assertSame(
            ['app' => 'GYMNASE PIERRE DE COUBERTIN', 'file' => 'GYMNASE MATEO'],
            $different['unresolvedDeviations'][0]['fields']['venue'],
        );
    }

    public function testPlacedHomeNamedByAConfirmedAliasIsNoDeviationAndGetsValidated(): void
    {
        // Le FAUX écart qui revenait à chaque dépôt : la source nomme le gymnase PLACÉ
        // par un alias CONFIRMÉ (pas le nom Amateo, et sans recouvrement de mot). Le
        // chemin placé porte désormais la même clause alias que le non placé → plus
        // d'écart ; et comme la source atteste date + heure + salle, la réconciliation
        // passe enfin la rencontre en VALIDATED (D9 — l'attestation qui fonctionne).
        $venueId = $this->createVenueWithAliases('GYMNASE COUBERTIN', ['salle du 8 mai']);
        $this->importMapped([['D2', 'PA1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Salle du 8 Mai']]);
        $this->placeAt('PA1', $venueId); // placé dans le gymnase que l'alias désigne

        $result = $this->importMapped([['D2', 'PA1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Salle du 8 Mai']]);

        self::assertSame([], $result['unresolvedDeviations'], 'l\'alias confirmé du gymnase placé n\'est pas un écart');
        $this->em->clear();
        self::assertSame(
            FixtureStatus::VALIDATED,
            $this->stageOfFixture($this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'PA1'])),
            'attestée sur les trois champs (salle par alias) → validée',
        );
    }

    public function testPlacedHomeWhoseFileAliasPointsAnotherVenueStillRaisesTheDeviation(): void
    {
        // La clause alias reste STRICTE sur l'identité : un alias qui désigne un AUTRE
        // gymnase que celui où la rencontre est placée lève toujours l'écart (jamais
        // validée sur la foi d'une salle qui n'est pas celle du placement).
        $jdr = $this->createVenue('GYMNASE JDR');
        $this->createVenueWithAliases('Debarros', ['salle raphael de barros']);
        $this->importMapped([['D2', 'PA2', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE JDR']]);
        $this->placeAt('PA2', $jdr); // placé dans JDR

        // La source nomme la salle d'un AUTRE gymnase (alias confirmé de Debarros).
        $result = $this->importMapped([['D2', 'PA2', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE RAPHAEL DE BARROS']]);

        self::assertCount(1, $result['unresolvedDeviations']);
        self::assertSame(
            ['app' => 'GYMNASE JDR', 'file' => 'SALLE RAPHAEL DE BARROS'],
            $result['unresolvedDeviations'][0]['fields']['venue'],
        );
        $this->em->clear();
        self::assertSame(
            FixtureStatus::PLACED,
            $this->stageOfFixture($this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'PA2'])),
            'un alias vers un autre gymnase n\'atteste pas → jamais validée',
        );
    }

    public function testTheZeroZeroSentinelIsNeverADeviation(): void
    {
        $this->importMapped([['D2', 'RZ01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->place('RZ01');

        $result = $this->importMapped([['D2', 'RZ01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '00:00', '']]);

        self::assertSame([], $result['unresolvedDeviations']);
        self::assertSame(1, $result['unchanged']);
        self::assertSame('15:30', $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RZ01'])?->getKickoffTime()?->format('H:i'));
    }

    public function testFixturePlacedAfterAnalyzeSurfacesAtImportWithoutDecision(): void
    {
        // The race the founder named: at analyze the home fixture was UNPLACED
        // (no deviation). Placed BETWEEN analyze and import → the recomputed diff
        // at import makes it a deviation; without a decision it stays intact.
        $this->importMapped([['D2', 'RC01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);

        $analysis = $this->importer->analyze($this->xlsx([['D2', 'RC01', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']]), $this->club);
        self::assertSame([], $analysis['deviations']); // UNPLACED at analyze → not in perimeter

        $this->place('RC01'); // the manager places it after analyzing

        $result = $this->importMapped([['D2', 'RC01', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']]);
        self::assertCount(1, $result['unresolvedDeviations']);
        self::assertSame('2026-10-03', $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RC01'])?->getMatchDate()->format('Y-m-d'));

        // Idempotence: re-deposit → the écart is presented again (still unresolved).
        $again = $this->importMapped([['D2', 'RC01', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']]);
        self::assertCount(1, $again['unresolvedDeviations']);
    }

    // ── Review workflow (PR-3a) ─────────────────────────────────────────────

    public function testAnImportedFixtureIsNewUntilTreated(): void
    {
        $this->importMapped([['D2', 'RN01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RN01']);
        self::assertSame(FixtureReviewState::NEW, $fixture?->getReviewState());
        self::assertNull($fixture?->getReviewedAt());
        self::assertSame([], $this->pendingDeviationsOf($fixture));
    }

    public function testAttestedPlacedHomeIsValidatedD9(): void
    {
        $venueId = $this->createVenue('GYMNASE MATEO');
        $this->importMapped([['D2', 'RV9', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']]);
        $this->placeAt('RV9', $venueId); // PLACED + REVIEWED

        // Same file re-deposited: date AND kickoff AND salle attested → VALIDATED.
        $result = $this->importMapped([['D2', 'RV9', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']]);
        self::assertSame([], $result['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RV9']);
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture));
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
    }

    public function testAttestedSubmittedHomeIsValidatedD9(): void
    {
        $venueId = $this->createVenue('GYMNASE MATEO');
        $this->importMapped([['D2', 'RV8', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']]);
        $this->placeAt('RV8', $venueId);
        $this->setFixtureStatus('RV8', FixtureStatus::SUBMITTED);

        $this->importMapped([['D2', 'RV8', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']]);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RV8']);
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture));
    }

    public function testNoD9WithoutARealKickoffOrWithoutASalle(): void
    {
        $venueId = $this->createVenue('GYMNASE MATEO');
        // No kickoff attested (00:00 sentinel) → no D9.
        $this->importMapped([['D2', 'RV7', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']]);
        $this->placeAt('RV7', $venueId);
        $this->importMapped([['D2', 'RV7', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '00:00', 'GYMNASE MATEO']]);
        $this->em->clear();
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RV7'])));

        // No salle attested (empty « Salle ») → no D9.
        $this->importMapped([['D2', 'RV6', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']]);
        $this->placeAt('RV6', $venueId);
        $this->importMapped([['D2', 'RV6', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->em->clear();
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RV6'])));
    }

    public function testAnAwayEcartIsTakenAsAcknowledgedStaysReviewedNeverOutOfSync(): void
    {
        // P4-199 décision 2 — un EXTÉRIEUR naît traité (REVIEWED) ; un écart ultérieur
        // applique la source d'office, laisse une entrée `autoApplied` (le bandeau
        // « la source a déplacé ce match ») mais RESTE traité — jamais OUT_OF_SYNC :
        // le club ne place pas un extérieur, il n'y a rien à ré-arbitrer.
        $this->importMapped([['D2', 'RA9', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);
        $away = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RA9']);
        self::assertSame(FixtureHomeAway::AWAY, $away?->getHomeAway());
        self::assertSame(FixtureReviewState::REVIEWED, $away?->getReviewState(), 'un extérieur naît déjà traité');

        $result = $this->importMapped([['D2', 'RA9', 'AS Voisins', 'BC TESTVILLE - 1', '10/10/2026', '15:30', 'Salle Adverse']]);
        self::assertSame(1, $result['updated']);
        self::assertSame([], $result['unresolvedDeviations'], 'un extérieur ne produit jamais d\'écart à arbitrer');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RA9']);
        self::assertSame('2026-10-10', $fixture?->getMatchDate()->format('Y-m-d'), 'la source est appliquée d\'office');
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState(), 'reste traité — jamais OUT_OF_SYNC');
        $entry = $this->pendingDeviationOf($fixture, 'date');
        self::assertNotNull($entry);
        self::assertTrue($entry['autoApplied'], 'l\'entrée autoApplied allume le bandeau « pris en compte »');
        self::assertSame('2026-10-10', $entry['sourceValue']);
    }

    public function testAutoAppliedChangeOnANewUnplacedHomeStaysNew(): void
    {
        // Never treated (a HOME still UNPLACED and future = NEW) → a reschedule out of
        // the perimeter stays NEW, no pending entry (an AWAY can no longer be NEW —
        // it is born REVIEWED, P4-199 décision 1).
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // mercredi
        $this->importMapped([['D2', 'RH8', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $born = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RH8']);
        self::assertSame(FixtureReviewState::NEW, $born?->getReviewState(), 'un domicile futur hors semaine naît NEW');

        $this->importMapped([['D2', 'RH8', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']]);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RH8']);
        self::assertSame(FixtureReviewState::NEW, $fixture?->getReviewState());
        self::assertSame([], $this->pendingDeviationsOf($fixture));
        self::assertSame('2026-10-10', $fixture?->getMatchDate()->format('Y-m-d'), 'hors périmètre, la source gagne directement');
    }

    // ── P4-199 : naissance « traitée » selon l'extérieur / la fenêtre temporelle ──

    public function testAnAwayFixtureIsBornTreated(): void
    {
        // Décision 1 — un extérieur naît REVIEWED + horodaté (date future indifférente).
        $this->importMapped([['D2', 'RX1', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RX1']);
        self::assertSame(FixtureHomeAway::AWAY, $fixture?->getHomeAway());
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
        self::assertNotNull($fixture?->getReviewedAt());
    }

    public function testAPastHomeFixtureIsBornTreated(): void
    {
        // Décision 1 — une rencontre PASSÉE (avant la semaine ISO en cours) naît traitée.
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // mercredi, semaine 14→20 sept.
        $this->importMapped([['D2', 'RP1', 'BC TESTVILLE - 1', 'AS Voisins', '12/09/2026', '15:30', '']]); // samedi passé
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RP1']);
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
        self::assertNotNull($fixture?->getReviewedAt());
    }

    public function testAHomeFixtureInTheCurrentIsoWeekIsBornTreated(): void
    {
        // Décision 1 — un match du samedi de la semaine ISO en cours (≤ dimanche) naît traité.
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // mercredi ; dimanche = 20 sept.
        $this->importMapped([['D2', 'RW1', 'BC TESTVILLE - 1', 'AS Voisins', '19/09/2026', '15:30', '']]); // samedi de cette semaine
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RW1']);
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
        self::assertNotNull($fixture?->getReviewedAt());
    }

    public function testAFutureHomeFixtureOutsideTheWeekStaysNew(): void
    {
        // Décision 1 — un domicile futur HORS de la semaine ISO reste à traiter (NEW).
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // dimanche = 20 sept.
        $this->importMapped([['D2', 'RF1', 'BC TESTVILLE - 1', 'AS Voisins', '26/09/2026', '15:30', '']]); // samedi suivant
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RF1']);
        self::assertSame(FixtureReviewState::NEW, $fixture?->getReviewState());
        self::assertNull($fixture?->getReviewedAt());
    }

    // ── D2 : rattrapage d'un existant resté « à traiter » au re-dépôt ───────

    public function testAnExistingNewAwayIsCaughtUpOnReDeposit(): void
    {
        // Résidu d'un dépôt antérieur à la naissance-traitée : un extérieur resté
        // NEW. Un re-dépôt identique le rattrape (REVIEWED + horodaté).
        $this->importMapped([['D2', 'CU1', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);
        $this->forceReviewState('CU1', FixtureReviewState::NEW);

        $this->importMapped([['D2', 'CU1', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'CU1']);
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
        self::assertNotNull($fixture?->getReviewedAt());
    }

    public function testAnExistingNewPastHomeIsCaughtUpOnReDeposit(): void
    {
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // mercredi ; dimanche = 20 sept.
        $this->importMapped([['D2', 'CU2', 'BC TESTVILLE - 1', 'AS Voisins', '12/09/2026', '15:30', '']]); // samedi passé
        $this->forceReviewState('CU2', FixtureReviewState::NEW);

        $this->importMapped([['D2', 'CU2', 'BC TESTVILLE - 1', 'AS Voisins', '12/09/2026', '15:30', '']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'CU2']);
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
        self::assertNotNull($fixture?->getReviewedAt());
    }

    public function testAnExistingNewHomeInTheCurrentWeekIsCaughtUpOnReDeposit(): void
    {
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // dimanche = 20 sept.
        $this->importMapped([['D2', 'CU3', 'BC TESTVILLE - 1', 'AS Voisins', '19/09/2026', '15:30', '']]); // samedi de cette semaine
        $this->forceReviewState('CU3', FixtureReviewState::NEW);

        $this->importMapped([['D2', 'CU3', 'BC TESTVILLE - 1', 'AS Voisins', '19/09/2026', '15:30', '']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'CU3']);
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
        self::assertNotNull($fixture?->getReviewedAt());
    }

    public function testAnExistingNewFutureHomeOutsideTheWeekStaysNewOnReDeposit(): void
    {
        // Le prédicat ne mord pas : un domicile futur hors semaine reste « à traiter ».
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // dimanche = 20 sept.
        $this->importMapped([['D2', 'CU4', 'BC TESTVILLE - 1', 'AS Voisins', '26/09/2026', '15:30', '']]); // samedi suivant
        // Il naît déjà NEW (hors fenêtre) ; un re-dépôt identique le laisse NEW.
        $this->importMapped([['D2', 'CU4', 'BC TESTVILLE - 1', 'AS Voisins', '26/09/2026', '15:30', '']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'CU4']);
        self::assertSame(FixtureReviewState::NEW, $fixture?->getReviewState());
        self::assertNull($fixture?->getReviewedAt());
    }

    public function testCatchUpNeverTouchesAnOutOfSyncFixture(): void
    {
        // Le rattrapage n'agit QUE sur NEW : un OUT_OF_SYNC (même un extérieur, que
        // le prédicat qualifierait) garde son état de traitement au re-dépôt.
        $this->importMapped([['D2', 'CU5', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);
        $this->forceReviewState('CU5', FixtureReviewState::OUT_OF_SYNC);

        $this->importMapped([['D2', 'CU5', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'CU5']);
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
    }

    public function testCatchUpIsIdempotentOnASecondReDeposit(): void
    {
        // Le premier re-dépôt rattrape (horodate à T1) ; un second, horloge avancée,
        // ne re-marque pas — reviewedAt reste T1 (catchUpReview ne mord plus, non-NEW).
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00'));
        $this->importMapped([['D2', 'CU6', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);
        $this->forceReviewState('CU6', FixtureReviewState::NEW);

        $this->pinClock(new DateTimeImmutable('2026-09-17 10:00:00'));
        $this->importMapped([['D2', 'CU6', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);
        $this->em->clear();
        $firstStamp = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'CU6'])?->getReviewedAt();
        self::assertNotNull($firstStamp);

        $this->pinClock(new DateTimeImmutable('2026-09-25 10:00:00'));
        $this->importMapped([['D2', 'CU6', 'AS Voisins', 'BC TESTVILLE - 1', '03/10/2026', '15:30', 'Salle Adverse']]);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'CU6']);
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
        self::assertSame($firstStamp->format('Y-m-d'), $fixture?->getReviewedAt()?->format('Y-m-d'), 'jamais re-horodaté');
    }

    // ── P4-199 : « FBI fait foi » sur un domicile placé déphasé dans la fenêtre ──

    /**
     * Semaine en cours (Q3 = B) : la date de la SOURCE (19/09) tombe dans la semaine ISO
     * (14/09 → 20/09), FBI fait foi même sur un match seulement Placé — la date est écrite
     * d'office, le match reste Placé dans son gymnase, une entrée autoApplied allume le
     * bandeau et la rencontre reste traitée. A1 : l'entrée porte l'heure d'application,
     * prise sur l'horloge RÉELLE (l'horloge métier est épinglée en septembre).
     */
    public function testPlacedHomeDeviationInTheCurrentWeekIsAppliedAtOnceKeepingStatusAndVenue(): void
    {
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // semaine ISO 14/09 → 20/09
        $this->importMapped([['D2', 'RW9', 'BC TESTVILLE - 1', 'AS Voisins', '12/09/2026', '15:30', '']]); // date app passée
        $venueId = $this->place('RW9'); // PLACED + REVIEWED
        $before = new DateTimeImmutable;

        $result = $this->importMapped([['D2', 'RW9', 'BC TESTVILLE - 1', 'AS Voisins', '19/09/2026', '15:30', '']]);
        self::assertSame(1, $result['updated']);
        self::assertSame([], $result['unresolvedDeviations'], 'FBI fait foi : rien à arbitrer');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RW9']);
        self::assertSame('2026-09-19', $fixture?->getMatchDate()->format('Y-m-d'), 'la source est écrite d\'office');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture), 'le match reste Placé');
        self::assertSame($venueId, $fixture?->getVenueId(), 'il garde son gymnase');
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
        $entry = $this->pendingDeviationOf($fixture, 'date');
        self::assertNotNull($entry);
        self::assertTrue($entry['autoApplied']);
        self::assertSame('2026-09-19', $entry['sourceValue']);
        self::assertIsString($entry['appliedAt'] ?? null, 'une application d\'office est datée');
        $appliedAt = DateTimeImmutable::createFromFormat(DateTimeImmutable::RFC3339, $entry['appliedAt']);
        self::assertInstanceOf(DateTimeImmutable::class, $appliedAt, 'appliedAt est en RFC 3339');
        self::assertGreaterThanOrEqual($before->getTimestamp() - 1, $appliedAt->getTimestamp(), 'horloge RÉELLE, jamais l\'horloge épinglée du 16/09');
    }

    public function testPlacedHomeDeviationWhoseSourceFallsBeforeTheCurrentWeekStaysAnArbitration(): void
    {
        // D3 (M15) — RESTREINT à la semaine ISO en cours : une date de source PASSÉE mais
        // ANTÉRIEURE au lundi de la semaine courante ne fait PLUS foi d'office (régime d'avant :
        // tout « ≤ dimanche » passait). App 26/09 (future hors semaine) et source 12/09 (avant
        // le lundi 14/09) → les deux hors fenêtre → écart à trancher, valeur app GARDÉE.
        // Angle « borne basse » (sensible : matchs) de la fenêtre, jumeau de bout en bout du
        // témoin unitaire {@see FbiArrivalReviewWindowTest::testTheDayBeforeTheCurrentIsoMondayIsOutsideTheWindow} ;
        // distinct de {@see testPlacedHomeDeviationFullyOutsideTheWeekStaysAnArbitration} (deux dates futures).
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // semaine ISO 14/09 → 20/09
        $this->importMapped([['D2', 'RW8', 'BC TESTVILLE - 1', 'AS Voisins', '26/09/2026', '15:30', '']]); // date app future hors semaine
        $this->place('RW8');

        $result = $this->importMapped([['D2', 'RW8', 'BC TESTVILLE - 1', 'AS Voisins', '12/09/2026', '15:30', '']]); // source avant le lundi courant
        self::assertCount(1, $result['unresolvedDeviations'], 'source hors de la semaine ISO → écart à trancher');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RW8']);
        self::assertSame('2026-09-26', $fixture?->getMatchDate()->format('Y-m-d'), 'valeur app gardée, jamais écrasée');
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
        self::assertFalse($this->pendingDeviationOf($fixture, 'date')['autoApplied'] ?? true, 'écart à arbitrer, pas auto-appliqué');
    }

    public function testPlacedHomeDeviationFullyOutsideTheWeekStaysAnArbitration(): void
    {
        // Décision 3 (borne) — les deux dates hors fenêtre : arbitrage inchangé
        // (OUT_OF_SYNC, valeur app gardée), le régime RMM-4 d'origine.
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // dimanche = 20 sept.
        $this->importMapped([['D2', 'RW7', 'BC TESTVILLE - 1', 'AS Voisins', '26/09/2026', '15:30', '']]);
        $this->place('RW7');

        $result = $this->importMapped([['D2', 'RW7', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        self::assertCount(1, $result['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RW7']);
        self::assertSame('2026-09-26', $fixture?->getMatchDate()->format('Y-m-d'), 'valeur app gardée, jamais écrasée');
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
        self::assertFalse($this->pendingDeviationOf($fixture, 'date')['autoApplied'] ?? true, 'écart à arbitrer, pas auto-appliqué');
    }

    public function testPlacedHomeVenueDeviationTowardAnUnknownSalleInTheWindowKeepsItsVenueAndStaysAnEcart(): void
    {
        // Chantier A PR 4 — « FBI fait foi » applique date/heure d'OFFICE, mais une SALLE
        // INCONNUE (aucun alias confirmé) ne dé-place JAMAIS un domicile à venueId null,
        // même dans la fenêtre : le gymnase courant est conservé et l'écart salle reste à
        // arbitrer. Sans cela, un domicile imminent perdrait son gymnase en silence.
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00')); // dimanche = 20 sept.
        $coubertin = $this->createVenue('GYMNASE COUBERTIN');
        // Un domicile PLACÉ au gymnase Coubertin, à une date DANS la fenêtre (19 sept.).
        $fixture = $this->unplacedHomeWithVenue('RWV1', $coubertin, 'GYMNASE COUBERTIN');
        $this->stageFixture($fixture, FixtureStatus::PLACED, new DateTimeImmutable);
        $fixture->setMatchDate(new DateTimeImmutable('2026-09-19'));
        $this->em->flush();

        // Re-dépôt : MÊME date (en fenêtre) et MÊME heure, mais une salle INCONNUE —
        // seule la salle diverge. Opt-out d'appariement : le libellé reste vraiment inconnu.
        $result = $this->importMapped([['D2', 'RWV1', 'BC TESTVILLE - 1', 'AS Voisins', '19/09/2026', '15:30', 'SALLE INCONNUE']], null, [], [], []);

        $this->em->clear();
        $reloaded = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RWV1']);
        self::assertSame($coubertin, $reloaded?->getVenueId(), 'le gymnase actuel est conservé — jamais venueId null');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($reloaded), 'le domicile n\'est pas dé-placé par une salle inconnue');
        self::assertCount(1, $result['unresolvedDeviations'], 'la salle inconnue reste un écart à arbitrer, jamais « FBI fait foi »');
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $reloaded?->getReviewState());
        $entry = $this->pendingDeviationOf($reloaded, 'venue');
        self::assertNotNull($entry, 'l\'écart de salle est ouvert');
        self::assertFalse($entry['autoApplied'] ?? true, 'la salle n\'est pas appliquée d\'office — c\'est un écart à trancher');
    }

    public function testAPlacedHomeWeeksOldReDatedFarAheadBecomesAnEcartNeverRewritten(): void
    {
        // D3 (M15) — le bug : un domicile PLACÉ de plusieurs semaines (10/10), que le dépôt
        // re-date loin devant (14/11), était réécrit D'OFFICE (« FBI fait foi ») parce que la
        // borne n'était qu'un plafond. Restreint à la semaine ISO en cours : AUCUNE des deux
        // dates n'y tombe → écart À TRANCHER, le placement est CONSERVÉ (jamais réécrit).
        // Jumeau de bout en bout du témoin unitaire {@see FbiArrivalReviewWindowTest} (sensible : matchs).
        $this->pinClock(new DateTimeImmutable('2026-10-28 10:00:00')); // semaine ISO 26/10 → 01/11
        $this->importMapped([['D2', '22', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'Gymnase X']]);
        $venueId = $this->place('22');

        $result = $this->importMapped([['D2', '22', 'BC TESTVILLE - 1', 'AS Voisins', '14/11/2026', '15:30', 'Gymnase X']]);

        self::assertCount(1, $result['unresolvedDeviations'], 'hors semaine ISO → écart à trancher, jamais « FBI fait foi »');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => '22']);
        self::assertSame('2026-10-10', $fixture?->getMatchDate()->format('Y-m-d'), 'la date d\'origine est intacte — jamais re-datée d\'office');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture), 'le placement est conservé');
        self::assertSame($venueId, $fixture?->getVenueId());
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
        self::assertFalse($this->pendingDeviationOf($fixture, 'date')['autoApplied'] ?? true, 'un écart à arbitrer, pas une application d\'office');
    }

    // ── Le fichier FBI fait foi : championnat commencé, match déjà dans FBI ──
    //
    // Décor de chaque test ◆ : horloge au mer. 16/09/2026 (semaine ISO 14/09 → 20/09), les
    // DEUX dates (appli et fichier) hors de cette semaine, et le championnat rendu commencé
    // EXPLICITEMENT par un match de la même division joué le 05/09 ({@see withPlayedMatch}).
    // Sans ce décor, la semaine en cours ferait foi seule et la règle visée ne serait jamais atteinte.

    /**
     * B1 — championnat commencé, match seulement PLACÉ, deux dates hors semaine : FBI ne fait
     * pas foi, les trois écarts (date, heure, salle) restent à trancher, rien n'est écrit, et le
     * dépôt suivant qui diverge encore ne le réécrit ni ne le valide. Une entrée d'écart à
     * trancher ne porte pas d'heure d'application (A1).
     */
    public function testAStartedChampionshipPlacedHomeKeepsEveryEcartToDecideDepositAfterDeposit(): void
    {
        $gymB = $this->createVenue('Gymnase B');
        $this->createVenueWithAliases('Gymnase A', ['gymnase a']);
        $this->importMapped($this->withPlayedMatch([['D2', 'B1', 'BC TESTVILLE - 1', 'AS Voisins', '04/10/2026', '15:30', '']]));
        $this->placeAt('B1', $gymB);
        $divergent = [['D2', 'B1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '20:00', 'GYMNASE A']];

        foreach (['premier dépôt', 'dépôt suivant'] as $deposit) {
            $result = $this->importMapped($divergent);
            self::assertCount(1, $result['unresolvedDeviations'], $deposit);
            self::assertSame(['date', 'kickoff', 'venue'], array_keys($result['unresolvedDeviations'][0]['fields']), $deposit . ' : trois écarts à trancher');
            $this->em->clear();
            $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'B1']);
            self::assertSame('2026-10-04', $fixture?->getMatchDate()->format('Y-m-d'), $deposit . ' : date de l\'appli intacte');
            self::assertSame('15:30', $fixture?->getKickoffTime()?->format('H:i'), $deposit . ' : heure intacte');
            self::assertSame($gymB, $fixture?->getVenueId(), $deposit . ' : gymnase intact');
            self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture), $deposit . ' : toujours Placé, jamais validé');
            self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState(), $deposit);
            foreach ($this->pendingDeviationsOf($fixture) ?? [] as $entry) {
                self::assertFalse($entry['autoApplied'], $deposit . ' : aucune application d\'office (' . $entry['field'] . ')');
                self::assertArrayHasKey('appliedAt', $entry, 'la clé appliedAt est toujours posée');
                self::assertNull($entry['appliedAt'], 'un écart à trancher n\'a pas d\'heure d\'application');
            }
        }
    }

    /**
     * Championnat commencé, match DÉJÀ DANS FBI (Saisi ou Déjà dans FBI), deux dates hors
     * semaine : la date du fichier est écrite d'office, statut et gymnase conservés, bandeau
     * (autoApplied) et rencontre traitée.
     */
    public function testAStartedChampionshipHomeAlreadyInFbiTakesTheFileDateAtOnceKeepingStatusAndVenue(): void
    {
        $this->importMapped($this->withPlayedMatch([
            ['D2', 'V1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', ''],
            ['D2', 'S1', 'BC TESTVILLE - 1', 'AS Autre', '03/10/2026', '15:30', ''],
        ]));
        $venues = ['V1' => $this->place('V1'), 'S1' => $this->place('S1')];
        $statuses = ['V1' => FixtureStatus::VALIDATED, 'S1' => FixtureStatus::SUBMITTED];
        foreach ($statuses as $ref => $status) {
            $this->setFixtureStatus($ref, $status);
        }

        $result = $this->importMapped([
            ['D2', 'V1', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', ''],
            ['D2', 'S1', 'BC TESTVILLE - 1', 'AS Autre', '10/10/2026', '15:30', ''],
        ]);

        self::assertSame([], $result['unresolvedDeviations'], 'FBI fait foi : rien à trancher');
        $this->em->clear();
        foreach ($statuses as $ref => $status) {
            $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => $ref]);
            self::assertSame('2026-10-10', $fixture?->getMatchDate()->format('Y-m-d'), $ref . ' : date du fichier écrite');
            self::assertSame($status, $this->stageOfFixture($fixture), $ref . ' : statut conservé');
            self::assertSame($venues[$ref], $fixture?->getVenueId(), $ref . ' : gymnase conservé');
            self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState(), $ref . ' : traitée');
            self::assertTrue($this->pendingDeviationOf($fixture, 'date')['autoApplied'] ?? false, $ref . ' : bandeau « FBI a déplacé ce match »');
        }
    }

    /** ◆ R3 — l'heure du fichier est écrite d'office sur un « Déjà dans FBI » : statut conservé, aucun mémo fbiEcho. */
    public function testAStartedChampionshipHomeAlreadyInFbiTakesTheFileKickoffAtOnceWithoutFbiEcho(): void
    {
        $this->importMapped($this->withPlayedMatch([['D2', 'V2', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '20:00', '']]));
        $this->place('V2');
        $this->setFixtureStatus('V2', FixtureStatus::VALIDATED);

        $result = $this->importMapped([['D2', 'V2', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '20:30', '']]);

        self::assertSame([], $result['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'V2']);
        self::assertSame('20:30', $fixture?->getKickoffTime()?->format('H:i'));
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture), 'aucun « à saisir » : FBI montre déjà cette heure');
        self::assertNull($this->fbiEchoOfFixture($fixture));
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
    }

    /** ◆ R3 — une salle du fichier à alias confirmé repointe d'office le gymnase d'un « Déjà dans FBI », statut conservé. */
    public function testAStartedChampionshipHomeAlreadyInFbiFollowsAConfirmedAliasToAnotherGymAtOnce(): void
    {
        $gymA = $this->createVenue('Gymnase A');
        $gymB = $this->createVenueWithAliases('Gymnase B', ['salle b']);
        $this->importMapped($this->withPlayedMatch([['D2', 'V3', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]));
        $this->placeAt('V3', $gymA);
        $this->setFixtureStatus('V3', FixtureStatus::VALIDATED);

        $result = $this->importMapped([['D2', 'V3', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE B']]);

        self::assertSame([], $result['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'V3']);
        self::assertSame($gymB, $fixture?->getVenueId(), 'l\'alias confirmé repointe le gymnase');
        self::assertSame('SALLE B', $fixture?->getFbiVenueLabel());
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture));
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
    }

    /** ◆ R3 — une salle inconnue (aucun alias) n'est jamais appliquée d'office : gymnase conservé, écart à trancher. */
    public function testAStartedChampionshipHomeAlreadyInFbiKeepsItsGymForAnUnknownSalleAndStaysAnEcart(): void
    {
        $gymA = $this->createVenue('Gymnase A');
        $this->importMapped($this->withPlayedMatch([['D2', 'V4', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]));
        $this->placeAt('V4', $gymA);
        $this->setFixtureStatus('V4', FixtureStatus::VALIDATED);

        // Opt-out d'appariement : le libellé reste vraiment inconnu.
        $result = $this->importMapped([['D2', 'V4', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE INCONNUE']], null, [], [], []);

        self::assertCount(1, $result['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'V4']);
        self::assertSame($gymA, $fixture?->getVenueId(), 'jamais un gymnase perdu');
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture));
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
        self::assertFalse($this->pendingDeviationOf($fixture, 'venue')['autoApplied'] ?? true);
    }

    /** ◆ R4 — un match déjà JOUÉ et déjà dans FBI s'aligne sur le fichier, statut et gymnase conservés. */
    public function testAPlayedHomeAlreadyInFbiIsAlignedOnTheFileKeepingItsStatus(): void
    {
        // Joué le jeu. 03/09 : avant le lundi 14/09, donc hors semaine.
        $this->importMapped($this->withPlayedMatch([['D2', 'V5', 'BC TESTVILLE - 1', 'AS Voisins', '03/09/2026', '20:00', '']]));
        $venueId = $this->place('V5');
        $this->setFixtureStatus('V5', FixtureStatus::VALIDATED);

        $result = $this->importMapped([['D2', 'V5', 'BC TESTVILLE - 1', 'AS Voisins', '03/09/2026', '20:30', '']]);

        self::assertSame([], $result['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'V5']);
        self::assertSame('20:30', $fixture?->getKickoffTime()?->format('H:i'));
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture));
        self::assertSame($venueId, $fixture?->getVenueId());
        self::assertTrue($this->pendingDeviationOf($fixture, 'kickoff')['autoApplied'] ?? false);
    }

    /** R5 — un amical n'entre jamais dans le régime « championnat commencé » : même joué et déjà dans FBI, l'écart reste à trancher. */
    public function testAFriendlyAlreadyInFbiIsNeverInTheStartedRegime(): void
    {
        $this->importMapped([
            ['Amical PNF', 'AM1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', ''],
            ['Amical PNF', 'AM0', 'BC TESTVILLE - 1', 'AS Jouée', '05/09/2026', '15:30', ''],
        ]);
        $this->place('AM1');
        $this->setFixtureStatus('AM1', FixtureStatus::VALIDATED);

        $result = $this->importMapped([['Amical PNF', 'AM1', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']]);

        self::assertCount(1, $result['unresolvedDeviations'], 'un amical garde l\'arbitrage');
        $this->em->clear();
        self::assertSame('2026-10-03', $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'AM1'])?->getMatchDate()->format('Y-m-d'));
    }

    /** ◇ R2 — semaine en cours, match Placé : une salle à alias confirmé repointe d'office le gymnase, Placé conservé. */
    public function testInTheCurrentWeekAPlacedHomeFollowsAConfirmedAliasToAnotherGymAtOnce(): void
    {
        $gymA = $this->createVenue('Gymnase A');
        $gymB = $this->createVenueWithAliases('Gymnase B', ['salle b']);
        // Le 19/09 tombe dans la semaine ISO du 16/09 ; même date des deux côtés, seule la salle diverge.
        $this->importMapped([['D2', 'W1', 'BC TESTVILLE - 1', 'AS Voisins', '19/09/2026', '15:30', '']]);
        $this->placeAt('W1', $gymA);

        $result = $this->importMapped([['D2', 'W1', 'BC TESTVILLE - 1', 'AS Voisins', '19/09/2026', '15:30', 'SALLE B']]);

        self::assertSame([], $result['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'W1']);
        self::assertSame($gymB, $fixture?->getVenueId(), 'le gymnase est repointé d\'office');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture), 'le match reste Placé');
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
    }

    /**
     * ◆ G1 — championnat commencé, « Déjà dans FBI » : la valeur gardée (correction ouverte) que
     * FBI montre encore n'est jamais appliquée d'office ; la question est reposée, rencontre déphasée.
     */
    public function testAStartedChampionshipKeptValueIsNeverAppliedAtOnceAndIsAskedAgain(): void
    {
        $this->importMapped($this->withPlayedMatch([['D2', 'G1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]));
        $this->place('G1');
        $this->setFixtureStatus('G1', FixtureStatus::VALIDATED);
        $id = $this->fixtureId('G1');
        $divergent = [['D2', 'G1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']];
        $this->importMapped($divergent, null, [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']]);

        $result = $this->importMapped($divergent);

        self::assertCount(1, $result['unresolvedDeviations'], 'la question est reposée');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'G1']);
        self::assertSame('15:30', $fixture?->getKickoffTime()?->format('H:i'), 'la valeur gardée n\'est jamais écrasée d\'office');
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture));
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
        $entry = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::KICKOFF]);
        self::assertTrue($entry?->isOpen(), 'la correction reste ouverte');
    }

    /**
     * ◆ G3 — championnat commencé, « Déjà dans FBI », correction ouverte : FBI montre une
     * TROISIÈME valeur → correction fermée et écart normal, valeur de l'appli intacte ce
     * dépôt-là ; laissé sans réponse, le dépôt suivant l'applique d'office.
     */
    public function testAThirdValueOnAStartedChampionshipHomeIsAnEcartThenAppliedAtOnceIfLeftUndecided(): void
    {
        $this->importMapped($this->withPlayedMatch([['D2', 'G3', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]));
        $this->place('G3');
        $this->setFixtureStatus('G3', FixtureStatus::VALIDATED);
        $id = $this->fixtureId('G3');
        $this->importMapped(
            [['D2', 'G3', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', '']],
            null,
            [['fixtureId' => $id, 'field' => 'kickoff', 'choice' => 'keep_app']],
        );
        $third = [['D2', 'G3', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '18:00', '']];

        $result = $this->importMapped($third);
        self::assertCount(1, $result['unresolvedDeviations'], 'un écart normal à trancher');
        $this->em->clear();
        self::assertSame('15:30', $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'G3'])?->getKickoffTime()?->format('H:i'), 'pas d\'office le dépôt de la troisième valeur');
        $entry = $this->em->getRepository(FbiCorrection::class)->findOneBy(['fixtureId' => $id, 'field' => FbiCorrectionField::KICKOFF]);
        self::assertFalse($entry?->isOpen(), 'la correction devient caduque');

        // Sans réponse, le dépôt suivant fait foi.
        $next = $this->importMapped($third);
        self::assertSame([], $next['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'G3']);
        self::assertSame('18:00', $fixture?->getKickoffTime()?->format('H:i'), 'appliquée d\'office au dépôt suivant');
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture));
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
    }

    /**
     * R3 + R6 — « Prendre le fichier » sur la SALLE d'un domicile placé, sans choix de gymnase :
     * l'alias confirmé du libellé repointe le gymnase, statut conservé (plus de refus), et le
     * rapport dit « salle du fichier retenue ».
     */
    public function testTakeFileOnTheVenueOfAPlacedHomeFollowsAConfirmedAliasAndSaysIt(): void
    {
        $gymA = $this->createVenue('Gymnase A');
        $gymB = $this->createVenueWithAliases('Gymnase B', ['salle b']);
        $this->importMapped([['D2', 'T1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $this->placeAt('T1', $gymA);
        $id = $this->fixtureId('T1');

        $result = $this->importMapped(
            [['D2', 'T1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE B']],
            null,
            [['fixtureId' => $id, 'field' => 'venue', 'choice' => 'take_file']],
        );

        self::assertSame([], $result['unresolvedDeviations']);
        self::assertSame(
            ['D2 n°T1 : salle du fichier retenue (SALLE B).'],
            array_column($this->warningsFor($result['warnings'], 'T1'), 'message'),
        );
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'T1']);
        self::assertSame($gymB, $fixture?->getVenueId());
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($fixture));
    }

    // ── A2 : un export plus ancien qu'une synchro API ne revient pas dessus ──

    /**
     * ◆ A2 — la synchro FFBB a appliqué d'office la date APRÈS la création du fichier déposé :
     * le champ est sauté (rien écrit, l'entrée API reste, aucun écart).
     */
    public function testAnExportOlderThanAnApiApplicationSkipsThatField(): void
    {
        $this->seedApiAppliedDate('A2S', '2026-11-11T11:00:00+00:00');

        $result = $this->importMapped([['D2', 'A2S', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']], exportedAt: new DateTimeImmutable('2026-11-11T07:00:00Z'));

        self::assertSame([], $result['unresolvedDeviations'], 'aucun écart : le fichier est en retard sur l\'API');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'A2S']);
        self::assertSame('2026-10-10', $fixture?->getMatchDate()->format('Y-m-d'), 'la valeur appliquée par l\'API reste');
        $entry = $this->pendingDeviationOf($fixture, 'date');
        self::assertSame('FFBB_API', $entry['channel'] ?? null, 'l\'entrée API reste (bandeau)');
        self::assertSame('2026-11-11T11:00:00+00:00', $entry['appliedAt'] ?? null);
        self::assertNotSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
    }

    /** ◆ A2 — l'API a appliqué AVANT la création du fichier : le fichier, plus récent, s'applique. */
    public function testAnExportNewerThanAnApiApplicationIsApplied(): void
    {
        $this->seedApiAppliedDate('A2N', '2026-11-11T05:00:00+00:00');

        $this->importMapped([['D2', 'A2N', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']], exportedAt: new DateTimeImmutable('2026-11-11T07:00:00Z'));

        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'A2N']);
        self::assertSame('2026-10-03', $fixture?->getMatchDate()->format('Y-m-d'));
        self::assertSame(FixtureStatus::VALIDATED, $this->stageOfFixture($fixture));
        self::assertSame('FBI_XLSX', $this->pendingDeviationOf($fixture, 'date')['channel'] ?? null);
    }

    /** ◆ A2 — une entrée API ancienne, sans clé appliedAt, ne fait jamais sauter le champ. */
    public function testAnApiEntryWithoutAppliedAtNeverSkipsTheField(): void
    {
        $this->seedApiAppliedDate('A2K', null);

        $this->importMapped([['D2', 'A2K', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']], exportedAt: new DateTimeImmutable('2026-11-11T07:00:00Z'));

        $this->em->clear();
        self::assertSame('2026-10-03', $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'A2K'])?->getMatchDate()->format('Y-m-d'));
    }

    // ── P4-199 : retrait du suffixe FFBB « (n) » ────────────────────────────

    public function testTheFfbbTeamNumberSuffixIsStrippedFromTheStoredOpponent(): void
    {
        $this->importMapped([['D2', 'RS9', 'BC TESTVILLE - 1', 'AS Voisins (2)', '03/10/2026', '15:30', '']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'RS9']);
        self::assertSame('AS Voisins', $fixture?->getOpponentLabel(), 'le suffixe « (2) » est retiré du libellé adverse stocké');
    }

    public function testAnalyzeReturnsTheClubLabelWithoutItsFfbbNumberSuffix(): void
    {
        // Le libellé de division renvoyé au dialog (fbiTeamLabel d'une division
        // multi-équipes) est nettoyé → la correspondance persistée l'est aussi.
        $this->createTeam('U15-2');
        $file = $this->xlsx([
            ['D2', 'A1', 'BC TESTVILLE - 1 (3)', 'AS X', '03/10/2026', '', ''],
            ['D2', 'A2', 'BC TESTVILLE - 2 (5)', 'AS Y', '03/10/2026', '', ''],
        ]);

        $analysis = $this->importer->analyze($file, $this->club);
        $labels = array_column($analysis['divisions'], 'fbiTeamLabel');
        sort($labels);
        self::assertSame(['BC TESTVILLE - 1', 'BC TESTVILLE - 2'], $labels, 'les suffixes « (3) »/« (5) » sont retirés du libellé renvoyé');
    }

    public function testEveryDepositWritesADatedIngestionAndOnlyXlsxIsTheLastDeposit(): void
    {
        $this->importMapped([['D2', 'RI01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        /** @var FbiIngestionRepository $repository */
        $repository = self::getContainer()->get(FbiIngestionRepository::class);
        $xlsx = $repository->latestXlsx();
        self::assertNotNull($xlsx);
        self::assertSame(FbiIngestionSource::FBI_XLSX, $xlsx->getSource());
        self::assertSame(1, $xlsx->getCreated());

        // A (future) API ingestion must NOT count as the last deposit and never
        // kills/reports a trace — the repository only ever returns the xlsx one.
        $api = new FbiIngestion($this->club->getId(), $this->team->getSeasonId(), FbiIngestionSource::FFBB_API, new DateTimeImmutable('+1 hour'), 0, 0, 0, 0);
        $this->em->persist($api);
        $this->em->flush();

        $stillXlsx = $repository->latestXlsx();
        self::assertSame(FbiIngestionSource::FBI_XLSX, $stillXlsx?->getSource());
    }

    // ── Row-level guards (PR-4 successors) ─────────────────────────────────

    public function testExemptIsCountedNotAnError(): void
    {
        $result = $this->importMapped([
            ['D2', 'R4001', 'BC TESTVILLE - 1', 'Exempt', '03/10/2026', '', ''],
            ['D2', 'R4002', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '', ''],
        ]);

        self::assertSame(1, $result['created']);
        self::assertSame(1, $result['exempted']);
        self::assertSame([], $result['errors']);
    }

    public function testUnrecognizedClubIsARowErrorAndValidRowsStillImport(): void
    {
        $result = $this->importMapped([
            ['D2', 'R5001', 'AS Ailleurs', 'US Autrepart', '03/10/2026', '', ''], // club absent
            ['D2', 'R5002', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '', ''],
        ]);

        self::assertSame(1, $result['created']);
        self::assertCount(1, $result['errors']);
        self::assertStringContainsString('aucune équipe ne correspond', $result['errors'][0]);
    }

    public function testIntraClubDerbyIsARowError(): void
    {
        $result = $this->importMapped([
            ['D2', 'R5003', 'BC TESTVILLE - 1', 'BC TESTVILLE - 2', '03/10/2026', '', ''],
        ]);

        self::assertSame(0, $result['created']);
        self::assertStringContainsString('derby intra-club', $result['errors'][0]);
    }

    public function testInvalidAndCalendarInvalidDatesAreRowErrors(): void
    {
        $result = $this->importMapped([
            ['D2', 'R6001', 'BC TESTVILLE - 1', 'AS Voisins', 'pas-une-date', '', ''],
            ['D2', 'R6002', 'BC TESTVILLE - 1', 'AS Voisins', '31/02/2026', '', ''], // no rollover
        ]);

        self::assertSame(0, $result['created']);
        self::assertCount(2, $result['errors']);
    }

    public function testUnpaddedDateAndTimeAreAccepted(): void
    {
        $result = $this->importMapped([
            ['D2', 'R6003', 'BC TESTVILLE - 1', 'AS Voisins', '3/10/2026', '9:30', ''],
        ]);

        self::assertSame(1, $result['created']);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'R6003']);
        self::assertSame('2026-10-03', $fixture?->getMatchDate()->format('Y-m-d'));
        self::assertSame('09:30', $fixture?->getKickoffTime()?->format('H:i'));
    }

    public function testClubNameAsPrefixOfOpponentIsNotADerby(): void
    {
        // Word-boundary match: "BC Testville" must not match "BC TESTVILLENORD".
        $result = $this->importMapped([
            ['D2', 'R6004', 'BC TESTVILLE - 1', 'AS BC TESTVILLENORD', '03/10/2026', '', ''],
        ]);

        self::assertSame(1, $result['created']);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'R6004']);
        self::assertSame(FixtureHomeAway::HOME, $fixture?->getHomeAway());
    }

    public function testOverlongMatchNumberIsARowError(): void
    {
        $result = $this->importMapped([
            ['D2', str_repeat('X', 65), 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '', ''],
        ]);

        self::assertSame(0, $result['created']);
        self::assertStringContainsString('numéro de rencontre trop long', $result['errors'][0]);
    }

    public function testLegacyNumeroHeaderIsStillAccepted(): void
    {
        // PR-4 files titled « Numéro » — both header generations parse.
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['Division', 'Numéro', 'Équipe 1', 'Équipe 2', 'Date de rencontre', 'Heure', 'Salle'],
            ['D2', 'R7001', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '', ''],
        ], null, 'A1');

        // Chantier A PR 2 — « pas de salles appariées, pas d'import » : le domicile sans salle
        // de D2 prend un gymnase via venueChoices (en-tête legacy → fichier custom, hors helper
        // importMapped qui écrit l'en-tête courant).
        $venueId = $this->createVenue('Gymnase Legacy');
        $result = $this->importer->import($this->write($spreadsheet), $this->club, [
            ['division' => 'D2', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId()],
        ], [], null, [], [['division' => 'D2', 'venueId' => $venueId]]);

        self::assertSame(1, $result['created']);
    }

    public function testNonXlsxContentIsRejectedByThePinnedReader(): void
    {
        // Arbitrary text renamed .xlsx must never fall back to the Csv/Html
        // readers (reader pinned to Xlsx — security-review PR-4).
        $path = tempnam(sys_get_temp_dir(), 'fbi') . '.xlsx';
        file_put_contents($path, "Division;N° de match\nD2;R1");
        $this->tempFiles[] = $path;

        $this->expectException(Throwable::class);
        $this->importer->import($path, $this->club, []);
    }

    public function testMissingRequiredColumnsRejectTheFile(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([['Division', 'N° de match ', 'Equipe 1']], null, 'A1');

        // Type dédié depuis P4-5 : SEUL `ImportRejectedException` voit son message
        // relayé à l'utilisateur ; une exception nue serait masquée par le contrôleur.
        $this->expectException(ImportRejectedException::class);
        $this->importer->analyze($this->write($spreadsheet), $this->club);
    }

    public function testAWrongMappingRefusedByTheGuardIsNotPersisted(): void
    {
        // Revue F2 round 1 : le garde-fou PRÉCÈDE l'écriture — un mapping dont
        // la division est refusée ne colle pas (le dialog n'a pas de re-mapping).
        $paired = $this->pairedCompetition('RM2', ['AS VOISINS'], 14, canonicalName: 'Pré régionale masculine');
        $file = $this->xlsx([
            ['PRE REGIONALE MASCULINE', 'X1', 'BC TESTVILLE - 1', 'US INCONNU', '03/10/2026', '', ''],
        ]);

        $result = $this->importer->import($file, $this->club, [
            ['division' => 'PRE REGIONALE MASCULINE', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId(), 'competitionId' => $paired->getId()],
        ]);

        self::assertSame(0, $result['created']);
        self::assertCount(1, array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'hors de la poule')));
        self::assertSame([], $result['unmappedDivisions'], 'une division refusée n\'est pas re-signalée « à mapper »');
        $this->em->clear();
        $reloaded = $this->em->getRepository(Competition::class)->findOneBy(['id' => $paired->getId()]);
        self::assertSame('RM2', $reloaded?->getName(), 'le mapping refusé n\'a pas renommé la compétition appariée');
        self::assertCount(1, self::getContainer()->get(CompetitionRegistry::class)->competitionsOf($this->team->getId()), 'et n\'a rien créé');
    }

    public function testAcceptedSuggestionReusesThePairedCompetition(): void
    {
        // Revue F2 round 1 : la suggestion voyage AVEC son competitionId — la
        // compétition appariée est RÉUTILISÉE (renommée vers le libellé FBI,
        // réfs/attendus/poule conservés), jamais dupliquée.
        $paired = $this->pairedCompetition('RM2', ['AS VOISINS'], 14, canonicalName: 'Pré régionale masculine');

        $result = $this->importMapped([
            ['PRE REGIONALE MASCULINE', 'X1', 'BC TESTVILLE - 1', 'AS VOISINS', '03/10/2026', '', ''],
        ], [
            ['division' => 'PRE REGIONALE MASCULINE', 'fbiTeamLabel' => null, 'teamId' => $this->team->getId(), 'competitionId' => $paired->getId()],
        ]);

        self::assertSame(1, $result['created']);
        $competitions = self::getContainer()->get(CompetitionRegistry::class)->competitionsOf($this->team->getId());
        self::assertCount(1, $competitions, 'pas de doublon non apparié');
        self::assertSame('PRE REGIONALE MASCULINE', $competitions[0]->getName(), 'le libellé FBI devient la clé du résolveur');
        self::assertSame('Pré régionale masculine', $competitions[0]->getFfbbCompetitionName(), 'le nom canonique reste');
        self::assertSame(14, self::getContainer()->get(CompetitionRegistry::class)->engagementsOf($competitions[0])[0]->expectedMatchdays, 'l\'appariement est conservé');
        self::assertSame($competitions[0]->getId(), $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'X1'])?->getCompetitionId());
    }

    public function testTwoMappingsToTheSameTeamAndDivisionInOneBatchCreateOneCompetition(): void
    {
        // Revue F2 round 1 : le dedupe DB ne voit pas les frères non flushés —
        // garde en mémoire dans le lot.
        $this->importMapped([
            ['D2', 'A1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', ''],
            ['D2', 'A2', 'BC TESTVILLE - 2', 'AS Y', '03/10/2026', '', ''],
        ], [
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 1', 'teamId' => $this->team->getId()],
            ['division' => 'D2', 'fbiTeamLabel' => 'BC TESTVILLE - 2', 'teamId' => $this->team->getId()],
        ]);

        self::assertCount(1, array_filter(self::getContainer()->get(CompetitionRegistry::class)->competitionsOf($this->team->getId()), static fn (Competition $competition): bool => 'D2' === $competition->getName()));
    }

    public function testNoSuggestionForAMultiLabelDivision(): void
    {
        // Revue F2 round 1 : le nom canonique ne sait pas dire LAQUELLE des deux
        // équipes du club — aucune suggestion aveugle.
        $this->pairedCompetition('RM2', ['AS VOISINS'], 14, canonicalName: 'D2');
        $file = $this->xlsx([
            ['D2', 'A1', 'BC TESTVILLE - 1', 'AS X', '03/10/2026', '', ''],
            ['D2', 'A2', 'BC TESTVILLE - 2', 'AS Y', '03/10/2026', '', ''],
        ]);

        $analysis = $this->importer->analyze($file, $this->club);

        foreach ($analysis['divisions'] as $division) {
            self::assertNull($division['suggestedTeamId']);
        }
    }

    // ── P4-187a : rattachement du gymnase depuis l'alias ────────────────────

    public function testHomeImportWithAConfirmedAliasIsBornWithItsVenueButStaysUnplaced(): void
    {
        $venueId = $this->createVenueWithAliases('Gymnase Matéo', ['gymnase mateo']);

        $this->importMapped([['D2', 'AL1', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']]);

        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'AL1']);
        self::assertNotNull($fixture);
        self::assertSame($venueId, $fixture->getVenueId(), 'le gymnase est rattaché depuis l\'alias confirmé');
        // …mais on ne place JAMAIS d'office : la rencontre reste à traiter et à placer.
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($fixture));
        self::assertSame(FixtureReviewState::NEW, $fixture->getReviewState());
    }

    public function testHomeImportWithoutAnyVenueCoverageIsRefused(): void
    {
        // Chantier A PR 2 — « pas de salle appariée, pas d'import » : un domicile dont la
        // salle n'est appariée à AUCUN gymnase (ni alias confirmé, ni venueMapping) fait
        // REFUSER tout le dépôt. L'ancienne promesse « naît sans gymnase » est devenue
        // impossible (le domicile venueless ne survit que par terrain neutre).
        $this->createVenueWithAliases('Gymnase Matéo', ['gymnase mateo']);

        $this->expectException(ImportRejectedException::class);
        $this->importMapped(
            [['D2', 'AL2', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE INCONNUE']],
            venueMappings: [],
            venueChoices: [],
        );
    }

    public function testAppairingAtDepositBornWithVenueThenASecondHomeIsAttachedByTheAlias(): void
    {
        // Nouveau monde — on apparie la salle AU DÉPÔT (venueMapping) : le domicile naît
        // AVEC son gymnase (UNPLACED). L'appariement pose l'alias, si bien qu'un dépôt
        // suivant d'un AUTRE match au même libellé est rattaché d'office, sans ré-apparier.
        $venue = $this->createVenue('Gymnase Matéo');

        $this->importMapped(
            [['D2', 'AL3', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']],
            venueMappings: [['label' => 'GYMNASE MATEO', 'venueId' => $venue]],
            venueChoices: [],
        );
        $first = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'AL3']);
        self::assertSame($venue, $first?->getVenueId(), 'le domicile naît avec le gymnase apparié');
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($first), 'apparier ne place jamais');

        // Un AUTRE match au même libellé, sans nouvel appariement (l'alias est confirmé).
        $this->importMapped(
            [['D2', 'AL3b', 'BC TESTVILLE - 1', 'AS Autre', '10/10/2026', '15:30', 'GYMNASE MATEO']],
            null,
            [],
            [],
            [],
        );
        self::assertSame($venue, $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'AL3b'])?->getVenueId(), 'rattaché d\'office par l\'alias confirmé');
    }

    public function testAPlacedFixtureIsNeverMovedByAnAlias(): void
    {
        $aliased = $this->createVenue('Gymnase Matéo');
        $placedVenue = $this->createVenue('Autre Gymnase');

        // Apparié au dépôt sur « Gymnase Matéo », puis PLACÉ à la main sur un AUTRE gymnase.
        $this->importMapped(
            [['D2', 'AL4', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']],
            venueMappings: [['label' => 'GYMNASE MATEO', 'venueId' => $aliased]],
            venueChoices: [],
        );
        $this->placeAt('AL4', $placedVenue);

        // Un re-dépôt au même libellé (alias confirmé) ne déplace JAMAIS un match déjà placé :
        // le backfill d'appariement ne touche que les domiciles encore SANS gymnase.
        $this->importMapped([['D2', 'AL4', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']], null, [], [], []);

        self::assertSame($placedVenue, $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'AL4'])?->getVenueId());
    }

    public function testAttachingAVenueClearsAPersistedVenueLostReason(): void
    {
        $venue = $this->em->getRepository(Venue::class)->find($this->createVenue('Gymnase Matéo'));
        self::assertNotNull($venue);
        $venue->setExternalLabels(['gymnase mateo']);
        $this->em->flush();

        // Un domicile qui a perdu son gymnase (VENUE_LOST persisté) et redevient sans salle…
        $this->importMapped([['D2', 'AL5', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'AL5']);
        self::assertNotNull($fixture);
        $fixture->setVenueId(null);
        $fixture->setUnplacedReason(FixtureUnplacedReason::VENUE_LOST);
        $this->em->flush();

        // …retrouve son gymnase au re-dépôt, et la raison de dépointage s'éteint (setVenueId).
        $this->importMapped([['D2', 'AL5', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE MATEO']], null);
        $this->em->refresh($fixture);
        self::assertSame($venue->getId(), $fixture->getVenueId());
        self::assertNull($fixture->getUnplacedReason());
    }

    // ── Écart salle d'un domicile NON PLACÉ (les « 20 » cas) ────────────────

    public function testUnplacedHomeWhoseVenueDivergesFromTheFileIsAReportedDeviationNotSilentlyRewritten(): void
    {
        $jdr = $this->createVenue('GYMNASE JDR');
        $this->createVenueWithAliases('Debarros', ['salle raphael de barros']);
        $this->unplacedHomeWithVenue('UV01', $jdr, 'OLD LABEL');

        // Re-dépôt : la ligue nomme « SALLE RAPHAEL DE BARROS » (alias de Debarros),
        // le gymnase rattaché est JDR → un écart salle, et RIEN n'est écrit en silence.
        $result = $this->importMapped([['D2', 'UV01', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE RAPHAEL DE BARROS']]);

        self::assertCount(1, $result['unresolvedDeviations']);
        self::assertSame(
            ['app' => 'GYMNASE JDR', 'file' => 'SALLE RAPHAEL DE BARROS'],
            $result['unresolvedDeviations'][0]['fields']['venue'],
        );
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV01']);
        self::assertSame($jdr, $fixture?->getVenueId(), 'le gymnase reste intact');
        self::assertSame('OLD LABEL', $fixture?->getFbiVenueLabel(), 'le libellé n\'est PAS réécrit en silence');
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $fixture?->getReviewState());
    }

    public function testTheTwentyCasesStoredLabelAlreadyEqualsTheFileButTheGymDiffersIsADeviation(): void
    {
        // L'état exact des 20 rencontres mesurées : le libellé STOCKÉ égale déjà celui
        // du fichier, mais le gymnase (JDR) n'est pas la salle confirmée du libellé
        // (Debarros). La détection compare le GYMNASE au fichier, jamais le libellé
        // stocké (déjà égal) — le prochain dépôt pose donc la question une fois.
        $jdr = $this->createVenue('GYMNASE JDR');
        $this->createVenueWithAliases('Debarros', ['salle raphael de barros']);
        $this->unplacedHomeWithVenue('UV20', $jdr, 'SALLE RAPHAEL DE BARROS');

        $result = $this->importMapped([['D2', 'UV20', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE RAPHAEL DE BARROS']]);

        self::assertCount(1, $result['unresolvedDeviations']);
        self::assertSame(
            ['app' => 'GYMNASE JDR', 'file' => 'SALLE RAPHAEL DE BARROS'],
            $result['unresolvedDeviations'][0]['fields']['venue'],
        );
    }

    public function testANeutralHomeStaysOutsideTheVenueDeviationDetector(): void
    {
        // Nouveau monde — un domicile sans gymnase n'existe plus que par TERRAIN NEUTRE.
        // Un neutre (venueId null) reste HORS du détecteur d'écart salle : un re-dépôt qui
        // nomme une autre salle ne lève aucun écart (le libellé se met à jour en silence),
        // et la rencontre reste un terrain neutre.
        $this->importMapped(
            [['D2', 'UV00', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Gymnase X']],
            venueMappings: [['label' => 'Gymnase X', 'venueId' => 'NEUTRAL']],
            venueChoices: [],
        );

        $result = $this->importMapped([['D2', 'UV00', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'Gymnase Y']], null, [], [], []);

        self::assertSame([], $result['unresolvedDeviations']);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV00']);
        self::assertNull($fixture?->getVenueId(), 'un terrain neutre n\'a pas de gymnase');
        self::assertSame(FixtureUnplacedReason::NEUTRAL_GROUND, $fixture?->getUnplacedReason(), 'il reste un terrain neutre');
    }

    public function testKeepAppOnAnUnplacedVenueStampsTheKeptLabelAndIsIdempotent(): void
    {
        $jdr = $this->createVenue('GYMNASE JDR');
        $this->createVenueWithAliases('Debarros', ['salle raphael de barros']);
        $fixture = $this->unplacedHomeWithVenue('UV02', $jdr, 'OLD LABEL');
        $id = $fixture->getId();

        // keep_app : on garde JDR, on adopte le libellé BRUT, on mémorise le normalisé.
        $result = $this->importMapped(
            [['D2', 'UV02', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE RAPHAEL DE BARROS']],
            null,
            [['fixtureId' => $id, 'field' => 'venue', 'choice' => 'keep_app']],
        );
        self::assertSame([], $result['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV02']);
        self::assertSame($jdr, $fixture?->getVenueId(), 'le gymnase est gardé');
        self::assertSame('SALLE RAPHAEL DE BARROS', $fixture?->getFbiVenueLabel(), 'le libellé BRUT est adopté');
        self::assertSame('salle raphael de barros', $this->keptVenueLabelOfFixture($fixture), 'le libellé NORMALISÉ est mémorisé');
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());

        // Un re-dépôt du MÊME libellé est désormais muet (idempotence).
        $again = $this->importMapped([['D2', 'UV02', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE RAPHAEL DE BARROS']]);
        self::assertSame([], $again['unresolvedDeviations']);

        // Un AUTRE libellé rouvre un écart.
        $other = $this->importMapped([['D2', 'UV02', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE AUTRE']]);
        self::assertCount(1, $other['unresolvedDeviations']);
        self::assertSame('SALLE AUTRE', $other['unresolvedDeviations'][0]['fields']['venue']['file']);
    }

    /**
     * Le libellé gardé par « Garder l'appli » s'éteint dès qu'une salle est posée sur le match, quel que soit
     * l'écrivain (ici une écriture directe de l'entité, flushée) ; un dépointage (salle retirée) le laisse. Depuis la
     * PR 6b du lot 7 le libellé vit dans le suivi fédéral : la règle tient au flush (`KeptVenueLabelListener`). Jumeau
     * sans base : `FixtureTest::testSettingANonNullVenueClearsTheKeptVenueLabel` (la règle sur la ligne de suivi seule).
     */
    public function testPuttingAVenueOnTheMatchClearsTheKeptLabelAndRemovingItKeepsIt(): void
    {
        $jdr = $this->createVenue('GYMNASE JDR');
        $debarros = $this->createVenueWithAliases('Debarros', ['salle raphael de barros']);
        $fixture = $this->unplacedHomeWithVenue('UV05', $jdr, 'OLD LABEL');
        $this->importMapped(
            [['D2', 'UV05', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE RAPHAEL DE BARROS']],
            null,
            [['fixtureId' => $fixture->getId(), 'field' => 'venue', 'choice' => 'keep_app']],
        );
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV05']);
        self::assertInstanceOf(Fixture::class, $fixture);
        self::assertSame('salle raphael de barros', $this->keptVenueLabelOfFixture($fixture), 'témoin : le libellé est gardé');

        $fixture->setVenueId(null);
        $this->em->flush();
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV05']);
        self::assertInstanceOf(Fixture::class, $fixture);
        self::assertSame('salle raphael de barros', $this->keptVenueLabelOfFixture($fixture), 'retirer la salle laisse le libellé gardé');

        $fixture->setVenueId($debarros);
        $this->em->flush();
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV05']);
        self::assertInstanceOf(Fixture::class, $fixture);
        self::assertNull($this->keptVenueLabelOfFixture($fixture), 'poser une salle éteint le libellé gardé');
    }

    public function testTakeFileOnAnUnplacedVenueFollowsAConfirmedAlias(): void
    {
        $jdr = $this->createVenue('GYMNASE JDR');
        $debarros = $this->createVenueWithAliases('Debarros', ['salle raphael de barros']);
        $fixture = $this->unplacedHomeWithVenue('UV03', $jdr, 'OLD LABEL');
        $id = $fixture->getId();

        $result = $this->importMapped(
            [['D2', 'UV03', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE RAPHAEL DE BARROS']],
            null,
            [['fixtureId' => $id, 'field' => 'venue', 'choice' => 'take_file']],
        );
        self::assertSame(1, $result['updated']);
        self::assertSame([], $result['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV03']);
        self::assertSame($debarros, $fixture?->getVenueId(), 'l\'alias confirmé repose le bon gymnase (Debarros)');
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($fixture), 'le statut reste UNPLACED');
        self::assertSame('SALLE RAPHAEL DE BARROS', $fixture?->getFbiVenueLabel());
        self::assertNull($this->keptVenueLabelOfFixture($fixture));
    }

    public function testTakeFileOnAnUnplacedVenueResolvesToTheMappedVenueNeverNull(): void
    {
        // Chantier A PR 2 (D-b) — dans le monde « domicile toujours avec gymnase »,
        // « prendre le fichier » sur l'écart salle résout vers le gymnase APPARIÉ du nouveau
        // libellé (venueMapping), JAMAIS vers venueId null : l'ancienne « salle remonte à
        // rattacher » disparaît.
        $jdr = $this->createVenue('GYMNASE JDR');
        $repris = $this->createVenue('Gymnase Repris');
        $fixture = $this->unplacedHomeWithVenue('UV04', $jdr, 'OLD LABEL');
        $id = $fixture->getId();

        $result = $this->importMapped(
            [['D2', 'UV04', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE REPRISE']],
            null,
            [['fixtureId' => $id, 'field' => 'venue', 'choice' => 'take_file']],
            [['label' => 'SALLE REPRISE', 'venueId' => $repris]],
            [],
        );
        self::assertSame([], $result['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV04']);
        self::assertSame($repris, $fixture?->getVenueId(), 'take_file résout vers le gymnase apparié, jamais null');
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($fixture));
        self::assertSame('SALLE REPRISE', $fixture?->getFbiVenueLabel());
    }

    public function testADateChangeAlongsideTheVenueTakesTheCurrentPathNoVenueDeviation(): void
    {
        // Décision C — la date change EN MÊME TEMPS : le chemin actuel s'exécute
        // intégralement (unplace vide le gymnase, le libellé est adopté, l'alias
        // re-rattache), AUCUN arbitrage salle.
        $jdr = $this->createVenue('GYMNASE JDR');
        $debarros = $this->createVenueWithAliases('Debarros', ['salle raphael de barros']);
        $this->unplacedHomeWithVenue('UV05', $jdr, 'OLD LABEL');

        $result = $this->importMapped([['D2', 'UV05', 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', 'SALLE RAPHAEL DE BARROS']]);

        self::assertSame([], $result['unresolvedDeviations'], 'un re-datage ne lève pas d\'écart salle');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV05']);
        self::assertSame('2026-10-10', $fixture?->getMatchDate()->format('Y-m-d'));
        self::assertSame($debarros, $fixture?->getVenueId(), 'le libellé adopté re-rattache le gymnase par alias');
        self::assertSame('SALLE RAPHAEL DE BARROS', $fixture?->getFbiVenueLabel());
    }

    public function testTheVenueScopedPurgeKeepsAKickoffAutoAppliedEntryFromTheSameDeposit(): void
    {
        // Piège vérifié — l'écart salle et un auto-apply d'HEURE du MÊME dépôt doivent
        // COEXISTER : la purge est bornée à ['venue'], elle n'efface jamais l'entrée
        // heure. (Une date ne peut pas coexister — unplace y vide le gymnase — d'où
        // l'heure.)
        $jdr = $this->createVenue('GYMNASE JDR');
        $this->createVenueWithAliases('Debarros', ['salle raphael de barros']);
        $fixture = $this->unplacedHomeWithVenue('UV06', $jdr, 'SALLE RAPHAEL DE BARROS');
        // Non-NEW pour que recordAutoApplied dépose l'entrée heure auto-appliquée.
        $fixture->setReviewState(FixtureReviewState::OUT_OF_SYNC);
        $this->em->flush();

        // Même dépôt : l'heure bouge (15:30 → 17:00) ET la salle diverge toujours.
        $result = $this->importMapped([['D2', 'UV06', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '17:00', 'SALLE RAPHAEL DE BARROS']]);

        self::assertCount(1, $result['unresolvedDeviations'], 'l\'écart salle est rapporté');
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV06']);
        $kickoff = $this->pendingDeviationOf($fixture, 'kickoff');
        self::assertNotNull($kickoff, 'l\'entrée heure du même dépôt survit à la purge scoped venue');
        self::assertTrue($kickoff['autoApplied']);
        self::assertNotNull($this->pendingDeviationOf($fixture, 'venue'));
    }

    public function testAPendingVenueDeviationDropsWhenTheLabelBecomesConformAgain(): void
    {
        $jdr = $this->createVenue('GYMNASE JDR');
        $this->unplacedHomeWithVenue('UV07', $jdr, 'OLD LABEL');

        // Premier dépôt divergent → un écart salle naît (OUT_OF_SYNC).
        $first = $this->importMapped([['D2', 'UV07', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'SALLE AUTRE']]);
        self::assertCount(1, $first['unresolvedDeviations']);
        $this->em->clear();
        $born = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV07']);
        self::assertNotNull($this->pendingDeviationOf($born, 'venue'));
        self::assertSame(FixtureReviewState::OUT_OF_SYNC, $born?->getReviewState());

        // Deuxième dépôt nommant le gymnase lui-même (conforme au fuzzy) → l'écart tombe.
        $second = $this->importMapped([['D2', 'UV07', 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', 'GYMNASE JDR']]);
        self::assertSame([], $second['unresolvedDeviations']);
        $this->em->clear();
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => 'UV07']);
        self::assertNull($this->pendingDeviationOf($fixture, 'venue'), 'l\'entrée salle pendante tombe');
        self::assertSame(FixtureReviewState::REVIEWED, $fixture?->getReviewState());
    }

    // ── Setup & helpers ────────────────────────────────────────────────────

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->importer = self::getContainer()->get(FbiFixtureImporter::class);

        $this->club = $this->createClub(self::CLUB_NAME, 'bc-testville');
        $this->scopeGucToClub($this->club->getId());
        $this->team = $this->createTeam('U13-1');

        // Horloge figée par défaut. Sans ancre, un domicile daté d'octobre bascule
        // « dans la semaine ISO en cours » au fil réel du calendrier : treatOnArrival
        // le fait alors naître REVIEWED et « FBI fait foi » applique d'office ses écarts
        // imminents (P4-199, {@see FbiFixtureImporter}) — d'où des tests verts un
        // dimanche puis rouges le lundi suivant. On fixe « aujourd'hui » avant l'octobre
        // de ces scénarios ; tout test qui a besoin d'un autre jour repose son pinClock.
        $this->pinClock(new DateTimeImmutable('2026-09-16 10:00:00'));
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        // Release any pinned clock so it never bleeds into another test (Redis is
        // shared, not rolled back).
        self::getContainer()->get(DevClockStore::class)->set(null);
        parent::tearDown();
    }

    /**
     * Les engagements des compétitions de ce nom exact, par compétition : [équipe, libellé FBI].
     *
     * @return array<string, array{0: string, 1: ?string}>
     */
    private function engagementsNamed(string $name): array
    {
        $rows = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT e.competition_id, e.team_id, e.fbi_team_label FROM engagement e JOIN competition c ON c.id = e.competition_id WHERE c.name = ? ORDER BY e.competition_id, e.team_id', [$name]) as $row) {
            self::assertArrayNotHasKey((string) $row['competition_id'], $rows, 'une compétition de division n\'a qu\'un engagement (Q8)');
            $rows[(string) $row['competition_id']] = [(string) $row['team_id'], null === $row['fbi_team_label'] ? null : (string) $row['fbi_team_label']];
        }

        return $rows;
    }

    /** @return array{0: string, 1: string} la seule compétition de ce nom où l'équipe est engagée, et l'équipe */
    private function competitionOfTeamNamed(string $teamId, string $name): array
    {
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT c.id FROM competition c JOIN engagement e ON e.competition_id = c.id WHERE e.team_id = ? AND c.name = ?', [$teamId, $name]);
        self::assertCount(1, $ids, \sprintf('l\'équipe est engagée dans une seule compétition « %s »', $name));

        return [(string) $ids[0], $teamId];
    }

    /** @return array{0: string, 1: string} la compétition et l'équipe du match de ce numéro */
    private function fixtureCompetitionAndTeam(string $externalRef): array
    {
        $row = $this->em->getConnection()->fetchAssociative('SELECT competition_id, team_id FROM fixture WHERE external_ref = ?', [$externalRef]);
        self::assertIsArray($row, \sprintf('le match %s existe', $externalRef));

        return [(string) $row['competition_id'], (string) $row['team_id']];
    }

    /** Le match de ce numéro n'est pas dans « Amicaux » : sa compétition a la nature attendue, la source FBI, et le match est suivi. */
    private function assertTrackedFederalMatchOutsideAmicaux(string $externalRef, string $amicauxId, CompetitionType $type): void
    {
        [$competitionId] = $this->fixtureCompetitionAndTeam($externalRef);
        self::assertNotSame($amicauxId, $competitionId, \sprintf('le match fédéral %s n\'est pas rangé dans « Amicaux »', $externalRef));
        $row = $this->em->getConnection()->fetchAssociative('SELECT competition_type, source FROM competition WHERE id = ?', [$competitionId]);
        self::assertSame(['competition_type' => $type->value, 'source' => 'FBI'], $row, 'sa compétition a la nature de son libellé et la source FBI');
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => $externalRef]);
        self::assertInstanceOf(Fixture::class, $fixture);
        self::assertTrue(self::getContainer()->get(FederalFollowUp::class)->isTracked($fixture), 'le match est suivi par la fédération (fbiTracked)');
    }

    /** @return array{competitions: int, engagements: int, fixtures: int} */
    private function matchesCounts(): array
    {
        $connection = $this->em->getConnection();

        return [
            'competitions' => (int) $connection->fetchOne('SELECT COUNT(*) FROM competition'),
            'engagements' => (int) $connection->fetchOne('SELECT COUNT(*) FROM engagement'),
            'fixtures' => (int) $connection->fetchOne('SELECT COUNT(*) FROM fixture'),
        ];
    }

    private function pinClock(DateTimeImmutable $at): void
    {
        self::getContainer()->get(DevClockStore::class)->set($at);
    }

    /** A competition of $this->team paired to a FFBB poule (refs + frozen data). */
    private function pairedCompetition(string $name, array $pouleClubs, int $expectedMatchdays, ?string $canonicalName = null): Competition
    {
        $teamId = $this->team->getId();

        return $this->competitionFor($teamId, $name, CompetitionType::CHAMPIONSHIP, static function (Competition $c, CompetitionRegistry $registry) use ($name, $canonicalName, $teamId, $pouleClubs, $expectedMatchdays): void {
            $c->setFfbbCompetitionId('ffbb-' . md5($name));
            $c->setFfbbCompetitionName($canonicalName ?? $name);
            $registry->writePoule($c, $teamId, 'poule-' . md5($name), 'Poule T', $pouleClubs, $expectedMatchdays);
        });
    }

    /**
     * A club named as the REAL export writes it, plus two teams to map onto —
     * the GUC is re-scoped so RLS confines every read/write to this club.
     *
     * @return array{Club, Team, Team}
     */
    private function realClub(): array
    {
        $club = $this->createClub(self::REAL_CLUB_NAME, 'bccl');
        $this->scopeGucToClub($club->getId());
        $this->club = $club;
        $teamA = $this->createTeam('SF3');
        $teamB = $this->createTeam('SM1');

        return [$club, $teamA, $teamB];
    }

    private function createClub(string $name, string $slugPrefix): Club
    {
        $uid = uniqid('', true);
        $club = new Club;
        $club->setName($name);
        $club->setSlug($slugPrefix . '-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setFfbbClubCode('ARA' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);
        $this->em->flush();

        return $club;
    }

    private function createTeam(string $name): Team
    {
        $season = $this->em->getRepository(Season::class)->findOneBy(['clubId' => $this->club->getId()]);
        if (!$season instanceof Season) {
            $season = new Season;
            $season->setClubId($this->club->getId());
            $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
            $season->setName((string) $year);
            $season->setStartDate(new DateTimeImmutable($year . '-08-01'));
            $season->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'));
            $season->setStatus(SeasonStatus::ACTIVE);
            $season->setTransitionData([]);
            $this->em->persist($season);
        }

        $team = new Team;
        $team->setClubId($this->club->getId());
        $team->setSeasonId($season->getId());
        $team->setSportCategoryId($this->createCategoryId());
        $team->setPriorityTierId(3);
        $team->setName($name);
        $team->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        return $team;
    }

    private function createCategoryId(): string
    {
        $sport = $this->em->getRepository(Sport::class)->findOneBy(['isActive' => true]);
        if (null === $sport) {
            $uid = uniqid('', true);
            $sport = new Sport;
            $sport->setName('Basket ' . $uid);
            $sport->setSlug('basket-' . $uid);
            $sport->setIsActive(true);
            $this->em->persist($sport);
        }
        $category = new SportCategory;
        $category->setClubId($this->club->getId());
        $category->setSportId($sport->getId());
        $category->setName('U13-' . uniqid('', true));
        $this->em->persist($category);
        $this->em->flush();

        return $category->getId();
    }

    /**
     * Imports rows with the default mapping (every division of the rows →
     * $this->team) unless explicit mappings are given.
     *
     * Chantier A PR 2 — « pas de salle appariée, pas d'import » : chaque domicile CRÉÉ
     * doit porter un gymnase. Par DÉFAUT ($venueMappings/$venueChoices null), ce helper
     * APPARIE automatiquement chaque salle à domicile du fichier à un gymnase par défaut
     * (sans alias → INERTE tant que le serveur n'enforce pas la règle : le venueMapping
     * est ignoré et le domicile reste venueId=null, comportement d'avant). Un test qui
     * veut piloter la couverture (refus, alias confirmé, écart salle, terrain neutre)
     * passe `venueMappings: []` / `venueChoices: []` (opt-out explicite).
     *
     * @param list<list<string>>                                                            $rows
     * @param list<array{division: string, fbiTeamLabel: string|null, teamId: string}>|null $mappings
     * @param list<array{fixtureId: string, field: string, choice: string}>                 $decisions
     * @param list<array{label: string, venueId: string}>|null                              $venueMappings null = auto-apparier les salles à domicile ; [] = opt-out
     * @param list<array{division: string, venueId: string}>|null                           $venueChoices  null = auto-apparier les domiciles sans salle ; [] = opt-out
     *
     * @return array{created: int, updated: int, unchanged: int, restored: int, exempted: int, errors: list<string>, warnings: list<array{type: string, division: string, externalRef: string, message: string}>, unmappedDivisions: list<array{name: string, fbiTeamLabel: string|null, rowCount: int}>, unresolvedDeviations: list<array{fixtureId: string, externalRef: string, division: string, teamId: string, status: string, persisting: bool, fields: array<string, array{app: string|null, file: string|null}>}>, depositedAt: string}
     */
    private function importMapped(array $rows, ?array $mappings = null, array $decisions = [], ?array $venueMappings = null, ?array $venueChoices = null, ?DateTimeImmutable $exportedAt = null): array
    {
        if (null === $mappings) {
            $divisions = array_values(array_unique(array_column($rows, 0)));
            $mappings = array_map(
                fn (string $division): array => ['division' => $division, 'fbiTeamLabel' => null, 'teamId' => $this->team->getId()],
                $divisions,
            );
        }
        if (null === $venueMappings || null === $venueChoices) {
            [$autoMappings, $autoChoices] = $this->autoVenueCoverage($rows);
            $venueMappings ??= $autoMappings;
            $venueChoices ??= $autoChoices;
        }

        return $this->importer->import($this->xlsx($rows), $this->club, $mappings, $decisions, null, $venueMappings, $venueChoices, $exportedAt);
    }

    /**
     * Ajoute aux lignes un domicile de la MÊME division (« D2 ») joué le sam. 05/09/2026 :
     * avec l'horloge par défaut (mer. 16/09), son premier match est strictement passé, le
     * championnat est COMMENCÉ — et le 05/09 est avant le lundi 14/09, donc hors semaine.
     *
     * @param list<list<string>> $rows
     *
     * @return list<list<string>>
     */
    private function withPlayedMatch(array $rows): array
    {
        return [...$rows, ['D2', 'J0', 'BC TESTVILLE - 1', 'AS Déjà Jouée', '05/09/2026', '15:30', '']];
    }

    /**
     * Un domicile « Déjà dans FBI » d'un championnat commencé dont la date (03/10 → 10/10) a été
     * appliquée d'office par la synchro FFBB : app = 10/10, entrée `autoApplied` canal API, son
     * heure d'application `appliedAt` (null = entrée ancienne, sans la clé).
     */
    private function seedApiAppliedDate(string $externalRef, ?string $appliedAt): void
    {
        $this->importMapped($this->withPlayedMatch([['D2', $externalRef, 'BC TESTVILLE - 1', 'AS Voisins', '10/10/2026', '15:30', '']]));
        $this->place($externalRef);
        $this->setFixtureStatus($externalRef, FixtureStatus::VALIDATED);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => $externalRef]);
        self::assertNotNull($fixture);
        $entry = ['field' => 'date', 'appValue' => '2026-10-03', 'sourceValue' => '2026-10-10', 'channel' => 'FFBB_API', 'seenAt' => '2026-11-11T05:00:00+00:00', 'autoApplied' => true];
        if (null !== $appliedAt) {
            $entry['appliedAt'] = $appliedAt;
        }
        $this->putPendingDeviationOn($fixture, $entry);
        $fixture->markReviewed(new DateTimeImmutable('2026-09-16 10:00:00'));
        $this->em->flush();
    }

    /**
     * Dérive la couverture « salles » des lignes : chaque salle à DOMICILE distincte (le
     * club en Equipe 1) → le gymnase par défaut ; chaque division ayant un domicile SANS
     * salle → le gymnase par défaut. Inerte tant que le serveur n'enforce pas (venueMappings
     * ignoré), couvre les domiciles une fois la règle en vigueur.
     *
     * @param list<list<string>> $rows
     *
     * @return array{0: list<array{label: string, venueId: string}>, 1: list<array{division: string, venueId: string}>}
     */
    private function autoVenueCoverage(array $rows): array
    {
        $normalizer = self::getContainer()->get(VenueLabelNormalizer::class);
        \assert($normalizer instanceof VenueLabelNormalizer);
        // Les libellés DÉJÀ confirmés comme alias d'un gymnase : on ne les ré-apparie pas
        // (ce serait une collision 422 avec leur porteur, p. ex. « SALLE RAPHAEL DE BARROS »
        // des cas d'écart salle). Ils sont déjà couverts par leur alias.
        $confirmed = [];
        foreach ($this->em->getRepository(Venue::class)->findAll() as $venue) {
            foreach ($venue->getExternalLabels() as $alias) {
                $confirmed[$alias] = true;
            }
        }

        $needle = mb_strtolower(self::CLUB_NAME);
        $labels = [];
        $divisionsNoSalle = [];
        foreach ($rows as $row) {
            $equipe1 = mb_strtolower(trim((string) ($row[2] ?? '')));
            if (false === mb_stripos($equipe1, $needle)) {
                continue; // extérieur : aucune salle à domicile à couvrir
            }
            $salle = trim((string) ($row[6] ?? ''));
            if ('' === $salle) {
                $divisionsNoSalle[trim((string) ($row[0] ?? ''))] = true;

                continue;
            }
            if (isset($confirmed[$normalizer->normalize($salle)])) {
                continue; // déjà couvert par un alias confirmé
            }
            $labels[$salle] = true;
        }
        if ([] === $labels && [] === $divisionsNoSalle) {
            return [[], []];
        }
        $venueId = $this->ensureDefaultVenue();
        $venueMappings = array_map(static fn (string $label): array => ['label' => $label, 'venueId' => $venueId], array_keys($labels));
        $venueChoices = array_map(static fn (string $division): array => ['division' => $division, 'venueId' => $venueId], array_keys($divisionsNoSalle));

        return [$venueMappings, $venueChoices];
    }

    /** Un gymnase par défaut SANS alias (inerte NOW), cible de l'appariement automatique. */
    private function ensureDefaultVenue(): string
    {
        if (null === $this->defaultVenueId) {
            $this->defaultVenueId = $this->createVenue('Gymnase par défaut (appariement)');
        }

        return $this->defaultVenueId;
    }

    /**
     * Imports a home fixture (no salle → nothing auto-attaches), then pins the exact
     * « 20 »-case state: UNPLACED, a REAL club gym as venueId, a divergent stored FBI
     * label. Returns the managed fixture.
     */
    private function unplacedHomeWithVenue(string $externalRef, string $venueId, string $fbiLabel): Fixture
    {
        $this->importMapped([['D2', $externalRef, 'BC TESTVILLE - 1', 'AS Voisins', '03/10/2026', '15:30', '']]);
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => $externalRef]);
        self::assertNotNull($fixture);
        $fixture->setVenueId($venueId);
        $fixture->setFbiVenueLabel($fbiLabel);
        $this->em->flush();

        return $fixture;
    }

    /**
     * Les avertissements du rapport portant sur ce numéro de match.
     *
     * @param list<array{type: string, division: string, externalRef: string, message: string}> $warnings
     *
     * @return list<array{type: string, division: string, externalRef: string, message: string}>
     */
    private function warningsFor(array $warnings, string $externalRef): array
    {
        return array_values(array_filter($warnings, static fn (array $w): bool => $w['externalRef'] === $externalRef));
    }

    /**
     * Les avertissements qui parlent de l'adversaire (rétablissement ou ancienne anomalie).
     *
     * @param list<array{type: string, division: string, externalRef: string, message: string}> $warnings
     *
     * @return list<array{type: string, division: string, externalRef: string, message: string}>
     */
    private function opponentWarnings(array $warnings): array
    {
        return array_values(array_filter($warnings, static fn (array $w): bool => str_starts_with($w['type'], 'OPPONENT_')));
    }

    /** The id of the imported fixture — the key of a reconciliation decision. */
    private function fixtureId(string $externalRef): string
    {
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => $externalRef]);
        self::assertNotNull($fixture);

        return $fixture->getId();
    }

    /** Marks the fixture as placed by the club: PLACED + a venue id. */
    private function place(string $externalRef): string
    {
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => $externalRef]);
        self::assertNotNull($fixture);
        $venueId = '11111111-1111-4111-8111-111111111111';
        $this->stageFixture($fixture, FixtureStatus::PLACED, new DateTimeImmutable);
        $fixture->setVenueId($venueId);
        $this->em->flush();

        return $venueId;
    }

    /** Places the fixture at a REAL venue (for the fuzzy salle compare). */
    private function placeAt(string $externalRef, string $venueId): void
    {
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => $externalRef]);
        self::assertNotNull($fixture);
        $this->stageFixture($fixture, FixtureStatus::PLACED, new DateTimeImmutable);
        $fixture->setVenueId($venueId);
        $this->em->flush();
    }

    private function setFixtureStatus(string $externalRef, FixtureStatus $status): void
    {
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => $externalRef]);
        self::assertNotNull($fixture);
        $this->stageFixture($fixture, $status, new DateTimeImmutable);
        $this->em->flush();
    }

    /** Force l'état de traitement : simule un résidu d'avant le rattrapage. */
    private function forceReviewState(string $externalRef, FixtureReviewState $state): void
    {
        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['externalRef' => $externalRef]);
        self::assertNotNull($fixture);
        $fixture->setReviewState($state);
        $this->em->flush();
    }

    /**
     * La rencontre importée de $this->team portant ce numéro SOUS cette division (son
     * championnat résolu par le nom) — pour distinguer deux phases qui partagent le numéro.
     */
    private function fixtureUnderDivision(string $externalRef, string $divisionName): ?Fixture
    {
        $competition = self::getContainer()->get(CompetitionRegistry::class)->findForTeam($this->team->getId(), $divisionName);
        if (!$competition instanceof Competition) {
            return null;
        }

        return $this->em->getRepository(Fixture::class)->findOneBy(['competitionId' => $competition->getId(), 'externalRef' => $externalRef]);
    }

    /** Une compétition brute de $this->team, sans appariement de poule. */
    private function rawCompetition(string $name): Competition
    {
        return $this->competitionFor($this->team->getId(), $name, CompetitionType::CHAMPIONSHIP);
    }

    /**
     * Une rencontre FBI-référencée brute de $this->team, portant une division (colonne
     * {@see Fixture::setExternalDivision}, D1) — pour éprouver l'index unique
     * (club, saison, équipe, division, ref) au niveau base.
     */
    private function rawReferencedFixture(string $externalRef, string $division, string $opponent, string $dateYmd): Fixture
    {
        $fixture = new Fixture;
        $fixture->setClubId($this->club->getId());
        $fixture->setSeasonId($this->team->getSeasonId());
        $fixture->setTeamId($this->team->getId());
        $fixture->setCompetitionId($this->friendlyCompetitionIdFor($this->team->getId(), $this->club->getId(), $this->team->getSeasonId()));
        $fixture->setMatchDate(new DateTimeImmutable($dateYmd));
        $fixture->setHomeAway(FixtureHomeAway::HOME);
        $fixture->setOpponentLabel($opponent);
        $fixture->setExternalRef($externalRef);
        $fixture->setExternalDivision($division);

        return $fixture;
    }

    /** A real Venue of the club+season; returns its id. */
    private function createVenue(string $name): string
    {
        $season = $this->em->getRepository(Season::class)->findOneBy(['clubId' => $this->club->getId()]);
        self::assertNotNull($season);
        $venue = $this->newVenue($this->club->getId(), $season->getId(), $name);
        $this->em->persist($venue);
        $this->em->flush();

        return $venue->getId();
    }

    /**
     * A Venue carrying confirmed FBI/FFBB aliases (P4-187a); returns its id.
     *
     * @param list<string> $aliases already-normalized labels
     */
    private function createVenueWithAliases(string $name, array $aliases): string
    {
        $id = $this->createVenue($name);
        $this->em->getRepository(Venue::class)->find($id)?->setExternalLabels($aliases);
        $this->em->flush();

        return $id;
    }

    /** @param list<list<string>> $rows real-format header (« N° de match » with its trailing space) */
    private function xlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray(
            [['Division', 'N° de match ', 'Equipe 1', 'Equipe 2', 'Date de rencontre', 'Heure', 'Salle'], ...$rows],
            null,
            'A1',
        );

        return $this->write($spreadsheet);
    }

    private function write(Spreadsheet $spreadsheet): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fbi') . '.xlsx';
        new Xlsx($spreadsheet)->save($path);
        $this->tempFiles[] = $path;

        return $path;
    }
}
