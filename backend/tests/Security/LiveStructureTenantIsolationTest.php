<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Club;
use App\Entity\CoachPlayerMembership;
use App\Entity\Constraint;
use App\Entity\Fixture;
use App\Entity\PriorityTier;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Enum\FixtureHomeAway;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Service\ConflictRadarLoader;
use App\Service\MatchPlacementPayloadBuilder;
use App\Service\PlacedSessionPersonConflictDetector;
use App\Structure\LiveStructure;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesCompetitionsTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

/**
 * NR BLOQUANT — ISOLATION ENTRE CLUBS (abus, lot 12) : aucun lecteur de la structure du jour ne rend la
 * structure d'un autre club, même quand la connexion porte encore le club de l'autre.
 *
 * Depuis le lot 12, les matchs, le radar et les conflits de séances lisent les équipes, gymnases, liens
 * équipe-coach et coachs-joueurs EN DIRECT (`LiveStructure`), club ET saison dans la clause. Le danger :
 * un processus (worker, commande) dont la connexion est restée sur le club B et qui sert le club A avec
 * un identifiant de saison de B. La RLS laisse alors passer les lignes de B ; seule la clause club du
 * lecteur les arrête. Chaque cas appelle donc un lecteur au nom du club A, avec la saison de B, sous la
 * connexion de B — et chaque cas a son témoin : le même appel au nom de B rend bien la donnée de B (un
 * décor vide ne prouverait rien).
 *
 * Une donnée par lecteur : la porte elle-même (quatre familles), la demande de placement des matchs
 * (worker), le radar des conflits de match, les conflits de personnes sur les séances placées. Le volet
 * HTTP (un club ne lit jamais le radar d'un autre) est déjà gardé par `MatchTenantIsolationTest`
 * (`/api/fixtures/conflicts`, :1230) : il n'est pas redit ici.
 */
#[Group('phase1')]
#[Group('integration')]
final class LiveStructureTenantIsolationTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesCompetitionsTrait;
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private const array STRUCTURE = [Team::class, Venue::class, TeamCoach::class, CoachPlayerMembership::class];

    private EntityManagerInterface $em;

    private Club $clubA;

    /** @var array{clubId: string, seasonId: string, teams: list<string>, venues: list<string>, coach: string, player: string} */
    private array $b;

    /** La structure du jour ne rend, pour aucune des quatre familles, une ligne de B demandée au nom de A. */
    public function testTheLiveStructureNeverServesAnotherClubsRows(): void
    {
        $live = self::getContainer()->get(LiveStructure::class);
        self::assertInstanceOf(LiveStructure::class, $live);

        foreach (self::STRUCTURE as $family) {
            $this->scopeGucToClub($this->b['clubId']);
            self::assertNotSame([], $live->rows($this->b['clubId'], $this->b['seasonId'], $family), 'témoin : B lit sa propre famille ' . $family);
            self::assertSame([], $live->rows($this->clubA->getId(), $this->b['seasonId'], $family), 'la famille ' . $family . ' de B ne sort jamais au nom de A, connexion restée sur B');
        }
    }

    /** La structure du jour ne lit que ses quatre familles : toute autre classe est refusée, jamais lue en direct. */
    public function testTheLiveStructureRefusesAnyOtherFamily(): void
    {
        $live = self::getContainer()->get(LiveStructure::class);
        self::assertInstanceOf(LiveStructure::class, $live);
        $this->scopeGucToClub($this->b['clubId']);

        $refused = false;
        try {
            $live->rows($this->b['clubId'], $this->b['seasonId'], Constraint::class);
        } catch (Throwable) {
            $refused = true;
        }
        self::assertTrue($refused, 'une règle n\'est pas de la structure : la lecture en direct la refuse');
    }

    /** La demande de placement des matchs (worker) préparée pour A ne porte aucune équipe, aucun gymnase, aucun coach de B. */
    public function testMatchPlacementPayloadNeverCarriesAnotherClubsStructure(): void
    {
        $builder = self::getContainer()->get(MatchPlacementPayloadBuilder::class);
        self::assertInstanceOf(MatchPlacementPayloadBuilder::class, $builder);
        $this->scopeGucToClub($this->b['clubId']);
        $clubB = $this->em->find(Club::class, $this->b['clubId']);
        self::assertInstanceOf(Club::class, $clubB);

        $own = $this->structureOf($builder->build($clubB, $this->b['seasonId'])['payload']);
        self::assertStringContainsString($this->b['teams'][0], $own, 'témoin : la demande de B porte ses équipes');
        self::assertStringContainsString($this->b['coach'], $own, 'témoin : la demande de B porte son coach');

        $forA = $this->structureOf($builder->build($this->clubA, $this->b['seasonId'])['payload']);
        foreach ([...$this->b['teams'], ...$this->b['venues'], $this->b['coach'], $this->b['player']] as $idOfB) {
            self::assertStringNotContainsString($idOfB, $forA, 'la demande préparée pour A ne porte rien de la structure de B');
        }
    }

    /** Le radar des matchs calculé pour A ne porte jamais un coach de B. */
    public function testConflictRadarNeverCarriesAnotherClubsCoach(): void
    {
        $radar = self::getContainer()->get(ConflictRadarLoader::class);
        self::assertInstanceOf(ConflictRadarLoader::class, $radar);
        $this->scopeGucToClub($this->b['clubId']);

        $own = $radar->conflicts($this->b['clubId'], $this->b['seasonId']);
        self::assertContains($this->b['coach'], array_column([...$own['conflicts'], ...$own['held']], 'coachId'), 'témoin : le radar de B porte le coach de B en double');

        $forA = $radar->conflicts($this->clubA->getId(), $this->b['seasonId']);
        self::assertNotContains($this->b['coach'], array_column([...$forA['conflicts'], ...$forA['held']], 'coachId'), 'le radar calculé pour A ne porte jamais un coach de B');
    }

    /** Les conflits de personnes sur les séances placées, calculés pour A, ne nomment jamais une personne de B. */
    public function testPlacedSessionConflictsNeverNameAnotherClubsPerson(): void
    {
        $detector = self::getContainer()->get(PlacedSessionPersonConflictDetector::class);
        self::assertInstanceOf(PlacedSessionPersonConflictDetector::class, $detector);
        $this->scopeGucToClub($this->b['clubId']);

        $own = $detector->detect($this->b['clubId'], $this->b['seasonId']);
        self::assertContains($this->b['coach'], array_column($own['conflicts'], 'personId'), 'témoin : B voit son coach à deux endroits');

        $forA = $detector->detect($this->clubA->getId(), $this->b['seasonId']);
        self::assertNotContains($this->b['coach'], array_column($forA['conflicts'], 'personId'), 'les conflits calculés pour A ne nomment jamais une personne de B');
        self::assertStringNotContainsString($this->b['coach'], (string) json_encode($forA['conflicts'], \JSON_THROW_ON_ERROR));
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;

        $suffix = bin2hex(random_bytes(4));
        $this->clubA = $this->newClub('Club A ' . $suffix, 'live-a-' . $suffix);
        $this->b = $this->seedClubB($suffix);
    }

    private function newClub(string $name, string $slug): Club
    {
        $club = (new Club)->setName($name)->setSlug($slug)->setTimezone('Europe/Paris')->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $this->em->persist($club);
        $this->em->flush();

        return $club;
    }

    /**
     * Le club B : deux équipes, deux gymnases, un coach principal des deux équipes (deux matchs qui se
     * chevauchent, deux séances placées en même temps dans deux gymnases), un coach-joueur. Son planning
     * de saison est validé : ses lecteurs ont de quoi rendre un conflit.
     *
     * @return array{clubId: string, seasonId: string, teams: list<string>, venues: list<string>, coach: string, player: string}
     */
    private function seedClubB(string $suffix): array
    {
        $clubId = $this->newClub('Club B ' . $suffix, 'live-b-' . $suffix)->getId();
        $this->scopeGucToClub($clubId);

        $season = (new Season)->setClubId($clubId)->setName('2026-2027')->setStartDate(new DateTimeImmutable('-3 months'))->setEndDate(new DateTimeImmutable('+9 months'))->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        $seasonId = $season->getId();

        $venueIds = [];
        foreach (['Gymnase B1', 'Gymnase B2'] as $name) {
            $venue = $this->newVenue($clubId, $seasonId, $name);
            $this->em->persist($venue);
            $this->em->flush();
            $venueIds[] = $venue->getId();
        }

        $sport = (new Sport)->setName('Basketball')->setSlug('live-' . $suffix)->setIsActive(true);
        $this->em->persist($sport);
        $this->em->flush();
        $category = (new SportCategory)->setClubId($clubId)->setSportId($sport->getId())->setName('U13')->setIsCustom(false)->setSortOrder(0);
        $this->em->persist($category);
        $this->em->flush();
        $tier = $this->em->getRepository(PriorityTier::class)->find(1);
        if (!$tier instanceof PriorityTier) {
            $tier = (new PriorityTier)->setId(1)->setLabel('S')->setName('Senior')->setColor('#FF0000')->setOrToolsWeight(100)->setDefaultMinSessions(2);
            $this->em->persist($tier);
            $this->em->flush();
        }

        $teamIds = [];
        foreach (['U13F B', 'U13M B'] as $name) {
            $team = (new Team)->setClubId($clubId)->setSeasonId($seasonId)->setSportCategoryId($category->getId())->setPriorityTierId($tier->getId())->setName($name)->setIsActive(true);
            $this->em->persist($team);
            $this->em->flush();
            self::getContainer()->get(PlanComposition::class)->ensureLines($seasonId, [$team->getId() => ['sessionsPerWeek' => 2]]);
            $this->em->flush();
            $teamIds[] = $team->getId();
        }

        $schedule = $this->settleSeasonPlan($season);

        $coach = $this->newCoach($clubId, $seasonId, 'Anna', 'Dupont');
        $player = $this->newCoach($clubId, $seasonId, 'Bruno', 'Martin');
        $this->em->persist($coach);
        $this->em->persist($player);
        $this->em->flush();

        foreach ($teamIds as $i => $teamId) {
            $this->em->persist((new TeamCoach)->setClubId($clubId)->setSeasonId($seasonId)->setTeamId($teamId)->setCoachId($coach->getId())->setRole(TeamCoachRole::MAIN));
            $fixture = (new Fixture)
                ->setClubId($clubId)
                ->setSeasonId($seasonId)
                ->setTeamId($teamId)
                ->setCompetitionId($this->friendlyCompetitionIdFor($teamId, $clubId, $seasonId))
                // Un match à venir : le radar écarte les matchs déjà joués (aujourd'hui du club).
                ->setMatchDate(new DateTimeImmutable('+30 days'))
                ->setHomeAway(FixtureHomeAway::HOME)
                ->setOpponentLabel('Adversaire')
                ->setKickoffTime(DateTimeImmutable::createFromFormat('!H:i', 0 === $i ? '16:00' : '16:30') ?: null);
            $this->em->persist($fixture);
            $this->em->persist((new ScheduleSlotTemplate)
                ->setClubId($clubId)
                ->setSeasonId($seasonId)
                ->setScheduleId($schedule->getId())
                ->setTeamId($teamId)
                ->setVenueId($venueIds[$i])
                ->setDayOfWeek(2)
                ->setStartTime(new DateTimeImmutable('18:00'))
                ->setDurationMinutes(90)
                ->setCoachLateToleranceMinutes(0));
        }
        $this->em->persist((new CoachPlayerMembership)->setClubId($clubId)->setSeasonId($seasonId)->setTeamId($teamIds[0])->setCoachId($player->getId())->setIsActive(true));
        $this->em->flush();
        // Le planning de saison validé porte la copie du décor à cet instant (l'état en vigueur).
        SeasonPlanOf::keepTheSeasonInForce(self::getContainer(), $seasonId);

        return ['clubId' => $clubId, 'seasonId' => $seasonId, 'teams' => $teamIds, 'venues' => $venueIds, 'coach' => $coach->getId(), 'player' => $player->getId()];
    }

    /**
     * La part « structure » d'une demande de placement (équipes avec leurs coachs et joueurs, gymnases,
     * occupations d'entraînement) — les matchs eux-mêmes se lisent sous la RLS et ne sont pas de la structure.
     *
     * @param array<string, mixed> $payload
     */
    private function structureOf(array $payload): string
    {
        return (string) json_encode([$payload['teams'] ?? null, $payload['venues'] ?? null, $payload['trainingOccupancies'] ?? null], \JSON_THROW_ON_ERROR);
    }
}
