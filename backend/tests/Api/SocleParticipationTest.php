<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\CalendarEntry;
use App\Entity\Schedule;
use App\Entity\Team;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ScheduleStatus;
use App\Plans\PlanComposition;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\Integration\Api\GenerationRefusesARecapBlockerTest;
use App\Tests\SeasonPlanOf;
use App\Tests\StrongDeletionDecorTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 6, PR 4, ligne 20 du plan) : un planning où aucune équipe, ou aucun gymnase, ne participe est voué à
 * l'échec ; le Récap le dit bloquant et les trois guichets de génération le refusent avant le moteur — `/generate` et
 * `/regenerate` pour le planning de saison, `/fill` pour une période : 422 `{error, blocker: true}`, rien en file, aucune
 * version créée. Témoin : une équipe recochée, le même guichet part.
 *
 * Trois cas : aucune équipe cochée au planning de saison ; aucun gymnase coché au planning de saison ; aucune équipe
 * cochée dans une période. Le patron du refus (motif du Récap, rien en file) : {@see GenerationRefusesARecapBlockerTest}.
 */
#[Group('integration')]
final class SocleParticipationTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use StrongDeletionDecorTrait;

    private KernelBrowser $client;

    private string $seasonPlanId;

    private Team $sm1;

    private Team $sf1;

    private Venue $nord;

    /** Aucune équipe cochée au planning de saison : le Récap bloque, `/generate` et `/regenerate` refusent ; une recochée, `/generate` part. */
    public function testNoTeamCheckedInTheSeasonPlanIsRefusedAtBothSeasonCounters(): void
    {
        $composition = self::getContainer()->get(PlanComposition::class);
        foreach ([$this->sm1, $this->sf1] as $team) {
            $composition->lineOf($this->seasonPlanId, $team->getId())->setParticipating(false);
        }
        $this->em()->flush();

        $this->assertTheRecapBlocks();
        $this->assertRefused('generate', $this->version(ScheduleStatus::DRAFT));
        $this->assertRefused('regenerate', $this->version(ScheduleStatus::COMPLETED));

        // Le noyau a redémarré avec les requêtes : la porte se relit sur le conteneur du moment.
        self::getContainer()->get(PlanComposition::class)->lineOf($this->seasonPlanId, $this->sm1->getId())->setParticipating(true);
        $this->em()->flush();
        $this->post('generate', $this->version(ScheduleStatus::DRAFT));
        self::assertSame(202, $this->client->getResponse()->getStatusCode(), 'témoin : une équipe recochée, la génération part : ' . $this->client->getResponse()->getContent());
    }

    /** Aucun gymnase coché au planning de saison : le Récap bloque, `/generate` et `/regenerate` refusent. */
    public function testNoVenueCheckedInTheSeasonPlanIsRefusedAtBothSeasonCounters(): void
    {
        $lines = self::getContainer()->get(PlanComposition::class)->venuesOf($this->seasonPlanId);
        self::assertArrayHasKey($this->nord->getId(), $lines, 'le Gymnase Nord a sa ligne au planning de saison');
        $lines[$this->nord->getId()]->setParticipating(false);
        $this->em()->flush();

        $this->assertTheRecapBlocks();
        $this->assertRefused('generate', $this->version(ScheduleStatus::DRAFT));
        $this->assertRefused('regenerate', $this->version(ScheduleStatus::COMPLETED));
    }

    /** Aucune équipe cochée dans une période : `/fill` refuse, aucune version n'est créée. */
    public function testNoTeamCheckedInAPeriodIsRefusedWhenFilling(): void
    {
        $this->settleSeasonPlan($this->season);
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setTitle('Fermeture')
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::CLOSURE)
            ->setStartDate(new DateTimeImmutable($this->season->getStartDate()->format('Y') . '-10-19'))
            ->setEndDate(new DateTimeImmutable($this->season->getStartDate()->format('Y') . '-11-01'));
        $this->em()->persist($entry);
        $this->em()->flush();
        $source = (new Schedule)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setName('Fermeture')->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($source, $entry->getId());
        $this->em()->flush();
        $planId = $source->getSchedulePlanId();
        $composition = self::getContainer()->get(PlanComposition::class);
        foreach ([$this->sm1, $this->sf1] as $team) {
            $composition->lineOf($planId, $team->getId())->setParticipating(false);
        }
        $this->em()->flush();

        $this->assertRefused('fill', $source, $planId);
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->seedDeletionClub('coches-guichets');
        $this->seasonPlanId = SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $this->sm1 = $this->deletionTeam('SM1');
        $this->sf1 = $this->deletionTeam('SF1');
        $this->nord = $this->deletionVenue('Gymnase Nord');
        foreach ([1, 2, 3, 4] as $day) {
            $this->em()->persist((new VenueTrainingSlot)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId($this->seasonPlanId)
                ->setVenueId($this->nord->getId())->setDayOfWeek($day)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)->setCapacity(2));
        }
        $this->em()->flush();
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());
    }

    private function version(ScheduleStatus $status): Schedule
    {
        $schedule = (new Schedule)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setName('Version')->setStatus($status);
        $this->linkSeededSchedule($schedule);
        $this->em()->flush();

        return $schedule;
    }

    private function post(string $counter, Schedule $schedule): void
    {
        $this->client->request('POST', \sprintf('/api/schedules/%s/%s', $schedule->getId(), $counter), [], [], $this->deletionHeaders(null, null));
    }

    /** Le guichet refuse en blocage, le statut de la version ne bouge pas, aucune version ne naît. */
    private function assertRefused(string $counter, Schedule $schedule, ?string $planId = null): void
    {
        $planId ??= $this->seasonPlanId;
        $versions = (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM schedule WHERE schedule_plan_id = ?', [$planId]);
        $status = $schedule->getStatus();

        $this->post($counter, $schedule);

        self::assertSame(422, $this->client->getResponse()->getStatusCode(), \sprintf('/%s refuse un planning où rien ne participe : %s', $counter, (string) $this->client->getResponse()->getContent()));
        self::assertTrue($this->responseJson()['blocker'] ?? false, 'le front reconnaît un blocage à ce drapeau');
        self::assertNotSame('', (string) ($this->responseJson()['error'] ?? ''), 'le refus dit son motif');
        self::assertSame($status->value, $this->em()->getConnection()->fetchOne('SELECT status FROM schedule WHERE id = ?', [$schedule->getId()]), 'rien n\'est mis en file');
        self::assertSame($versions, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM schedule WHERE schedule_plan_id = ?', [$planId]), 'aucune version créée');
    }

    /** Le Récap du planning de saison porte un blocage. */
    private function assertTheRecapBlocks(): void
    {
        $this->client->request('POST', '/api/constraints/validate', [], [], $this->deletionHeaders(null, null));
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'le Récap répond 422 quand il porte un blocage (ValidateConstraintsController)');
        self::assertNotSame([], $this->responseJson()['blockers'] ?? [], 'le Récap dit le planning voué à l\'échec');
    }
}
