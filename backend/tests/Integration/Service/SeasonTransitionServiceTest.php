<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Club;
use App\Entity\ClubLeagueWindow;
use App\Entity\Coach;
use App\Entity\CoachPlayerMembership;
use App\Entity\Constraint;
use App\Entity\ImplicitRuleSetting;
use App\Entity\MatchConstraint;
use App\Entity\PriorityTier;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\SchedulePlan;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\TeamLink;
use App\Entity\TeamMatchHabit;
use App\Entity\Venue;
use App\Entity\VenueMatchWindow;
use App\Entity\VenueTrainingSlot;
use App\Enum\CoachGender;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\ImplicitRuleKey;
use App\Enum\MatchWeek;
use App\Enum\RuleIntensity;
use App\Enum\SchedulePlanType;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Enum\TeamLinkType;
use App\Plans\PlanBirth;
use App\Plans\PlanComposition;
use App\Plans\SoclePlan;
use App\Service\ScheduleConstraintBuilder;
use App\Service\SeasonAlreadyTransitionedException;
use App\Service\SeasonResolver;
use App\Service\SeasonTransitionService;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\StoresTravelRuleTrait;
use App\Tests\Support\SubscribesClub;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Season transition copy NR (spec transition-de-saison §2-3): the ENTRIES of
 * N are copied into N+1 with every cross-reference remapped, permanent
 * constraints only, no link back to season N, and NOTHING generated copied.
 */
#[Group('phase1')]
#[Group('integration')]
final class SeasonTransitionServiceTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesPeopleAndPlacesTrait;
    use StoresTravelRuleTrait;
    use SubscribesClub;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private SeasonTransitionService $service;

    public function testCopiesTheFullEntryGraphWithRemappedReferences(): void
    {
        [$club, $season, $refs] = $this->createClubGraph();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        // Season shell: dates +1 year, draft, gates null, lineage in transitionData.
        self::assertSame($club->getId(), $target->getClubId());
        self::assertSame($season->getStartDate()->modify('+1 year')->format('Y-m-d'), $target->getStartDate()->format('Y-m-d'));
        self::assertSame(SeasonStatus::DRAFT, $target->getStatus());
        self::assertNull($this->chosenPlanVersion($target), 'N+1 starts as an empty espace de travail');
        self::assertSame($season->getId(), $target->getTransitionData()['sourceSeasonId']);
        self::assertSame($target->getId(), $season->getTransitionData()['transitionedTo']);

        $counts = $target->getTransitionData()['counts'];
        self::assertSame(
            ['venues' => 2, 'venueTrainingSlots' => 1, 'coaches' => 2, 'teams' => 2, 'teamCoaches' => 1, 'coachPlayerMemberships' => 1, 'constraints' => 3],
            $counts,
        );

        // Venue copy + slot remap.
        $newVenues = $this->em->getRepository(Venue::class)->findBy(['seasonId' => $target->getId()], ['name' => 'ASC']);
        self::assertCount(2, $newVenues);
        // P4-187a — les alias de salle confirmés suivent la copie N+1.
        self::assertSame(['gymnase mateo'], $newVenues[0]->getExternalLabels());
        self::assertSame([], $newVenues[1]->getExternalLabels());
        $newSlot = $this->em->getRepository(VenueTrainingSlot::class)->findOneBy(['seasonId' => $target->getId()]);
        self::assertSame($newVenues[0]->getId(), $newSlot?->getVenueId());

        // P1-4 PR B — match access windows follow (city-hall convention renews),
        // remapped to the copied venue.
        $newWindow = $this->em->getRepository(VenueMatchWindow::class)->findOneBy(['seasonId' => $target->getId()]);
        self::assertSame($newVenues[0]->getId(), $newWindow?->getVenueId());
        self::assertSame('14:00', $newWindow?->getStartTime()->format('H:i'));

        // P1-4 PR C — habitude remappée (équipe + gymnase), passerelle remappée
        // des DEUX côtés et toujours normalisée (teamAId < teamBId).
        $newTeamsById = $this->em->getRepository(Team::class)->findBy(['seasonId' => $target->getId()]);
        $newTeamIds = array_map(static fn (Team $t): string => $t->getId(), $newTeamsById);
        $newHabit = $this->em->getRepository(TeamMatchHabit::class)->findOneBy(['seasonId' => $target->getId()]);
        self::assertNotNull($newHabit);
        self::assertContains($newHabit->getTeamId(), $newTeamIds);
        self::assertSame('15:30', $newHabit->getKickoffTime()->format('H:i'));
        self::assertSame($newVenues[0]->getId(), $newHabit->getVenueId());
        // P4-271 — le tag de semaine A/B/toutes se renouvelle avec la saison.
        self::assertSame(MatchWeek::B, $newHabit->getWeek());
        // P4-272 ① — la copie club de l'enveloppe ligue suit la saison (verbatim).
        $newLeagueWindow = $this->em->getRepository(ClubLeagueWindow::class)->findOneBy(['seasonId' => $target->getId()]);
        self::assertNotNull($newLeagueWindow);
        self::assertSame('Seniors', $newLeagueWindow->getCategory());
        self::assertSame('REGIONAL', $newLeagueWindow->getLevel());
        self::assertSame(6, $newLeagueWindow->getDayOfWeek());
        self::assertSame('14:00', $newLeagueWindow->getKickoffMin()->format('H:i'));
        self::assertSame('16:00', $newLeagueWindow->getKickoffMax()->format('H:i'));
        // P4-272 ③ — la règle de match du club suit la saison (verbatim, scope CLUB).
        $newClubRule = $this->em->getRepository(MatchConstraint::class)->findOneBy(['seasonId' => $target->getId(), 'scope' => ConstraintScope::CLUB]);
        self::assertNotNull($newClubRule);
        self::assertSame(ConstraintScope::CLUB, $newClubRule->getScope());
        self::assertSame(RuleIntensity::HARD, $newClubRule->getRuleType());
        self::assertSame([6], $newClubRule->getDaysOfWeek());
        self::assertNull($newClubRule->getKickoffMin());
        self::assertSame('21:00', $newClubRule->getKickoffMax()?->format('H:i'));
        // P4-272 ④ — l'interdiction de gymnase (scope TEAM) suit la saison, REMAPPÉE :
        // l'équipe pointe l'équipe COPIÉE, le gymnase le gymnase COPIÉ (jamais un id de N).
        $newVenueBan = $this->em->getRepository(MatchConstraint::class)->findOneBy(['seasonId' => $target->getId(), 'scope' => ConstraintScope::TEAM]);
        self::assertNotNull($newVenueBan);
        self::assertSame(RuleIntensity::HARD, $newVenueBan->getRuleType());
        self::assertSame([], $newVenueBan->getDaysOfWeek());
        self::assertContains($newVenueBan->getScopeTargetId(), $newTeamIds, 'l\'équipe visée est l\'équipe COPIÉE');
        self::assertSame($newVenues[0]->getId(), $newVenueBan->getVenueId(), 'le gymnase interdit est le gymnase COPIÉ (Gym A)');
        // P4-272 ⑤ — l'indisponibilité d'entraîneur (scope COACH) suit la saison, REMAPPÉE :
        // le coach pointe le coach COPIÉ (jamais un id de N), jours + fourchette conservés, SOFT.
        $newCoachUnavailability = $this->em->getRepository(MatchConstraint::class)->findOneBy(['seasonId' => $target->getId(), 'scope' => ConstraintScope::COACH]);
        self::assertNotNull($newCoachUnavailability);
        self::assertSame(RuleIntensity::PREFERRED, $newCoachUnavailability->getRuleType());
        self::assertSame([6], $newCoachUnavailability->getDaysOfWeek());
        self::assertSame('14:00', $newCoachUnavailability->getKickoffMin()?->format('H:i'));
        self::assertSame('16:00', $newCoachUnavailability->getKickoffMax()?->format('H:i'));
        $copiedCoachIds = array_map(static fn (Coach $c): string => $c->getId(), $this->em->getRepository(Coach::class)->findBy(['seasonId' => $target->getId()]));
        self::assertContains($newCoachUnavailability->getScopeTargetId(), $copiedCoachIds, 'le coach visé est le coach COPIÉ (jamais un id de N)');
        $newTeamLink = $this->em->getRepository(TeamLink::class)->findOneBy(['seasonId' => $target->getId()]);
        self::assertNotNull($newTeamLink);
        self::assertContains($newTeamLink->getTeamAId(), $newTeamIds);
        self::assertContains($newTeamLink->getTeamBId(), $newTeamIds);
        self::assertLessThan(0, strcasecmp($newTeamLink->getTeamAId(), $newTeamLink->getTeamBId()));
        // L'intensité côté entraînement suit la recopie (non-défaut : prouve le set).
        self::assertSame(RuleIntensity::HARD, $newTeamLink->getTrainingIntensity());

        // Lot 6, PR 7b — le temps de trajet vit dans sa saison, entre deux gymnases : la saison suivante reçoit sa
        // copie, entre les gymnases COPIÉS (jamais un id de N), rangée plus petit identifiant d'abord ; minutes ET source
        // MANUAL intactes. La ligne de la saison en cours reste, à l'identique.
        $travelsOf = fn (string $seasonId): array => $this->em->getConnection()->fetchAllAssociative(
            'SELECT venue_a_id::text AS venue_a_id, venue_b_id::text AS venue_b_id, driving_minutes, driving_source FROM venue_travel_time WHERE club_id = ? AND season_id = ?',
            [$club->getId(), $seasonId],
        );
        $newVenueIds = [$newVenues[0]->getId(), $newVenues[1]->getId()];
        sort($newVenueIds, \SORT_STRING);
        self::assertSame(
            [['venue_a_id' => $newVenueIds[0], 'venue_b_id' => $newVenueIds[1], 'driving_minutes' => 22, 'driving_source' => 'MANUAL']],
            $travelsOf($target->getId()),
            'la saison suivante a sa ligne, entre les gymnases copiés, minutes et source recopiées',
        );
        $sourceVenueIds = [$refs['venueA']->getId(), $refs['venueB']->getId()];
        sort($sourceVenueIds, \SORT_STRING);
        self::assertSame(
            [['venue_a_id' => $sourceVenueIds[0], 'venue_b_id' => $sourceVenueIds[1], 'driving_minutes' => 22, 'driving_source' => 'MANUAL']],
            $travelsOf($season->getId()),
            'la ligne de la saison en cours reste, à l\'identique',
        );

        // Team: name untouched (lot 9, PR 6 : le gymnase imposé ne vit plus sur l'équipe ; sa règle « impose ce gymnase »
        // se recopie remappée, testConstraintsArePermanentOnlyWithRemappedTargets).
        $newTeams = $this->em->getRepository(Team::class)->findBy(['seasonId' => $target->getId()], ['name' => 'ASC']);
        self::assertSame('SM1', $newTeams[0]->getName());
        // Club-scoped referentials shared: same category/tier ids.
        self::assertSame($refs['teamA']->getSportCategoryId(), $newTeams[0]->getSportCategoryId());

        // Links remapped on BOTH ends.
        $newLink = $this->em->getRepository(TeamCoach::class)->findOneBy(['seasonId' => $target->getId()]);
        self::assertSame($newTeams[0]->getId(), $newLink?->getTeamId());
        self::assertSame($this->copiedCoach($target, $refs['anna'])->getId(), $newLink?->getCoachId());
        // Lot 6, PR 7a — la saison suivante recopie chaque coach sur une ligne neuve (identité : testTheNextSeasonCoachLineCarriesACopyOfTheFiveIdentityFields).
        self::assertNotSame($refs['anna']->getId(), $this->copiedCoach($target, $refs['anna'])->getId(), 'le coach de la saison suivante est une ligne neuve');
        // Le destinataire choisi et l'ordre de liaison passent à la saison suivante (premier lié = défaut).
        self::assertTrue($newLink?->isWishRecipient(), 'le choix du gestionnaire est mémorisé d\'une saison à l\'autre');
        self::assertSame('2025-09-15', $newLink?->getCreatedAt()->format('Y-m-d'));
        $newMembership = $this->em->getRepository(CoachPlayerMembership::class)->findOneBy(['seasonId' => $target->getId()]);
        self::assertSame($newTeams[1]->getId(), $newMembership?->getTeamId());
    }

    /** D12 : la convention mairie se renouvelle, un fait daté non : une ouverture n'existe pas la saison suivante. */
    public function testADatedOpeningIsNeverCopiedToTheNextSeason(): void
    {
        [, $season, $refs] = $this->createClubGraph();
        $opening = new VenueMatchWindow;
        $opening->setClubId($season->getClubId());
        $opening->setSeasonId($season->getId());
        $opening->setVenueId($refs['venueA']->getId());
        $opening->setOpeningDate(new DateTimeImmutable('2027-03-14'));
        $opening->setLabel('Tournoi');
        $opening->setStartTime(new DateTimeImmutable('09:00'));
        $opening->setEndTime(new DateTimeImmutable('18:00'));
        $this->em->persist($opening);
        $this->em->flush();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $copied = $this->em->getRepository(VenueMatchWindow::class)->findBy(['seasonId' => $target->getId()]);
        self::assertCount(1, $copied, 'seule la ligne du samedi suit');
        self::assertSame(6, $copied[0]->getDayOfWeek());
        self::assertNull($copied[0]->getOpeningDate());
    }

    public function testConstraintsArePermanentOnlyWithRemappedTargets(): void
    {
        [, $season, $refs] = $this->createClubGraph();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $copied = $this->em->getRepository(Constraint::class)->findBy(['seasonId' => $target->getId()], ['name' => 'ASC']);
        // The dated constraint (calendarEntryId set) is NOT copied.
        self::assertCount(3, $copied);
        self::assertSame(['Coach indispo', 'Salle imposée', 'Salle interdite'], [$copied[0]->getName(), $copied[1]->getName(), $copied[2]->getName()]);

        $newCoach = $this->copiedCoach($target, $refs['anna']);
        $newVenueB = $this->em->getRepository(Venue::class)->findOneBy(['seasonId' => $target->getId(), 'name' => 'Gym B']);

        // scopeTargetId remapped per scope; config id keys remapped too.
        self::assertSame($newCoach->getId(), $copied[0]->getScopeTargetId());
        self::assertArrayNotHasKey('coachId', $copied[0]->getConfig(), 'La cible du coach est le scope (SEC-13), jamais le config.');
        self::assertSame($newVenueB?->getId(), $copied[2]->getConfig()['forbiddenVenueId']);
        // D-08 : `forcedVenueId` n'était PAS dans la liste de remap — la contrainte partait
        // en saison N+1 avec l'uuid du gymnase de l'ancienne saison, sans skip ni log.
        self::assertSame($newVenueB?->getId(), $copied[1]->getConfig()['forcedVenueId'], 'forcedVenueId doit être remappé comme les autres clés uuid.');
    }

    /**
     * Bulle, PR 3b (ligne 25) : « Préparer la saison suivante » ne reprend que les règles et les passerelles du planning
     * de saison ; ni les copies portées par un plan de période, ni une règle propre à la période n'y passent.
     */
    public function testTheNextSeasonTakesOnlyTheSeasonPlanRulesAndLinks(): void
    {
        [$club, $season, $refs] = $this->createClubGraph();
        $plan = (new SchedulePlan)->setClubId($club->getId())->setSeasonId($season->getId())->setType(SchedulePlanType::CLOSURE)
            ->setName('Fermeture de février')->setStartDate($season->getStartDate()->modify('+6 months'))->setEndDate($season->getStartDate()->modify('+6 months +6 days'));
        $this->em->persist($plan);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($season->getId());
        self::getContainer()->get(PlanBirth::class)->copy(SeasonPlanOf::id(self::getContainer(), $season->getId()), $plan->getId());
        $this->em->persist((new Constraint)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId($plan->getId())->setName('Propre à février')
            ->setScope(ConstraintScope::TEAM)->setScopeTargetId($refs['teamA']->getId())->setFamily(ConstraintFamily::DAY)->setRuleType(RuleIntensity::HARD)->setConfig(['forbiddenDays' => [3]]));
        $this->em->flush();
        $connection = $this->em->getConnection();
        self::assertGreaterThan(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM "constraint" WHERE schedule_plan_id = ? AND copied_from_id IS NOT NULL', [$plan->getId()]), 'témoin : la fermeture porte les copies des règles de saison');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM team_link WHERE schedule_plan_id = ? AND copied_from_id IS NOT NULL', [$plan->getId()]), 'témoin : et la copie de la passerelle');

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $nextSocle = SeasonPlanOf::id(self::getContainer(), $target->getId());
        self::assertSame(
            ['Coach indispo', 'Salle imposée', 'Salle interdite'],
            array_map('strval', $connection->fetchFirstColumn('SELECT name FROM "constraint" WHERE season_id = ? ORDER BY name', [$target->getId()])),
            'la saison suivante reprend les règles permanentes du planning de saison, une fois chacune, sans la règle propre à la fermeture',
        );
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM team_link WHERE season_id = ?', [$target->getId()]), 'une passerelle, celle du planning de saison');
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT (SELECT COUNT(*) FROM "constraint" WHERE season_id = :s AND (schedule_plan_id <> :p OR copied_from_id IS NOT NULL)) + (SELECT COUNT(*) FROM team_link WHERE season_id = :s AND (schedule_plan_id <> :p OR copied_from_id IS NOT NULL))',
            ['s' => $target->getId(), 'p' => $nextSocle],
        ), 'tout ce qui passe est rangé dans le planning de saison suivant, sans rattachement à une copie');
    }

    public function testDanglingConstraintReferencesAreSkippedNotPropagated(): void
    {
        [$club, $season] = $this->createClubGraph();
        // A constraint whose scope target no longer exists in N (deleted entity)
        // and one whose config id is dangling — both must NOT be copied.
        $ghost = new Constraint;
        $ghost->setClubId($club->getId());
        $ghost->setSeasonId($season->getId());
        $ghost->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $ghost->setName('Cible fantôme');
        $ghost->setScope(ConstraintScope::TEAM);
        $ghost->setScopeTargetId('deadbeef-0000-4000-8000-000000000000');
        $ghost->setFamily(ConstraintFamily::TIME);
        $ghost->setRuleType(RuleIntensity::HARD);
        $ghost->setConfig(['maxStartTime' => '19:30']);
        $this->em->persist($ghost);

        $ghostConfig = new Constraint;
        $ghostConfig->setClubId($club->getId());
        $ghostConfig->setSeasonId($season->getId());
        $ghostConfig->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $ghostConfig->setName('Config fantôme');
        $ghostConfig->setScope(ConstraintScope::CLUB);
        $ghostConfig->setFamily(ConstraintFamily::FACILITY);
        $ghostConfig->setRuleType(RuleIntensity::PREFERRED);
        $ghostConfig->setConfig(['forbiddenVenueId' => 'deadbeef-1111-4000-8000-000000000000']);
        $this->em->persist($ghostConfig);
        $this->em->flush();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $copiedNames = array_map(
            static fn (Constraint $c): string => $c->getName(),
            $this->em->getRepository(Constraint::class)->findBy(['seasonId' => $target->getId()]),
        );
        self::assertNotContains('Cible fantôme', $copiedNames);
        self::assertNotContains('Config fantôme', $copiedNames);
        // The valid permanent constraints are still copied.
        self::assertContains('Coach indispo', $copiedNames);
    }

    /**
     * P4-272 ④ — une INTERDICTION de gymnase (scope TEAM) dont l'équipe visée n'existe
     * plus en N (référence pendante) n'est PAS propagée : elle est abandonnée, jamais
     * recopiée avec un id mort. Seule l'interdiction LÉGITIME de createClubGraph survit.
     */
    public function testDanglingTeamVenueBanIsAbandoned(): void
    {
        [$club, $season] = $this->createClubGraph();
        $venue = $this->em->getRepository(Venue::class)->findOneBy(['seasonId' => $season->getId(), 'name' => 'Gym A']);
        self::assertInstanceOf(Venue::class, $venue);
        // Une interdiction visant une équipe FANTÔME (aucune ligne team ne la porte).
        $ghostBan = new MatchConstraint;
        $ghostBan->setClubId($club->getId());
        $ghostBan->setSeasonId($season->getId());
        $ghostBan->setScope(ConstraintScope::TEAM);
        $ghostBan->setScopeTargetId('deadbeef-2222-4000-8000-000000000000');
        $ghostBan->setVenueId($venue->getId());
        $ghostBan->setRuleType(RuleIntensity::HARD);
        $ghostBan->setDaysOfWeek([]);
        $this->em->persist($ghostBan);
        $this->em->flush();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        // La cible : seule l'interdiction légitime (équipe réelle) a été recopiée.
        $copiedBans = $this->em->getRepository(MatchConstraint::class)->findBy(['seasonId' => $target->getId(), 'scope' => ConstraintScope::TEAM]);
        self::assertCount(1, $copiedBans, 'l\'interdiction à l\'équipe fantôme est abandonnée, jamais recopiée');
    }

    /**
     * P4-272 ⑤ — une INDISPONIBILITÉ d'entraîneur (scope COACH) dont le coach visé n'existe
     * plus en N (référence pendante) n'est PAS propagée : elle est abandonnée, jamais recopiée
     * avec un id mort. Seule l'indisponibilité LÉGITIME de createClubGraph (Anna) survit.
     */
    public function testDanglingCoachUnavailabilityIsAbandoned(): void
    {
        [$club, $season] = $this->createClubGraph();
        // Une indisponibilité visant un coach FANTÔME (aucune ligne coach ne le porte).
        $ghost = new MatchConstraint;
        $ghost->setClubId($club->getId());
        $ghost->setSeasonId($season->getId());
        $ghost->setScope(ConstraintScope::COACH);
        $ghost->setScopeTargetId('deadbeef-3333-4000-8000-000000000000');
        $ghost->setRuleType(RuleIntensity::PREFERRED);
        $ghost->setDaysOfWeek([6]);
        $ghost->setKickoffMin(new DateTimeImmutable('14:00'));
        $this->em->persist($ghost);
        $this->em->flush();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        // La cible : seule l'indisponibilité légitime (coach réel) a été recopiée.
        $copied = $this->em->getRepository(MatchConstraint::class)->findBy(['seasonId' => $target->getId(), 'scope' => ConstraintScope::COACH]);
        self::assertCount(1, $copied, 'l\'indisponibilité au coach fantôme est abandonnée, jamais recopiée');
    }

    public function testNothingGeneratedIsCopied(): void
    {
        [, $season] = $this->createClubGraph();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        self::assertCount(0, $this->em->getRepository(Schedule::class)->findBy(['seasonId' => $target->getId()]));
    }

    /**
     * Lot 6, PR 7a (ligne 42 du plan) : « Préparer la saison suivante » recopie sur la ligne neuve du coach son prénom,
     * son nom, son e-mail, son téléphone et son genre (P4-311 : jamais retombé à UNSPECIFIED ; l'API ne sert pas le
     * genre, seul ce test le voit). Anna est posée FEMALE, avec contacts. Puis aucune saison ne touche l'autre : corriger
     * la copie laisse la ligne de la saison en cours telle quelle. Jumelle, par l'API :
     * `features/preparer-la-saison-suivante-reprend-la-structure.feature`.
     */
    public function testTheNextSeasonCoachLineCarriesACopyOfTheFiveIdentityFields(): void
    {
        [, $season, $refs] = $this->createClubGraph();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $copiedAnna = $this->copiedCoach($target, $refs['anna']);
        self::assertNotSame($refs['anna']->getId(), $copiedAnna->getId(), 'une ligne neuve');
        $identity = static fn (Coach $coach): array => [$coach->getFirstName(), $coach->getLastName(), $coach->getEmail(), $coach->getPhone(), $coach->getGender()];
        self::assertSame(['Anna', 'Test', 'anna@club.fr', '0611223344', CoachGender::FEMALE], $identity($copiedAnna), 'les cinq champs d\'identité sont recopiés');

        $copiedAnna->setEmail('anna.nouvelle@club.fr')->setPhone('0699887766');
        $this->em->flush();
        $this->em->clear();
        $current = $this->em->find(Coach::class, $refs['anna']->getId());
        self::assertInstanceOf(Coach::class, $current);
        self::assertSame(['anna@club.fr', '0611223344'], [$current->getEmail(), $current->getPhone()], 'corriger la copie ne touche pas la ligne de la saison en cours');
    }

    /** Le plafond de séances par jour est un réglage permanent de l'équipe : il suit la copie de la saison suivante. */
    public function testTheTeamDailyCapSurvivesTheTransition(): void
    {
        [, $season] = $this->createClubGraph();
        $sm1 = $this->em->getRepository(Team::class)->findOneBy(['seasonId' => $season->getId(), 'name' => 'SM1']);
        self::assertInstanceOf(Team::class, $sm1);
        self::getContainer()->get(PlanComposition::class)->socleLinesOf([$sm1->getId()])[$sm1->getId()]->setMaxSessionsPerDay(2);
        $this->em->flush();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $copied = $this->em->getRepository(Team::class)->findOneBy(['seasonId' => $target->getId(), 'name' => 'SM1']);
        self::assertInstanceOf(Team::class, $copied);
        self::assertSame(2, self::getContainer()->get(PlanComposition::class)->socleLinesOf([$copied->getId()])[$copied->getId()]->getMaxSessionsPerDay());
    }

    /** PR 1b — une règle du club réglée sur « Ignorée » le reste à la saison suivante. */
    public function testAnIgnoredClubRuleSurvivesTheTransition(): void
    {
        [$club, $season] = $this->createClubGraph();
        $this->em->persist((new ImplicitRuleSetting)
            ->setClubId($club->getId())
            ->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setRuleKey(ImplicitRuleKey::AGE_ASCENDING)
            ->setIntensity(RuleIntensity::OFF));
        $this->em->flush();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $copied = $this->em->getRepository(ImplicitRuleSetting::class)->findOneBy([
            'seasonId' => $target->getId(),
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $target->getId()),
            'ruleKey' => ImplicitRuleKey::AGE_ASCENDING,
        ]);
        self::assertInstanceOf(ImplicitRuleSetting::class, $copied, 'le réglage de la règle suit la saison suivante');
        self::assertSame(RuleIntensity::OFF, $copied->getIntensity());
    }

    /**
     * Lot 9, PR 3 (ligne 19 du plan, décision 4 du fondateur) : la règle de trajet du planning de saison suit la saison
     * suivante en entier, cran, battement et temps par défaut, rangée sur son planning de saison. Jumeau :
     * `preparer-la-saison-suivante-reprend-la-structure.feature` (le même geste, lu par l'encart).
     */
    public function testTheTravelRuleFollowsTheNextSeasonWithItsMinutes(): void
    {
        [$club, $season] = $this->createClubGraph();
        $socle = self::getContainer()->get(SoclePlan::class)->idOf($season->getId());
        $this->storeTravelRule($this->em->getConnection(), $club->getId(), $season->getId(), $socle, RuleIntensity::HARD->value, 10, 15);

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $nextSocle = self::getContainer()->get(SoclePlan::class)->idOf($target->getId());
        self::assertSame(
            ['intensity' => 'HARD', 'toleranceMinutes' => 10, 'defaultMinutes' => 15],
            $this->storedTravelRule($this->em->getConnection(), $nextSocle),
            'le planning de saison suivant porte la règle de trajet entière : cran, battement et temps par défaut',
        );
    }

    /**
     * Lot 5, PR 7 — la tolérance de retard du coach d'une réservation est froide et part au moteur
     * (`slotTemplates.coachLateToleranceMinutes`) : elle suit la réservation dans la saison suivante. Le reste de la
     * reprise des réservations : `EngineRequestReferenceTest`, cas 20, et `preparer-la-saison-suivante-reprend-la-structure.feature`.
     */
    public function testAReservationKeepsItsCoachLateToleranceInTheNextSeason(): void
    {
        [$club, $season, $refs] = $this->createClubGraph();
        $this->em->persist((new Reservation)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setTeamId($refs['teamA']->getId())->setVenueId($refs['venueA']->getId())
            ->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)
            ->setCoachLateToleranceMinutes(10));
        $this->em->flush();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $copied = $this->em->getRepository(Reservation::class)->findOneBy(['seasonId' => $target->getId()]);
        self::assertInstanceOf(Reservation::class, $copied, 'la réservation suit la saison suivante');
        self::assertSame(10, $copied->getCoachLateToleranceMinutes(), 'la tolérance de retard du coach suit la réservation');
    }

    public function testCoachIsVehicledSurvivesTheTransition(): void
    {
        // P4-311 — la case « véhiculé » (le coach peut transporter : attribut métier qui
        // pèse sur l'affectation) est permanente : elle suit la copie N+1 comme phone/genre,
        // jamais retomber à false au passage de saison. Anna est posée véhiculée.
        [, $season, $refs] = $this->createClubGraph();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $copiedAnna = $this->copiedCoach($target, $refs['anna']);
        self::assertTrue($copiedAnna->isVehicled(), 'la case véhiculé du coach survit au passage de saison (P4-311)');
    }

    public function testCanPrepareNextSeasonInJuneFromASettledCurrentSeason(): void
    {
        // Real anticipation flow (spec §1): mid-June, the current season's plan
        // points at a version; the manager prepares next season ahead of the rush.
        // The transition works and N+1 starts as an empty espace de travail, so
        // the cockpit gate makes it build its own plan.
        $club = $this->minimalClub();
        // Season 2025-26 (started Aug 2025) — current on 2026-06-01, and settled.
        $current = $this->createSeason($club, 2025);
        $this->settleSeasonPlan($current);

        $june1 = new DateTimeImmutable('2026-06-01');
        $target = $this->service->transition($current, $june1);

        self::assertSame(SeasonStatus::DRAFT, $target->getStatus());
        self::assertNull($this->chosenPlanVersion($target), 'N+1 must not inherit the pointer');
        // N+1 = the 2026-27 season-year.
        self::assertSame('2026-08-01', $target->getStartDate()->format('Y-m-d'));
        self::assertSame($current->getId(), $target->getTransitionData()['sourceSeasonId']);
    }

    public function testEnginePayloadOfTransitionedSeasonReferencesCopiedEntities(): void
    {
        // Constraint-semantics NR (§7.1): a constraint copied by the transition
        // must be HONOURED when generating N+1 — i.e. the engine payload built
        // for the target season references the COPIED entities, never season-N ids.
        [$club, $season, $refs] = $this->createClubGraph();

        $target = $this->service->transition($season, $this->inPreparationWindow());

        $builder = self::getContainer()->get(ScheduleConstraintBuilder::class);
        $payload = $builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($target->getId()));

        $newCoach = $this->copiedCoach($target, $refs['anna']);
        $newTeams = $this->em->getRepository(Team::class)->findBy(['seasonId' => $target->getId()], ['name' => 'ASC']);

        $payloadTeamIds = array_column($payload['teams'], 'id');
        self::assertContains($newTeams[0]->getId(), $payloadTeamIds);
        self::assertNotContains($refs['teamA']->getId(), $payloadTeamIds);

        $coachConstraints = array_values(array_filter(
            $payload['constraints'],
            static fn (array $c): bool => 'Coach indispo' === ($c['name'] ?? null),
        ));
        self::assertNotEmpty($coachConstraints);
        self::assertSame($newCoach->getId(), $coachConstraints[0]['scopeTargetId']);
        self::assertArrayNotHasKey('coachId', $coachConstraints[0]['config'] ?? [], 'SEC-13 : la cible du coach est le scope.');
    }

    public function testRerunReturnsConflictWithTheExistingSuccessor(): void
    {
        [, $season] = $this->createClubGraph();
        $target = $this->service->transition($season, $this->inPreparationWindow());

        try {
            $this->service->transition($season, $this->inPreparationWindow());
            self::fail('Expected SeasonAlreadyTransitionedException');
        } catch (SeasonAlreadyTransitionedException $e) {
            self::assertSame($target->getId(), $e->getExistingSeasonId());
        }
    }

    public function testNonCurrentSourceIsRefused(): void
    {
        [$club, $season] = $this->createClubGraph();
        // Add a PAST season and try to transition it: refused.
        $past = $this->createSeason($club, SeasonResolver::seasonYear($season->getStartDate()) - 1);
        $this->em->flush();

        // Le 30 avril, AVANT la fenêtre : la saison se vérifie avant la date, le motif dit donc que
        // c'est la saison qui est refusée (une date vérifiée d'abord dirait « à partir du 1er mai »).
        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('Seule la saison en cours peut être basculée.');
        $this->service->transition($past, $this->inPreparationWindow()->setDate(SeasonResolver::seasonYear(new DateTimeImmutable('today')) + 1, 4, 30));
    }

    /**
     * Avant le 1er mai, la date refuse AVANT le paiement : un club qui n'a pas réglé la saison
     * suivante s'entend dire « à partir du 1er mai », pas « payez ». La date elle-même est la
     * promesse de `features/la-saison-suivante-se-prepare-a-partir-du-1er-mai.feature`, dont les
     * clubs ont tous payé (l'ordre des deux refus y est invisible).
     */
    public function testBeforeMayTheDateRefusesBeforeThePayment(): void
    {
        [$club, $season] = $this->createClubGraph();
        $this->em->getConnection()->executeStatement('DELETE FROM club_subscription WHERE club_id = ?', [$club->getId()]);

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('La saison suivante se prépare à partir du 1er mai.');
        $this->service->transition($season, $this->inPreparationWindow()->setDate(SeasonResolver::seasonYear(new DateTimeImmutable('today')) + 1, 4, 30));
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->service = self::getContainer()->get(SeasonTransitionService::class);
    }

    /**
     * Le 15 mai de la saison créée par {@see self::createClubGraph()} : la saison suivante ne se
     * prépare qu'à partir du 1er mai, et l'horloge réelle tomberait hors fenêtre de novembre à avril.
     */
    private function inPreparationWindow(): DateTimeImmutable
    {
        return new DateTimeImmutable(\sprintf('%d-05-15', SeasonResolver::seasonYear(new DateTimeImmutable('today')) + 1));
    }

    /**
     * One club, one current season, a full entry graph:
     * 2 venues (A with slot, B), 2 coaches (Anna, Bob), 2 teams (SM1 forced on
     * venue A + tagged, U13 with Bob as player), 1 team-coach link, 1
     * membership, 3 constraints (COACH scoped + config.coachId, FACILITY
     * config.forbiddenVenueId, 1 DATED excluded) and 1 generated Schedule.
     *
     * @return array{0: Club, 1: Season, 2: array{venueA: Venue, venueB: Venue, teamA: Team, coachConstraint: Constraint, anna: Coach, bob: Coach}}
     */
    private function createClubGraph(): array
    {
        $uid = uniqid('', true);

        $club = new Club;
        $club->setName('Club transition');
        $club->setSlug('club-transition-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('TRA' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);

        $sport = new Sport;
        $sport->setName('Basketball ' . $uid);
        $sport->setSlug('basket-' . $uid);
        $this->em->persist($sport);
        $this->em->flush();
        // P1-5 : la saison que la bascule crée est réglée — ces tests couvrent la copie, pas le gate.
        $this->subscribeClub($club->getId(), SeasonResolver::seasonYear(new DateTimeImmutable('today')) + 1, 'beta');

        $this->scopeGucToClub($club->getId());

        $category = new SportCategory;
        $category->setClubId($club->getId());
        $category->setSportId($sport->getId());
        $category->setName('Séniors ' . substr($uid, -4));
        $category->setIsCustom(false);
        $category->setSortOrder(0);
        $this->em->persist($category);

        $tier = $this->em->getRepository(PriorityTier::class)->find(1);
        if (!$tier instanceof PriorityTier) {
            $tier = new PriorityTier;
            $tier->setId(1);
            $tier->setLabel('S');
            $tier->setName('Senior');
            $tier->setColor('#FF0000');
            $tier->setOrToolsWeight(100);
            $tier->setDefaultMinSessions(2);
            $this->em->persist($tier);
        }

        $season = $this->createSeason($club, SeasonResolver::seasonYear(new DateTimeImmutable('today')));
        $this->em->flush();

        $venueA = $this->venue($club, $season, 'Gym A');
        // P4-187a — un alias de salle confirmé : la copie N+1 doit le porter.
        $venueA->setExternalLabels(['gymnase mateo']);
        $this->em->flush();
        $venueB = $this->venue($club, $season, 'Gym B');

        // Un temps de trajet A↔B de la saison, saisi à la main (lot 6, PR 7b) : la saison N+1 doit en recevoir la copie,
        // entre les gymnases copiés (sinon régression muette).
        [$loV, $hiV] = strcmp($venueA->getId(), $venueB->getId()) > 0 ? [$venueB->getId(), $venueA->getId()] : [$venueA->getId(), $venueB->getId()];
        $this->em->getConnection()->executeStatement(
            'INSERT INTO venue_travel_time (id, version, created_at, updated_at, club_id, season_id, venue_a_id, venue_b_id, driving_minutes, driving_source) VALUES (?, 1, now(), now(), ?, ?, ?, ?, 22, \'MANUAL\')',
            [Uuid::v4()->toRfc4122(), $club->getId(), $season->getId(), $loV, $hiV],
        );

        $slot = new VenueTrainingSlot;
        $slot->setClubId($club->getId());
        $slot->setSeasonId($season->getId());
        $slot->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $slot->setVenueId($venueA->getId());
        $slot->setDayOfWeek(2);
        $slot->setStartTime(new DateTimeImmutable('18:00'));
        $slot->setDurationMinutes(90);
        $slot->setCapacity(1);
        $this->em->persist($slot);

        // P1-4 PR B — capacité : la fenêtre match se recopie (convention mairie).
        $window = new VenueMatchWindow;
        $window->setClubId($club->getId());
        $window->setSeasonId($season->getId());
        $window->setVenueId($venueA->getId());
        $window->setDayOfWeek(6);
        $window->setStartTime(new DateTimeImmutable('14:00'));
        $window->setEndTime(new DateTimeImmutable('22:00'));
        $this->em->persist($window);

        // P4-311 — genre + case véhiculé NON-DÉFAUT : la recopie N+1 doit les transporter
        // (sinon le coach retomberait à UNSPECIFIED / non véhiculé au passage de saison —
        // les NR rougissent si setGender/setIsVehicled sont omis).
        $anna = $this->coach($club, $season, 'Anna', CoachGender::FEMALE, true);
        $bob = $this->coach($club, $season, 'Bob');

        $teamA = $this->team($club, $season, 'SM1', $category->getId(), (int) $tier->getId());
        $teamB = $this->team($club, $season, 'U13', $category->getId(), (int) $tier->getId());

        // P1-4 PR C — habitude (avec gymnase) + passerelle : recopiées remappées.
        $habit = new TeamMatchHabit;
        $habit->setClubId($club->getId());
        $habit->setSeasonId($season->getId());
        $habit->setTeamId($teamA->getId());
        $habit->setDayOfWeek(6);
        $habit->setKickoffTime(new DateTimeImmutable('15:30'));
        $habit->setVenueId($venueA->getId());
        $habit->setWeek(MatchWeek::B);
        $this->em->persist($habit);

        // P4-272 ① — la copie club de l'enveloppe ligue : recopiée verbatim en N+1.
        $leagueWindow = new ClubLeagueWindow;
        $leagueWindow->setClubId($club->getId());
        $leagueWindow->setSeasonId($season->getId());
        $leagueWindow->setLeague('AURA');
        $leagueWindow->setCategory('Seniors');
        $leagueWindow->setLevel('REGIONAL');
        $leagueWindow->setGender(null);
        $leagueWindow->setDayOfWeek(6);
        $leagueWindow->setKickoffMin(new DateTimeImmutable('14:00'));
        $leagueWindow->setKickoffMax(new DateTimeImmutable('16:00'));
        $this->em->persist($leagueWindow);

        // P4-272 ③ — une règle de match du club (scope CLUB) : recopiée verbatim en N+1.
        $clubRule = new MatchConstraint;
        $clubRule->setClubId($club->getId());
        $clubRule->setSeasonId($season->getId());
        $clubRule->setScope(ConstraintScope::CLUB);
        $clubRule->setRuleType(RuleIntensity::HARD);
        $clubRule->setDaysOfWeek([6]);
        $clubRule->setKickoffMax(new DateTimeImmutable('21:00'));
        $this->em->persist($clubRule);

        // P4-272 ④ — une INTERDICTION de gymnase (scope TEAM) : l'équipe A ne joue jamais
        // à Gym A. Recopiée en N+1 avec REMAP de l'équipe (teamMap) ET du gymnase (venueMap).
        $venueBan = new MatchConstraint;
        $venueBan->setClubId($club->getId());
        $venueBan->setSeasonId($season->getId());
        $venueBan->setScope(ConstraintScope::TEAM);
        $venueBan->setScopeTargetId($teamA->getId());
        $venueBan->setVenueId($venueA->getId());
        $venueBan->setRuleType(RuleIntensity::HARD);
        $venueBan->setDaysOfWeek([]);
        $this->em->persist($venueBan);

        // P4-272 ⑤ — une INDISPONIBILITÉ d'entraîneur (scope COACH) : Anna indisponible le
        // samedi 14h00-16h00. Recopiée en N+1 avec REMAP du coach (coachMap), jours+fourchette
        // conservés, toujours SOFT (PREFERRED).
        $coachUnavailability = new MatchConstraint;
        $coachUnavailability->setClubId($club->getId());
        $coachUnavailability->setSeasonId($season->getId());
        $coachUnavailability->setScope(ConstraintScope::COACH);
        $coachUnavailability->setScopeTargetId($anna->getId());
        $coachUnavailability->setRuleType(RuleIntensity::PREFERRED);
        $coachUnavailability->setDaysOfWeek([6]);
        $coachUnavailability->setKickoffMin(new DateTimeImmutable('14:00'));
        $coachUnavailability->setKickoffMax(new DateTimeImmutable('16:00'));
        $this->em->persist($coachUnavailability);

        $teamLink = new TeamLink;
        $teamLink->setClubId($club->getId());
        $teamLink->setSeasonId($season->getId());
        $teamLink->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $ids = [$teamA->getId(), $teamB->getId()];
        sort($ids);
        $teamLink->setTeamAId($ids[0]);
        $teamLink->setTeamBId($ids[1]);
        $teamLink->setLinkType(TeamLinkType::NOT_SIMULTANEOUS);
        // Intensité NON-DÉFAUT : la recopie N+1 doit la transporter (le test rougit si
        // SeasonTransitionService omet setTrainingIntensity — la copie retomberait à PREFERRED).
        $teamLink->setTrainingIntensity(RuleIntensity::HARD);
        $this->em->persist($teamLink);

        $link = new TeamCoach;
        $link->setClubId($club->getId());
        $link->setSeasonId($season->getId());
        $link->setTeamId($teamA->getId());
        $link->setCoachId($anna->getId());
        $link->setRole(TeamCoachRole::MAIN);
        $link->setCreatedAt(new DateTimeImmutable('2025-09-15'));
        $link->setWishRecipient(true);
        $this->em->persist($link);

        $membership = new CoachPlayerMembership;
        $membership->setClubId($club->getId());
        $membership->setSeasonId($season->getId());
        $membership->setCoachId($bob->getId());
        $membership->setTeamId($teamB->getId());
        $membership->setIsActive(true);
        $this->em->persist($membership);

        $coachConstraint = new Constraint;
        $coachConstraint->setClubId($club->getId());
        $coachConstraint->setSeasonId($season->getId());
        $coachConstraint->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $coachConstraint->setName('Coach indispo');
        $coachConstraint->setScope(ConstraintScope::COACH);
        $coachConstraint->setScopeTargetId($anna->getId());
        $coachConstraint->setFamily(ConstraintFamily::COACH_AVAILABILITY);
        $coachConstraint->setRuleType(RuleIntensity::HARD);
        // D-08 — le fixture portait `config.coachId`, clé SUPPRIMÉE par SEC-13 (doublon
        // exact du scope, refusée à l'écriture) : le test vérifiait le remap d'une clé qui
        // ne peut plus exister. La cible du coach, c'est le scope.
        $coachConstraint->setConfig(['unavailableDays' => [1]]);
        $this->em->persist($coachConstraint);

        $venueConstraint = new Constraint;
        $venueConstraint->setClubId($club->getId());
        $venueConstraint->setSeasonId($season->getId());
        $venueConstraint->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $venueConstraint->setName('Salle interdite');
        $venueConstraint->setScope(ConstraintScope::TEAM);
        $venueConstraint->setScopeTargetId($teamA->getId());
        $venueConstraint->setFamily(ConstraintFamily::FACILITY);
        $venueConstraint->setRuleType(RuleIntensity::PREFERRED);
        $venueConstraint->setConfig(['forbiddenVenueId' => $venueB->getId()]);
        $this->em->persist($venueConstraint);

        // D-08 — la clé que la liste de remap manuscrite OUBLIAIT.
        $forcedConstraint = new Constraint;
        $forcedConstraint->setClubId($club->getId());
        $forcedConstraint->setSeasonId($season->getId());
        $forcedConstraint->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $forcedConstraint->setName('Salle imposée');
        $forcedConstraint->setScope(ConstraintScope::TEAM);
        $forcedConstraint->setScopeTargetId($teamA->getId());
        $forcedConstraint->setFamily(ConstraintFamily::FACILITY);
        $forcedConstraint->setRuleType(RuleIntensity::HARD);
        $forcedConstraint->setConfig(['forcedVenueId' => $venueB->getId()]);
        $this->em->persist($forcedConstraint);

        $dated = new Constraint;
        $dated->setClubId($club->getId());
        $dated->setSeasonId($season->getId());
        $dated->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $dated->setName('Fermeture datée');
        $dated->setScope(ConstraintScope::FACILITY);
        $dated->setScopeTargetId($venueA->getId());
        $dated->setFamily(ConstraintFamily::FACILITY);
        $dated->setRuleType(RuleIntensity::HARD);
        $dated->setConfig(['type' => 'venue_closed', 'startDate' => '2026-05-04', 'endDate' => '2026-05-10']);
        $dated->setCalendarEntryId('99999999-9999-4999-8999-999999999999');
        $this->em->persist($dated);

        $schedule = new Schedule;
        $schedule->setClubId($club->getId());
        $schedule->setSeasonId($season->getId());
        $schedule->setName('Plan N');
        $schedule->setStatus(ScheduleStatus::COMPLETED);
        // lot D : schedule_plan_id NOT NULL — le helper résout le plan SEASON, le POSE,
        // persiste et NUMÉROTE la version avant le flush (pas de persist brut sans plan).
        $this->linkSeededSchedule($schedule);

        $this->em->flush();

        return [$club, $season, [
            'venueA' => $venueA,
            'venueB' => $venueB,
            'teamA' => $teamA,
            'coachConstraint' => $coachConstraint,
            'anna' => $anna,
            'bob' => $bob,
        ]];
    }

    /** Le coach de la saison `$target` recopié de `$source` (lot 6, PR 7a : une ligne neuve, au même prénom et au même nom). */
    private function copiedCoach(Season $target, Coach $source): Coach
    {
        $copied = $this->em->getRepository(Coach::class)->findOneBy(['seasonId' => $target->getId(), 'firstName' => $source->getFirstName(), 'lastName' => $source->getLastName()]);
        self::assertInstanceOf(Coach::class, $copied, 'la saison suivante recopie le coach');

        return $copied;
    }

    private function minimalClub(): Club
    {
        $uid = uniqid('', true);
        $club = new Club;
        $club->setName('Club juin');
        $club->setSlug('club-juin-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('JUN' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);
        $this->em->flush();
        $this->scopeGucToClub($club->getId());
        // P1-5 : ces tests couvrent la COPIE, pas le gate de paiement — la saison 2026-2027, que
        // crée la bascule de juin 2026, est réglée (le gate a ses propres tests, ApiTest).
        $this->subscribeClub($club->getId(), 2026, 'beta');

        return $club;
    }

    private function createSeason(Club $club, int $startYear): Season
    {
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName((string) $startYear);
        $season->setStartDate(new DateTimeImmutable($startYear . '-08-01'));
        $season->setEndDate(new DateTimeImmutable(($startYear + 1) . '-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);

        return $season;
    }

    private function venue(Club $club, Season $season, string $name): Venue
    {
        $venue = $this->newVenue($club->getId(), $season->getId(), $name);
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    private function coach(Club $club, Season $season, string $firstName, CoachGender $gender = CoachGender::UNSPECIFIED, bool $isVehicled = false): Coach
    {
        $coach = $this->newCoach($club->getId(), $season->getId(), $firstName, 'Test');
        $coach->setIsVehicled($isVehicled)->setGender($gender);
        if ('Anna' === $firstName) {
            $coach->setEmail('anna@club.fr')->setPhone('0611223344');
        }
        $this->em->flush();

        return $coach;
    }

    private function team(Club $club, Season $season, string $name, string $categoryId, int $tierId): Team
    {
        $team = new Team;
        $team->setClubId($club->getId());
        $team->setSeasonId($season->getId());
        $team->setSportCategoryId($categoryId);
        $team->setPriorityTierId($tierId);
        $team->setName($name);
        $team->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        return $team;
    }
}
