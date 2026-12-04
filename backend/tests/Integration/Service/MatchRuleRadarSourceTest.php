<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Club;
use App\Entity\Fixture;
use App\Entity\MatchConstraint;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\Venue;
use App\Enum\ConstraintScope;
use App\Enum\FixtureHomeAway;
use App\Enum\RuleIntensity;
use App\Enum\SeasonStatus;
use App\Enum\TeamLevel;
use App\Plans\PlanComposition;
use App\Service\ConflictRadarLoader;
use App\Service\SeasonResolver;
use App\Tests\CreatesCompetitionsTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Promesse : une règle de match saisie dans l'onglet « Contraintes » des matchs atteint le radar de conflits. Un match
 * à domicile posé hors d'une règle stricte du club est signalé `CLUB_RULE_VIOLATION`, un match à domicile posé dans un
 * gymnase interdit à son équipe est signalé `TEAM_VENUE_FORBIDDEN`, une fois chacun.
 *
 * Le test passe par {@see ConflictRadarLoader} (la lecture des règles stockées), pas par le détecteur seul que
 * `MatchConflictDetectorTest` nourrit à la main. La troisième sorte de règle de match, l'indisponibilité d'un coach,
 * est gardée au même niveau par {@see MatchCoachUnavailableRadarSourceTest}.
 */
#[Group('integration')]
final class MatchRuleRadarSourceTest extends KernelTestCase
{
    use CreatesCompetitionsTrait;
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private ConflictRadarLoader $radar;

    private Club $club;

    private Season $season;

    private Team $team;

    private Venue $venue;

    private string $saturday;

    public function testAHomeMatchOutsideAStrictClubRuleIsSignalledOnce(): void
    {
        $rule = (new MatchConstraint)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setScope(ConstraintScope::CLUB)->setRuleType(RuleIntensity::HARD)->setDaysOfWeek([6])
            ->setKickoffMax(new DateTimeImmutable('21:00'));
        $this->em->persist($rule);
        $fixture = $this->homeFixture('21:30');

        $signalled = $this->conflictsOn($fixture, 'CLUB_RULE_VIOLATION');

        self::assertCount(1, $signalled, 'le samedi 21h30 viole « pas après 21h » le samedi : une alerte');
    }

    public function testAHomeMatchInAForbiddenVenueIsSignalledOnce(): void
    {
        $ban = (new MatchConstraint)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setScope(ConstraintScope::TEAM)->setScopeTargetId($this->team->getId())->setVenueId($this->venue->getId())
            ->setRuleType(RuleIntensity::HARD)->setDaysOfWeek([]);
        $this->em->persist($ban);
        $fixture = $this->homeFixture('15:00');

        $signalled = $this->conflictsOn($fixture, 'TEAM_VENUE_FORBIDDEN');

        self::assertCount(1, $signalled, 'le gymnase interdit à l\'équipe : une alerte');
        self::assertSame($this->venue->getId(), $signalled[0]['venueId'] ?? null);
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->radar = self::getContainer()->get(ConflictRadarLoader::class);

        $uid = uniqid('', true);
        $this->club = (new Club)
            ->setName('Radar règles ' . $uid)->setSlug('radar-regles-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);
        $this->em->flush();
        $this->scopeGucToClub($this->club->getId());

        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $this->season = (new Season)
            ->setClubId($this->club->getId())->setName((string) $year)
            ->setStartDate(new DateTimeImmutable($year . '-08-01'))->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($this->season);

        $sport = $this->em->getRepository(Sport::class)->findOneBy(['isActive' => true]);
        if (!$sport instanceof Sport) {
            $sport = (new Sport)->setName('Basket ' . $uid)->setSlug('basket-' . $uid)->setIsActive(true);
            $this->em->persist($sport);
        }
        $category = (new SportCategory)->setClubId($this->club->getId())->setSportId($sport->getId())->setName('U15M-' . $uid);
        $this->em->persist($category);

        $this->team = (new Team)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSportCategoryId($category->getId())
            ->setPriorityTierId(3)->setName('U15M1')->setLevel(TeamLevel::REGIONAL)->setIsActive(true);
        $this->em->persist($this->team);
        $this->venue = $this->newVenue($this->club->getId(), $this->season->getId(), 'Gymnase Nord');
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($this->season->getId(), [$this->team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());

        $this->saturday = new DateTimeImmutable('today')->modify('next saturday')->format('Y-m-d');
    }

    private function homeFixture(string $kickoff): Fixture
    {
        $competition = $this->competitionFor($this->team->getId(), 'Régionale U15 ' . uniqid('', true));
        $fixture = (new Fixture)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setTeamId($this->team->getId())
            ->setCompetitionId($competition->getId())->setMatchDate(new DateTimeImmutable($this->saturday))
            ->setHomeAway(FixtureHomeAway::HOME)->setOpponentLabel('Adversaire')->setVenueId($this->venue->getId());
        $fixture->setKickoffTime(new DateTimeImmutable($kickoff));
        $this->em->persist($fixture);
        $this->em->flush();

        return $fixture;
    }

    /** @return list<array<string, mixed>> les alertes de ce type portées sur ce match */
    private function conflictsOn(Fixture $fixture, string $type): array
    {
        $conflicts = $this->radar->conflicts($this->club->getId(), $this->season->getId())['conflicts'];

        return array_values(array_filter($conflicts, static function (array $conflict) use ($fixture, $type): bool {
            $view = \is_array($conflict['fixture'] ?? null) ? $conflict['fixture'] : [];

            return $type === ($conflict['type'] ?? null) && ($view['fixtureId'] ?? null) === $fixture->getId();
        }));
    }
}
