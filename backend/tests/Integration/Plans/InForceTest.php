<?php

declare(strict_types=1);

namespace App\Tests\Integration\Plans;

use App\Entity\Constraint;
use App\Entity\PlanTeam;
use App\Entity\PlanTeamLink;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\TeamLink;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\TeamLinkType;
use App\Plans\InForce;
use App\Plans\PlanComposition;
use App\Plans\PlanStates;
use App\Tests\EngineRequestDecorTrait;
use App\Tests\EngineRequestSocleNetDecorTrait;
use App\Tests\EngineRequestTravelDecorTrait;
use App\Tests\Integration\EngineRequestReferenceTest;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Promesse : la porte de l'en vigueur ne rend que les lignes de la saison demandée — chez un club qui prépare sa
 * saison suivante, le placement des matchs, le radar et la demande d'une période d'une saison ne lisent jamais les
 * équipes, gymnases, coachs, règles ou créneaux de l'autre.
 *
 * Le worker de placement ne pose que le club (`PlaceMatchesHandler`, jamais le `season_filter`) : avant la porte, il
 * lisait toutes les saisons du club. Les références de demande au moteur ({@see EngineRequestReferenceTest})
 * n'ont de club à deux saisons que pour le socle (cas 9), qui ne passe pas par la porte : une porte sans clause de
 * saison les laisse vertes. Ce cas tient la frontière pour tous les lecteurs nommés d'un coup.
 *
 * Décor : `EngineRequestDecorTrait` (saison en cours) et `EngineRequestTravelDecorTrait` (saison suivante, saisie à
 * la main), identifiants écrits en dur.
 */
#[Group('phase1')]
#[Group('integration')]
final class InForceTest extends KernelTestCase
{
    use EngineRequestDecorTrait;
    use EngineRequestSocleNetDecorTrait;
    use EngineRequestTravelDecorTrait;

    public function testTheDoorReadsOnlyTheRowsOfTheAskedSeason(): void
    {
        $this->seedEngineRequestTravelOfCurrentSeason();
        $this->seedEngineRequestNextSeason();
        $door = self::getContainer()->get(InForce::class);

        $witnesses = [
            Team::class => [self::ER_TEAM_U13, self::ER_NEXT_TEAM_U13],
            Venue::class => [self::ER_VENUE_NORD, self::ER_NEXT_VENUE_NORD],
            TeamCoach::class => [self::erId('7c0a', 1), self::erId('7c0a', 21)],
            Constraint::class => [self::erId('c057', 4), self::erId('c057', 21)],
            VenueTrainingSlot::class => [self::erId('a7a1', 7), self::erId('a7a1', 21)],
        ];
        foreach ($witnesses as $family => [$current, $next]) {
            foreach ([[self::ER_SEASON, $current, $next], [self::ER_NEXT_SEASON, $next, $current]] as [$season, $own, $other]) {
                $ids = array_map(static fn (object $row): string => $row->getId(), $door->rows($season, $family));
                $seasons = array_values(array_unique(array_map(static fn (object $row): string => $row->getSeasonId(), $door->rows($season, $family))));

                self::assertContains($own, $ids, \sprintf('témoin : %s de la saison %s est lue', $family, $season));
                self::assertNotContains($other, $ids, \sprintf('%s de l\'autre saison n\'est jamais rendue pour la saison %s', $family, $season));
                self::assertSame([$season], $seasons, \sprintf('%s : toutes les lignes rendues sont de la saison %s', $family, $season));
            }
        }
    }

    /**
     * Promesse (lot 12) : après la validation, une ligne de réglage née depuis ne vaut que si elle désigne une équipe ou
     * un gymnase créés depuis — né depuis = une ligne vivante `PlanTeam`/`PlanVenue` au planning de saison, qu'aucune
     * ligne de la copie en vigueur ne désigne. Une règle neuve sur une équipe ou un gymnase existants, ou sur un coach
     * (`scopeTargetId` désigne aussi un coach : la règle n'a pas de cas à part), attend la validation.
     *
     * Jumeaux, cités : la référence 21 de {@see EngineRequestReferenceTest} (la demande de placement qui porte U17 F) et
     * `PlanRulesApiTest::testARuleBornSinceTheValidationIsRetakenOnlyOnAStructureBornSince` (la reprise d'une période,
     * axe planning lifecycle) ; ici, la règle de lecture elle-même, famille par famille.
     */
    public function testAfterValidationALineBornSinceCountsOnlyWhenItDesignatesATeamOrVenueCreatedSince(): void
    {
        $this->validateSocleNow();
        $em = $this->erEm();
        $this->seedEngineRequestTeamCreatedAfterValidation();
        $bornVenue = self::erId('be0e', 61);
        $em->persist(new Venue()->setId($bornVenue)->setClubId(self::ER_CLUB)->setSeasonId(self::ER_SEASON)->setName('Gymnase Ouest')->setCanSplit(false)->setSource('manual'));
        $em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines(self::ER_SEASON);
        foreach ([[61, $bornVenue], [62, self::ER_VENUE_NORD]] as [$n, $venueId]) {
            $em->persist((new VenueTrainingSlot)->setId(self::erId('a7a1', $n))->setClubId(self::ER_CLUB)->setSeasonId(self::ER_SEASON)
                ->setVenueId($venueId)->setDayOfWeek(5)->setStartTime(new DateTimeImmutable('18:00'))
                ->setDurationMinutes(90)->setCapacity(1)->setSchedulePlanId($this->erSeasonPlanId()));
        }
        $this->erConstraint(61, ConstraintScope::TEAM, self::ER_TEAM_U17_AFTER_VALIDATION, ConstraintFamily::DAY, RuleIntensity::PREFERRED, ['preferredDays' => [2]]);
        $this->erConstraint(62, ConstraintScope::TEAM, self::ER_TEAM_U13, ConstraintFamily::DAY, RuleIntensity::PREFERRED, ['preferredDays' => [2]]);
        $this->erConstraint(63, ConstraintScope::COACH, self::ER_COACH_A, ConstraintFamily::COACH_AVAILABILITY, RuleIntensity::HARD, ['unavailableDays' => [2]]);
        $this->erConstraint(64, ConstraintScope::FACILITY, self::ER_VENUE_NORD, ConstraintFamily::TIME, RuleIntensity::PREFERRED, ['minStartTime' => '19:00']);
        $em->flush();
        $em->getConnection()->executeStatement('UPDATE "constraint" SET config = ? WHERE id = ?', ['{"minStartTime": "20:00"}', self::erId('c057', 1)]);
        $em->clear();

        $door = self::getContainer()->get(InForce::class);
        $rules = [];
        foreach ($door->rows(self::ER_SEASON, Constraint::class) as $rule) {
            $rules[$rule->getId()] = $rule;
        }
        self::assertArrayHasKey(self::erId('c057', 1), $rules, 'témoin : la règle d\'U13 validée est lue');
        self::assertSame(['minStartTime' => '18:00'], $rules[self::erId('c057', 1)]->getConfig(), 'témoin : une règle changée depuis garde la valeur de la copie');
        self::assertArrayHasKey(self::erId('c057', 61), $rules, '1. la règle sur U17 F, créée depuis la validation, est rendue');
        self::assertArrayNotHasKey(self::erId('c057', 62), $rules, '3. une règle neuve sur U13, équipe existante, attend la validation');
        self::assertArrayNotHasKey(self::erId('c057', 63), $rules, '4. une indisponibilité neuve d\'un coach attend la validation');
        self::assertArrayNotHasKey(self::erId('c057', 64), $rules, '5. une règle neuve sur Nord, gymnase existant, attend la validation');

        $planTeams = array_map(static fn (PlanTeam $line): string => $line->getTeamId(), $door->rows(self::ER_SEASON, PlanTeam::class));
        self::assertContains(self::ER_TEAM_U13, $planTeams, 'témoin : la ligne d\'U13 validée est lue');
        self::assertContains(self::ER_TEAM_U17_AFTER_VALIDATION, $planTeams, '2. la ligne de planning d\'U17 F, créée depuis, est rendue');

        $slots = array_map(static fn (VenueTrainingSlot $slot): string => $slot->getId(), $door->rows(self::ER_SEASON, VenueTrainingSlot::class));
        self::assertContains(self::erId('a7a1', 1), $slots, 'témoin : un créneau validé de Nord est lu');
        self::assertContains(self::erId('a7a1', 61), $slots, '6. le créneau du gymnase créé depuis est rendu');
        self::assertNotContains(self::erId('a7a1', 62), $slots, '6. un créneau ajouté à Nord, gymnase existant, attend la validation');

        $em->flush();
        self::assertSame('20:00', json_decode((string) $em->getConnection()->fetchOne('SELECT config FROM "constraint" WHERE id = ?', [self::erId('c057', 1)]), true)['minStartTime'] ?? null, 'lire la porte n\'écrit rien : l\'état de travail garde sa valeur');
    }

    /**
     * Promesse (lot 12) : la structure n'attend pas la validation — la porte la lit en direct, son rang changé depuis et
     * l'équipe créée depuis avec son coach principal compris ; la copie ne la porte plus (plan v4 §3.2).
     *
     * Remplace, retourné, l'ancien « champs froids d'une équipe pris dans la copie » (lot 5) : la promesse d'une
     * valeur de la copie qui l'emporte sur le travail vit désormais sur une famille de planning, témoin du test
     * précédent (la règle d'U13 changée depuis).
     */
    public function testAfterValidationTheStructureIsReadLive(): void
    {
        $this->validateSocleNow();
        $em = $this->erEm();
        $em->getConnection()->executeStatement('UPDATE team SET priority_tier_id = 1, name = \'U13 Filles\' WHERE id = ?', [self::ER_TEAM_U13]);
        $this->seedEngineRequestTeamCreatedAfterValidation();
        $em->clear();

        $door = self::getContainer()->get(InForce::class);
        $teams = [];
        foreach ($door->rows(self::ER_SEASON, Team::class) as $team) {
            $teams[$team->getId()] = $team;
        }
        self::assertSame(1, $teams[self::ER_TEAM_U13]->getPriorityTierId(), 'le rang d\'U13, changé depuis, est lu en direct');
        self::assertSame('U13 Filles', $teams[self::ER_TEAM_U13]->getName());
        self::assertArrayHasKey(self::ER_TEAM_U17_AFTER_VALIDATION, $teams, 'U17 F, créée après la validation, est lue');

        $links = array_map(static fn (TeamCoach $link): string => $link->getTeamId() . '→' . $link->getCoachId(), $door->rows(self::ER_SEASON, TeamCoach::class));
        self::assertContains(self::ER_TEAM_U17_AFTER_VALIDATION . '→' . self::ER_COACH_B, $links, 'le coach principal d\'U17 F, posé après la validation, est lu');
    }

    /**
     * Promesse (lot 12) : une règle de la copie dont le coach a été supprimé depuis la validation ne renaît pas — la
     * porte ne sert jamais au moteur une indisponibilité d'une personne qui n'existe plus.
     *
     * Retourne l'ancien « coach principal de la copie supprimé depuis » (lot 5) : `TeamCoach` est de la structure, lu en
     * direct (test précédent) ; la référence morte se prouve désormais sur la famille de planning qui désigne un coach.
     */
    public function testARuleOfTheCopyOnACoachDeletedSinceIsNeverServed(): void
    {
        $this->validateSocleNow();
        $door = self::getContainer()->get(InForce::class);
        self::assertContains(self::erId('c057', 4), array_map(static fn (Constraint $rule): string => $rule->getId(), $door->rows(self::ER_SEASON, Constraint::class)), 'témoin : l\'indisponibilité de B, validée, est lue');

        $connection = $this->erEm()->getConnection();
        $connection->executeStatement('DELETE FROM coach_player_membership WHERE coach_id = ?', [self::ER_COACH_B]);
        $connection->executeStatement('DELETE FROM team_coach WHERE coach_id = ?', [self::ER_COACH_B]);
        $connection->executeStatement('DELETE FROM "constraint" WHERE id = ?', [self::erId('c057', 4)]);
        $connection->executeStatement('DELETE FROM coach WHERE id = ?', [self::ER_COACH_B]);
        $this->erEm()->clear();

        self::assertNotContains(self::erId('c057', 4), array_map(static fn (Constraint $rule): string => $rule->getId(), $door->rows(self::ER_SEASON, Constraint::class)), 'l\'indisponibilité du coach supprimé ne renaît pas de la copie');
    }

    /**
     * Promesse (lot 5, PR 5, limite 8 du plan) : une version en vigueur sans copie de son état fait lever la porte ; elle
     * ne retombe jamais en silence sur les lignes de travail, qui serviraient alors aux matchs et aux périodes des
     * modifications pas validées.
     */
    public function testAVersionInForceWithoutACopyMakesTheDoorRaise(): void
    {
        $this->validateSocleNow();
        $this->erEm()->getConnection()->executeStatement('DELETE FROM schedule_state WHERE schedule_id = ?', [self::ER_SOCLE_V1]);
        $this->erEm()->clear();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/n\'a pas de copie de son état/');
        self::getContainer()->get(InForce::class)->rows(self::ER_SEASON, Constraint::class);
    }

    /**
     * Promesse (lot 11, T5) : la case de passerelle en vigueur est celle de la copie de la version validée ; la case
     * d'une passerelle supprimée depuis n'est jamais rendue, et la case d'une passerelle créée depuis ne vaut pas (une
     * période qui naît se replie alors sur la case de travail du planning de saison : scénario « vacances de Pâques »
     * de `les-passerelles-vivent-dans-la-structure.feature:23`).
     */
    public function testTheCaseOfALinkDeletedSinceIsNeverServedAndACaseBornSinceDoesNotCount(): void
    {
        $this->validateSocleNow();
        $door = self::getContainer()->get(InForce::class);
        $caseOf = static fn (PlanTeamLink $case): string => $case->getTeamLinkId() . '|' . ($case->isParticipating() ? 'cochée' : 'décochée');
        self::assertSame([self::erId('11c0', 1) . '|cochée'], array_map($caseOf, $door->rows(self::ER_SEASON, PlanTeamLink::class)), 'témoin : la case U13-U15, cochée à la validation, est en vigueur');

        $em = $this->erEm();
        $em->getConnection()->executeStatement('DELETE FROM team_link WHERE id = ?', [self::erId('11c0', 1)]);
        $em->persist((new TeamLink)->setId(self::erId('11c0', 2))->setClubId(self::ER_CLUB)->setSeasonId(self::ER_SEASON)
            ->setTeamAId(self::ER_TEAM_U15)->setTeamBId(self::ER_TEAM_SM1)->setLinkType(TeamLinkType::NOT_SIMULTANEOUS));
        $em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines(self::ER_SEASON);
        $em->clear();
        self::assertSame(1, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM plan_team_link WHERE team_link_id = ?', [self::erId('11c0', 2)]), 'témoin : la passerelle U15-SM1, créée depuis, a sa case de travail');

        self::assertSame([], array_map($caseOf, $door->rows(self::ER_SEASON, PlanTeamLink::class)), 'ni la case de la passerelle supprimée, ni celle de la passerelle créée depuis la validation');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->pinEngineRequestClock();
        $this->seedEngineRequestBase();
    }

    protected function tearDown(): void
    {
        $this->unpinEngineRequestClock();
        parent::tearDown();
    }

    /** La validation du socle : V1 terminée, pointée et chargée, avec la copie de l'état du jour. */
    private function validateSocleNow(): void
    {
        $version = $this->seedSocleVersion(self::ER_SOCLE_V1, ScheduleStatus::COMPLETED);
        $this->chooseAndLoadSocle(self::ER_SOCLE_V1);
        $states = self::getContainer()->get(PlanStates::class);
        $states->store($version, $states->capture($version->getSchedulePlanId()));
    }
}
