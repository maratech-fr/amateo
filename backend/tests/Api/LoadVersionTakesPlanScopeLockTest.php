<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\CalendarEntry;
use App\Entity\Schedule;
use App\Entity\SchedulePlan;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\SchedulePlanType;
use App\Enum\ScheduleStatus;
use App\Plans\PlanComposition;
use App\Plans\PlanStates;
use App\Tests\LoadsVersionDecorTrait;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse : « Charger » une version de période se fait sous le verrou de SON entrée de calendrier (clé
 * `schedule-plan-link:<entrée>`, celle que prennent la validation et la génération de la période) — tant qu'un autre
 * geste la tient, rien n'est chargé.
 *
 * Patron du verrou tenu par une seconde connexion : `Security/PeriodPlanAutoValidationTest::testAClubThatThrowsNeverStopsTheOthersAndTheGucIsReleased`.
 * Le plan de période est semé sans passer par la porte qui prend la clé de l'entrée (sous DAMA, la session du test la
 * garderait jusqu'à la fin et la seconde connexion ne pourrait pas la prendre) ; `pg_try_advisory_lock` le vérifie au
 * lieu d'attendre. `lock_timeout` court change l'attente du geste en échec.
 */
#[Group('integration')]
final class LoadVersionTakesPlanScopeLockTest extends WebTestCase
{
    use LoadsVersionDecorTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    public function testLoadingAPeriodVersionWaitsForTheLockOfItsCalendarEntry(): void
    {
        $this->loadTeam('SM1');
        ['entryId' => $entryId, 'planId' => $planId] = $this->periodPlanWithItsEntry();
        $v1 = $this->unlinkedVersionOf($planId, 1);
        $v2 = $this->unlinkedVersionOf($planId, 2);
        $this->makeLoaded($v2);

        $conn = $this->em->getConnection();
        $blocker = DriverManager::getConnection($conn->getParams());
        try {
            self::assertTrue((bool) $blocker->fetchOne('SELECT pg_try_advisory_lock(hashtext(:k))', ['k' => 'schedule-plan-link:' . $entryId]), 'décor : la seconde connexion tient la clé de l\'entrée');
            $conn->executeStatement('SET lock_timeout = \'700ms\'');

            $this->loadVersion($v1->getId());
        } finally {
            $conn->executeStatement('RESET lock_timeout');
            $blocker->executeStatement('SELECT pg_advisory_unlock(hashtext(:k))', ['k' => 'schedule-plan-link:' . $entryId]);
            $blocker->close();
        }

        self::assertNotSame(200, $this->client->getResponse()->getStatusCode(), 'tant que la clé de l\'entrée est tenue, « Charger » ne passe pas');
        self::assertSame($v2->getId(), $this->loadedOf($planId), 'l\'étoile ne bouge pas');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seedLoadClub('charger-verrou');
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
        self::getContainer()->get(PlanComposition::class)->ensureLines($this->seasonId);
        $this->em->flush();

        return ['entryId' => $entry->getId(), 'planId' => $plan->getId()];
    }

    /** Une version terminée du plan, numérotée à la main (sans `linkSchedule`, qui prend la clé), avec sa copie. */
    private function unlinkedVersionOf(string $planId, int $number): Schedule
    {
        $this->scopeGucToClub($this->clubId);
        $version = (new Schedule)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setName('V')
            ->setStatus(ScheduleStatus::COMPLETED)->setSchedulePlanId($planId)->setVersionNumber($number);
        $this->em->persist($version);
        $this->em->flush();
        $states = self::getContainer()->get(PlanStates::class);
        $states->store($version, $states->capture($planId));

        return $version;
    }
}
