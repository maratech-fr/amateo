<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Reservation;
use App\Entity\SchedulePlan;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\SchedulePlanType;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Service\SeasonResolver;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * P2-51 PR-1 — CRUD du bloc de mutualisation : le modèle N-aire naît, scopé club+saison, filtrable
 * par portée (socle NULL vs plan de période). La lecture est ouverte au Membre, l'écriture par
 * remplacement, l'isolation tenant tenue, et chaque refus de saisie est NOMMÉ (422/403).
 */
#[Group('integration')]
final class SharedTrainingBlockApiTest extends WebTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /** @var array<string, string> le plan de saison du club de chaque gestionnaire créé */
    private array $seasonPlanByUser = [];

    public function testCreatesBlockAtSeasonBaseAndReadsItBack(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);
        $t2 = $this->createTeam($club, $season, 'U9F2', 2);
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $created = $this->responseData();
        self::assertSame(SeasonPlanOf::id(self::getContainer(), $season->getId()), $created['schedulePlanId']);
        self::assertSame($this->sorted([$t1->getId(), $t2->getId()]), $created['teamIds']);
        self::assertSame(1, $created['commonSessions']);

        // Stored: parent stamped + two member rows.
        $block = $this->em->getRepository(SharedTrainingBlock::class)->find($created['id']);
        self::assertNotNull($block);
        self::assertSame($club->getId(), $block->getClubId());
        self::assertSame($season->getId(), $block->getSeasonId());
        self::assertSame(SeasonPlanOf::id(self::getContainer(), $block->getSeasonId()), $block->getSchedulePlanId());
        self::assertCount(2, $this->em->getRepository(SharedTrainingBlockTeam::class)->findBy(['blockId' => $created['id']]));
    }

    public function testScopeFilterSeparatesBaseFromPeriod(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);
        $t2 = $this->createTeam($club, $season, 'U9F2', 2);
        $plan = $this->periodPlan($club, $season);
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];

        // Un bloc SOCLE et un bloc de PÉRIODE, mêmes équipes : deux mondes, tous deux acceptés.
        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, json_encode([
            'schedulePlanId' => $plan->getId(), 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        // ?schedulePlanId= ne rend QUE la période.
        $this->client->request('GET', '/api/shared_training_blocks?schedulePlanId=' . $plan->getId(), [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(200);
        $rows = $this->responseData()['member'] ?? [];
        self::assertCount(1, $rows);
        self::assertSame($plan->getId(), $rows[0]['schedulePlanId']);

        // Et le planning de saison ne rend QUE le sien : le groupe d'une période n'y compte pas (lot 6, PR 8c — la
        // portée est servie par le serveur ; elle remplace le tri de la modale des passerelles, ancien cas
        // `TeamLinksModal.test.tsx` « depuis la saison, un groupe d'une période ne compte pas »).
        $seasonPlanId = SeasonPlanOf::id(self::getContainer(), $season->getId());
        $this->client->request('GET', '/api/shared_training_blocks?schedulePlanId=' . $seasonPlanId, [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(200);
        $rows = $this->responseData()['member'] ?? [];
        self::assertSame([$seasonPlanId], array_column($rows, 'schedulePlanId'), 'le planning de saison ne lit que son groupe');
    }

    public function testReadIsOpenToANonManagementMember(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);
        $t2 = $this->createTeam($club, $season, 'U9F2', 2);
        $this->client->request('POST', '/api/shared_training_blocks', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        $member = $this->createMember($club, 'member');
        $this->client->request('GET', '/api/shared_training_blocks', [], [], $this->authHeaders($member));
        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $this->responseData()['member'] ?? []);
    }

    public function testReplacingMembersRewritesTheRoster(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);
        $t2 = $this->createTeam($club, $season, 'U9F2', 2);
        $t3 = $this->createTeam($club, $season, 'U9M1', 2);
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $id = $this->responseData()['id'];

        $this->client->request('PUT', '/api/shared_training_blocks/' . $id, [], [], $headers, json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t3->getId(), $t2->getId()], 'commonSessions' => 2,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->sorted([$t3->getId(), $t2->getId()]), $this->responseData()['teamIds']);
        self::assertSame(2, $this->responseData()['commonSessions']);

        $this->em->clear();
        $members = $this->em->getRepository(SharedTrainingBlockTeam::class)->findBy(['blockId' => $id], ['teamId' => 'ASC']);
        self::assertSame($this->sorted([$t3->getId(), $t2->getId()]), array_map(static fn (SharedTrainingBlockTeam $m): string => $m->getTeamId(), $members));
    }

    public function testAtLeastTwoMembersRequired(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t1->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->em->getRepository(SharedTrainingBlock::class)->findBy(['clubId' => $club->getId()]));
    }

    public function testDuplicateMemberRejected(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t1->getId(), $t1->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    public function testCommonSessionsSumOverCapRejected(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $shared = $this->createTeam($club, $season, 'U9F1', 2); // 2 séances
        $a = $this->createTeam($club, $season, 'U9F2', 2);
        $b = $this->createTeam($club, $season, 'U9M1', 2);
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$shared->getId(), $a->getId()], 'commonSessions' => 2,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        // Σ(shared) = 2 + 1 = 3 > 2 → 422.
        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$shared->getId(), $b->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->em->getRepository(SharedTrainingBlock::class)->findBy(['clubId' => $club->getId()]));
    }

    public function testSameTeamSetInSameScopeRejected(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 3);
        $t2 = $this->createTeam($club, $season, 'U9F2', 3);
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t2->getId(), $t1->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->em->getRepository(SharedTrainingBlock::class)->findBy(['clubId' => $club->getId()]));
    }

    public function testForeignTeamRejectedWithoutCrossClubWrite(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);
        [$clubB, , $seasonB] = $this->createClubUser('b');
        $foreign = $this->createTeam($clubB, $seasonB, 'Étrangère', 2);

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'schedulePlanId' => $this->seasonPlanByUser[$user->getId()], 'teamIds' => [$t1->getId(), $foreign->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->em->getRepository(SharedTrainingBlock::class)->findBy(['clubId' => $club->getId()]), 'aucune écriture sur un membre étranger');
    }

    public function testDeleteRemovesBlockAndItsMembers(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);
        $t2 = $this->createTeam($club, $season, 'U9F2', 2);
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];
        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $id = $this->responseData()['id'];

        $this->client->request('DELETE', '/api/shared_training_blocks/' . $id, [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(204);
        $this->em->clear();
        self::assertNull($this->em->getRepository(SharedTrainingBlock::class)->find($id));
        self::assertCount(0, $this->em->getRepository(SharedTrainingBlockTeam::class)->findBy(['blockId' => $id]));
    }

    public function testSessionsExposeThePlacedSessionsOfAPeriodBlock(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);
        $t2 = $this->createTeam($club, $season, 'U9F2', 2);
        $plan = $this->periodPlan($club, $season);
        $venue = $this->createVenue($club, $season, 'Gymnase Jean-Macé');
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, json_encode([
            'schedulePlanId' => $plan->getId(), 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $blockId = $this->responseData()['id'];

        // Deux séances placées, liées au bloc : mardi (2) 18:00, durée 90 → fin 19:30.
        $this->placeSession($club, $season, $blockId, $t1, $venue, 2, '18:00', 90);
        $this->placeSession($club, $season, $blockId, $t2, $venue, 2, '18:00', 90);

        $this->client->request('GET', '/api/shared_training_blocks/' . $blockId, [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(200);
        $sessions = $this->responseData()['sessions'];
        self::assertCount(2, $sessions);
        // Tri : jour, heure, nom d'équipe → U9F1 avant U9F2.
        self::assertSame(['U9F1', 'U9F2'], array_map(static fn (array $s): string => $s['teamName'], $sessions));
        self::assertSame([$t1->getId(), $t2->getId()], array_map(static fn (array $s): string => $s['teamId'], $sessions));
        self::assertSame(2, $sessions[0]['dayOfWeek']);
        self::assertStringContainsString('18:00', (string) $sessions[0]['startTime']);
        self::assertStringContainsString('19:30', (string) $sessions[0]['endTime']);
        self::assertSame('Gymnase Jean-Macé', $sessions[0]['venueName']);
    }

    public function testSocleBlockHasNoSessions(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);
        $t2 = $this->createTeam($club, $season, 'U9F2', 2);
        $this->client->request('POST', '/api/shared_training_blocks', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $blockId = $this->responseData()['id'];

        $this->client->request('GET', '/api/shared_training_blocks/' . $blockId, [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseData()['sessions']);
    }

    public function testSessionsOfAnotherClubNeverLeak(): void
    {
        // Club A : un bloc de période AVEC séances placées.
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $a1 = $this->createTeam($clubA, $seasonA, 'U9F1', 2);
        $a2 = $this->createTeam($clubA, $seasonA, 'U9F2', 2);
        $planA = $this->periodPlan($clubA, $seasonA);
        $venueA = $this->createVenue($clubA, $seasonA, 'Gymnase A');
        $this->client->request('POST', '/api/shared_training_blocks', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'schedulePlanId' => $planA->getId(), 'teamIds' => [$a1->getId(), $a2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $blockA = $this->responseData()['id'];
        $this->placeSession($clubA, $seasonA, $blockA, $a1, $venueA, 2, '18:00', 90);
        $this->placeSession($clubA, $seasonA, $blockA, $a2, $venueA, 2, '18:00', 90);

        // Club B ne voit NI le bloc de A NI ses séances — ni en collection, ni en item (404).
        [, $userB] = $this->createClubUser('b');
        $this->client->request('GET', '/api/shared_training_blocks', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->responseData()['member'] ?? []);

        $this->client->request('GET', '/api/shared_training_blocks/' . $blockA, [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Promesse fondateur 2026-10-30 : on ne baisse pas les séances communes d'un groupe sous le nombre
     * de cases déjà réservées pour lui, sinon le planning sort en échec à la génération suivante.
     */
    public function testLoweringCommonSessionsBelowTheReservedCasesIsRefused(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 4);
        $t2 = $this->createTeam($club, $season, 'U9F2', 4);
        $venue = $this->createVenue($club, $season, 'Platane');
        $id = $this->postBlock($user, [$t1, $t2], 3);
        $this->reservePair($club, $season, [$t1, $t2], $venue, 1);
        $this->reservePair($club, $season, [$t1, $t2], $venue, 2);

        $this->putBlock($user, $id, [$t1, $t2], 1);

        self::assertResponseStatusCodeSame(422);
        $body = json_encode($this->responseData(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('2 séances communes sont réservées pour ce groupe', $body);
        self::assertStringContainsString('Retirez d\'abord une réservation', $body);
        $this->em->clear();
        $this->scopeGucToClub($club->getId());
        self::assertSame(3, $this->em->getRepository(SharedTrainingBlock::class)->find($id)?->getCommonSessions(), 'rien n\'est écrit');
    }

    /** Témoin : la baisse reste permise jusqu'au nombre de cases réservées, pas en dessous. */
    public function testLoweringCommonSessionsDownToTheReservedCasesIsAccepted(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 4);
        $t2 = $this->createTeam($club, $season, 'U9F2', 4);
        $venue = $this->createVenue($club, $season, 'Platane');
        $id = $this->postBlock($user, [$t1, $t2], 3);
        $this->reservePair($club, $season, [$t1, $t2], $venue, 1);
        $this->reservePair($club, $season, [$t1, $t2], $venue, 2);

        $this->putBlock($user, $id, [$t1, $t2], 2);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $this->responseData()['commonSessions']);
    }

    /** Retirer un membre peut créer des cases complètes : {a,b,c} devient {a,b} sur deux cases {a,b}. */
    public function testRemovingAMemberThatCreatesMoreCompleteCasesThanSessionsIsRefused(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 4);
        $t2 = $this->createTeam($club, $season, 'U9F2', 4);
        $t3 = $this->createTeam($club, $season, 'U9F3', 4);
        $venue = $this->createVenue($club, $season, 'Platane');
        $id = $this->postBlock($user, [$t1, $t2, $t3], 1);
        $this->reservePair($club, $season, [$t1, $t2], $venue, 1);
        $this->reservePair($club, $season, [$t1, $t2], $venue, 2);

        $this->putBlock($user, $id, [$t1, $t2], 1);

        self::assertResponseStatusCodeSame(422);
    }

    /** Même trou à la création : un groupe déclaré sur des équipes déjà réservées ensemble sur deux cases. */
    public function testCreatingABlockOverMoreCoLocatedReservationsThanSessionsIsRefused(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 4);
        $t2 = $this->createTeam($club, $season, 'U9F2', 4);
        $venue = $this->createVenue($club, $season, 'Platane');
        $this->reservePair($club, $season, [$t1, $t2], $venue, 1);
        $this->reservePair($club, $season, [$t1, $t2], $venue, 2);
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];
        $plan = $this->seasonPlanByUser[$user->getId()];
        $body = static fn (int $k): string => json_encode(['schedulePlanId' => $plan, 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => $k], \JSON_THROW_ON_ERROR);

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, $body(1));
        self::assertResponseStatusCodeSame(422);

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $headers, $body(2));
        self::assertResponseStatusCodeSame(201);
    }

    public function testNonManagementWriteRefused(): void
    {
        [$club, , $season] = $this->createClubUser('a');
        $t1 = $this->createTeam($club, $season, 'U9F1', 2);
        $t2 = $this->createTeam($club, $season, 'U9F2', 2);
        $member = $this->createMember($club, 'member');

        $this->client->request('POST', '/api/shared_training_blocks', [], [], $this->authHeaders($member) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $season->getId()), 'teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @param list<Team> $teams */
    private function postBlock(User $user, array $teams, int $commonSessions): string
    {
        $this->client->request('POST', '/api/shared_training_blocks', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'schedulePlanId' => $this->seasonPlanByUser[$user->getId()], 'teamIds' => array_map(static fn (Team $t): string => $t->getId(), $teams), 'commonSessions' => $commonSessions,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        return (string) $this->responseData()['id'];
    }

    /** @param list<Team> $teams */
    private function putBlock(User $user, string $id, array $teams, int $commonSessions): void
    {
        $this->client->request('PUT', '/api/shared_training_blocks/' . $id, [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamIds' => array_map(static fn (Team $t): string => $t->getId(), $teams), 'commonSessions' => $commonSessions,
        ], \JSON_THROW_ON_ERROR));
    }

    /** @param list<Team> $teams */
    private function reservePair(Club $club, Season $season, array $teams, Venue $venue, int $dayOfWeek): void
    {
        $this->scopeGucToClub($club->getId());
        foreach ($teams as $team) {
            $reservation = (new Reservation)
                ->setClubId($club->getId())
                ->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
                ->setTeamId($team->getId())
                ->setVenueId($venue->getId())
                ->setDayOfWeek($dayOfWeek)
                ->setStartTime(new DateTimeImmutable('1970-01-01 18:00:00'))
                ->setDurationMinutes(90);
            $this->em->persist($reservation);
        }
        $this->em->flush();
    }

    private function periodPlan(Club $club, Season $season): SchedulePlan
    {
        $this->scopeGucToClub($club->getId());
        $plan = (new SchedulePlan)
            ->setClubId($club->getId())
            ->setSeasonId($season->getId())
            ->setType(SchedulePlanType::HOLIDAY)
            ->setName('Vacances')
            ->setStartDate(new DateTimeImmutable('2025-10-20'))
            ->setEndDate(new DateTimeImmutable('2025-10-26'));
        $this->em->persist($plan);
        $this->em->flush();
        // Lot 4, PR 3a : un plan naît avec une ligne par équipe de sa saison (la porte, comme `provisionPeriodPlan`).
        SeasonPlanOf::id(self::getContainer(), $plan->getSeasonId());
        $this->em->flush();

        return $plan;
    }

    private function createTeam(Club $club, Season $season, string $name, int $sessionsPerWeek): Team
    {
        $this->scopeGucToClub($club->getId());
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
        $category->setClubId($club->getId());
        $category->setSportId($sport->getId());
        $category->setName('U9-' . uniqid('', true));
        $this->em->persist($category);

        $team = new Team;
        $team->setClubId($club->getId());
        $team->setSeasonId($season->getId());
        $team->setSportCategoryId($category->getId());
        $team->setPriorityTierId(3);
        $team->setName($name);
        $team->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => $sessionsPerWeek]]);
        $this->em->flush();

        return $team;
    }

    private function createVenue(Club $club, Season $season, string $name): Venue
    {
        $this->scopeGucToClub($club->getId());
        $venue = $this->newVenue($club->getId(), $season->getId(), $name);
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    /**
     * Pose une séance DÉJÀ PLACÉE liée au bloc : un créneau `schedule_slot_template` dont
     * `shared_training_block_id` cible le bloc (l'image de la cascade de suppression).
     */
    private function placeSession(Club $club, Season $season, string $blockId, Team $team, Venue $venue, int $dayOfWeek, string $startTime, int $durationMinutes): void
    {
        $this->scopeGucToClub($club->getId());
        $slot = (new ScheduleSlotTemplate)
            ->setClubId($club->getId())
            ->setSeasonId($season->getId())
            ->setScheduleId('00000000-0000-4000-8000-000000000001')
            ->setTeamId($team->getId())
            ->setVenueId($venue->getId())
            ->setDayOfWeek($dayOfWeek)
            ->setStartTime(new DateTimeImmutable('1970-01-01 ' . $startTime . ':00'))
            ->setDurationMinutes($durationMinutes)
            ->setSharedTrainingBlockId($blockId);
        $this->em->persist($slot);
        $this->em->flush();
    }

    private function createMember(Club $club, string $role): User
    {
        $hasher = self::getContainer()->get('security.user_password_hasher');
        $uid = uniqid($role, true);
        $user = new User;
        $user->setEmail($role . $uid . '@test.com');
        $user->setFirstName('N');
        $user->setLastName('Member');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);

        $this->scopeGucToClub($club->getId());
        $membership = new ClubUser;
        $membership->setClubId($club->getId());
        $membership->setUserId($user->getId());
        $membership->setRole($role);
        $membership->setIsActive(true);
        $this->em->persist($membership);
        $this->em->flush();

        return $user;
    }

    /**
     * @return array{0: Club, 1: User, 2: Season}
     */
    private function createClubUser(string $suffix): array
    {
        $uid = uniqid($suffix, true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('Club bloc ' . $suffix);
        $club->setSlug('club-bloc-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode(strtoupper(substr(md5($uid), 0, 3)) . strtoupper(substr(md5($uid), 3, 10)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('bloc' . $uid . '@test.com');
        $user->setFirstName('Bloc');
        $user->setLastName('User');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());

        $membership = new ClubUser;
        $membership->setClubId($club->getId());
        $membership->setUserId($user->getId());
        $membership->setRole('admin');
        $membership->setIsActive(true);
        $this->em->persist($membership);

        $season = new Season;
        $season->setClubId($club->getId());
        $startYear = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $season->setName((string) $startYear);
        $season->setStartDate(new DateTimeImmutable($startYear . '-08-01'));
        $season->setEndDate(new DateTimeImmutable(($startYear + 1) . '-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        $this->seasonPlanByUser[$user->getId()] = SeasonPlanOf::id(self::getContainer(), $season->getId());

        return [$club, $user, $season];
    }

    /**
     * @return array{HTTP_AUTHORIZATION: string}
     */
    private function authHeaders(User $user): array
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /** @return array<string, mixed> */
    private function responseData(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $data;
    }
}
