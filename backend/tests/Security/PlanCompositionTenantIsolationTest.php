<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Plans\StructureMark;
use App\Service\SchedulePlanProvisioner;
use App\Tests\ComposesPlanConstraintsTrait;
use App\Tests\ComposesPlanTeamsTrait;
use App\Tests\ComposesPlanVenuesTrait;
use App\Tests\ConfirmsStrongDeletionTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\Integration\Migration\Lot4MigrationChainTest;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * NR d'axe *tenant isolation* et test d'abus (lot 4, PR 3a, ligne 22 du plan) : les équipes d'un plan ne traversent
 * jamais la frontière d'un club. Un plan d'un club ne reçoit jamais le réglage d'une équipe d'un autre club, une
 * équipe d'un club n'atteint jamais le plan d'un autre, et les réglages d'un autre club ne se lisent pas.
 *
 * Deux étages, parce qu'aucun ne suffit seul : la route d'exception (`/api/team_period_overrides`, le geste d'un
 * gestionnaire qui forgerait un identifiant) refuse et n'écrit rien ; en base, sous la RLS de `plan_team`, une ligne
 * d'un autre club est invisible et intouchable, et la clé composée (plan, club) refuse une ligne dont le plan est
 * celui d'un autre club — une clé simple vers le plan ne verrait pas la RLS. dama annule chaque test.
 *
 * Lot 4, PR 3b (ligne 27 du plan) : même frontière pour les gymnases d'un plan de période — un plan d'un club ne
 * reçoit jamais le réglage d'un gymnase d'un autre club, un gymnase d'un club n'atteint jamais le plan d'un autre.
 *
 * Lot 4, PR 4 (ligne 33 du plan) : même frontière pour les règles appliquées par un plan de période
 * (`/api/constraints?schedulePlanId=`) — un plan d'un club ne coche jamais la règle d'un autre club, une règle d'un club
 * n'atteint jamais le plan d'un autre, et les coches d'un autre club ne se lisent pas.
 *
 * Jumeaux cités : la structure des tables (unicité, clé composée en cascade, RLS forcée) à la conversion,
 * {@see Lot4MigrationChainTest::testTheConversionGivesEveryTeamALineInEveryPlan},
 * {@see Lot4MigrationChainTest::testTheConversionGivesEveryVenueALineInEveryPeriodPlan},
 * {@see Lot4MigrationChainTest::testTheConversionGivesEveryPermanentRuleALineInEveryPeriodPlan} ; la RLS de toute table à `club_id`,
 * {@see RlsIsolationTest::testEveryClubIdTableIsUnderForcedRls}.
 *
 * Chantier « bulle », PR 2 (ligne 13 du plan) : la marque « La structure du club a changé : ce planning est à revoir »
 * (`schedule_plan.structure_changed_at`) ne franchit pas non plus la frontière — une suppression dans un club ne marque
 * aucun plan d'un autre, et l'écrivain de la marque, qui reçoit des identifiants de plans, n'écrit que ceux du club
 * courant. Jumeaux cités : « J'ai vu » d'un autre club refusé,
 * `Integration/Api/SchedulePlanAlertSeenTest::testAnotherClubManagerCannotMarkTheStructureSeen` ; qui est marqué dans le
 * club, `Integration/Service/DeletionImpactParityTest::testTheAnnouncedPlansAreTheTouchedOnesAndOnlyTheUnfinishedAreMarked`.
 *
 * Chantier « bulle », PR 3a (ligne 19 du plan) : les règles, rangées dans leur plan, ne désignent jamais le plan d'un
 * autre club (clé composée en base), et aucune API ne laisse choisir leur plan. Lot 11 : la passerelle vit dans la
 * structure de sa saison, jamais lue chez un autre club ; sa case par planning porte la même clé composée.
 *
 * Lot 12, PR 2 (ligne 14 du plan) : la marque naît désormais de l'écriture de structure elle-même (le listener, et
 * l'écrivain des passerelles `markWhereLinkChecked`) ; ni l'une ni l'autre n'atteint un plan d'un autre club, même nommé
 * par ses identifiants. Un plan n'est marqué que s'il a une version réussie : le décor de ces cas en pose une dans le
 * planning de saison de chaque club, sans quoi « rien de B n'est marqué » serait vrai d'un plan jamais marquable. Jumeau
 * dans le club (qui est marqué, qui ne l'est pas) : `Integration/Plans/StructureChangeMarkTest`.
 *
 * Bloquant : step `Blocking suite` de `ci.yml` et `docs/testing/blocking-tests.md`.
 */
#[Group('phase1')]
#[Group('integration')]
final class PlanCompositionTenantIsolationTest extends WebTestCase
{
    use ComposesPlanConstraintsTrait;

    use ComposesPlanTeamsTrait;
    use ComposesPlanVenuesTrait;
    use ConfirmsStrongDeletionTrait;
    use CreatesPeopleAndPlacesTrait;
    use ProvisionsPeriodPlanTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /** @var array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} */
    private array $a;

    /** @var array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} */
    private array $b;

    /** @return iterable<string, array{0: string}> la route par plan */
    public static function rulesAndLinksRoutes(): iterable
    {
        yield 'règles' => ['constraints'];
        // Lot 11 : la passerelle ne se lit plus par plan (`?schedulePlanId=` refusé 422, `Api/PlanRulesApiTest`) ; sa
        // lecture par saison est gardée par {@see testALinkOfAnotherClubIsNeverReadBySeasonOrTeam}.
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: array<string, mixed>}> route, table, colonne de l'objet, corps */
    public static function lineRoutes(): iterable
    {
        yield 'équipes' => ['plan_teams', 'plan_team', 'team', ['participates' => false, 'sessionsPerWeek' => 1]];
        yield 'gymnases' => ['plan_venues', 'plan_venue', 'venue', ['participates' => false]];
    }

    /** @return iterable<string, array{0: string}> la route seule, des mêmes lignes */
    public static function lineRouteNames(): iterable
    {
        foreach (self::lineRoutes() as $name => [$route]) {
            yield $name => [$route];
        }
    }

    /**
     * Abus (lot 4, PR 3a et 3b, lignes 22 et 27 ; réécrit au lot 6, PR 8c, sur `/api/plan_teams` et `/api/plan_venues`) :
     * les lignes du plan de vacances du club A ne portent que ses équipes et ses gymnases ; le gestionnaire du club A qui
     * règle la ligne du club B reçoit la même réponse qu'une ligne inconnue, et rien n'est écrit chez B ; témoin, la même
     * écriture sur sa propre ligne passe.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('lineRoutes')]
    public function testAPlanOfOneClubNeverTakesTheObjectOfAnotherNorReachesIt(string $route, string $table, string $object, array $body): void
    {
        $this->client->request('GET', '/api/' . $route . '?schedulePlanId=' . $this->a['holiday'], [], [], $this->headers($this->a));
        self::assertResponseIsSuccessful();
        $ids = array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['member'] ?? [], $object . 'Id');
        self::assertContains($this->a[$object], $ids, 'témoin : le plan A sert son objet');
        self::assertNotContains($this->b[$object], $ids, 'le plan A ne sert jamais l\'objet du club B');

        $theirLine = $this->lineOf($this->b, $table, $object);
        $bBefore = $this->rowsOf($this->b, $table);
        $this->client->request('PUT', '/api/' . $route . '/' . $theirLine, [], [], $this->headers($this->a), json_encode($body, \JSON_THROW_ON_ERROR));
        $foreign = $this->answerWithoutTrace();
        $this->client->request('PUT', '/api/' . $route . '/00000000-0000-4000-8000-0000000000e1', [], [], $this->headers($this->a), json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertSame(404, $foreign[0], 'la ligne du club B est introuvable pour le club A');
        self::assertSame($this->answerWithoutTrace(), $foreign, 'même réponse qu\'une ligne inconnue');
        self::assertSame($bBefore, $this->rowsOf($this->b, $table), 'les lignes du club B sont intactes');

        $this->client->request('PUT', '/api/' . $route . '/' . $this->lineOf($this->a, $table, $object), [], [], $this->headers($this->a), json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(200, 'témoin : le club A règle sa propre ligne par la même route');
    }

    /**
     * Les lignes du plan d'un autre club ne se lisent pas, même en nommant son plan : même réponse qu'un plan inconnu,
     * jamais une liste vide (lot 6, PR 8c) ; témoin, le club B lit les siennes.
     */
    #[DataProvider('lineRouteNames')]
    public function testTheLinesOfAnotherClubAreNeverRead(string $route): void
    {
        $this->client->request('GET', '/api/' . $route . '?schedulePlanId=' . $this->b['holiday'], [], [], $this->headers($this->a));
        $foreign = $this->answerWithoutTrace();
        $this->client->request('GET', '/api/' . $route . '?schedulePlanId=00000000-0000-4000-8000-0000000000e2', [], [], $this->headers($this->a));
        self::assertContains($foreign[0], [404, 422], 'les lignes du club B sont refusées au club A, jamais servies vides');
        self::assertSame($this->answerWithoutTrace(), $foreign, 'même réponse qu\'un plan inconnu');

        $this->client->request('GET', '/api/' . $route . '?schedulePlanId=' . $this->b['holiday'], [], [], $this->headers($this->b));
        self::assertResponseIsSuccessful();
        self::assertNotEmpty(json_decode((string) $this->client->getResponse()->getContent(), true)['member'] ?? [], 'témoin : le club B lit ses lignes');
    }

    /**
     * Abus (lot 6, Restes A3b, A3-7) : l'annonce « vider ou reprendre la grille » de la ligne de gymnase du club B,
     * demandée par le club A, rend la même réponse qu'une ligne inconnue — 404 « Ressource introuvable. » — et jamais la
     * liste des séances verrouillées du club B ; témoin, le club A lit l'annonce de sa propre ligne.
     */
    public function testTheGridImpactOfAnotherClubsLineIsNeverRead(): void
    {
        $theirLine = $this->lineOf($this->b, 'plan_venue', 'venue');
        $this->client->request('GET', '/api/plan_venues/' . $theirLine . '/grid-impact', [], [], $this->headers($this->a));
        $foreign = $this->answerWithoutTrace();
        $this->client->request('GET', '/api/plan_venues/00000000-0000-4000-8000-0000000000e3/grid-impact', [], [], $this->headers($this->a));
        self::assertSame([404, ['error' => 'Ressource introuvable.']], $foreign, 'la ligne du club B est introuvable pour le club A');
        self::assertSame($this->answerWithoutTrace(), $foreign, 'même statut et même corps qu\'une ligne inconnue');

        $this->client->request('GET', '/api/plan_venues/' . $this->lineOf($this->a, 'plan_venue', 'venue') . '/grid-impact', [], [], $this->headers($this->a));
        self::assertResponseStatusCodeSame(200, 'témoin : le club A lit l\'annonce de sa propre ligne');
    }

    /**
     * Abus (lot 4, PR 4, ligne 33 ; chantier « bulle », PR 3b, sur les copies) : la copie d'une règle dans les vacances
     * du club B ne se coche ni ne se lit depuis le club A, et la liste des coches du club A ne sert jamais une copie du
     * club B ; la copie du club B garde sa coche.
     */
    public function testAPlanOfOneClubNeverTakesTheRuleOfAnotherNorReachesIt(): void
    {
        $aRule = $this->clubRuleOf($this->a);
        $bRule = $this->clubRuleOf($this->b);
        $aHoliday = $this->holidayBornAfterTheRules($this->a, 'A');
        $bHoliday = $this->holidayBornAfterTheRules($this->b, 'B');
        $this->scopeGucToClub($this->b['club']->getId());
        $bCopy = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM "constraint" WHERE schedule_plan_id = ? AND copied_from_id = ?', [$bHoliday, $bRule]);
        $this->clearGuc();
        self::assertIsString($bCopy, 'témoin : les vacances du club B portent la copie de sa règle');
        $bBefore = $this->copiesOfClub($this->b);

        $this->client->request('PUT', '/api/constraints/' . $bCopy, [], [], $this->headers($this->a), json_encode(['isActive' => false], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(404, 'la copie d\'un autre club est introuvable : ' . $this->client->getResponse()->getContent());
        self::assertSame($bBefore, $this->copiesOfClub($this->b), 'les copies du club B sont intactes, coche comprise');

        $this->client->request('GET', '/api/constraints?schedulePlanId=' . $bHoliday, [], [], $this->headers($this->a));
        self::assertSame([], json_decode((string) $this->client->getResponse()->getContent(), true)['member'] ?? [], 'aucune copie du club B ne sort vers le club A');

        $this->client->request('GET', '/api/constraints?schedulePlanId=' . $aHoliday, [], [], $this->headers($this->a));
        self::assertResponseIsSuccessful();
        $served = array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['member'] ?? [], 'id');
        self::assertNotSame([], $served, 'témoin : le club A lit les copies de ses vacances');
        self::assertNotContains($bCopy, $served, 'la liste du club A ne sert aucune copie du club B');
        self::assertContains($aRule, array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['member'] ?? [], 'copiedFromId'), 'témoin : la copie de sa propre règle y est');
    }

    /**
     * Isolation (bulle, ligne 13) : le gestionnaire du club A supprime son équipe ; son planning de saison, qui portait sa
     * réservation, est « à revoir » (témoin), aucun plan du club B ne l'est. La réservation est ce qui touche le planning :
     * depuis le lot 6 (PR 2, détail tranché 2), la seule ligne de participation de l'équipe n'en fait pas un planning touché.
     */
    public function testADeletionInOneClubNeverMarksAPlanOfAnother(): void
    {
        $aSeasonPlan = $this->seasonPlanOf($this->a);
        $this->completedVersionIn($this->a, $aSeasonPlan);
        $this->completedVersionIn($this->b, $this->seasonPlanOf($this->b));
        $this->scopeGucToClub($this->a['club']->getId());
        $this->em->persist((new Reservation)->setClubId($this->a['club']->getId())->setSeasonId($this->a['season']->getId())
            ->setSchedulePlanId($aSeasonPlan)->setTeamId($this->a['team'])->setVenueId($this->a['venue'])
            ->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        $this->em->flush();
        $this->clearGuc();

        $this->client->request('DELETE', '/api/teams/' . $this->a['team'] . $this->confirmQueryFor($this->client, 'teams', $this->a['team'], $this->headers($this->a)), [], [], $this->headers($this->a));
        self::assertResponseStatusCodeSame(204, (string) $this->client->getResponse()->getContent());

        self::assertSame(1, $this->markedPlansOf($this->a, [$this->seasonPlanOf($this->a)]), 'témoin : le planning de saison du club A est « à revoir »');
        self::assertSame(0, $this->markedPlansOf($this->b), 'aucun plan du club B n\'est marqué');
    }

    /**
     * Abus (bulle, ligne 13) : l'écrivain de la marque reçoit, sous le contexte du club A, les plans du club B avec le sien ;
     * il ne marque que celui du club A (contrat : « borné au club »). Les plannings de saison des deux clubs ont une version
     * réussie : sans elle, aucun ne serait marquable et l'assertion sur le club B serait vraie à vide.
     */
    public function testTheMarkWriterNeverReachesThePlanOfAnotherClub(): void
    {
        $bPlans = [$this->seasonPlanOf($this->b), $this->b['holiday']];
        $aSeasonPlan = $this->seasonPlanOf($this->a);
        $this->completedVersionIn($this->a, $aSeasonPlan);
        $this->completedVersionIn($this->b, $bPlans[0]);

        $this->scopeGucToClub($this->a['club']->getId());
        self::getContainer()->get(SchedulePlanProvisioner::class)->markStructureChanged([...$bPlans, $aSeasonPlan], new DateTimeImmutable);
        $this->clearGuc();

        self::assertSame(1, $this->markedPlansOf($this->a, [$aSeasonPlan]), 'témoin : le plan du club A est marqué');
        self::assertSame(0, $this->markedPlansOf($this->b), 'aucun plan du club B n\'est marqué');
    }

    /**
     * Abus (lot 12, ligne 14) : une écriture de structure du club A (son équipe change de rang, hors requête HTTP) marque
     * son planning de saison généré (témoin) et aucun plan du club B ; l'écrivain par équipes cochées, appelé sous le
     * contexte du club A avec l'équipe, puis le club et la saison du club B, n'en marque aucun non plus. Témoin positif :
     * sous le contexte du club B, le même appel marque son planning de saison.
     */
    public function testAStructureWriteInOneClubNeverMarksAPlanOfAnother(): void
    {
        $aSeasonPlan = $this->seasonPlanOf($this->a);
        $bSeasonPlan = $this->seasonPlanOf($this->b);
        $this->completedVersionIn($this->a, $aSeasonPlan);
        $this->completedVersionIn($this->b, $bSeasonPlan);

        $this->scopeGucToClub($this->a['club']->getId());
        $team = $this->em->find(Team::class, $this->a['team']);
        self::assertInstanceOf(Team::class, $team);
        $team->setPriorityTierId(2);
        $this->em->flush();
        $this->clearGuc();
        self::assertSame(1, $this->markedPlansOf($this->a, [$aSeasonPlan]), 'témoin : le planning de saison généré du club A est « à revoir »');
        self::assertSame(0, $this->markedPlansOf($this->b), 'l\'écriture du club A ne marque aucun plan du club B');

        $mark = self::getContainer()->get(StructureMark::class);
        $this->scopeGucToClub($this->a['club']->getId());
        $mark->markWhereTeamsChecked($this->a['club']->getId(), $this->a['season']->getId(), [$this->b['team']]);
        $mark->markWhereTeamsChecked($this->b['club']->getId(), $this->b['season']->getId(), [$this->b['team']]);
        $this->clearGuc();
        self::assertSame(0, $this->markedPlansOf($this->b), 'sous le contexte du club A, l\'équipe du club B ne marque aucun de ses plans');

        $this->scopeGucToClub($this->b['club']->getId());
        $mark->markWhereTeamsChecked($this->b['club']->getId(), $this->b['season']->getId(), [$this->b['team']]);
        $this->clearGuc();
        self::assertSame(1, $this->markedPlansOf($this->b, [$bSeasonPlan]), 'témoin : sous son propre contexte, le club B marque son planning de saison');
    }

    /**
     * Abus (lot 12, ligne 14) : l'écrivain des passerelles, appelé sous le contexte du club A avec la passerelle du club B
     * (et le club et la saison de l'un puis de l'autre), ne marque aucun plan du club B, planning de saison compris. Témoin
     * positif : sous le contexte du club B, la même passerelle marque son planning de saison où elle est cochée.
     */
    public function testTheLinkMarkWriterNeverReachesThePlanOfAnotherClub(): void
    {
        $bLink = $this->structureLinkOf($this->b);
        $bSeasonPlan = $this->seasonPlanOf($this->b);
        $this->completedVersionIn($this->a, $this->seasonPlanOf($this->a));
        $this->completedVersionIn($this->b, $bSeasonPlan);
        $this->clearMarksOf($this->b);

        $mark = self::getContainer()->get(StructureMark::class);
        $this->scopeGucToClub($this->a['club']->getId());
        $mark->markWhereLinkChecked($this->a['club']->getId(), $this->a['season']->getId(), $bLink);
        $mark->markWhereLinkChecked($this->b['club']->getId(), $this->b['season']->getId(), $bLink);
        $this->clearGuc();
        self::assertSame(0, $this->markedPlansOf($this->b), 'sous le contexte du club A, la passerelle du club B ne marque aucun de ses plans');

        $this->scopeGucToClub($this->b['club']->getId());
        $mark->markWhereLinkChecked($this->b['club']->getId(), $this->b['season']->getId(), $bLink);
        $this->clearGuc();
        self::assertSame(1, $this->markedPlansOf($this->b, [$bSeasonPlan]), 'témoin : sous son propre contexte, la passerelle du club B marque son planning de saison');
    }

    /**
     * Lot 6, Restes A1 — les lectures « décochés » et « rien de coché » d'un plan ne rendent rien du plan d'un autre
     * club, même appelées avec son identifiant : sous le contexte du club A, les vacances du club B (son équipe
     * décochée) ne décochent rien et ne sont pas vouées à l'échec. Témoin : sous le contexte du club B, la même lecture
     * rend son équipe décochée.
     */
    public function testTheUncheckedReadsNeverReadThePlanOfAnotherClub(): void
    {
        $composition = self::getContainer()->get(PlanComposition::class);

        $this->scopeGucToClub($this->a['club']->getId());
        self::assertSame(['teams' => [], 'venues' => []], $composition->uncheckedOf($this->b['holiday']), 'le club A ne lit aucun décoché du plan du club B');
        self::assertSame(['teams' => false, 'venues' => false], $composition->noneChecked($this->b['holiday']), 'le plan du club B n\'est pas « rien de coché » pour le club A');

        $this->scopeGucToClub($this->b['club']->getId());
        self::assertSame(['teams' => [$this->b['team'] => true], 'venues' => []], $composition->uncheckedOf($this->b['holiday']), 'témoin : le club B lit son équipe décochée');
        self::assertSame(['teams' => true, 'venues' => false], $composition->noneChecked($this->b['holiday']), 'témoin : sa seule équipe décochée, le plan du club B n\'a rien de coché');
        $this->clearGuc();
    }

    /** En base, sous la RLS : une ligne d'un autre club est invisible et intouchable ; la clé composée refuse un plan étranger. */
    public function testTheDatabaseKeepsEveryLineInsideItsClub(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $this->scopeGucToClub($this->a['club']->getId());

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM plan_team WHERE club_id = ?', [$this->b['club']->getId()]), 'les lignes du club B sont invisibles au club A');
        self::assertGreaterThan(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM plan_team WHERE club_id = ?', [$this->a['club']->getId()]), 'témoin : le club A voit les siennes');
        self::assertSame(0, $connection->executeStatement('UPDATE plan_team SET sessions_per_week = 4 WHERE schedule_plan_id = ?', [$this->b['holiday']]), 'UPDATE des lignes du club B : zéro ligne');
        self::assertSame(0, $connection->executeStatement('DELETE FROM plan_team WHERE schedule_plan_id = ?', [$this->b['holiday']]), 'DELETE des lignes du club B : zéro ligne');

        self::assertSame('23503', $this->sqlStateOf($connection, $this->a, $this->b['holiday']), 'une ligne du club A ne désigne jamais le plan du club B (clé composée avec le club)');
        $connection->executeStatement('DELETE FROM plan_team WHERE schedule_plan_id = ? AND team_id = ?', [$this->a['holiday'], $this->a['team']]);
        self::assertNull($this->sqlStateOf($connection, $this->a, $this->a['holiday']), 'témoin : une ligne du club A désigne son propre plan');
    }

    /**
     * Isolation (bulle, PR 3a, ligne 19 du plan) : une règle ou une case de passerelle (lot 11) rangée dans son plan ne
     * désigne jamais le plan d'un autre club — la clé composée (plan, club) la refuse en base, quel que soit l'écrivain. Une clé simple vers
     * le plan ne suffirait pas : la vérification d'une clé étrangère ne voit pas la RLS. Jumeau cité, la structure à la
     * conversion : {@see Lot4MigrationChainTest::testTheConversionGivesEveryRuleAndLinkItsSeasonPlan}.
     */
    public function testTheDatabaseRefusesARuleOrALinkThatNamesThePlanOfAnotherClub(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $aSeasonPlan = $this->seasonPlanOf($this->a);
        $bSeasonPlan = $this->seasonPlanOf($this->b);
        $secondTeam = $this->secondTeamOf($this->a);
        $this->scopeGucToClub($this->a['club']->getId());

        $rule = 'INSERT INTO "constraint" (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, name, scope, family, rule_type, config, is_active, sort_order)'
            . ' VALUES (gen_random_uuid(), 1, now(), now(), ?, ?, ?, \'Pas le vendredi\', \'CLUB\', \'DAY\', \'HARD\', \'{"forbiddenDays":[5]}\', true, 0)';
        self::assertSame('23503', $this->refusalOf($connection, $rule, [$this->a['club']->getId(), $this->a['season']->getId(), $bSeasonPlan]), 'une règle du club A ne désigne jamais le planning de saison du club B');
        self::assertNull($this->refusalOf($connection, $rule, [$this->a['club']->getId(), $this->a['season']->getId(), $aSeasonPlan]), 'témoin : une règle du club A désigne son propre planning de saison');

        // Lot 11 (T2) : la passerelle vit dans la structure, sans plan ; c'est sa case qui est rangée dans un plan. La
        // passerelle de structure et sa case naissent dans la même instruction, annulée après coup.
        $teams = [$this->a['team'], $secondTeam];
        sort($teams);
        $case = 'WITH l AS (INSERT INTO team_link (id, version, created_at, updated_at, club_id, season_id, team_a_id, team_b_id, link_type, training_intensity)'
            . ' VALUES (gen_random_uuid(), 1, now(), now(), ?, ?, ?, ?, \'NOT_SIMULTANEOUS\', \'PREFERRED\') RETURNING id)'
            . ' INSERT INTO plan_team_link (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, team_link_id, team_a_id, team_b_id, participates, training_intensity)'
            . ' SELECT gen_random_uuid(), 1, now(), now(), ?, ?, ?, l.id, ?, ?, true, \'PREFERRED\' FROM l';
        $of = fn (string $plan): array => [$this->a['club']->getId(), $this->a['season']->getId(), ...$teams, $this->a['club']->getId(), $this->a['season']->getId(), $plan, ...$teams];
        self::assertSame('23503', $this->refusalOf($connection, $case, $of($bSeasonPlan)), 'la case de passerelle du club A ne désigne jamais le planning de saison du club B');
        self::assertNull($this->refusalOf($connection, $case, $of($aSeasonPlan)), 'témoin : la case de passerelle du club A désigne son propre planning de saison');
        $this->clearGuc();
    }

    /**
     * Abus (bulle, PR 3a, ligne 19 du plan) : `/api/constraints` n'expose aucun champ de plan (une règle saisie dans une
     * période naît datée de son entrée, lot 6 PR 8b). Le gestionnaire du club A qui en glisse un (le planning de saison du
     * club B, ou ses propres vacances) n'obtient jamais qu'une règle rangée dans son propre planning de saison : aucune
     * ligne ne nomme le plan forgé.
     */
    public function testTheRuleApiNeverLetsTheCallerChooseThePlan(): void
    {
        $aSeasonPlan = $this->seasonPlanOf($this->a);
        $bSeasonPlan = $this->seasonPlanOf($this->b);
        $body = ['name' => 'Toutes les équipes · pas le vendredi', 'scope' => 'CLUB', 'family' => 'DAY', 'ruleType' => 'HARD', 'config' => ['forbiddenDays' => [5]], 'isActive' => true];

        foreach ([$bSeasonPlan, $this->a['holiday']] as $forged) {
            $this->post($this->a, [...$body, 'schedulePlanId' => $forged], 'constraints');
            $status = $this->client->getResponse()->getStatusCode();
            self::assertContains($status, [201, 400, 422], \sprintf('un plan forgé est ignoré ou refusé : %s', $this->client->getResponse()->getContent()));
            if (201 === $status) {
                $id = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['id'] ?? null;
                self::assertIsString($id);
                self::assertSame($aSeasonPlan, $this->planOfRow('"constraint"', $id), 'la règle écrite est rangée dans le planning de saison du club A');
            }
        }
        self::assertSame(0, $this->countUnscoped('SELECT COUNT(*) FROM "constraint" WHERE schedule_plan_id IN (?, ?)', [$bSeasonPlan, $this->a['holiday']]), 'aucune règle ne nomme le plan forgé');
    }

    /**
     * Abus (lot 6, PR 8b) : le club A qui lit les règles d'un plan du club B, par `?schedulePlanId=`, reçoit 404 et
     * aucune ligne. La lecture est ici la PREMIÈRE requête du test : le plan du club B, posé au décor, est encore en
     * mémoire du gestionnaire d'entités. Un plan cherché par `find()` y serait trouvé sans le filtre du club ; la garde
     * le cherche sous ce filtre (`findOneBy`). Jumeau en écriture : {@see testTheRuleApiNeverLetsTheCallerChooseThePlan}.
     */
    #[DataProvider('rulesAndLinksRoutes')]
    public function testAPlanOfAnotherClubIsNeverReadByItsRulesOrLinks(string $route): void
    {
        $this->client->request('GET', '/api/' . $route . '?schedulePlanId=' . $this->b['holiday'], [], [], $this->headers($this->a));

        self::assertResponseStatusCodeSame(404, $route . ' : un plan du club B est introuvable pour le club A : ' . $this->client->getResponse()->getContent());
        self::assertSame([], json_decode((string) $this->client->getResponse()->getContent(), true)['member'] ?? [], $route . ' : aucune ligne du club B ne sort');
    }

    /**
     * Abus (lot 11, T1) : la passerelle vit dans la structure de sa saison et se lit par `?seasonId=` ou `?teamId=`. Le
     * gestionnaire du club A qui nomme la saison ou l'équipe du club B ne reçoit jamais la passerelle du club B ; témoin :
     * la saison et l'équipe du club A rendent la sienne. Créer une passerelle en nommant un plan, du club B compris, est
     * refusé 422 sans rien écrire : jumeau cité, `Api/PlanRulesApiTest::testALinkIsNeverCreatedNorListedInAPlan`.
     */
    public function testALinkOfAnotherClubIsNeverReadBySeasonOrTeam(): void
    {
        $bLink = $this->structureLinkOf($this->b);
        $aLink = $this->structureLinkOf($this->a);

        foreach (['seasonId=' . $this->b['season']->getId(), 'teamId=' . $this->b['team']] as $query) {
            $this->client->request('GET', '/api/team_links?' . $query, [], [], $this->headers($this->a));
            $status = $this->client->getResponse()->getStatusCode();
            self::assertContains($status, [200, 404], $query . ' : la saison ou l\'équipe du club B répond comme une inconnue, jamais une erreur : ' . $status);
            $ids = array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['member'] ?? [], 'id');
            self::assertNotContains($bLink, $ids, $query . ' : la passerelle du club B ne sort jamais pour le club A');
        }

        foreach (['seasonId=' . $this->a['season']->getId(), 'teamId=' . $this->a['team']] as $query) {
            $this->client->request('GET', '/api/team_links?' . $query, [], [], $this->headers($this->a));
            self::assertResponseIsSuccessful($query . ' : ' . $this->client->getResponse()->getContent());
            self::assertSame([$aLink], array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['member'] ?? [], 'id'), 'témoin : ' . $query . ' rend la passerelle du club A');
        }
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->a = $this->seedClub('A');
        $this->b = $this->seedClub('B');
        // Le club B écarte son équipe de ses vacances : un réglage qui diffère du socle, à protéger.
        $this->scopeGucToClub($this->b['club']->getId());
        $this->teamLine($this->b['holiday'], $this->b['team'])->setParticipating(false);
        $this->em->flush();
        $this->clearGuc();
    }

    /** @return array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} */
    private function seedClub(string $tag): array
    {
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');
        $club = (new Club)->setName('Composition ' . $tag . ' ' . $uid)->setSlug('composition-' . strtolower($tag) . '-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($club);
        $user = (new User)->setEmail('composition-' . strtolower($tag) . $uid . '@test.com')->setFirstName('G')->setLastName('Estionnaire');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());
        $this->em->persist((new ClubUser)->setClubId($club->getId())->setUserId($user->getId())->setRole('admin')->setIsActive(true));
        $season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());
        $team = (new Team)->setClubId($club->getId())->setSeasonId($season->getId())->setSportCategoryId('33333333-3333-3333-3333-333333333333')
            ->setPriorityTierId(1)->setName('SM1 ' . $tag)->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        $this->setSocleTeam($season->getId(), $team->getId(), 2);
        $venue = $this->newVenue($club->getId(), $season->getId(), 'Gymnase ' . $tag);
        $this->em->flush();
        $entry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Noël ' . $tag)
            ->setStartDate(new DateTimeImmutable('2025-12-22'))->setEndDate(new DateTimeImmutable('2025-12-28'));
        $this->em->persist($entry);
        $holiday = $this->planIdOf($entry);
        $this->layTeamLines($season->getId());

        return ['club' => $club, 'user' => $user, 'season' => $season, 'holiday' => $holiday, 'team' => $team->getId(), 'venue' => $venue->getId()];
    }

    /**
     * Une règle de saison de tout le club, créée par le geste du gestionnaire de ce club (elle reçoit sa ligne dans ses
     * vacances) ; rend son identifiant.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     */
    private function clubRuleOf(array $of): string
    {
        $this->client->request('POST', '/api/constraints', [], [], $this->headers($of), json_encode([
            'name' => 'Toutes les équipes · pas le dimanche',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [7]],
            'isActive' => true,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $id = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /**
     * Des vacances nées après les règles du club, sous son propre contexte : elles en portent les copies ; rend le plan.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     */
    private function holidayBornAfterTheRules(array $of, string $tag): string
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        foreach (['tenant_filter', 'season_filter'] as $filter) {
            if ($this->em->getFilters()->isEnabled($filter)) {
                $this->em->getFilters()->disable($filter);
            }
        }
        $this->scopeGucToClub($of['club']->getId());
        $entry = (new CalendarEntry)->setClubId($of['club']->getId())->setSeasonId($of['season']->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Février ' . $tag)
            ->setStartDate(new DateTimeImmutable('2026-02-16'))->setEndDate(new DateTimeImmutable('2026-02-22'));
        $this->em->persist($entry);
        $planId = $this->planIdOf($entry);
        $this->clearGuc();

        return $planId;
    }

    /**
     * Les copies de règle d'un club, colonne par colonne, lues sous son propre contexte.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     *
     * @return list<array<string, mixed>>
     */
    private function copiesOfClub(array $of): array
    {
        $this->scopeGucToClub($of['club']->getId());
        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT * FROM "constraint" WHERE club_id = ? AND copied_from_id IS NOT NULL ORDER BY id', [$of['club']->getId()]);
        $this->clearGuc();

        return $rows;
    }

    /**
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $as
     * @param array<string, mixed>                                                                        $body
     */
    private function post(array $as, array $body, string $route): void
    {
        $this->client->request('POST', '/api/' . $route, [], [], $this->headers($as), json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * La ligne de l'équipe ou du gymnase d'un club dans son plan de vacances, lue sous son propre contexte.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     */
    private function lineOf(array $of, string $table, string $object): string
    {
        $this->scopeGucToClub($of['club']->getId());
        $id = self::getContainer()->get(Connection::class)->fetchOne(\sprintf('SELECT id FROM %s WHERE schedule_plan_id = ? AND %s_id = ?', $table, $object), [$of['holiday'], $of[$object]]);
        $this->clearGuc();
        self::assertIsString($id, 'témoin : l\'objet a sa ligne dans le plan de vacances de son club');

        return $id;
    }

    /**
     * Les lignes d'une table de composition d'un club, colonne par colonne, lues sous son propre contexte.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     *
     * @return list<array<string, mixed>>
     */
    private function rowsOf(array $of, string $table): array
    {
        $this->scopeGucToClub($of['club']->getId());
        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative(\sprintf('SELECT * FROM %s WHERE club_id = ? ORDER BY id', $table), [$of['club']->getId()]);
        $this->clearGuc();
        self::assertNotSame([], $rows, 'témoin : le club a ses lignes');

        return $rows;
    }

    /**
     * Statut et corps de la dernière réponse, sans la pile d'appels que l'environnement de test ajoute aux erreurs.
     *
     * @return array{0: int, 1: mixed}
     */
    private function answerWithoutTrace(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        if (\is_array($body)) {
            unset($body['trace']);
        }

        return [$this->client->getResponse()->getStatusCode(), $body];
    }

    /**
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $as
     *
     * @return array<string, string>
     */
    private function headers(array $as): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($as['user']),
            'HTTP_X-Season-Id' => $as['season']->getId(),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/ld+json',
        ];
    }

    /**
     * Le planning de saison d'un club, lu sous son propre contexte.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     */
    private function seasonPlanOf(array $of): string
    {
        $this->scopeGucToClub($of['club']->getId());
        $planId = SeasonPlanOf::id(self::getContainer(), $of['season']->getId());
        $this->clearGuc();

        return $planId;
    }

    /**
     * Les plans « à revoir » d'un club (tous, ou parmi `$planIds`), lus en base sous son propre contexte.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     * @param list<string>|null                                                                           $planIds
     */
    private function markedPlansOf(array $of, ?array $planIds = null): int
    {
        $this->scopeGucToClub($of['club']->getId());
        $connection = self::getContainer()->get(Connection::class);
        $count = null === $planIds
            ? (int) $connection->fetchOne('SELECT COUNT(*) FROM schedule_plan WHERE club_id = ? AND structure_changed_at IS NOT NULL', [$of['club']->getId()])
            : (int) $connection->fetchOne('SELECT COUNT(*) FROM schedule_plan WHERE id IN (?) AND structure_changed_at IS NOT NULL', [$planIds], [ArrayParameterType::STRING]);
        $this->clearGuc();

        return $count;
    }

    /**
     * Une version réussie dans ce plan du club, posée sous son propre contexte : seul un plan déjà généré se marque.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     */
    private function completedVersionIn(array $of, string $planId): void
    {
        $this->scopeGucToClub($of['club']->getId());
        $version = (new Schedule)->setClubId($of['club']->getId())->setSeasonId($of['season']->getId())->setName('V')
            ->setStatus(ScheduleStatus::COMPLETED)->setSchedulePlanId($planId);
        $this->em->persist($version);
        self::getContainer()->get(SchedulePlanProvisioner::class)->linkSchedule($version);
        $this->em->flush();
        $this->clearGuc();
    }

    /**
     * Les marques du club effacées (décor : la saisie d'une passerelle a pu en poser), sous son propre contexte.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     */
    private function clearMarksOf(array $of): void
    {
        $this->scopeGucToClub($of['club']->getId());
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE schedule_plan SET structure_changed_at = NULL WHERE club_id = ?', [$of['club']->getId()]);
        $this->clearGuc();
        self::assertSame(0, $this->markedPlansOf($of), 'témoin : aucun plan du club n\'est marqué');
    }

    /**
     * Un compte lu sous le contexte de chacun des deux clubs, additionné : ce qu'une écriture fautive aurait laissé,
     * quel que soit le club qu'elle porte. (La connexion d'administration ne voit pas la transaction du test.).
     *
     * @param list<string> $params
     */
    private function countUnscoped(string $sql, array $params): int
    {
        $count = 0;
        foreach ([$this->a, $this->b] as $club) {
            $this->scopeGucToClub($club['club']->getId());
            $count += (int) self::getContainer()->get(Connection::class)->fetchOne($sql, $params);
        }
        $this->clearGuc();

        return $count;
    }

    /**
     * Une seconde équipe du club, pour une passerelle ; rend son identifiant.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     */
    private function secondTeamOf(array $of): string
    {
        $this->scopeGucToClub($of['club']->getId());
        $team = (new Team)->setClubId($of['club']->getId())->setSeasonId($of['season']->getId())->setSportCategoryId('33333333-3333-3333-3333-333333333333')
            ->setPriorityTierId(1)->setName('SM2 ' . $of['club']->getId())->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        $this->clearGuc();

        return $team->getId();
    }

    /** Le plan que porte une ligne du club A, lu sous son contexte. */
    /**
     * Une passerelle de structure du club, saisie comme le gestionnaire la saisit (sans plan) ; rend son identifiant.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $of
     */
    private function structureLinkOf(array $of): string
    {
        $this->post($of, ['teamAId' => $of['team'], 'teamBId' => $this->secondTeamOf($of), 'linkType' => 'NOT_SIMULTANEOUS'], 'team_links');
        self::assertResponseStatusCodeSame(201, 'décor : la passerelle se saisit dans la structure : ' . $this->client->getResponse()->getContent());
        $id = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    private function planOfRow(string $table, string $id): ?string
    {
        $this->scopeGucToClub($this->a['club']->getId());
        $plan = self::getContainer()->get(Connection::class)->fetchOne(\sprintf('SELECT schedule_plan_id FROM %s WHERE id = ?', $table), [$id]);
        $this->clearGuc();

        return \is_string($plan) ? $plan : null;
    }

    /**
     * SQLSTATE du refus de cette écriture, jouée dans un point de sauvegarde annulé, ou null si elle passe.
     *
     * @param list<string> $params
     */
    private function refusalOf(Connection $connection, string $sql, array $params): ?string
    {
        $connection->beginTransaction();
        try {
            $connection->executeStatement($sql, $params);

            return null;
        } catch (DriverException $refusal) {
            return $refusal->getSQLState();
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * SQLSTATE du refus d'une ligne du club `$as` vers `$planId`, jouée dans un point de sauvegarde annulé, ou null si elle passe.
     *
     * @param array{club: Club, user: User, season: Season, holiday: string, team: string, venue: string} $as
     */
    private function sqlStateOf(Connection $connection, array $as, string $planId): ?string
    {
        $connection->beginTransaction();
        try {
            $connection->executeStatement(
                'INSERT INTO plan_team (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, team_id, participates, sessions_per_week, max_sessions_per_day, source)'
                . ' VALUES (gen_random_uuid(), 1, now(), now(), ?, ?, ?, ?, true, 2, 1, NULL)',
                [$as['club']->getId(), $as['season']->getId(), $planId, $as['team']],
            );

            return null;
        } catch (DriverException $refusal) {
            return $refusal->getSQLState();
        } finally {
            $connection->rollBack();
        }
    }
}
