<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\Venue;
use App\Entity\VenueTravelTime;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\RuleIntensity;
use App\Enum\SeasonStatus;
use App\Enum\VenueTravelTimeSource;
use App\Service\ScheduleConstraintBuilder;
use App\Service\SchedulePlanProvisioner;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\StoresTravelRuleTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

/**
 * NR d'axe *constraint semantics* (lot 5, PR 2, décision de l'orchestrateur du 2026-11-24 sur le §3.1, E1) : la RÈGLE de
 * trajet (intensité, tolérance, temps par défaut ; depuis le lot 9 PR 3, la ligne `travelTime` des réglages de règles de
 * chaque plan) est FROIDE, le TEMPS de trajet est LIBRE.
 * L'empreinte du plan — celle que l'écran compare au `snapshotHash` d'une version pour dire « périmé »
 * (`SchedulePlanProvisioner::structureHashOfPlan`) — suit donc la règle, matrice saisie ou non, et ignore la matrice,
 * y compris le PREMIER temps saisi, qui allume aujourd'hui le bloc `implicitRules.travelTime` de la demande.
 *
 * Le piège : la demande n'émet la règle que lorsqu'une matrice existe ; une empreinte lue sur ce bloc périmerait le
 * planning au premier temps saisi (libre), et une empreinte qui retire ce bloc ne verrait plus la règle changer
 * (froide). Angle jumeau, cité : `Integration/EngineRequestKeySourcesTest::testATravelTimeIsFree` (même vérité, clé par
 * clé, sur la demande figée) ; par l'écran : `la-boucle-de-travail-du-gestionnaire.feature` (« je saisis puis corrige
 * le trajet »).
 */
#[Group('phase1')]
#[Group('integration')]
final class TravelRuleFingerprintTest extends KernelTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use ProvisionsPeriodPlanTrait;
    use StoresTravelRuleTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private string $clubId;

    private string $seasonId;

    private string $planId;

    /** @var list<Venue> */
    private array $venues = [];

    /** Changer la règle de trajet (obligatoire → souhaitée, ou sa tolérance) change l'empreinte, matrice saisie ou non. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testChangingTheTravelRuleChangesTheFingerprint(bool $withMatrix): void
    {
        if ($withMatrix) {
            $this->addTravelTime(15);
        }
        $this->em->flush();
        $this->storeTravelRule($this->em->getConnection(), $this->clubId, $this->seasonId, $this->planId, RuleIntensity::HARD->value);
        $mandatory = $this->fingerprint();

        $this->storeTravelRule($this->em->getConnection(), $this->clubId, $this->seasonId, $this->planId, RuleIntensity::PREFERRED->value);
        $preferred = $this->fingerprint();
        self::assertNotSame($mandatory, $preferred, 'la règle de trajet passée d\'obligatoire à souhaitée périme le planning : elle est froide');

        $this->storeTravelRule($this->em->getConnection(), $this->clubId, $this->seasonId, $this->planId, RuleIntensity::PREFERRED->value, 30);
        self::assertNotSame($preferred, $this->fingerprint(), 'la tolérance de la règle de trajet périme aussi le planning');
    }

    /**
     * Lot 9, PR 3 (ligne 18 du plan), cas « période » : l'empreinte d'un plan de vacances lit la règle de trajet rangée
     * sur son plan, pas celle du planning de saison. Changer la règle de la saison périme le planning de saison seul ;
     * changer celle des vacances périme les vacances seules.
     */
    public function testAPeriodPlanFingerprintReadsItsOwnTravelRule(): void
    {
        $this->addTravelTime(15);
        $this->em->flush();
        $holiday = $this->holidayPlan();
        $seasonBefore = $this->fingerprint();
        $holidayBefore = $this->fingerprint($holiday);

        $this->storeTravelRule($this->em->getConnection(), $this->clubId, $this->seasonId, $this->planId, RuleIntensity::HARD->value, 10, 15);
        self::assertNotSame($seasonBefore, $seasonChanged = $this->fingerprint(), 'la règle de la saison changée périme le planning de saison');
        self::assertSame($holidayBefore, $this->fingerprint($holiday), 'elle ne périme pas les vacances, qui ont la leur');

        $this->storeTravelRule($this->em->getConnection(), $this->clubId, $this->seasonId, $holiday, RuleIntensity::HARD->value, 10, 15);
        self::assertNotSame($holidayBefore, $this->fingerprint($holiday), 'la règle des vacances changée périme les vacances');
        self::assertSame($seasonChanged, $this->fingerprint(), 'elle ne périme pas le planning de saison');
    }

    /** Saisir un temps de trajet, le premier compris (matrice vide au départ), puis le corriger, ne change pas l'empreinte. */
    public function testEnteringTheFirstTravelTimeLeavesTheFingerprint(): void
    {
        $this->storeTravelRule($this->em->getConnection(), $this->clubId, $this->seasonId, $this->planId, RuleIntensity::HARD->value);
        $before = $this->fingerprint();
        self::assertSame([], $this->request()['venueTravelTimes'] ?? [], 'témoin : la matrice est vide au départ');

        $travel = $this->addTravelTime(12);
        $this->em->flush();
        self::assertNotSame([], $this->request()['venueTravelTimes'] ?? [], 'témoin : le premier temps saisi part bien au moteur');
        self::assertSame($before, $this->fingerprint(), 'saisir le premier temps de trajet ne périme rien : il est libre');

        $travel = $this->em->find(VenueTravelTime::class, $travel->getId());
        self::assertInstanceOf(VenueTravelTime::class, $travel);
        $travel->setDrivingMinutes(25);
        $this->em->flush();
        self::assertSame($before, $this->fingerprint(), 'le corriger ne périme rien non plus');
    }

    /**
     * Lot 9, PR 2 (ligne 7 du plan) : l'empreinte d'une version au trajet obligatoire est la même avant et après le
     * vocabulaire unique. La règle arrive rangée (`HARD`) et se traduit dans l'empreinte seulement (`MANDATORY`, comme
     * la demande) : la valeur figée ci-dessous est celle que le code d'avant le lot calculait pour la même règle écrite
     * `MANDATORY`. Une empreinte qui hacherait le mot rangé périmerait, à la conversion, toute version déjà générée au
     * trajet obligatoire. Aux défauts, l'empreinte reste celle de la demande seule.
     */
    public function testAHardTravelRuleKeepsTheFingerprintComputedBeforeTheLot(): void
    {
        $payload = ['teams' => [['id' => '7ea00000-0000-4000-8000-000000000001', 'name' => 'U15 M']]];

        self::assertSame(
            '02083b0812595e7fa863aa8d4eea87bbf1bebe1797e67aa1e0fc90eb1a3e97c1',
            ScheduleConstraintBuilder::fingerprint($payload, ['defaultMinutes' => 15, 'intensity' => 'HARD', 'toleranceMinutes' => 10]),
            'trajet obligatoire, battement 10, défaut 15 : l\'empreinte d\'avant le lot (calculée sur MANDATORY)',
        );
        self::assertSame(
            ScheduleConstraintBuilder::structureHash($payload),
            ScheduleConstraintBuilder::fingerprint($payload, ['defaultMinutes' => 20, 'intensity' => 'PREFERRED', 'toleranceMinutes' => 20]),
            'aux défauts, l\'empreinte est celle de la demande seule',
        );
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $uid = uniqid('', true);
        $club = (new Club)->setName('Trajet ' . $uid)->setSlug('trajet-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($club);
        $this->em->flush();
        $this->clubId = $club->getId();
        $this->scopeGucToClub($this->clubId);
        $season = (new Season)->setClubId($this->clubId)->setName('2025-2026')->setStartDate(new DateTimeImmutable('2025-09-01'))
            ->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        $this->em->flush();
        $this->seasonId = $season->getId();
        $this->venues = [$this->newVenue($this->clubId, $this->seasonId, 'Gymnase Nord'), $this->newVenue($this->clubId, $this->seasonId, 'Gymnase Sud')];
        $this->em->persist((new Team)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setName('U15')
            ->setSportCategoryId('cccccccc-cccc-4ccc-8ccc-cccccccccccc')->setPriorityTierId(2));
        $this->em->flush();
        $this->planId = SeasonPlanOf::id(self::getContainer(), $this->seasonId);
    }

    protected function tearDown(): void
    {
        if (isset($this->clubId)) {
            $this->cachePool()->invalidateTags([ScheduleConstraintBuilder::cacheTag($this->clubId)]);
        }
        parent::tearDown();
    }

    /** Le temps de trajet entre les deux gymnases du décor, saisi à la main. */
    private function addTravelTime(int $minutes): VenueTravelTime
    {
        $travel = (new VenueTravelTime)->setClubId($this->clubId)->setSeasonId($this->venues[0]->getSeasonId())
            ->setVenues($this->venues[0]->getId(), $this->venues[1]->getId())
            ->setDrivingMinutes($minutes)->setDrivingSource(VenueTravelTimeSource::MANUAL);
        $this->em->persist($travel);

        return $travel;
    }

    /** L'empreinte du plan (le planning de saison par défaut) telle que l'écran la compare au `snapshotHash`, cache de la demande purgé. */
    private function fingerprint(?string $planId = null): string
    {
        $this->em->clear();
        $this->cachePool()->invalidateTags([ScheduleConstraintBuilder::cacheTag($this->clubId)]);
        $hash = self::getContainer()->get(SchedulePlanProvisioner::class)->structureHashOfPlan($planId ?? $this->planId);
        self::assertIsString($hash, 'le plan a une empreinte');

        return $hash;
    }

    /** Des vacances de la saison et leur plan, né comme en production (`provisionPeriodPlan`). */
    private function holidayPlan(): string
    {
        $entry = new CalendarEntry;
        $entry->setClubId($this->clubId);
        $entry->setSeasonId($this->seasonId);
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setPeriodType(CalendarEntryPeriodType::HOLIDAY);
        $entry->setTitle('Vacances de Noël');
        $entry->setStartDate(new DateTimeImmutable('2025-12-22'));
        $entry->setEndDate(new DateTimeImmutable('2025-12-28'));
        $this->em->persist($entry);

        return $this->planIdOf($entry);
    }

    /** @return array<string, mixed> la demande du plan, cache purgé */
    private function request(): array
    {
        $this->em->clear();
        $this->cachePool()->invalidateTags([ScheduleConstraintBuilder::cacheTag($this->clubId)]);

        return self::getContainer()->get(ScheduleConstraintBuilder::class)->buildForPlan($this->planId);
    }

    private function cachePool(): TagAwareAdapterInterface
    {
        $pool = self::getContainer()->get('cache.schedule');
        self::assertInstanceOf(TagAwareAdapterInterface::class, $pool);

        return $pool;
    }
}
