<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Coach;
use App\Entity\Constraint;
use App\Entity\PriorityTier;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Plans\PlanStates;
use App\Service\SeasonResolver;
use App\Tests\ChoosesPlanVersionTrait;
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
 * P4-269 — le radar « une personne à deux endroits » sur le planning d'entraînement
 * EN VIGUEUR, servi en lecture. Ouvert à tout membre actif (un Membre lit tout) et strictement
 * scopé au club appelant (§7.1 tenant : un club ne voit jamais les conflits d'un autre).
 */
#[Group('integration')]
final class TrainingPlacedConflictsApiTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    public function testManagerSeesTheLivePersonConflict(): void
    {
        [, $userA, $ctxA] = $this->createClubWithConflict('a');

        $this->client->request('GET', '/api/training/placed-conflicts', [], [], $this->authHeaders($userA));
        self::assertResponseStatusCodeSame(200);

        $data = $this->responseData();
        self::assertTrue($data['seasonPlanChosen']);
        self::assertCount(1, $data['conflicts']);
        self::assertSame($ctxA['coach'], $data['conflicts'][0]['personId']);
        self::assertSame(2, $data['conflicts'][0]['dayOfWeek']);
        self::assertArrayHasKey('first', $data['conflicts'][0]);
        self::assertArrayHasKey('second', $data['conflicts'][0]);
    }

    /**
     * Un Membre (non gestionnaire) LIT le radar comme le gestionnaire : un Membre voit tout, ne
     * modifie rien. Inversion de l'ancien « 403 non-gestionnaire ». L'absence d'effet de bord de
     * cette lecture est prouvée par `MemberReadsAreSideEffectFreeTest`.
     */
    public function testANonManagerReadsTheLivePersonConflict(): void
    {
        [$clubA, , $ctxA] = $this->createClubWithConflict('perm');
        $member = $this->createMember($clubA, 'member');

        $this->client->request('GET', '/api/training/placed-conflicts', [], [], $this->authHeaders($member));
        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertCount(1, $data['conflicts'], 'le Membre voit le même conflit que le gestionnaire');
        self::assertSame($ctxA['coach'], $data['conflicts'][0]['personId']);
    }

    public function testAnotherClubsConflictNeverLeaks(): void
    {
        // Club A a un conflit ; club B n'a rien. B ne voit jamais celui de A.
        $this->createClubWithConflict('leaka');
        [, $userB] = $this->createClubWithConflict('leakb', withConflict: false);

        $this->client->request('GET', '/api/training/placed-conflicts', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseData()['conflicts']);
    }

    /** `absences` est toujours là : le front lit la clé sans repli, même sans rien à dire. */
    public function testAbsencesAreAlwaysInTheResponse(): void
    {
        [, $user] = $this->createClubWithConflict('shape', withConflict: false);

        $this->client->request('GET', '/api/training/placed-conflicts', [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(200);

        self::assertSame([], $this->responseData()['absences']);
    }

    /**
     * Lot 12 : `scheduleId` donné, les conflits sont ceux de CETTE version. La version de travail a déplacé la séance
     * d'U11M1 au mercredi : Anna n'y est plus à deux endroits, alors que la version en vigueur garde son conflit. Le
     * détail par version (travail, période, règles, groupes) : `PlacedSessionPersonConflictDetectorTest`, cas du lot 12.
     */
    public function testConflictsAreThoseOfTheRequestedVersion(): void
    {
        [$club, $user] = $this->createClubWithConflict('same');
        $seasonId = (string) $this->em->getRepository(Season::class)->findOneBy(['clubId' => $club->getId()])?->getId();
        $work = (new Schedule)->setClubId($club->getId())->setSeasonId($seasonId)->setName('Travail')->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($work);
        $this->em->flush();
        foreach ([2 => ['U13F', 'Gymnase A'], 3 => ['U11M1', 'Gymnase B']] as $day => [$teamName, $venueName]) {
            $team = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $club->getId(), 'name' => $teamName]);
            $venue = $this->em->getRepository(Venue::class)->findOneBy(['clubId' => $club->getId(), 'name' => $venueName]);
            self::assertInstanceOf(Team::class, $team);
            self::assertInstanceOf(Venue::class, $venue);
            $this->em->persist((new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($seasonId)->setScheduleId($work->getId())
                ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek($day)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        }
        $this->em->flush();

        $this->client->request('GET', '/api/training/placed-conflicts', [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $this->responseData()['conflicts'], 'témoin : la version en vigueur garde son conflit');

        $this->client->request('GET', '/api/training/placed-conflicts?scheduleId=' . $work->getId(), [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseData()['conflicts'], 'la version demandée n\'a plus de chevauchement');
    }

    /**
     * `scheduleId` donné : les absences sont celles de cette version (les conflits aussi, voir le cas précédent). Une
     * version de travail du planning de saison lit les règles permanentes de travail du plan (lot 12) : l'indisponibilité
     * saisie après le choix de la version en vigueur y marque la séance. Le pendant sur la version en vigueur :
     * `testOnTheVersionInForceAnAbsenceEnteredSinceTheValidationWaitsForIt`.
     */
    public function testAbsencesAreComputedOnTheRequestedVersion(): void
    {
        [$club, $user, $ctx] = $this->createClubWithConflict('work', withConflict: false);
        $seasonId = (string) $this->em->getRepository(Season::class)->findOneBy(['clubId' => $club->getId()])?->getId();
        $team = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $club->getId(), 'name' => 'U13F']);
        $venue = $this->em->getRepository(Venue::class)->findOneBy(['clubId' => $club->getId(), 'name' => 'Gymnase A']);
        self::assertInstanceOf(Team::class, $team);
        self::assertInstanceOf(Venue::class, $venue);

        $constraint = new Constraint;
        $constraint->setClubId($club->getId())->setSeasonId($seasonId)->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $seasonId));
        $constraint->setName('Indisponibilité')->setScope(ConstraintScope::COACH)->setScopeTargetId($ctx['coach']);
        $constraint->setFamily(ConstraintFamily::COACH_AVAILABILITY)->setRuleType(RuleIntensity::HARD);
        $constraint->setConfig(['unavailableDays' => [2]]);
        $constraint->setIsActive(true);
        $this->em->persist($constraint);

        $work = (new Schedule)->setClubId($club->getId())->setSeasonId($seasonId)->setName('Travail')->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($work);
        $this->em->flush();
        $this->em->persist((new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($seasonId)->setScheduleId($work->getId())
            ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        $this->em->flush();

        $this->client->request('GET', '/api/training/placed-conflicts?scheduleId=' . $work->getId(), [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertSame([[
            'scheduleId' => $work->getId(),
            'dayOfWeek' => 2,
            'startTime' => '18:00',
            'venueName' => 'Gymnase A',
            'teamNames' => ['U13F'],
            'coachNames' => ['Anna Dupont'],
        ]], $data['absences']);
        self::assertSame([], $data['conflicts']);

        // TÉMOIN : sans paramètre, la version pointée n'a aucune séance.
        $this->client->request('GET', '/api/training/placed-conflicts', [], [], $this->authHeaders($user));
        self::assertSame([], $this->responseData()['absences']);
    }

    /**
     * Lot 12 : sur la version EN VIGUEUR, les absences sont celles des règles validées — une indisponibilité saisie
     * depuis la validation ne marque aucune séance tant qu'elle n'est pas adoptée, puis la marque. Le pendant, sur une
     * version de travail du planning de saison (ses règles permanentes de travail) :
     * `testAbsencesAreComputedOnTheRequestedVersion`.
     */
    public function testOnTheVersionInForceAnAbsenceEnteredSinceTheValidationWaitsForIt(): void
    {
        [$club, $user, $ctx] = $this->createClubWithConflict('force', withConflict: false);
        $seasonId = (string) $this->em->getRepository(Season::class)->findOneBy(['clubId' => $club->getId()])?->getId();
        $planId = SeasonPlanOf::id(self::getContainer(), $seasonId);
        $inForce = $this->em->getRepository(Schedule::class)->findOneBy(['clubId' => $club->getId()]);
        self::assertInstanceOf(Schedule::class, $inForce);
        $sessions = [2 => ['U13F', 'Gymnase A'], 3 => ['U11M1', 'Gymnase B']];
        foreach ($sessions as $day => [$teamName, $venueName]) {
            $team = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $club->getId(), 'name' => $teamName]);
            $venue = $this->em->getRepository(Venue::class)->findOneBy(['clubId' => $club->getId(), 'name' => $venueName]);
            self::assertInstanceOf(Team::class, $team);
            self::assertInstanceOf(Venue::class, $venue);
            $this->em->persist((new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($seasonId)->setScheduleId($inForce->getId())
                ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek($day)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        }
        $unavailable = function (int $day) use ($club, $seasonId, $planId, $ctx): void {
            $constraint = (new Constraint)->setClubId($club->getId())->setSeasonId($seasonId)->setSchedulePlanId($planId)
                ->setName('Indisponibilité ' . $day)->setScope(ConstraintScope::COACH)->setScopeTargetId($ctx['coach'])
                ->setFamily(ConstraintFamily::COACH_AVAILABILITY)->setRuleType(RuleIntensity::HARD)
                ->setConfig(['unavailableDays' => [$day]])->setIsActive(true);
            $this->em->persist($constraint);
            $this->em->flush();
        };
        $validate = function () use ($inForce, $planId): void {
            $states = self::getContainer()->get(PlanStates::class);
            $states->store($inForce, $states->capture($planId));
        };
        $absentDays = function () use ($user): array {
            $this->client->request('GET', '/api/training/placed-conflicts', [], [], $this->authHeaders($user));
            self::assertResponseStatusCodeSame(200);

            return array_map(static fn (array $absence): int => $absence['dayOfWeek'], $this->responseData()['absences']);
        };

        $unavailable(2);
        $validate();
        $unavailable(3);

        self::assertSame([2], $absentDays(), 'l\'indisponibilité validée marque la séance du mardi ; celle du mercredi, saisie depuis, attend la validation');

        $validate();

        self::assertSame([2, 3], $absentDays(), 'adoptée, l\'indisponibilité du mercredi marque sa séance');
    }

    /**
     * Tenant, test d'abus : la version d'un autre club et une version inexistante répondent pareil, 404 ; un identifiant
     * mal formé aussi, jamais 500. Depuis le lot 12 PR 3, les trois listes (conflits, relais, absences) se lisent sur la
     * version demandée : ce refus est la seule porte, d'où le gate (step `Blocking suite`, méthode seule en `phase1`).
     */
    #[Group('phase1')]
    public function testAVersionOfAnotherClubOrUnknownIs404(): void
    {
        [$clubA] = $this->createClubWithConflict('admin');
        [, $userB] = $this->createClubWithConflict('other', withConflict: false);
        $this->scopeGucToClub($clubA->getId());
        $foreign = $this->em->getRepository(Schedule::class)->findOneBy(['clubId' => $clubA->getId()]);
        self::assertInstanceOf(Schedule::class, $foreign);
        $foreignId = $foreign->getId();

        $this->client->request('GET', '/api/training/placed-conflicts?scheduleId=' . $foreignId, [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(404);
        $foreignBody = (string) $this->client->getResponse()->getContent();

        $this->client->request('GET', '/api/training/placed-conflicts?scheduleId=99999999-9999-4999-8999-999999999999', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(404);
        self::assertSame((string) $this->client->getResponse()->getContent(), $foreignBody, 'même réponse : aucun oracle sur l\'existence');

        $this->client->request('GET', '/api/training/placed-conflicts?scheduleId=pas-un-uuid', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(404);
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * A club whose in-effect season plan places two overlapping sessions in two gyms,
     * both coached by the same person → exactly one person conflict (unless withConflict
     * is false, in which case no session is placed).
     *
     * @return array{0: Club, 1: User, 2: array{coach: string}}
     */
    private function createClubWithConflict(string $suffix, bool $withConflict = true): array
    {
        $uid = uniqid($suffix, true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('Club ' . $suffix);
        $club->setSlug('tpc-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('tpc' . $uid . '@test.com');
        $user->setFirstName('Tpc');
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

        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName((string) $year);
        $season->setStartDate(new DateTimeImmutable($year . '-08-01'));
        $season->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();

        $schedule = $this->settleSeasonPlan($season);

        $coachId = $this->buildConflictData($club->getId(), $season->getId(), $schedule->getId(), $withConflict);

        return [$club, $user, ['coach' => $coachId]];
    }

    private function buildConflictData(string $clubId, string $seasonId, string $scheduleId, bool $withConflict): string
    {
        $sport = (new Sport)->setName('Basketball')->setSlug('bball-' . uniqid('', true))->setIsActive(true);
        $this->em->persist($sport);
        $this->em->flush();
        $category = (new SportCategory)->setClubId($clubId)->setSportId($sport->getId())->setName('U11')->setIsCustom(false)->setSortOrder(0);
        $this->em->persist($category);
        $this->em->flush();
        $tier = $this->em->getRepository(PriorityTier::class)->find(1);
        if (!$tier instanceof PriorityTier) {
            $tier = (new PriorityTier)->setId(1)->setLabel('S')->setName('Senior')->setColor('#FF0000')->setOrToolsWeight(100)->setDefaultMinSessions(2);
            $this->em->persist($tier);
            $this->em->flush();
        }

        $teamIds = [];
        foreach (['U13F', 'U11M1'] as $name) {
            $team = (new Team)->setClubId($clubId)->setSeasonId($seasonId)->setSportCategoryId($category->getId())->setPriorityTierId($tier->getId())->setName($name);
            $this->em->persist($team);
            $this->em->flush();
            self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
            $this->em->flush();
            $teamIds[] = $team->getId();
        }
        $gymIds = [];
        foreach (['Gymnase A', 'Gymnase B'] as $name) {
            $venue = $this->newVenue($clubId, $seasonId, $name);
            $this->em->persist($venue);
            $this->em->flush();
            $gymIds[] = $venue->getId();
        }
        $coach = $this->newCoach($clubId, $seasonId, 'Anna', 'Dupont');
        $this->em->persist($coach);
        $this->em->flush();

        foreach ($teamIds as $teamId) {
            $link = (new TeamCoach)->setClubId($clubId)->setSeasonId($seasonId)->setTeamId($teamId)->setCoachId($coach->getId())->setRole(TeamCoachRole::MAIN);
            $this->em->persist($link);
        }
        $this->em->flush();

        if ($withConflict) {
            foreach ([[$teamIds[0], $gymIds[0]], [$teamIds[1], $gymIds[1]]] as [$teamId, $venueId]) {
                $slot = (new ScheduleSlotTemplate)
                    ->setClubId($clubId)
                    ->setSeasonId($seasonId)
                    ->setScheduleId($scheduleId)
                    ->setTeamId($teamId)
                    ->setVenueId($venueId)
                    ->setDayOfWeek(2)
                    ->setStartTime(new DateTimeImmutable('18:00'))
                    ->setDurationMinutes(90);
                $this->em->persist($slot);
            }
            $this->em->flush();
        }

        return $coach->getId();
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
     * @return array{HTTP_AUTHORIZATION: string}
     */
    private function authHeaders(User $user): array
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }

    /** @return array<string, mixed> */
    private function responseData(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $data;
    }
}
