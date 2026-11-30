<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\Constraint;
use App\Entity\Schedule;
use App\Entity\ScheduleDiagnostic;
use App\Entity\Season;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Service\ScheduleDiagnosticsRecorder;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Promesse (chantier « bulle », PR 3b, ligne 28 du plan) : le diagnostic d'une version de période nomme la copie de la
 * règle que la période porte — retrouvée par (plan, règle d'origine), puisque le moteur ne connaît que l'identifiant
 * émis, celui de la règle d'origine —, même si la règle de saison a été renommée ou supprimée depuis : le lien du
 * diagnostic ouvre la règle de la période, jamais une règle de saison absente ou étrangère à la période.
 *
 * Jumeau, cité : `Integration/Service/ScheduleDiagnosticsRecorderTest::testTeamSuffixedConstraintIdIsNormalisedToTheEntityUuid`
 * (la coupe du suffixe `:teamId`, au planning de saison).
 */
#[Group('integration')]
final class PeriodDiagnosticNamesItsCopyTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesReferencedStructureTrait;
    use TenantGucTrait;

    private const string TEAM_ID = '22222222-2222-4222-8222-222222222222';

    private EntityManagerInterface $em;

    /** La règle de saison renommée après la naissance de la période : la cause nomme la copie de la période. */
    public function testTheCauseNamesThePeriodsCopyOnceTheSeasonRuleIsRenamed(): void
    {
        [$rule, $schedule, $copyId] = $this->periodVersionWithACopiedRule();
        $rule->setName('Pas le dimanche, renommée');
        $this->em->flush();

        $this->recordACauseOn($schedule, $rule->getId());

        self::assertSame($copyId, $this->storedCauseId($schedule));
    }

    /** La règle de saison supprimée après la naissance de la période : la cause nomme encore la copie de la période. */
    public function testTheCauseNamesThePeriodsCopyOnceTheSeasonRuleIsRemoved(): void
    {
        [$rule, $schedule, $copyId] = $this->periodVersionWithACopiedRule();
        $ruleId = $rule->getId();
        $this->em->remove($rule);
        $this->em->flush();

        $this->recordACauseOn($schedule, $ruleId);

        self::assertSame($copyId, $this->storedCauseId($schedule));
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * Une règle de tout le club au planning de saison, puis une fermeture née après elle (elle en porte la copie) et une
     * version terminée de la fermeture.
     *
     * @return array{0: Constraint, 1: Schedule, 2: string} la règle de saison, la version de la période, l'identifiant de la copie
     */
    private function periodVersionWithACopiedRule(): array
    {
        $uid = uniqid('', true);
        $club = (new Club)->setName('C ' . $uid)->setSlug('c-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')
            ->setOnboardingCompleted(true)->setFfbbClubCode('PDN' . strtoupper(substr(md5($uid), 0, 9)));
        $this->em->persist($club);
        $this->em->flush();
        $this->scopeGucToClub($club->getId());
        $season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        $this->em->flush();

        $rule = (new Constraint)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setName('Pas le dimanche')->setScope(ConstraintScope::CLUB)->setFamily(ConstraintFamily::DAY)
            ->setRuleType(RuleIntensity::HARD)->setConfig(['forbiddenDays' => [7]])->setIsActive(true);
        $this->ensureReferencedStructureOf($rule);
        $this->em->persist($rule);
        $entry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::CLOSURE)->setTitle('Fermeture de février')
            ->setStartDate(new DateTimeImmutable('2026-02-09'))->setEndDate(new DateTimeImmutable('2026-02-15'));
        $this->em->persist($entry);
        $this->em->flush();
        $schedule = (new Schedule)->setClubId($club->getId())->setSeasonId($season->getId())->setName('F')->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($schedule, $entry->getId());
        $this->em->flush();

        $copies = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM "constraint" WHERE schedule_plan_id = ?', [$schedule->getSchedulePlanId()]);
        self::assertCount(1, $copies, 'témoin : la fermeture, née après la règle, en porte la copie');
        self::assertNotSame($rule->getId(), $copies[0], 'témoin : la copie a son propre identifiant');

        return [$rule, $schedule, (string) $copies[0]];
    }

    /** Le moteur cite la règle par l'identifiant émis (celui d'origine), suffixé par équipe comme la demande l'a envoyé. */
    private function recordACauseOn(Schedule $schedule, string $emittedRuleId): void
    {
        $this->ensureTeamRow(self::TEAM_ID, $schedule->getClubId(), $schedule->getSeasonId());
        self::getContainer()->get(ScheduleDiagnosticsRecorder::class)->record($schedule, ['diagnostics' => [[
            'type' => 'session_below_effective_min',
            'severity' => 'WARNING',
            'teamId' => self::TEAM_ID,
            'message' => 'Une séance manque à cette équipe.',
            'causes' => [['kind' => 'day_forbidden', 'constraintId' => $emittedRuleId . ':' . self::TEAM_ID, 'label' => 'Jour interdit', 'count' => 1]],
            'openCandidates' => 0,
        ]]]);
        $this->em->flush();
    }

    private function storedCauseId(Schedule $schedule): mixed
    {
        $this->em->clear();
        $found = $this->em->getRepository(ScheduleDiagnostic::class)->findBy(['scheduleId' => $schedule->getId()]);
        self::assertCount(1, $found);

        return $found[0]->getCauses()[0]['constraintId'] ?? null;
    }
}
