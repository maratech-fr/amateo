<?php

declare(strict_types=1);

namespace App\Tests\Integration\Plans;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\SeasonStatus;
use App\Plans\PendingChanges;
use App\Plans\PlanComposition;
use App\Service\PeriodPlanTranscriber;
use App\Service\SchedulePlanProvisioner;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\ComposesPlanTeamsTrait;
use App\Tests\ComposesPlanVenuesTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Promesse (lot 6, PR 4, ligne 19 du plan ; annexe de la v4, point 2 ; ADR-0008, décision 1) : une période naît du
 * planning de saison EN VIGUEUR — la coche de chaque équipe (en plus de sa nature) et ses séances et son plafond sont
 * ceux de la version validée, jamais ceux de l'état de travail. Ensuite la période vit seule : sa case se coche
 * librement et aucune validation du planning de saison ne la réécrit.
 *
 * Sept cas : décochée et validée, l'équipe naît décochée ; elle s'y coche ensuite librement ; décochée sans valider,
 * elle naît cochée ; ses séances changées sans valider, elle naît aux séances en vigueur ; la transcription d'une
 * période ne donne aucune séance à une équipe décochée en vigueur, même quand la version en vigueur, validée sans
 * régénérer, porte encore ses séances ; et, même règle pour un gymnase (décision 2026-11-30), décoché et validé il naît
 * décoché, décoché sans valider il naît coché.
 *
 * Décor : SM1 et SF1 (rang 1, cochées par nature dans des vacances), deux séances chacune ; le Gymnase Nord ouvert du
 * lundi au jeudi à 18:00 ; un planning de saison en vigueur dont la version porte deux séances par équipe. « Valider »
 * est « Valider ces modifications » (`PendingChanges::apply`). La période naît par le geste du serveur
 * (`SchedulePlanProvisioner::provisionPeriodPlan`), sans repasser par le décor (qui recopierait l'état de travail dans
 * la version en vigueur). Jumeau de la nature seule : `PlanBirthTeamDefaultTest`.
 */
#[Group('integration')]
final class PlanBirthReadsInForceTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use ComposesPlanTeamsTrait;
    use ComposesPlanVenuesTrait;
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private Club $club;

    private Season $season;

    private string $seasonPlanId;

    private Team $sm1;

    private Team $sf1;

    private Venue $nord;

    private string $inForceId;

    /** Décochée du planning de saison puis validée : l'équipe naît décochée dans des vacances créées ensuite. */
    public function testATeamUncheckedAndValidatedIsBornUnchecked(): void
    {
        $this->uncheckInTheSeasonPlan($this->sm1);
        $this->validate();

        $holiday = $this->holidayPlan('2026-04-13');

        self::assertSame(['SM1' => false, 'SF1' => true], $this->participation($holiday), 'SM1, décochée en vigueur, naît décochée ; SF1 naît cochée par sa nature');
    }

    /** Née décochée, l'équipe se coche librement dans la période, et une validation du planning de saison ne la décoche pas. */
    public function testItIsThenCheckedFreelyInThePeriod(): void
    {
        $this->uncheckInTheSeasonPlan($this->sm1);
        $this->validate();
        $holiday = $this->holidayPlan('2026-04-13');
        self::assertFalse($this->participation($holiday)['SM1'], 'témoin : SM1 naît décochée');

        $this->teamLine($holiday, $this->sm1->getId())->setParticipating(true);
        $this->em->flush();
        $this->teamLine($this->seasonPlanId, $this->sf1->getId())->setSessionsPerWeek(3);
        $this->em->flush();
        $this->validate();
        $this->em->clear();

        self::assertTrue($this->participation($holiday)['SM1'], 'cochée dans la période, SM1 le reste après une validation du planning de saison');
        self::assertFalse($this->participation($this->seasonPlanId)['SM1'], 'et le planning de saison garde SM1 décochée : aucune case n\'en écrit une autre');
    }

    /** Décochée sans valider : la période naît du planning en vigueur, où l'équipe est cochée. */
    public function testATeamUncheckedWithoutValidatingIsBornChecked(): void
    {
        $this->uncheckInTheSeasonPlan($this->sm1);

        $holiday = $this->holidayPlan('2026-04-13');

        self::assertSame(['SM1' => true, 'SF1' => true], $this->participation($holiday), 'la décoche non validée ne vaut pas pour la période qui naît');
    }

    /** Même règle pour un gymnase : décoché du planning de saison puis validé, il naît décoché dans des vacances créées ensuite. */
    public function testAVenueUncheckedAndValidatedIsBornUnchecked(): void
    {
        $this->venueLine($this->seasonPlanId, $this->nord->getId())->setParticipating(false);
        $this->em->flush();
        $this->validate();

        $holiday = $this->holidayPlan('2026-04-13');

        self::assertFalse($this->venueLine($holiday, $this->nord->getId())->isParticipating(), 'le Gymnase Nord, décoché en vigueur, naît décoché');
    }

    /** Décoché sans valider : le gymnase naît coché, comme au planning de saison en vigueur. */
    public function testAVenueUncheckedWithoutValidatingIsBornChecked(): void
    {
        $this->venueLine($this->seasonPlanId, $this->nord->getId())->setParticipating(false);
        $this->em->flush();

        $holiday = $this->holidayPlan('2026-04-13');

        self::assertTrue($this->venueLine($holiday, $this->nord->getId())->isParticipating(), 'la décoche non validée du Gymnase Nord ne vaut pas pour la période qui naît');
    }

    /** Séances et plafond changés sans valider : la période naît aux valeurs en vigueur. */
    public function testSessionsChangedWithoutValidatingAreBornAtTheValuesInForce(): void
    {
        $this->teamLine($this->seasonPlanId, $this->sm1->getId())->setSessionsPerWeek(3)->setMaxSessionsPerDay(2);
        $this->em->flush();

        $holiday = $this->holidayPlan('2026-04-13');

        $line = self::getContainer()->get(PlanComposition::class)->lineOf($holiday, $this->sm1->getId());
        self::assertSame([2, 1], [$line->getSessionsPerWeek(), $line->getMaxSessionsPerDay()], 'SM1 naît à 2 séances et 1 par jour, les valeurs en vigueur, pas 3 et 2 de l\'état de travail');
    }

    /**
     * Décochée puis validée sans régénérer, l'équipe garde ses séances dans la version en vigueur ; des vacances de
     * Pâques nées ensuite et transcrites ne lui en donnent aucune, et donnent les siennes à SF1.
     */
    public function testTheTranscriptionGivesNoSessionToATeamUncheckedInForce(): void
    {
        $this->uncheckInTheSeasonPlan($this->sm1);
        $this->validate();
        self::assertSame(2, $this->sessionsOf($this->inForceId, $this->sm1), 'témoin : la version en vigueur, validée sans régénérer, porte encore les deux séances de SM1');

        $easter = $this->holidayPlan('2026-04-13');
        $transcribed = self::getContainer()->get(PeriodPlanTranscriber::class)->transcribe($easter)->scheduleId;

        self::assertSame(0, $this->sessionsOf($transcribed, $this->sm1), 'la transcription de Pâques ne donne aucune séance à SM1, décochée en vigueur');
        self::assertSame(2, $this->sessionsOf($transcribed, $this->sf1), 'témoin : SF1 garde ses deux séances');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $uid = uniqid('', true);
        $this->club = (new Club)->setName('En vigueur ' . $uid)->setSlug('en-vigueur-' . str_replace('.', '', $uid))->setTimezone('Europe/Paris')
            ->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);
        $this->em->flush();
        $this->scopeGucToClub($this->club->getId());
        $this->season = (new Season)->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);
        $this->em->flush();
        $this->seasonPlanId = SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $this->ensureProductionPriorityTiers();

        $this->sm1 = $this->team('SM1');
        $this->sf1 = $this->team('SF1');
        $this->nord = $this->newVenue($this->club->getId(), $this->season->getId(), 'Gymnase Nord')->setCanSplit(false);
        $this->em->flush();
        foreach ([1, 2, 3, 4] as $day) {
            $this->em->persist((new VenueTrainingSlot)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId($this->seasonPlanId)
                ->setVenueId($this->nord->getId())->setDayOfWeek($day)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)->setCapacity(1));
        }
        $this->em->flush();
        $this->layVenueLines($this->season->getId());

        // Le planning de saison en vigueur : sa version porte deux séances par équipe, sa copie l'état du décor.
        $version = $this->settleSeasonPlan($this->season);
        $this->inForceId = $version->getId();
        foreach ([[$this->sm1, 1], [$this->sm1, 3], [$this->sf1, 2], [$this->sf1, 4]] as [$team, $day]) {
            $this->em->persist((new ScheduleSlotTemplate)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
                ->setScheduleId($this->inForceId)->setTeamId($team->getId())->setVenueId($this->nord->getId())
                ->setDayOfWeek($day)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        }
        $this->em->flush();
    }

    private function team(string $name): Team
    {
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSportCategoryId('33333333-3333-3333-3333-333333333333')->setPriorityTierId(1)->setName($name);
        $this->em->persist($team);
        $this->em->flush();
        $this->setSocleTeam($this->season->getId(), $team->getId(), 2);

        return $team;
    }

    /** Le geste de la case, au planning de saison, sans valider. */
    private function uncheckInTheSeasonPlan(Team $team): void
    {
        $this->teamLine($this->seasonPlanId, $team->getId())->setParticipating(false);
        $this->em->flush();
    }

    /** « Valider ces modifications » : la version en vigueur adopte l'état de travail, sans régénérer. */
    private function validate(): void
    {
        self::getContainer()->get(PendingChanges::class)->apply($this->seasonPlanId);
        $this->em->flush();
    }

    /** Des vacances d'une semaine à partir de ce lundi, nées par le geste du serveur ; rend leur plan. */
    private function holidayPlan(string $monday): string
    {
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Vacances ' . $monday)
            ->setStartDate(new DateTimeImmutable($monday))->setEndDate(new DateTimeImmutable($monday . ' +4 days'));
        $this->em->persist($entry);
        $this->em->flush();
        $planId = self::getContainer()->get(SchedulePlanProvisioner::class)->provisionPeriodPlan($entry->getId());
        Assert::assertIsString($planId, 'les vacances naissent avec leur plan');
        $this->em->flush();

        return $planId;
    }

    /** @return array{SM1: bool, SF1: bool} */
    private function participation(string $planId): array
    {
        $lines = self::getContainer()->get(PlanComposition::class)->teamsOf($planId);

        return ['SM1' => $lines[$this->sm1->getId()]->isParticipating(), 'SF1' => $lines[$this->sf1->getId()]->isParticipating()];
    }

    private function sessionsOf(string $scheduleId, Team $team): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM schedule_slot_template WHERE schedule_id = ? AND team_id = ?', [$scheduleId, $team->getId()]);
    }
}
