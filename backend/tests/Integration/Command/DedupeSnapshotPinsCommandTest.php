<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Command\DedupeSnapshotPinsCommand;
use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ImplicitRuleSetting;
use App\Entity\Place;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\Venue;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\LockLevel;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Plans\PlanStates;
use App\Plans\SoclePlan;
use App\Service\ScheduleConstraintBuilder;
use App\Service\SchedulePlanProvisioner;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\Integration\ReservationPinsNotDoubledTest;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * NR de nettoyage de données (axe generation pipeline) : `app:schedule:dedupe-snapshot-pins`
 * répare les snapshots déjà DOUBLÉS en base par le défaut corrigé par ailleurs (l'import écrivait
 * une épingle HARD/RESERVATION redondante avec la réservation durable, cf.
 * {@see ReservationPinsNotDoubledTest}).
 *
 * La commande dédoublonne `snapshotData['slotTemplates']` sur la clé de placement
 * (teamId, venueId, dayOfWeek, startTime H:i, durationMinutes) des entrées HARD, en GARDANT
 * l'entrée de forme réservation (id ∈ réservations du périmètre) et en laissant tomber le
 * template redondant, puis recalcule `snapshot_hash = sha256(json_encode(snapshotData))` — mais
 * SEULEMENT si un doublon est tombé. Sa sortie est le nombre de schedules retouchés. Elle est
 * idempotente et ne touche JAMAIS un snapshot sain.
 *
 * Patron de garde migration de données (charte tests-par-parcours §2) : ce test protège le run
 * réel tant que la commande n'a pas tourné en prod. La RÈGLE « une réservation n'est épinglée
 * qu'une fois » vit, elle, dans le test de code vivant ci-dessus — jamais garantie par ce seul test.
 *
 * Étendu le 2026-10-30 : l'empreinte ne compte plus les séances `NONE` du solveur. Une version née
 * d'une génération antérieure porte un `snapshotHash` qui les comptait : la commande le recalcule,
 * sinon toutes ces versions paraîtraient périmées après le correctif. `snapshotData` n'est pas touché,
 * et une version dont la structure a VRAIMENT changé reste périmée.
 */
#[Group('phase1')]
#[Group('integration')]
final class DedupeSnapshotPinsCommandTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesReferencedStructureTrait;
    use ProvisionsPeriodPlanTrait;
    use TenantGucTrait;

    private const string VENUE_ID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const string TEAM_ID = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    private const string TEMPLATE_PIN_ID = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
    private const string HEALTHY_PIN_ID = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';

    private EntityManagerInterface $em;

    private string $recalibratedClubId = '';

    /** @return iterable<string, array{string}> */
    public static function oldContractVersions(): iterable
    {
        yield 'contrat 1.0' => ['1.0'];
        yield 'contrat 1.5' => ['1.5'];
        yield 'contrat 1.7' => ['1.7'];
    }

    /**
     * Un snapshot DOUBLÉ (réservation + son template HARD redondant au même placement) est
     * réparé : le template tombe, la réservation et l'épingle saine restent, et le hash est
     * recalculé sur le snapshot nettoyé. Un snapshot SAIN du même club n'est pas compté ni touché.
     */
    public function testDedupesDoubledSnapshotAndRecomputesHashLeavingHealthyOnesUntouched(): void
    {
        $f = $this->seed();

        $tester = $this->runCommand([]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('1', $tester->getDisplay(), 'la sortie annonce le nombre de schedules retouchés (1)');

        $this->em->clear();
        $this->scopeGucToClub($f['clubId']);

        $doubled = $this->em->getRepository(Schedule::class)->find($f['doubled']);
        self::assertNotNull($doubled);
        $pins = $doubled->getSnapshotData()['slotTemplates'];
        self::assertCount(2, $pins, 'le template HARD/RESERVATION redondant est tombé ; la réservation et l’épingle saine restent');
        $ids = array_map(static fn (array $row): string => (string) $row['id'], $pins);
        self::assertContains($f['reservationId'], $ids, 'l’entrée de forme réservation est GARDÉE (id ∈ réservations du périmètre)');
        self::assertContains(self::HEALTHY_PIN_ID, $ids, 'l’épingle saine (placement distinct) survit');
        self::assertNotContains(self::TEMPLATE_PIN_ID, $ids, 'le template redondant au placement de la réservation est retiré');
        self::assertSame(
            ScheduleConstraintBuilder::structureHash($doubled->getSnapshotData()),
            $doubled->getSnapshotHash(),
            'le hash est recalculé sur le snapshot nettoyé',
        );

        // Le snapshot sain n'a pas bougé (ni data ni hash).
        $healthy = $this->em->getRepository(Schedule::class)->find($f['healthy']);
        self::assertNotNull($healthy);
        self::assertCount(1, $healthy->getSnapshotData()['slotTemplates']);
        self::assertSame($f['healthyHash'], $healthy->getSnapshotHash(), 'un snapshot sain n’est jamais retouché');
    }

    /** Idempotente : un second passage ne retouche plus rien. */
    public function testIsIdempotent(): void
    {
        $f = $this->seed();

        $this->runCommand([])->assertCommandIsSuccessful();
        $this->em->clear();
        $this->scopeGucToClub($f['clubId']);
        $afterFirst = $this->em->getRepository(Schedule::class)->find($f['doubled'])?->getSnapshotHash();

        $second = $this->runCommand([]);
        $second->assertCommandIsSuccessful();
        self::assertStringContainsString('0', $second->getDisplay(), 'le second passage ne retouche aucun schedule');

        $this->em->clear();
        $this->scopeGucToClub($f['clubId']);
        self::assertSame($afterFirst, $this->em->getRepository(Schedule::class)->find($f['doubled'])?->getSnapshotHash());
    }

    /** `--dry-run` compte sans rien écrire. */
    public function testDryRunWritesNothing(): void
    {
        $f = $this->seed();

        $tester = $this->runCommand(['--dry-run' => true]);
        $tester->assertCommandIsSuccessful();

        $this->em->clear();
        $this->scopeGucToClub($f['clubId']);
        $doubled = $this->em->getRepository(Schedule::class)->find($f['doubled']);
        self::assertNotNull($doubled);
        self::assertCount(3, $doubled->getSnapshotData()['slotTemplates'], 'en dry-run le snapshot doublé n’est pas nettoyé');
        self::assertSame($f['doubledHash'], $doubled->getSnapshotHash(), 'en dry-run le hash n’est pas recalculé');
    }

    /**
     * Lot 5, PR 2 — le recalcul passe par le point d'entrée unique de l'empreinte, avec la règle de trajet que la
     * version a vue (sa copie du froid) : un club à règle NON par défaut, structure inchangée, n'est pas périmé après la
     * commande. Avec la seule empreinte de la demande, rejouer la commande ferait paraître périmés ses plannings.
     */
    public function testAVersionWithANonDefaultTravelRuleIsNotStaleAfterTheCommand(): void
    {
        $f = $this->seedLegacyVersion();
        $this->scopeGucToClub($f['clubId']);
        $this->em->persist((new ImplicitRuleSetting)->setClubId($f['clubId'])->setSeasonId($f['seasonId'])->setSchedulePlanId($f['planId'])
            ->setRuleKeyValue(ImplicitRuleSetting::TRAVEL_KEY)->setIntensity(RuleIntensity::HARD)->setParams(ImplicitRuleSetting::travelParams(35, 20)));
        $this->em->flush();
        $states = self::getContainer()->get(PlanStates::class);
        $states->store($this->reloadLegacy($f), $states->capture($f['planId']));
        $this->em->flush();
        self::assertNotNull($states->travelRuleOfVersion($f['scheduleId']), 'témoin : la copie porte la règle de trajet');

        $this->runCommand([])->assertCommandIsSuccessful();

        // La commande rend le contexte du club en fin de passe : la version se relit d'abord, ce qui le remet.
        $rehashed = $this->reloadLegacy($f)->getSnapshotHash();
        $this->purgeCache($f);
        self::assertSame(
            self::getContainer()->get(SchedulePlanProvisioner::class)->structureHashOfPlan($f['planId']),
            $rehashed,
            'règle de trajet non par défaut, structure inchangée : la version recalculée n\'est pas périmée',
        );
    }

    /** Une version d'avant le correctif, structure inchangée, n'est plus vue comme périmée après passage. */
    public function testALegacyVersionCountingSolverSessionsIsRehashedAndNoLongerStale(): void
    {
        $f = $this->seedLegacyVersion();

        $this->runCommand([])->assertCommandIsSuccessful();

        $legacy = $this->reloadLegacy($f);
        self::assertSame($f['snapshot'], $legacy->getSnapshotData(), 'snapshotData reste tel quel, seule l\'empreinte change');
        self::assertNotSame($f['legacyHash'], $legacy->getSnapshotHash(), 'l\'ancienne empreinte comptait les séances NONE');
        $this->purgeCache($f);
        self::assertSame(
            self::getContainer()->get(SchedulePlanProvisioner::class)->structureHashOfPlan($f['planId']),
            $legacy->getSnapshotHash(),
            'structure inchangée : la version n\'est plus vue comme périmée',
        );

        // Idempotente.
        $rehashed = $legacy->getSnapshotHash();
        $this->runCommand([])->assertCommandIsSuccessful();
        self::assertSame($rehashed, $this->reloadLegacy($f)->getSnapshotHash());
    }

    /**
     * Le numéro de contrat ne fait pas partie de la structure : un snapshot pris sous un ancien contrat,
     * structure inchangée, n'est pas vu comme périmé après le passage de la commande (sinon chaque montée
     * de `CONTRACT_VERSION` ferait paraître tous les plannings périmés).
     */
    #[DataProvider('oldContractVersions')]
    public function testAVersionSnappedUnderAnOldContractIsNotStaleAfterTheCommand(string $oldContract): void
    {
        $f = $this->seedLegacyVersion($oldContract);
        self::assertNotSame($oldContract, ScheduleConstraintBuilder::CONTRACT_VERSION, 'témoin : le contrat a bien changé depuis le snapshot');

        $this->runCommand([])->assertCommandIsSuccessful();

        $legacy = $this->reloadLegacy($f);
        self::assertSame($oldContract, $legacy->getSnapshotData()['version'], 'snapshotData reste tel quel, le rejeu sait sous quel contrat il est né');
        $this->purgeCache($f);
        self::assertSame(
            self::getContainer()->get(SchedulePlanProvisioner::class)->structureHashOfPlan($f['planId']),
            $legacy->getSnapshotHash(),
            'même structure sous un contrat différent : même empreinte',
        );
    }

    /** `--dry-run` ne recalcule rien non plus pour ce cas. */
    public function testDryRunDoesNotRehashALegacyVersion(): void
    {
        $f = $this->seedLegacyVersion();

        $this->runCommand(['--dry-run' => true])->assertCommandIsSuccessful();

        self::assertSame($f['legacyHash'], $this->reloadLegacy($f)->getSnapshotHash());
    }

    /** Une structure VRAIMENT changée reste périmée : on ne recopie jamais l'empreinte courante. */
    public function testAVersionWhoseStructureReallyChangedStaysStale(): void
    {
        $f = $this->seedLegacyVersion();
        $this->scopeGucToClub($f['clubId']);
        $this->seedTeam($f['clubId'], $f['seasonId'], '99999999-9999-4999-8999-999999999999', 'Nouvelle');
        $this->em->flush();

        $this->runCommand([])->assertCommandIsSuccessful();

        $legacy = $this->reloadLegacy($f);
        $this->purgeCache($f);
        self::assertNotSame(
            self::getContainer()->get(SchedulePlanProvisioner::class)->structureHashOfPlan($f['planId']),
            $legacy->getSnapshotHash(),
            'une équipe ajoutée depuis la génération : le planning reste périmé',
        );
    }

    /** Recalage : deux versions au même placement, ids inversés, finissent à la même empreinte, sans réécrire le snapshot. */
    public function testTheNewRecipeIsAppliedToEveryVersionWithoutTouchingTheSnapshotData(): void
    {
        [$a, $b] = $this->twoVersionsWithSamePlacementsInverted();
        $dataBefore = $this->reload($a)->getSnapshotData();

        $this->runCommand([])->assertCommandIsSuccessful();

        self::assertSame($this->reload($a)->getSnapshotHash(), $this->reload($b)->getSnapshotHash());
        self::assertSame($dataBefore, $this->reload($a)->getSnapshotData(), 'hors doublon, aucune donnée de snapshot n’est réécrite');
    }

    /** Le dry-run ne recale rien, et une seconde passe ne retouche plus rien. */
    public function testRecalibrationHonoursDryRunAndIsIdempotent(): void
    {
        [$a] = $this->twoVersionsWithSamePlacementsInverted();
        $stale = 'ancienne-recette';
        $this->reload($a)->setSnapshotHash($stale);
        $this->em->flush();

        $this->runCommand(['--dry-run' => true])->assertCommandIsSuccessful();
        self::assertSame($stale, $this->reload($a)->getSnapshotHash());

        $this->runCommand([])->assertCommandIsSuccessful();
        $hash = $this->reload($a)->getSnapshotHash();
        self::assertNotSame($stale, $hash);

        $second = $this->runCommand([]);
        $second->assertCommandIsSuccessful();
        self::assertStringContainsString('0 schedule', $second->getDisplay());
        self::assertSame($hash, $this->reload($a)->getSnapshotHash());
    }

    /** Le recalage vaut aussi pour une version de plan de période. */
    public function testRecalibrationCoversAPeriodVersion(): void
    {
        [$a, , $clubId, $seasonId] = $this->twoVersionsWithSamePlacementsInverted();
        $entry = (new CalendarEntry)->setClubId($clubId)->setSeasonId($seasonId)
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::CLOSURE)
            ->setTitle('Fermeture')->setStartDate(new DateTimeImmutable('2026-02-01'))->setEndDate(new DateTimeImmutable('2026-02-10'));
        $this->em->persist($entry);
        $this->em->flush();
        $snapshot = ['slotTemplates' => [$this->pin('dddddddd-0000-4000-8000-000000000002', 3, '20:00:00'), $this->pin('dddddddd-0000-4000-8000-000000000001', 2, '18:00:00')], 'venues' => [], 'teams' => []];
        $period = (new Schedule)->setClubId($clubId)->setSeasonId($seasonId)->setName('Période')->setStatus(ScheduleStatus::COMPLETED)
            ->setSnapshotData($snapshot)->setSnapshotHash('ancienne-recette');
        $this->linkSeededSchedule($period, $entry->getId());
        $this->em->flush();
        $id = $period->getId();

        $this->runCommand([])->assertCommandIsSuccessful();

        self::assertSame($this->reload($a)->getSnapshotHash(), $this->reload($id)->getSnapshotHash());
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private function twoVersionsWithSamePlacementsInverted(): array
    {
        $f = $this->seed();
        $this->recalibratedClubId = $f['clubId'];
        $this->em->clear();
        $this->scopeGucToClub($f['clubId']);
        $club = $this->em->getRepository(Club::class)->find($f['clubId']);
        $seasonId = (string) $this->em->getRepository(Schedule::class)->find($f['doubled'])?->getSeasonId();
        $season = $this->em->getRepository(Season::class)->find($seasonId);
        self::assertInstanceOf(Club::class, $club);
        self::assertInstanceOf(Season::class, $season);
        $a = $this->schedule($club, $season, [$this->pin('aaaa0000-0000-4000-8000-000000000001', 2, '18:00:00'), $this->pin('aaaa0000-0000-4000-8000-000000000002', 3, '20:00:00')]);
        $b = $this->schedule($club, $season, [$this->pin('bbbb0000-0000-4000-8000-000000000001', 3, '20:00:00'), $this->pin('bbbb0000-0000-4000-8000-000000000002', 2, '18:00:00')]);
        $this->em->flush();

        return [$a->getId(), $b->getId(), $f['clubId'], $seasonId];
    }

    private function reload(string $id): Schedule
    {
        $this->em->clear();
        $this->scopeGucToClub($this->recalibratedClubId);
        $schedule = $this->em->getRepository(Schedule::class)->find($id);
        self::assertInstanceOf(Schedule::class, $schedule);

        return $schedule;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCommand(array $options): CommandTester
    {
        $tester = new CommandTester(self::getContainer()->get(DedupeSnapshotPinsCommand::class));
        $tester->execute($options);

        return $tester;
    }

    /**
     * Une 2ᵉ version née avant le correctif : son snapshot porte la séance NONE de la 1ʳᵉ version, et
     * son hash la compte. Snapshot pris par le VRAI builder, sur la structure qui existe encore.
     *
     * @return array{clubId: string, seasonId: string, planId: string, scheduleId: string, legacyHash: string, snapshot: array<string, mixed>}
     */
    private function seedLegacyVersion(?string $contractVersion = null): array
    {
        $uid = uniqid('', true);
        $club = (new Club)->setName('Legacy Club')->setSlug('legacy-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true)
            ->setFfbbClubCode('LGC' . strtoupper(substr(md5($uid), 0, 8)));
        $this->em->persist($club);
        $this->em->flush();
        $this->scopeGucToClub($club->getId());

        $season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))
            ->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        $this->em->flush();

        $this->seedTeam($club->getId(), $season->getId(), self::TEAM_ID, 'Seniors A');
        $place = (new Place)->setClubId($club->getId());
        $this->em->persist($place);
        $venue = new Venue($place)->setClubId($club->getId())->setSeasonId($season->getId())->setName('Platane')
            ->setCanSplit(false)->setSource('manual');
        $venue->setId(self::VENUE_ID);
        $this->em->persist($venue);

        $planId = $this->seasonPlanIdOf($season);
        $first = (new Schedule)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setName('V1')->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($first);
        $this->em->persist((new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScheduleId($first->getId())->setTeamId(self::TEAM_ID)->setVenueId(self::VENUE_ID)
            ->setDayOfWeek(4)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)
            ->setLockLevel(LockLevel::NONE));
        $this->em->flush();

        $f = ['clubId' => $club->getId(), 'seasonId' => $season->getId(), 'planId' => $planId];
        $this->purgeCache($f);
        $snapshot = self::getContainer()->get(ScheduleConstraintBuilder::class)->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));
        self::assertContains('NONE', array_column($snapshot['slotTemplates'], 'lockLevel'), 'témoin : le snapshot d\'avant le correctif compte la séance du solveur');
        if (null !== $contractVersion) {
            $snapshot['version'] = $contractVersion;
        }
        $legacyHash = hash('sha256', json_encode($snapshot, \JSON_THROW_ON_ERROR));

        $second = (new Schedule)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setName('V2')->setStatus(ScheduleStatus::COMPLETED)
            ->setSnapshotData($snapshot)->setSnapshotHash($legacyHash);
        $this->linkSeededSchedule($second);
        $this->em->flush();

        return [...$f, 'scheduleId' => $second->getId(), 'legacyHash' => $legacyHash, 'snapshot' => $snapshot];
    }

    private function seedTeam(string $clubId, string $seasonId, string $id, string $name): void
    {
        $team = (new Team)->setClubId($clubId)->setSeasonId($seasonId)->setName($name)
            ->setSportCategoryId('cccccccc-cccc-4ccc-8ccc-cccccccccccc')->setPriorityTierId(1);
        $team->setId($id);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId());
    }

    /** @param array{clubId: string, seasonId: string, scheduleId: string} $f */
    private function reloadLegacy(array $f): Schedule
    {
        $this->em->clear();
        $this->scopeGucToClub($f['clubId']);
        $schedule = $this->em->getRepository(Schedule::class)->find($f['scheduleId']);
        self::assertInstanceOf(Schedule::class, $schedule);

        return $schedule;
    }

    /** @param array{clubId: string, seasonId: string} $f */
    private function purgeCache(array $f): void
    {
        self::getContainer()->get('cache.schedule')->invalidateTags([ScheduleConstraintBuilder::cacheTag($f['clubId'])]);
    }

    /**
     * Un club avec : (a) un schedule dont le snapshot est DOUBLÉ (réservation + template HARD
     * redondant au même placement + une épingle saine ailleurs) ; (b) un schedule SAIN.
     *
     * @return array{clubId: string, doubled: string, healthy: string, reservationId: string, doubledHash: string, healthyHash: string}
     */
    private function seed(): array
    {
        $uid = uniqid('', true);

        $club = (new Club)->setName('Dedupe Club')->setSlug('dedupe-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true)
            ->setFfbbClubCode('DDP' . strtoupper(substr(md5($uid), 0, 8)));
        $this->em->persist($club);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());

        $season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))
            ->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        $this->em->flush();

        // La réservation durable dont le template HARD/RESERVATION est né à l'import.
        $this->ensureTeamRow(self::TEAM_ID, $club->getId(), $season->getId());
        $this->ensureVenueRow(self::VENUE_ID, $club->getId(), $season->getId());
        $reservation = (new Reservation)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))->setTeamId(self::TEAM_ID)->setVenueId(self::VENUE_ID)
            ->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90);
        $this->em->persist($reservation);
        $this->em->flush();
        $reservationId = $reservation->getId();

        $reservationEntry = $this->pin($reservationId, 2, '18:00');            // forme réservation
        $templateEntry = $this->pin(self::TEMPLATE_PIN_ID, 2, '18:00');        // doublon né de l'import
        $healthyEntry = $this->pin(self::HEALTHY_PIN_ID, 4, '20:00');          // épingle saine, placement distinct

        $doubled = $this->schedule($club, $season, [$reservationEntry, $templateEntry, $healthyEntry]);
        $healthy = $this->schedule($club, $season, [$this->pin(self::HEALTHY_PIN_ID, 4, '20:00')]);
        $this->em->flush();

        return [
            'clubId' => $club->getId(),
            'doubled' => $doubled->getId(),
            'healthy' => $healthy->getId(),
            'reservationId' => $reservationId,
            'doubledHash' => (string) $doubled->getSnapshotHash(),
            'healthyHash' => (string) $healthy->getSnapshotHash(),
        ];
    }

    /**
     * @param list<array<string, mixed>> $pins
     */
    private function schedule(Club $club, Season $season, array $pins): Schedule
    {
        $snapshot = ['slotTemplates' => $pins, 'venues' => [], 'teams' => []];
        $schedule = (new Schedule)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setName('Version')->setStatus(ScheduleStatus::COMPLETED)
            ->setSnapshotData($snapshot)
            ->setSnapshotHash(ScheduleConstraintBuilder::structureHash($snapshot));
        $this->linkSeededSchedule($schedule);

        return $schedule;
    }

    /**
     * Une entrée `slotTemplates` telle que la pose la sérialisation du payload (forme identique
     * pour une réservation et pour un template HARD — seul l'`id` les distingue).
     *
     * @return array<string, mixed>
     */
    private function pin(string $id, int $dayOfWeek, string $startTime): array
    {
        return [
            'id' => $id,
            'teamId' => self::TEAM_ID,
            'venueId' => self::VENUE_ID,
            'coachId' => null,
            'dayOfWeek' => $dayOfWeek,
            'startTime' => $startTime,
            'durationMinutes' => 90,
            'lockLevel' => 'HARD',
            'coachLateToleranceMinutes' => 0,
            'pendingConstraintSuggestion' => null,
        ];
    }
}
