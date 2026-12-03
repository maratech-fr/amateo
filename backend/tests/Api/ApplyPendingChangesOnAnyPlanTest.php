<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\CalendarEntry;
use App\Entity\Coach;
use App\Entity\Constraint;
use App\Entity\Schedule;
use App\Entity\SchedulePlan;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\LockLevel;
use App\Enum\RuleIntensity;
use App\Enum\SchedulePlanType;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Repository\ImplicitRuleSettingRepository;
use App\Service\EngineClient;
use App\Service\RequestIdContext;
use App\Service\SchedulePlanProvisioner;
use App\Tests\LoadsVersionDecorTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Promesse (lot 12, PR 2, lignes 10 et 13 du plan) : le bandeau « à revoir » vaut pour tout planning. `pending-changes`
 * dit ce qui est à revoir (`review` : la structure si le plan est marqué, sinon les réglages d'une saison validée) et
 * quel geste est ouvert (`canApply`, `canRework`) ; « Ne pas retravailler le planning » (`apply-pending-changes`) passe
 * sur une période validée comme sur un plan en préparation : les séances de l'ancien coach principal passent au
 * nouveau, la marque s'éteint, et l'empreinte de la version devient celle du plan — sauf si des réglages attendent
 * (« périmé » reste dit, seules les lignes de coach de l'entrée figée changent).
 *
 * Les refus (autre club, Membre, saison archivée, copie de travail, rien en attente) : `Api/ApplyPendingChangesGuardsTest`.
 * La règle « quelles séances changent de coach » : `Integration/Plans/SessionCoachesTest`. Le scénario du geste sur la
 * saison : `features/valider-des-modifications-sans-regenerer.feature`.
 */
#[Group('integration')]
final class ApplyPendingChangesOnAnyPlanTest extends WebTestCase
{
    use LoadsVersionDecorTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /** Période validée : marquée, elle est « structure » et les deux gestes sont ouverts ; sans marque ni écart, rien à revoir. */
    public function testAValidatedPeriodIsToReviewOnlyOnceMarked(): void
    {
        ['planId' => $planId] = $this->periodWithItsEntry();
        $version = $this->loadVersionOf($planId);
        $this->inForceAndLoaded($version);

        self::assertSame(['review' => null, 'canApply' => false, 'canRework' => true], $this->reviewOf($planId), 'sans marque ni écart : rien à revoir, « Retravailler » reste ouvert');

        $this->mark($planId);

        self::assertSame(['review' => 'structure', 'canApply' => true, 'canRework' => true], $this->reviewOf($planId), 'marquée : la structure est à revoir, les deux gestes sont ouverts');
    }

    /** Plan en préparation (aucune version en vigueur) marqué : à revoir, « Ne pas retravailler » ouvert, « Retravailler » fermé. */
    public function testAPreparationMarkedIsToReviewWithoutRework(): void
    {
        ['planId' => $planId] = $this->periodWithItsEntry();
        $version = $this->loadVersionOf($planId);
        $this->makeLoaded($version);
        $this->mark($planId);

        self::assertSame(['review' => 'structure', 'canApply' => true, 'canRework' => false], $this->reviewOf($planId));
    }

    /** Saison validée dont un réglage a changé : « réglages » ; une copie de travail ouverte ferme les deux gestes et éteint la revue. */
    public function testAValidatedSeasonWithASettingChangedIsToReviewUntilAWorkCopyOpens(): void
    {
        $team = $this->loadTeam('SM1');
        // Le gymnase de la séance existe avant la version : seul le réglage change depuis, la structure non.
        $venue = $this->loadVenue('Gymnase Nord');
        $version = $this->loadVersionOf($this->soclePlanId);
        $this->inForceAndLoaded($version);
        $this->session($version, $team, null, $venue);
        $this->loadTeamRule($team, '19:00');

        self::assertSame(['review' => 'settings', 'canApply' => true, 'canRework' => true], $this->reviewOf($this->soclePlanId), 'un réglage changé depuis la validation : à revoir');

        $this->call('POST', '/api/schedules/' . $version->getId() . '/rework');
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), 'décor : « Retravailler » — corps : ' . $this->client->getResponse()->getContent());

        self::assertSame(['review' => null, 'canApply' => false, 'canRework' => false], $this->reviewOf($this->soclePlanId), 'copie de travail ouverte : ni revue, ni geste');
    }

    /**
     * Période validée, marquée, coach principal changé, aucun réglage en attente : le geste passe, la séance de l'ancien
     * coach passe au nouveau, la marque s'éteint et l'empreinte de la version devient celle du plan (« périmé » ne revient pas).
     */
    public function testApplyingOnAMarkedPeriodAlignsTheCoachClearsTheMarkAndTakesThePlansFingerprint(): void
    {
        ['planId' => $planId] = $this->periodWithItsEntry();
        $team = $this->loadTeam('U13M1');
        $alix = $this->coach('Alix', 'Ancien');
        $link = $this->link($team, $alix);
        $version = $this->loadVersionOf($planId);
        $this->withReference($version, $team, $alix, $link);
        $this->inForceAndLoaded($version);
        $session = $this->session($version, $team, $alix);
        $bao = $this->replaceMain($link, 'Bao', 'Nouveau');
        $this->mark($planId);

        $this->call('GET', '/api/schedule_plans/' . $planId . '/pending-impact');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'l\'annonce : ' . $this->client->getResponse()->getContent());
        $announced = $this->decoded();
        self::assertSame([['teamId' => $team->getId(), 'teamName' => 'U13M1', 'coachId' => $bao->getId(), 'coachName' => 'Bao Nouveau', 'sessions' => 1]], $announced['coachChanges'] ?? null, 'l\'annonce compte la séance qui change de coach');
        $this->call('POST', '/api/schedule_plans/' . $planId . '/apply-pending-changes', ['confirmChanges' => $announced['changesToken'] ?? null]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'ne pas retravailler une période : ' . $this->client->getResponse()->getContent());
        self::assertSame($bao->getId(), $this->loadScalar('SELECT coach_id FROM schedule_slot_template WHERE id = ?', [$session->getId()]), 'la séance d\'Alix est tenue par Bao');
        self::assertNull($this->loadScalar('SELECT structure_changed_at FROM schedule_plan WHERE id = ?', [$planId]), 'la marque s\'éteint');
        $this->scopeGucToClub($this->clubId);
        $planHash = self::getContainer()->get(SchedulePlanProvisioner::class)->structureHashOfPlan($planId);
        self::assertNotNull($planHash, 'témoin : le plan a une empreinte');
        self::assertSame($planHash, $this->loadScalar('SELECT snapshot_hash FROM schedule WHERE id = ?', [$version->getId()]), 'aucun réglage en attente : l\'empreinte de la version devient celle du plan');
    }

    /**
     * Plan en préparation, marqué, coach principal changé, un réglage de la période en attente : le geste passe, la séance
     * passe au nouveau coach, la marque s'éteint ; l'empreinte reste (« périmé » reste dit) et seules les lignes de coach de
     * l'entrée figée sont rafraîchies.
     */
    public function testApplyingOnAPreparationWithUnsavedSettingsKeepsTheFingerprintAndRefreshesOnlyTheCoachLines(): void
    {
        ['planId' => $planId] = $this->periodWithItsEntry();
        $team = $this->loadTeam('U13M1');
        $alix = $this->coach('Alix', 'Ancien');
        $link = $this->link($team, $alix);
        $version = $this->loadVersionOf($planId);
        $this->withReference($version, $team, $alix, $link);
        $this->makeLoaded($version);
        $session = $this->session($version, $team, $alix);
        $this->periodRule($planId);
        $bao = $this->replaceMain($link, 'Bao', 'Nouveau');
        $this->mark($planId);
        $this->call('GET', '/api/schedule_plans/' . $planId . '/structure-hash');
        self::assertTrue($this->decoded()['unsavedSettings'] ?? null, 'témoin : un réglage de la période attend');

        $this->call('GET', '/api/schedule_plans/' . $planId . '/pending-impact');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'l\'annonce : ' . $this->client->getResponse()->getContent());
        $this->call('POST', '/api/schedule_plans/' . $planId . '/apply-pending-changes', ['confirmChanges' => $this->decoded()['changesToken'] ?? null]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'ne pas retravailler un plan en préparation : ' . $this->client->getResponse()->getContent());
        self::assertSame($bao->getId(), $this->loadScalar('SELECT coach_id FROM schedule_slot_template WHERE id = ?', [$session->getId()]), 'la séance d\'Alix est tenue par Bao');
        self::assertNull($this->loadScalar('SELECT structure_changed_at FROM schedule_plan WHERE id = ?', [$planId]), 'la marque s\'éteint');
        self::assertSame('empreinte-de-la-generation', $this->loadScalar('SELECT snapshot_hash FROM schedule WHERE id = ?', [$version->getId()]), 'un réglage attend : l\'empreinte reste, « périmé » reste dit');
        $snapshot = json_decode((string) $this->loadScalar('SELECT snapshot_data FROM schedule WHERE id = ?', [$version->getId()]), true);
        self::assertIsArray($snapshot);
        $coachLines = array_values(array_filter($snapshot['constraints'] ?? [], static fn (array $line): bool => 'TEAM_COACH' === ($line['type'] ?? null)));
        self::assertSame([$bao->getId()], array_map(static fn (array $line): mixed => $line['metadata']['coachId'] ?? null, $coachLines), 'la référence de l\'entrée figée nomme désormais Bao');
        self::assertContains('témoin-de-la-generation', array_map(static fn (array $line): mixed => $line['id'] ?? null, $snapshot['constraints']), 'le reste de l\'entrée figée n\'est pas recalculé');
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
        $this->seedLoadClub('revoir-tout-plan');
    }

    /** @return array{entryId: string, planId: string} des vacances à venir et leur plan */
    private function periodWithItsEntry(): array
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

    /** La version pointée (en vigueur) et chargée de son plan. */
    private function inForceAndLoaded(Schedule $version): void
    {
        $this->scopeGucToClub($this->clubId);
        self::assertTrue(self::getContainer()->get(SchedulePlanProvisioner::class)->choose($version), 'témoin : la version se pointe');
        $this->makeLoaded($version);
    }

    /**
     * La marque « structure changée » du plan, posée en SQL (sa pose par les écritures de structure est prouvée ailleurs),
     * à la seconde comme l'écrivain réel (`StructureMark::mark`) : à la microseconde, elle tomberait après l'instant
     * (tronqué à la seconde) du geste rendu dans la même seconde, et ne s'éteindrait pas.
     */
    private function mark(string $planId): void
    {
        $this->scopeGucToClub($this->clubId);
        $this->em->getConnection()->executeStatement('UPDATE schedule_plan SET structure_changed_at = date_trunc(\'second\', now()) WHERE id = ?', [$planId]);
    }

    /** @return array{review: mixed, canApply: mixed, canRework: mixed} */
    private function reviewOf(string $planId): array
    {
        $this->call('GET', '/api/schedule_plans/' . $planId . '/pending-changes');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $body = $this->decoded();

        // `array_key_exists` et non `??` : un `review: null` rendu par le serveur se distingue d'une clé absente.
        $read = static fn (string $key): mixed => \array_key_exists($key, $body) ? $body[$key] : 'absent';

        return ['review' => $read('review'), 'canApply' => $read('canApply'), 'canRework' => $read('canRework')];
    }

    private function coach(string $firstName, string $lastName): Coach
    {
        $this->scopeGucToClub($this->clubId);
        $coach = $this->newCoach($this->clubId, $this->seasonId, $firstName, $lastName);
        $this->em->persist($coach);
        $this->em->flush();

        return $coach;
    }

    private function link(Team $team, Coach $coach): TeamCoach
    {
        $this->scopeGucToClub($this->clubId);
        $link = (new TeamCoach)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setTeamId($team->getId())->setCoachId($coach->getId())->setRole(TeamCoachRole::MAIN);
        $this->em->persist($link);
        $this->em->flush();

        return $link;
    }

    /** Le coach principal confié à un autre, sans rien valider (le lien est réécrit). */
    private function replaceMain(TeamCoach $link, string $firstName, string $lastName): Coach
    {
        $successor = $this->coach($firstName, $lastName);
        $this->em->getConnection()->executeStatement('UPDATE team_coach SET coach_id = ? WHERE id = ?', [$successor->getId(), $link->getId()]);
        $this->em->clear();

        return $successor;
    }

    /** L'entrée figée de la génération : une ligne témoin, la ligne de coach principal de l'équipe, et une empreinte. */
    private function withReference(Schedule $version, Team $team, Coach $coach, TeamCoach $link): void
    {
        $this->scopeGucToClub($this->clubId);
        $this->em->getConnection()->executeStatement('UPDATE schedule SET snapshot_data = ?, snapshot_hash = ? WHERE id = ?', [
            json_encode(['constraints' => [
                ['id' => 'témoin-de-la-generation', 'teamId' => $team->getId(), 'type' => 'TEAM_MIN_START', 'value' => '17:00'],
                ['id' => 'team-coach:' . $link->getId(), 'teamId' => $team->getId(), 'type' => 'TEAM_COACH', 'value' => $coach->getId(),
                    'metadata' => ['coachId' => $coach->getId(), 'role' => TeamCoachRole::MAIN->value]],
            ]], \JSON_THROW_ON_ERROR),
            'empreinte-de-la-generation',
            $version->getId(),
        ]);
    }

    private function session(Schedule $version, Team $team, ?Coach $coach, ?Venue $venue = null): ScheduleSlotTemplate
    {
        $venue ??= $this->loadVenue('Gymnase Nord ' . uniqid());
        $this->scopeGucToClub($this->clubId);
        $session = (new ScheduleSlotTemplate)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setScheduleId($version->getId())
            ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek(1)
            ->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)->setLockLevel(LockLevel::NONE)->setCoachId($coach?->getId());
        $this->em->persist($session);
        $this->em->flush();

        return $session;
    }

    /** Un réglage de la période ajouté depuis la génération (« Pas le dimanche ») : des réglages attendent. */
    private function periodRule(string $planId): void
    {
        $this->scopeGucToClub($this->clubId);
        $this->em->persist((new Constraint)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setSchedulePlanId($planId)->setName('Pas le dimanche')
            ->setScope(ConstraintScope::CLUB)->setFamily(ConstraintFamily::DAY)->setRuleType(RuleIntensity::HARD)->setConfig(['forbiddenDays' => [7]])->setIsActive(true));
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($this->seasonId);
        $this->em->flush();
    }

    /** @param array<string, mixed> $body */
    private function call(string $method, string $url, array $body = []): void
    {
        $this->client->request($method, $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], 'GET' === $method ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function decoded(): array
    {
        $decoded = json_decode($this->client->getResponse()->getContent() ?: '{}', true);

        return \is_array($decoded) ? $decoded : [];
    }
}
