<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\CalendarEntry;
use App\Entity\Schedule;
use App\Entity\SchedulePlan;
use App\Entity\Season;
use App\Entity\TeamCoach;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\SchedulePlanType;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Plans\PlanStates;
use App\Repository\ImplicitRuleSettingRepository;
use App\Service\EngineClient;
use App\Service\RequestIdContext;
use App\Service\SchedulePlanProvisioner;
use App\Tests\LoadsVersionDecorTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Promesse (lot 12, PR 2, ligne 33 du plan) : « Ne pas retravailler le planning » écrit la version d'un plan sous le
 * verrou de ce plan — la clé de la saison (`schedule-plan-link:season:<saison>`) pour le planning de saison, la clé de
 * la saison PUIS celle de l'entrée de calendrier (`schedule-plan-link:<entrée>`) pour une période. Tant qu'un autre
 * geste tient l'une d'elles, rien n'est écrit ; relâchée, le même geste passe.
 *
 * Patron du verrou tenu par une seconde connexion : `Api/LoadVersionTakesPlanScopeLockTest`. Les versions sont semées
 * sans `linkSchedule` (sous DAMA, la session du test garderait la clé jusqu'à la fin) ; `pg_try_advisory_lock` le
 * vérifie au lieu d'attendre ; `lock_timeout` court change l'attente du geste en échec. Hors portée : « la reprise
 * relit l'état » (une copie de travail née pendant l'attente) — une seule connexion applicative sous DAMA ne peut pas
 * écrire pendant que la requête attend.
 */
#[Group('integration')]
final class ApplyPendingChangesTakesPlanScopeLockTest extends WebTestCase
{
    use LoadsVersionDecorTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /** Planning de saison : la clé de la saison tenue, le geste ne passe pas et n'écrit rien ; relâchée, il passe. */
    public function testApplyingOnTheSeasonPlanWaitsForTheSeasonKey(): void
    {
        $version = $this->inForceWithAPendingCoachChange($this->soclePlanId);
        $token = $this->tokenOf($this->soclePlanId);
        $copy = $this->copyOf($version);

        $this->applyWhileHeld($this->soclePlanId, $token, 'schedule-plan-link:season:' . $this->seasonId);

        self::assertNotSame(200, $this->client->getResponse()->getStatusCode(), 'clé de la saison tenue : le geste ne passe pas');
        self::assertSame($copy, $this->copyOf($version), 'la copie de la version n\'est pas écrite');

        $this->apply($this->soclePlanId, $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'témoin, clé relâchée : ' . $this->client->getResponse()->getContent());
    }

    /** Période : la clé de la saison tenue, le geste ne passe pas et n'écrit rien ; relâchée, il passe. */
    public function testApplyingOnAPeriodWaitsForTheSeasonKey(): void
    {
        ['planId' => $planId] = $this->periodPlanWithItsEntry();
        $version = $this->inForceWithAPendingCoachChange($planId);
        $this->mark($planId);
        $token = $this->tokenOf($planId);
        $copy = $this->copyOf($version);

        $this->applyWhileHeld($planId, $token, 'schedule-plan-link:season:' . $this->seasonId);

        self::assertNotSame(200, $this->client->getResponse()->getStatusCode(), 'clé de la saison tenue : le geste ne passe pas');
        self::assertSame($copy, $this->copyOf($version), 'la copie de la version n\'est pas écrite');
        self::assertNotNull($this->loadScalar('SELECT structure_changed_at FROM schedule_plan WHERE id = ?', [$planId]), 'la marque reste');

        $this->apply($planId, $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'témoin, clé relâchée — le refus n\'était pas celui d\'un plan de période : ' . $this->client->getResponse()->getContent());
    }

    /** Période : la clé de son entrée de calendrier tenue, le geste ne passe pas ; relâchée, il passe et la marque s'éteint. */
    public function testApplyingOnAPeriodWaitsForTheKeyOfItsCalendarEntry(): void
    {
        ['entryId' => $entryId, 'planId' => $planId] = $this->periodPlanWithItsEntry();
        $version = $this->inForceWithAPendingCoachChange($planId);
        $this->mark($planId);
        $token = $this->tokenOf($planId);
        $copy = $this->copyOf($version);

        $this->applyWhileHeld($planId, $token, 'schedule-plan-link:' . $entryId);

        self::assertNotSame(200, $this->client->getResponse()->getStatusCode(), 'clé de l\'entrée tenue : le geste ne passe pas');
        self::assertSame($copy, $this->copyOf($version), 'la copie de la version n\'est pas écrite');

        $this->apply($planId, $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'témoin, clé relâchée : ' . $this->client->getResponse()->getContent());
        self::assertNull($this->loadScalar('SELECT structure_changed_at FROM schedule_plan WHERE id = ?', [$planId]), 'la marque s\'éteint');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::getContainer()->set(EngineClient::class, new EngineClient(new MockHttpClient(static fn (): MockResponse => new MockResponse(
            '{"valid":true,"violations":[],"metrics":{"solver_version":"cp-sat","nb_variables":0,"nb_constraints":0,"wall_time_ms":0}}',
            ['http_code' => 200],
        )), new RequestIdContext));
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seedLoadClub('ne-pas-retravailler-verrou');
        $this->onASeasonWhoseKeyIsFree();
    }

    /**
     * Le décor du trait naît par `ensureSeasonPlanId`, qui prend la clé de sa saison : sous DAMA, la session du test la
     * garde jusqu'à la fin. Le test travaille donc sur une seconde saison du club (commencée après, elle est la saison en
     * cours), dont le plan naît par `ensureSeasonPlan`, sans verrou.
     */
    private function onASeasonWhoseKeyIsFree(): void
    {
        $this->scopeGucToClub($this->clubId);
        $season = (new Season)->setClubId($this->clubId)->setName('2026-2027 verrou')
            ->setStartDate(new DateTimeImmutable('2026-08-02'))->setEndDate(new DateTimeImmutable('2027-07-15'))->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        $this->seasonId = $season->getId();
        $this->soclePlanId = self::getContainer()->get(SchedulePlanProvisioner::class)->ensureSeasonPlan($season)->getId();
        $this->em->flush();
    }

    private function applyWhileHeld(string $planId, string $token, string $key): void
    {
        $conn = $this->em->getConnection();
        $blocker = DriverManager::getConnection($conn->getParams());
        try {
            self::assertTrue((bool) $blocker->fetchOne('SELECT pg_try_advisory_lock(hashtext(:k))', ['k' => $key]), 'décor : la seconde connexion tient ' . $key);
            $conn->executeStatement('SET lock_timeout = \'700ms\'');

            $this->apply($planId, $token);
        } finally {
            $this->release($conn, $blocker, $key);
        }
    }

    private function release(Connection $conn, Connection $blocker, string $key): void
    {
        $conn->executeStatement('RESET lock_timeout');
        $blocker->executeStatement('SELECT pg_advisory_unlock(hashtext(:k))', ['k' => $key]);
        $blocker->close();
    }

    /**
     * Une équipe dont Alix est le coach principal ; la version 1 du plan (semée sans `linkSchedule`), pointée et chargée,
     * porte sa copie ; puis le coach principal confié à Bao sans valider : du froid attend.
     */
    private function inForceWithAPendingCoachChange(string $planId): Schedule
    {
        $team = $this->loadTeam('SM1');
        $this->scopeGucToClub($this->clubId);
        $alix = $this->newCoach($this->clubId, $this->seasonId, 'Alix', 'Ancien');
        $this->em->persist($alix);
        $this->em->flush();
        $link = (new TeamCoach)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setTeamId($team->getId())->setCoachId($alix->getId())->setRole(TeamCoachRole::MAIN);
        $this->em->persist($link);
        $this->em->flush();

        $version = (new Schedule)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setName('V')
            ->setStatus(ScheduleStatus::COMPLETED)->setSchedulePlanId($planId)->setVersionNumber(1);
        $this->em->persist($version);
        $this->em->flush();
        $states = self::getContainer()->get(PlanStates::class);
        $states->store($version, $states->capture($planId));
        self::assertTrue(self::getContainer()->get(SchedulePlanProvisioner::class)->choose($version), 'témoin : la version 1 se pointe');
        $this->makeLoaded($version);

        $this->scopeGucToClub($this->clubId);
        $this->em->remove($link);
        $bao = $this->newCoach($this->clubId, $this->seasonId, 'Bao', 'Nouveau');
        $this->em->persist($bao);
        $this->em->flush();
        $this->em->persist((new TeamCoach)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setTeamId($team->getId())->setCoachId($bao->getId())->setRole(TeamCoachRole::MAIN));
        $this->em->flush();

        return $version;
    }

    /** @return array{entryId: string, planId: string} des vacances à venir et leur plan, semés sans prendre la clé de l'entrée */
    private function periodPlanWithItsEntry(): array
    {
        $this->scopeGucToClub($this->clubId);
        $entry = (new CalendarEntry)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setKind(CalendarEntryKind::PERIOD)
            ->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Vacances de Noël')
            ->setStartDate(new DateTimeImmutable('2026-12-19'))->setEndDate(new DateTimeImmutable('2027-01-03'));
        $this->em->persist($entry);
        $plan = (new SchedulePlan)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setType(SchedulePlanType::HOLIDAY)
            ->setName('Vacances de Noël')->setStartDate(new DateTimeImmutable('2026-12-19'))->setEndDate(new DateTimeImmutable('2027-01-03'))
            ->setCalendarEntryId($entry->getId());
        $this->em->persist($plan);
        $this->em->flush();
        // Un plan de période naît avec ses lignes de règle de bien-être (il ne suit pas le planning de saison).
        self::getContainer()->get(ImplicitRuleSettingRepository::class)->materializeForPlan($this->clubId, $this->seasonId, $plan->getId());
        self::getContainer()->get(PlanComposition::class)->ensureLines($this->seasonId);
        $this->em->flush();

        return ['entryId' => $entry->getId(), 'planId' => $plan->getId()];
    }

    private function mark(string $planId): void
    {
        $this->scopeGucToClub($this->clubId);
        $this->em->getConnection()->executeStatement('UPDATE schedule_plan SET structure_changed_at = date_trunc(\'second\', now()) WHERE id = ?', [$planId]);
    }

    private function tokenOf(string $planId): string
    {
        $this->client->request('GET', '/api/schedule_plans/' . $planId . '/pending-impact', [], [], $this->headers());
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'décor, l\'annonce : ' . $this->client->getResponse()->getContent());
        $token = json_decode((string) $this->client->getResponse()->getContent(), true)['changesToken'] ?? null;
        self::assertIsString($token, 'décor : l\'annonce rend un jeton');

        return $token;
    }

    private function apply(string $planId, string $token): void
    {
        $this->client->request('POST', '/api/schedule_plans/' . $planId . '/apply-pending-changes', [], [], $this->headers(), json_encode(['confirmChanges' => $token], \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    }

    /** @return array<mixed> la copie portée par la version */
    private function copyOf(Schedule $version): array
    {
        $this->scopeGucToClub($version->getClubId());
        $this->em->clear();

        return self::getContainer()->get(PlanStates::class)->of($version->getId())->toArray();
    }
}
