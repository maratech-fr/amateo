<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\Coach;
use App\Entity\CoachPlayerMembership;
use App\Entity\Constraint;
use App\Entity\PriorityTier;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Entity\VenueTravelTime;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\LockLevel;
use App\Enum\LockOrigin;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Service\CoachDoubleBookingDetector;
use App\Service\PlacedSessionPersonConflictDetector;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * P4-269 — « une personne à deux endroits en même temps » sur le planning
 * d'entraînement EN VIGUEUR (version pointée du plan SEASON). Cette détection
 * n'existait pas APRÈS génération : {@see CoachDoubleBookingDetector}
 * n'est consommé que pré-solve. Un simple lien (coach adjoint ajouté tard, joueur
 * lié) peut mettre une personne sur deux séances déjà placées qui se chevauchent.
 *
 * La règle de collision est CELLE du pré-solve, réutilisée sans être réécrite
 * ({@see CoachDoubleBookingDetector::bookingsCollide}) : personne
 * identique, équipes DIFFÉRENTES, gymnases DIFFÉRENTS (même gymnase = mutualisation),
 * même jour, intervalles réels demi-ouverts. Amendé le 2026-10-30 (validé fondateur) : conflit
 * SEULEMENT si une séance n'a personne pour la tenir. Un adjoint ne tient pas, un second coach
 * principal tient, le rôle de joueur occupe la personne.
 *
 * ⚠ Chaque cas négatif ne diffère du cas positif QUE par la variable testée (même
 * club, saison, équipes, jour) : un cas qui rougirait pour un motif étranger
 * rougirait aussi le témoin positif.
 *
 * PREUVES DE CHUTE (2026-09-28) :
 *  - inclusion des joueurs retirée (`$playersByTeam` ignoré) →
 *    {@see self::testPlayerWhoAlsoPlaysElsewhereIsDetected} rougit seul ;
 *  - repli `slot.coachId ?? coachs de l'équipe` neutralisé (toujours les coachs de
 *    l'équipe) → {@see self::testSlotOwnCoachOverridesTeamCoaches} rougit seul.
 * Règles remises → tout vert.
 */
#[Group('integration')]
final class PlacedSessionPersonConflictDetectorTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private PlacedSessionPersonConflictDetector $detector;

    /** Cas positif nominal : MAIN des deux équipes, chevauchement, deux gymnases. */
    public function testMainCoachOnTwoTeamsOverlappingInTwoGymsIsDetected(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);

        $result = $this->detectInForce($ctx['clubId'], $ctx['seasonId']);

        self::assertTrue($result['seasonPlanChosen']);
        self::assertCount(1, $result['conflicts']);
        $conflict = $result['conflicts'][0];
        self::assertSame($ctx['coach'], $conflict['personId']);
        self::assertSame('Anna Dupont', $conflict['personName']);
        self::assertSame(2, $conflict['dayOfWeek']);
        // Les deux côtés portent équipe + gymnase + heure — sans quoi l'affichage
        // « Anna à deux endroits » n'a rien à montrer.
        $teams = [$conflict['first']['teamName'], $conflict['second']['teamName']];
        self::assertContains('U13F', $teams);
        self::assertContains('U11M1', $teams);
        $gyms = [$conflict['first']['venueName'], $conflict['second']['venueName']];
        self::assertContains('Gymnase A', $gyms);
        self::assertContains('Gymnase B', $gyms);
        self::assertSame('18:00', $conflict['first']['startTime']);
    }

    /**
     * Amende la décision V1 du 2026-09-28 (validé fondateur 2026-10-30) : un adjoint absent n'est pas
     * un conflit, il ne tient pas la séance et la séance n'attend rien de lui.
     */
    public function testAnAbsentAssistantIsNotAConflict(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::ASSISTANT);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Le cas réel : Anna sur deux séances, Bob tient la seconde. Personne n'est signalé. */
    public function testASecondMainCoachHoldingTheSessionIsNotAConflict(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $this->createCoach($ctx, 'Bob'), TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /**
     * Un planning déjà en base porte le PREMIER coach sur chaque séance (avant cette règle, le moteur
     * ne nommait que lui). Bob reste principal de l'équipe : la séance a quelqu'un, le radar se tait.
     */
    public function testASlotNamingTheBusyCoachStillHasItsSecondMainCoach(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $this->createCoach($ctx, 'Bob'), TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90, $ctx['coach']);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90, $ctx['coach']);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Même case sans groupe : chacun ses coachs. Anna (A, C) est à deux endroits, le radar le signale. */
    public function testTheSameCaseWithoutAGroupLendsNoCoach(): void
    {
        $ctx = $this->seed();
        $bob = $this->createCoach($ctx, 'Bob');
        $teamC = $this->thirdTeam($ctx);
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $bob, TeamCoachRole::MAIN);
        $this->link($ctx, $teamC, $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '19:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym1'], 2, '19:00', 90);
        $this->place($ctx, $teamC, $ctx['gym2'], 2, '19:00', 90);

        self::assertNotSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Le cas des trois appelants : U9 = Anna + Bob, Anna joue ailleurs, U11-2 = Bob. Personne pour tout tenir. */
    public function testACoachPlayingElsewhereLeavesTheSecondCoachOverbooked(): void
    {
        $ctx = $this->seed();
        $bob = $this->createCoach($ctx, 'Bob');
        $teamC = $this->thirdTeam($ctx);
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamA'], $bob, TeamCoachRole::MAIN);
        $this->playIn($ctx, $teamC, $ctx['coach'], true);
        $this->link($ctx, $ctx['teamB'], $bob, TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);
        $this->place($ctx, $teamC, $this->thirdGym($ctx), 2, '18:00', 90);

        self::assertNotSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Un second coach qui joue ailleurs au même moment ne tient rien : la séance n'a personne. */
    public function testASecondCoachPlayingElsewhereDoesNotHoldTheSession(): void
    {
        $ctx = $this->seed();
        $bob = $this->createCoach($ctx, 'Bob');
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->playIn($ctx, $ctx['teamA'], $bob, true);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $bob, TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);

        self::assertNotSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts'], 'Anna tient A, Bob y joue : B n\'a personne');
    }

    /** Retirer le lien fait disparaître le conflit : la détection suit les liens COURANTS. */
    public function testRemovingTheLinkClearsTheConflict(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $second = $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);

        self::assertCount(1, $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts'], 'témoin : le conflit existe tant que le lien est là');

        $this->em->remove($second);
        $this->em->flush();

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts'], 'lien retiré → plus de personne présente aux deux séances → plus de conflit');
    }

    /** MÊME gymnase = mutualisation voulue, jamais un conflit. */
    public function testSameGymIsMutualisationNotAConflict(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym1'], 2, '18:00', 90);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Créneaux ADJACENTS (fin de l'un = début de l'autre) : demi-ouverts, aucun chevauchement. */
    public function testAdjacentSessionsDoNotConflict(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '17:00', 90); // → 18h30
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:30', 90);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Même chevauchement, jours DIFFÉRENTS. */
    public function testDifferentDaysDoNotConflict(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 3, '18:00', 90);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Un JOUEUR (membership actif « joue aussi dans ») est détecté comme une personne présente. */
    public function testPlayerWhoAlsoPlaysElsewhereIsDetected(): void
    {
        $ctx = $this->seed();
        // Anna coache A, et JOUE dans B — deux séances qui se chevauchent, deux gymnases.
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->playIn($ctx, $ctx['teamB'], $ctx['coach'], true);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);

        self::assertCount(1, $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Un membership joueur INACTIF ne compte pas (la personne ne joue plus là). */
    public function testInactivePlayerMembershipIsIgnored(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->playIn($ctx, $ctx['teamB'], $ctx['coach'], false);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Le coach DÉSIGNÉ de la séance (slot.coachId) prime sur les coachs de l'équipe (repli planning). */
    public function testSlotOwnCoachOverridesTeamCoaches(): void
    {
        $ctx = $this->seed();
        $bob = $this->createCoach($ctx, 'Bob');
        // Anna est MAIN des DEUX équipes, mais la séance de B est explicitement confiée à Bob.
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90, $bob);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts'], 'la séance de B est à Bob : Anna n\'y est pas, malgré son lien MAIN');

        // Témoin : sans coach désigné, le repli tombe sur les coachs de l'équipe (Anna) → conflit.
        $ctx2 = $this->seed();
        $this->link($ctx2, $ctx2['teamA'], $ctx2['coach'], TeamCoachRole::MAIN);
        $this->link($ctx2, $ctx2['teamB'], $ctx2['coach'], TeamCoachRole::MAIN);
        $this->place($ctx2, $ctx2['teamA'], $ctx2['gym1'], 2, '18:00', 90);
        $this->place($ctx2, $ctx2['teamB'], $ctx2['gym2'], 2, '18:00', 90);
        self::assertCount(1, $this->detectInForce($ctx2['clubId'], $ctx2['seasonId'])['conflicts']);
    }

    // ── Chantier H : un retard toléré ouvert par un adjoint est un RELAIS, hors du compte de conflits ──

    public function testAToleratedPairWithAnAvailableAdjointBecomesARelayNotAConflict(): void
    {
        // Anna coache U13F (Gymnase A, mardi 19:00-20:15) ET U11M1 (Gymnase B, mardi 20:00-21:30).
        // La séance rejointe (B) tolère 30 min ; trajet à pied 15 min, chevauchement 15 min → retard
        // 30 ≤ 30. Jules est adjoint DISPONIBLE de U11M1 → c'est un RELAIS, PAS un conflit : le radar
        // l'inscrit dans `relays` (avec le retard et le nom de l'adjoint), hors du compte de conflits.
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $jules = $this->createCoach($ctx, 'Jules');
        $this->link($ctx, $ctx['teamB'], $jules, TeamCoachRole::ASSISTANT);
        $this->travel($ctx, $ctx['gym1'], $ctx['gym2'], 15);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '19:00', 75);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '20:00', 90, tolerance: 30);

        $result = $this->detectInForce($ctx['clubId'], $ctx['seasonId']);

        self::assertSame([], $result['conflicts'], 'la paire tolérée + adjoint dispo n\'est plus un conflit');
        self::assertCount(1, $result['relays'], 'elle est inscrite comme relais, hors du compte de conflits');
        self::assertSame(30, $result['relays'][0]['lateMinutes'], 'le relais porte le retard calculé');
        self::assertSame('Jules Dupont', $result['relays'][0]['adjointName'], 'le relais nomme l\'adjoint qui ouvre');
    }

    public function testAToleratedPairWithoutAnAvailableAdjointStaysAConflict(): void
    {
        // Même tolérance, mais AUCUN adjoint sur la séance rejointe → personne ne l'ouvre : ça reste
        // un conflit (le relais exige un adjoint disponible).
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->travel($ctx, $ctx['gym1'], $ctx['gym2'], 15);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '19:00', 75);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '20:00', 90, tolerance: 30);

        $result = $this->detectInForce($ctx['clubId'], $ctx['seasonId']);
        self::assertCount(1, $result['conflicts'], 'sans adjoint disponible, la tolérance ne fait pas de relais');
    }

    // ── Finitions : un adjoint nommé sur une séance ne la tient jamais, les principaux restent attendus ──

    /** Karim, principal de U13 et U15, reste attendu aux deux endroits même si Emma, adjointe de U15, est nommée sur la séance de U15. */
    public function testAnAssistantNamedOnASessionLeavesItsMainCoachExpected(): void
    {
        $ctx = $this->seed();
        $emma = $this->createCoach($ctx, 'Emma');
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $emma, TeamCoachRole::ASSISTANT);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 5, '20:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 5, '20:00', 90, $emma);

        $conflicts = $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts'];

        self::assertCount(1, $conflicts);
        self::assertSame($ctx['coach'], $conflicts[0]['personId']);
    }

    /** Témoin du cas précédent : sans séance en face le même soir, le principal n'est nulle part en double. */
    public function testAnAssistantNamedOnASessionWithoutOverlapIsSilent(): void
    {
        $ctx = $this->seed();
        $emma = $this->createCoach($ctx, 'Emma');
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $emma, TeamCoachRole::ASSISTANT);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 4, '20:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 5, '20:00', 90, $emma);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Retard toléré et adjointe libre : la séance où l'adjointe est nommée se lit comme un relais, pas comme un conflit. */
    public function testAToleratedLateArrivalOnASessionNamingAnAssistantIsARelay(): void
    {
        $ctx = $this->seed();
        $emma = $this->createCoach($ctx, 'Emma');
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $emma, TeamCoachRole::ASSISTANT);
        $this->travel($ctx, $ctx['gym1'], $ctx['gym2'], 15);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '19:00', 75);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '20:00', 90, $emma, 30);

        $result = $this->detectInForce($ctx['clubId'], $ctx['seasonId']);

        self::assertSame([], $result['conflicts']);
        self::assertCount(1, $result['relays']);
        self::assertSame('Emma Dupont', $result['relays'][0]['adjointName']);
    }

    /**
     * Karim, adjoint de U15 et principal de U17, n'ouvre pas U15 : sa séance de U17 l'occupe, même quand
     * c'est son adjointe Emma qui y est nommée. Le relais serait faux, le conflit d'Anna reste.
     */
    public function testAMainCoachBusyOnASessionNamingHisAssistantOpensNothing(): void
    {
        $ctx = $this->seed();
        $karim = $this->createCoach($ctx, 'Karim');
        $emma = $this->createCoach($ctx, 'Emma');
        $u17 = $this->thirdTeam($ctx);
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $karim, TeamCoachRole::ASSISTANT);
        $this->link($ctx, $u17, $karim, TeamCoachRole::MAIN);
        $this->link($ctx, $u17, $emma, TeamCoachRole::ASSISTANT);
        $this->travel($ctx, $ctx['gym1'], $ctx['gym2'], 15);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '19:00', 75);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '20:00', 90, tolerance: 30);
        $this->place($ctx, $u17, $this->thirdGym($ctx), 2, '20:00', 90, $emma);

        $result = $this->detectInForce($ctx['clubId'], $ctx['seasonId']);

        self::assertSame([], $result['relays'], 'Karim est pris par U17 : il n\'ouvre pas U15');
        self::assertContains($ctx['coach'], array_column($result['conflicts'], 'personId'));
    }

    /** Équipe sans principal, adjointe nommée : l'adjointe n'y est ni candidate ni attendue, le radar se tait, sans repli. */
    public function testAnAssistantNamedOnATeamWithoutMainCoachRaisesNothing(): void
    {
        $ctx = $this->seed();
        $emma = $this->createCoach($ctx, 'Emma');
        $this->link($ctx, $ctx['teamA'], $emma, TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $emma, TeamCoachRole::ASSISTANT);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90, $emma);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts']);
    }

    /** Emma joue dans deux équipes : être nommée adjointe sur l'une n'en fait pas une coach, aucun coach ne la remplace sur le terrain. */
    public function testAPlayerNamedAsAssistantStillOnlyPlays(): void
    {
        $ctx = $this->seed();
        $emma = $this->createCoach($ctx, 'Emma');
        $bob = $this->createCoach($ctx, 'Bob');
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamA'], $emma, TeamCoachRole::ASSISTANT);
        $this->link($ctx, $ctx['teamB'], $bob, TeamCoachRole::MAIN);
        $this->playIn($ctx, $ctx['teamA'], $emma, true);
        $this->playIn($ctx, $ctx['teamB'], $emma, true);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90, $emma);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);

        self::assertContains($emma, array_column($this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts'], 'personId'));
    }

    /** Aucune version pointée → pas de planning en vigueur : seasonPlanChosen false, rien scanné. */
    public function testNoChosenVersionMeansNoScan(): void
    {
        $ctx = $this->seed(chooseVersion: false);
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);

        $result = $this->detectInForce($ctx['clubId'], $ctx['seasonId']);
        self::assertFalse($result['seasonPlanChosen']);
        self::assertSame([], $result['conflicts']);
    }

    /** Les séances d'un AUTRE club ne fuient jamais : chaque club ne voit que son planning. */
    public function testForeignClubSessionsDoNotLeak(): void
    {
        // Club B a un vrai conflit ...
        $ctxB = $this->seed();
        $this->link($ctxB, $ctxB['teamA'], $ctxB['coach'], TeamCoachRole::MAIN);
        $this->link($ctxB, $ctxB['teamB'], $ctxB['coach'], TeamCoachRole::MAIN);
        $this->place($ctxB, $ctxB['teamA'], $ctxB['gym1'], 2, '18:00', 90);
        $this->place($ctxB, $ctxB['teamB'], $ctxB['gym2'], 2, '18:00', 90);
        self::assertCount(1, $this->detectInForce($ctxB['clubId'], $ctxB['seasonId'])['conflicts'], 'témoin : B a bien son conflit');

        // ... club A n'a rien, et ne voit jamais celui de B.
        $ctxA = $this->seed();
        $this->scopeGucToClub($ctxA['clubId']);
        self::assertSame([], $this->detectInForce($ctxA['clubId'], $ctxA['seasonId'])['conflicts']);
    }

    // ── Une séance sans coach au début est dite sur la version affichée, qu'elle soit ou non en vigueur ─────

    /** Un seul coach principal absent au début : une alerte, même pour une seule séance au planning. */
    public function testASessionWhoseOnlyMainCoachIsAbsentAtItsStartIsReported(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);

        $result = $this->detectOnDisplayed($ctx);

        self::assertSame([[
            'scheduleId' => $ctx['scheduleId'],
            'dayOfWeek' => 2,
            'startTime' => '18:00',
            'venueName' => 'Gymnase A',
            'teamNames' => ['U13F'],
            'coachNames' => ['Anna Dupont'],
        ]], $result['absences']);
    }

    /** Deux principaux absents : la liste est complète. */
    public function testEveryAbsentMainCoachIsNamed(): void
    {
        $ctx = $this->seed();
        $bea = $this->createCoach($ctx, 'Bea');
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamA'], $bea, TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);
        $this->coachOff($ctx, $bea, ['unavailableDays' => [2]]);

        [$absence] = $this->detectOnDisplayed($ctx)['absences'];

        self::assertEqualsCanonicalizing(['Anna Dupont', 'Bea Dupont'], $absence['coachNames']);
    }

    /** TÉMOIN : un second principal libre tient la séance. */
    public function testASecondMainCoachFreeKeepsTheSessionSilent(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamA'], $this->createCoach($ctx, 'Bea'), TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);

        self::assertSame([], $this->detectOnDisplayed($ctx)['absences']);
    }

    /** Groupe déclaré figé sur la case : tous absents, UNE alerte qui nomme les deux équipes. */
    public function testADeclaredGroupOnTheCaseIsOneAbsenceNamingBothTeams(): void
    {
        $ctx = $this->seedGroupOnOneCase();
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);
        $this->coachOff($ctx, $ctx['partner'], ['unavailableDays' => [2]]);

        $absences = $this->detectOnDisplayed($ctx)['absences'];

        self::assertCount(1, $absences);
        self::assertEqualsCanonicalizing(['U13F', 'U11M1'], $absences[0]['teamNames']);
        self::assertEqualsCanonicalizing(['Anna Dupont', 'Bea Dupont'], $absences[0]['coachNames']);
    }

    /** TÉMOIN : le coach du partenaire de groupe, présent, tient la séance commune. */
    public function testAGroupPartnerPresentHoldsTheCommonSession(): void
    {
        $ctx = $this->seedGroupOnOneCase();
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);

        self::assertSame([], $this->detectOnDisplayed($ctx)['absences']);
    }

    /** TÉMOIN : même case sans groupe déclaré, chacun ses coachs, l'équipe d'Anna reste sans personne. */
    public function testTheSameCaseWithoutAGroupLendsNoCoachToTheAbsence(): void
    {
        $ctx = $this->seedGroupOnOneCase(declared: false);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);

        $absences = $this->detectOnDisplayed($ctx)['absences'];

        self::assertCount(1, $absences);
        self::assertSame(['U13F'], $absences[0]['teamNames']);
    }

    /** Même case, sans groupe, les deux équipes sans personne : une case, une ligne, tous nommés. */
    public function testOneCaseIsOneLineEvenWithoutAGroup(): void
    {
        $ctx = $this->seedGroupOnOneCase(declared: false);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);
        $this->coachOff($ctx, $ctx['partner'], ['unavailableDays' => [2]]);

        $absences = $this->detectOnDisplayed($ctx)['absences'];

        self::assertCount(1, $absences);
        self::assertEqualsCanonicalizing(['U13F', 'U11M1'], $absences[0]['teamNames']);
        self::assertSame(['Anna Dupont', 'Bea Dupont'], $absences[0]['coachNames']);
    }

    /** Un adjoint présent ne tient pas la séance : le principal absent reste signalé. */
    public function testAnAssistantPresentDoesNotHoldTheSession(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamA'], $this->createCoach($ctx, 'Jules'), TeamCoachRole::ASSISTANT);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);

        self::assertCount(1, $this->detectOnDisplayed($ctx)['absences']);
    }

    /** Le coach nommé sur la séance peut être périmé : il est ignoré, ce sont les principaux de l'équipe qui comptent. */
    public function testAStaleCoachNamedOnTheSessionIsIgnored(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90, $this->createCoach($ctx, 'Parti'));
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);

        [$absence] = $this->detectOnDisplayed($ctx)['absences'];

        self::assertSame(['Anna Dupont'], $absence['coachNames']);
    }

    /** Sans principal, personne n'est attendu : pas d'alerte, même avec un adjoint absent. */
    public function testATeamWithoutMainCoachRaisesNoAbsence(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::ASSISTANT);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);

        self::assertSame([], $this->detectOnDisplayed($ctx)['absences']);
    }

    /** Une séance verrouillée n'est pas dispensée : c'est la réservation qui gagne, mais l'absence reste dite. */
    public function testALockedSessionIsReportedToo(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);
        foreach ($this->em->getRepository(ScheduleSlotTemplate::class)->findBy(['scheduleId' => $ctx['scheduleId']]) as $slot) {
            $slot->setLockLevel(LockLevel::HARD)->setLockOrigin(LockOrigin::MANUAL);
        }
        $this->em->flush();

        self::assertCount(1, $this->detectOnDisplayed($ctx)['absences']);
    }

    /** Deux séances sans aucune paire en conflit : les absences sortent quand même, le chemin sans paire ne les perd pas. */
    public function testAbsencesSurviveWhenThereIsNoCollidingPair(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 3, '18:00', 90);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);

        $result = $this->detectOnDisplayed($ctx);

        self::assertSame([], $result['conflicts']);
        self::assertCount(1, $result['absences']);
    }

    /** Parti pendant la séance : présent à son début, c'est la phrase du Récap qui le dit, pas ce bandeau. */
    public function testACoachLeavingDuringTheSessionIsNotAnAbsence(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2], 'fromTime' => '19:00']);

        self::assertSame([], $this->detectOnDisplayed($ctx)['absences']);
    }

    /** Une version de travail, non pointée : l'alerte suit la version affichée (conflits et relais aussi, voir les cas du lot 12 plus bas). */
    public function testAbsencesFollowTheDisplayedVersionNotTheChosenOne(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);
        $work = $this->workVersion($ctx);
        $this->place([...$ctx, 'scheduleId' => $work->getId()], $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);

        $onWork = $this->detectInForce($ctx['clubId'], $ctx['seasonId'], $work);
        self::assertCount(1, $onWork['absences']);
        self::assertSame($work->getId(), $onWork['absences'][0]['scheduleId']);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['absences'], 'sans version affichée : la version pointée, vide ici');
    }

    /** Aucune version pointée n'empêche pas de signaler une absence sur la version de travail affichée. */
    public function testAbsencesAreReportedWithoutAChosenVersion(): void
    {
        $ctx = $this->seed(chooseVersion: false);
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]]);
        $work = $this->workVersion($ctx);
        $this->place([...$ctx, 'scheduleId' => $work->getId()], $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);

        $result = $this->detectInForce($ctx['clubId'], $ctx['seasonId'], $work);

        self::assertFalse($result['seasonPlanChosen']);
        self::assertCount(1, $result['absences']);
    }

    /** Une absence DATÉE de la Toussaint alerte la version de cette période, jamais le planning annuel. */
    public function testADatedAbsenceAlertsItsPeriodAndNotTheSeason(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);

        $entry = (new CalendarEntry)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setTitle('Toussaint')
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)
            ->setStartDate(new DateTimeImmutable('2026-10-19'))->setEndDate(new DateTimeImmutable('2026-11-01'));
        $this->em->persist($entry);
        $this->em->flush();
        $this->coachOff($ctx, $ctx['coach'], ['unavailableDays' => [2]], $entry->getId());

        $period = (new Schedule)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setName('Toussaint')->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($period, $entry->getId());
        $this->em->flush();
        $this->place([...$ctx, 'scheduleId' => $period->getId()], $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);

        self::assertSame([], $this->detectOnDisplayed($ctx)['absences'], 'le planning annuel ne lit que les règles permanentes');
        self::assertCount(1, $this->detectInForce($ctx['clubId'], $ctx['seasonId'], $period)['absences']);
    }

    // ── Lot 12 : conflits, relais et absences sont ceux de la MÊME version, celle qu'on regarde ──

    /** Sur une version de travail où la séance en conflit est déplacée au mercredi, le conflit de la version en vigueur n'est plus signalé. */
    public function testOnAWorkVersionWhereTheSessionMovedTheConflictIsGone(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);
        $work = $this->workVersion($ctx);
        $onWork = [...$ctx, 'scheduleId' => $work->getId()];
        $this->place($onWork, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($onWork, $ctx['teamB'], $ctx['gym2'], 3, '18:00', 90);

        self::assertCount(1, $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts'], 'témoin : la version en vigueur garde son conflit');
        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'], $work)['conflicts'], 'la version de travail ne porte plus le chevauchement');
    }

    /** Sur une version de période qui fait se chevaucher Anna, le conflit est signalé même si la version en vigueur n'en a aucun. */
    public function testOnAPeriodVersionItsOwnConflictIsReported(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 3, '18:00', 90);

        $entry = (new CalendarEntry)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setTitle('Toussaint')
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)
            ->setStartDate(new DateTimeImmutable('2026-10-19'))->setEndDate(new DateTimeImmutable('2026-11-01'));
        $this->em->persist($entry);
        $this->em->flush();
        $period = (new Schedule)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setName('Toussaint')->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($period, $entry->getId());
        $this->em->flush();
        $onPeriod = [...$ctx, 'scheduleId' => $period->getId()];
        $this->place($onPeriod, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($onPeriod, $ctx['teamB'], $ctx['gym2'], 2, '18:00', 90);

        self::assertSame([], $this->detectInForce($ctx['clubId'], $ctx['seasonId'])['conflicts'], 'témoin : la version en vigueur n\'a aucun chevauchement');
        $result = $this->detectInForce($ctx['clubId'], $ctx['seasonId'], $period);
        self::assertCount(1, $result['conflicts'], 'la version de période porte son propre chevauchement');
        self::assertSame('Anna Dupont', $result['conflicts'][0]['personName']);
    }

    /**
     * Le relais se juge avec les règles de la version regardée : Jules, déclaré indisponible le mardi APRÈS la
     * validation, ouvre encore la séance sur la version en vigueur (règles figées), plus sur la version de travail.
     */
    public function testARelayIsJudgedWithTheRulesOfTheDisplayedVersion(): void
    {
        $ctx = $this->seed();
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $ctx['coach'], TeamCoachRole::MAIN);
        $jules = $this->createCoach($ctx, 'Jules');
        $this->link($ctx, $ctx['teamB'], $jules, TeamCoachRole::ASSISTANT);
        $this->travel($ctx, $ctx['gym1'], $ctx['gym2'], 15);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '19:00', 75);
        $this->place($ctx, $ctx['teamB'], $ctx['gym2'], 2, '20:00', 90, tolerance: 30);
        $work = $this->workVersion($ctx);
        $onWork = [...$ctx, 'scheduleId' => $work->getId()];
        $this->place($onWork, $ctx['teamA'], $ctx['gym1'], 2, '19:00', 75);
        $this->place($onWork, $ctx['teamB'], $ctx['gym2'], 2, '20:00', 90, tolerance: 30);
        $this->validateInForce($ctx);
        $this->coachOff($ctx, $jules, ['unavailableDays' => [2]]);

        $inForce = $this->detectAsIs($ctx, null);
        self::assertCount(1, $inForce['relays'], 'témoin : la version en vigueur garde ses règles validées, Jules ouvre');
        $onWorkResult = $this->detectAsIs($ctx, $work);
        self::assertSame([], $onWorkResult['relays'], 'sur la version de travail, Jules est indisponible : pas de relais');
        self::assertCount(1, $onWorkResult['conflicts'], 'la paire redevient un conflit');
    }

    /**
     * Les groupes de la version regardée tiennent ses séances : le groupe {U13F, U11M1} déclaré APRÈS la validation
     * laisse Bob tenir la séance commune sur la version de travail ; la version en vigueur, sans ce groupe, garde le conflit.
     */
    public function testTheGroupsOfTheDisplayedVersionHoldItsSessions(): void
    {
        $ctx = $this->seed();
        $bob = $this->createCoach($ctx, 'Bob');
        $teamC = $this->thirdTeam($ctx);
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $bob, TeamCoachRole::MAIN);
        $this->link($ctx, $teamC, $ctx['coach'], TeamCoachRole::MAIN);
        $work = $this->workVersion($ctx);
        foreach ([$ctx, [...$ctx, 'scheduleId' => $work->getId()]] as $on) {
            $this->place($on, $ctx['teamA'], $ctx['gym1'], 2, '19:00', 90);
            $this->place($on, $ctx['teamB'], $ctx['gym1'], 2, '19:00', 90);
            $this->place($on, $teamC, $ctx['gym2'], 2, '19:00', 90);
        }
        $this->validateInForce($ctx);
        $planId = SeasonPlanOf::id(self::getContainer(), $ctx['seasonId']);
        $block = (new SharedTrainingBlock)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setSchedulePlanId($planId)->setCommonSessions(1);
        $this->em->persist($block);
        $this->em->flush();
        foreach ([$ctx['teamA'], $ctx['teamB']] as $teamId) {
            $this->em->persist((new SharedTrainingBlockTeam)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setSchedulePlanId($planId)->setBlockId($block->getId())->setTeamId($teamId));
        }
        $this->em->flush();

        self::assertCount(1, $this->detectAsIs($ctx, null)['conflicts'], 'témoin : la version en vigueur n\'a pas ce groupe, Anna est à deux endroits');
        self::assertSame([], $this->detectAsIs($ctx, $work)['conflicts'], 'sur la version de travail, Bob tient la séance commune du groupe');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->detector = self::getContainer()->get(PlacedSessionPersonConflictDetector::class);
    }

    /**
     * @return array{seasonPlanChosen: bool, conflicts: list<mixed>, relays: list<mixed>, absences: list<array<string, mixed>>}
     */
    /**
     * Le radar sur le décor tel qu'il est : la version en vigueur du décor porte la copie de son état (lot 5, la porte
     * lit la copie).
     *
     * @return array<string, mixed>
     */
    private function detectInForce(string $clubId, string $seasonId, ?Schedule $schedule = null): array
    {
        $this->scopeGucToClub($clubId);
        SeasonPlanOf::keepTheSeasonInForce(self::getContainer(), $seasonId);

        return $this->detector->detect($clubId, $seasonId, $schedule);
    }

    /**
     * Fige l'état courant dans la version en vigueur (la validation) : ce qui s'ajoute ensuite ne vit que dans le plan.
     *
     * @param array{clubId: string, seasonId: string} $ctx
     */
    private function validateInForce(array $ctx): void
    {
        $this->scopeGucToClub($ctx['clubId']);
        SeasonPlanOf::keepTheSeasonInForce(self::getContainer(), $ctx['seasonId']);
    }

    /**
     * Le radar SANS re-valider : la version en vigueur garde ce qui a été figé à la dernière validation.
     *
     * @param array{clubId: string, seasonId: string} $ctx
     *
     * @return array<string, mixed>
     */
    private function detectAsIs(array $ctx, ?Schedule $displayed): array
    {
        $this->scopeGucToClub($ctx['clubId']);

        return $this->detector->detect($ctx['clubId'], $ctx['seasonId'], $displayed);
    }

    private function detectOnDisplayed(array $ctx): array
    {
        $this->em->clear();
        $this->scopeGucToClub($ctx['clubId']);
        $schedule = $this->em->getRepository(Schedule::class)->find($ctx['scheduleId']);
        self::assertInstanceOf(Schedule::class, $schedule);

        return $this->detectInForce($ctx['clubId'], $ctx['seasonId'], $schedule);
    }

    /** @param array{clubId: string, seasonId: string} $ctx */
    private function workVersion(array $ctx): Schedule
    {
        $work = (new Schedule)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setName('Travail')->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($work);
        $this->em->flush();

        return $work;
    }

    /**
     * U13F (Anna) et U11M1 (Bea) sur la même case, groupe déclaré ou simple coïncidence.
     *
     * @return array{clubId: string, seasonId: string, scheduleId: string|null, teamA: string, teamB: string, gym1: string, gym2: string, coach: string, partner: string}
     */
    private function seedGroupOnOneCase(bool $declared = true): array
    {
        $ctx = $this->seed();
        $partner = $this->createCoach($ctx, 'Bea');
        $this->link($ctx, $ctx['teamA'], $ctx['coach'], TeamCoachRole::MAIN);
        $this->link($ctx, $ctx['teamB'], $partner, TeamCoachRole::MAIN);
        $this->place($ctx, $ctx['teamA'], $ctx['gym1'], 2, '18:00', 90);
        $this->place($ctx, $ctx['teamB'], $ctx['gym1'], 2, '18:00', 90);
        if ($declared) {
            $block = (new SharedTrainingBlock)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $ctx['seasonId']))->setCommonSessions(1);
            $this->em->persist($block);
            $this->em->flush();
            foreach ([$ctx['teamA'], $ctx['teamB']] as $teamId) {
                $this->em->persist((new SharedTrainingBlockTeam)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $ctx['seasonId']))->setBlockId($block->getId())->setTeamId($teamId));
            }
            $this->em->flush();
        }

        return [...$ctx, 'partner' => $partner];
    }

    /**
     * @param array{clubId: string, seasonId: string} $ctx
     * @param array<string, mixed>                    $config
     */
    private function coachOff(array $ctx, string $coachId, array $config, ?string $calendarEntryId = null): void
    {
        $constraint = new Constraint;
        $constraint->setClubId($ctx['clubId']);
        $constraint->setSeasonId($ctx['seasonId']);
        $constraint->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $ctx['seasonId']));
        $constraint->setName('Indisponibilité');
        $constraint->setScope(ConstraintScope::COACH);
        $constraint->setScopeTargetId($coachId);
        $constraint->setFamily(ConstraintFamily::COACH_AVAILABILITY);
        $constraint->setRuleType(RuleIntensity::HARD);
        $constraint->setConfig($config);
        $constraint->setIsActive(true);
        $constraint->setCalendarEntryId($calendarEntryId);
        $this->em->persist($constraint);
        $this->em->flush();
    }

    /**
     * Deux équipes (U13F, U11M1), deux gymnases (A, B), un coach Anna, une saison dont
     * le plan SEASON POINTE une version (sauf variante) — c'est cette version qui est
     * scannée. Le contexte est identique pour tous les cas.
     *
     * @return array{clubId: string, seasonId: string, scheduleId: string|null, teamA: string, teamB: string, gym1: string, gym2: string, coach: string}
     */
    private function seed(bool $chooseVersion = true): array
    {
        $suffix = bin2hex(random_bytes(4));

        $club = (new Club)->setName('Club ' . $suffix)->setSlug('pspc-' . $suffix)->setTimezone('Europe/Paris')->setLocale('fr');
        $this->em->persist($club);
        $this->em->flush();
        $clubId = $club->getId();
        $this->scopeGucToClub($clubId);

        $season = (new Season)->setClubId($clubId)->setName('2026-2027')->setStartDate(new DateTimeImmutable('2026-09-01'))->setEndDate(new DateTimeImmutable('2027-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        $seasonId = $season->getId();

        $gymIds = [];
        foreach (['Gymnase A', 'Gymnase B'] as $name) {
            $venue = $this->newVenue($clubId, $seasonId, $name);
            $this->em->persist($venue);
            $this->em->flush();
            $gymIds[] = $venue->getId();
        }

        $sport = (new Sport)->setName('Basketball')->setSlug('bball-' . $suffix)->setIsActive(true);
        $this->em->persist($sport);
        $this->em->flush();
        $category = (new SportCategory)->setClubId($clubId)->setSportId($sport->getId())->setName('U11')->setIsCustom(false)->setSortOrder(0);
        $this->em->persist($category);
        $this->em->flush();
        $tier = $this->em->getRepository(PriorityTier::class)->find(1);
        if (!$tier instanceof PriorityTier) {
            $tier = (new PriorityTier)->setId(1)->setLabel('S')->setName('Senior')->setColor('#FF0000')->setOrToolsWeight(100)->setDefaultMinSessions(2);
            $this->em->persist($tier);
            $this->em->flush();
        }

        $teamIds = [];
        foreach (['U13F', 'U11M1'] as $name) {
            $team = (new Team)->setClubId($clubId)->setSeasonId($seasonId)->setSportCategoryId($category->getId())->setPriorityTierId($tier->getId())->setName($name);
            $this->em->persist($team);
            $this->em->flush();
            self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
            $this->em->flush();
            $teamIds[] = $team->getId();
        }

        $scheduleId = null;
        if ($chooseVersion) {
            // Le plan SEASON pointe une version : c'est « le planning en vigueur ».
            $schedule = $this->settleSeasonPlan($season);
            $scheduleId = $schedule->getId();
        } else {
            $this->provisionSeasonPlan($season); // plan présent, mais aucune version pointée
        }

        return [
            'clubId' => $clubId, 'seasonId' => $seasonId, 'scheduleId' => $scheduleId,
            'teamA' => $teamIds[0], 'teamB' => $teamIds[1],
            'gym1' => $gymIds[0], 'gym2' => $gymIds[1],
            'coach' => $this->createCoach(['clubId' => $clubId, 'seasonId' => $seasonId], 'Anna'),
        ];
    }

    /**
     * @param array{teamA: string} $ctx
     */
    private function thirdTeam(array $ctx): string
    {
        $model = $this->em->getRepository(Team::class)->find($ctx['teamA']);
        self::assertInstanceOf(Team::class, $model);
        $team = (new Team)->setClubId($model->getClubId())->setSeasonId($model->getSeasonId())->setSportCategoryId($model->getSportCategoryId())->setPriorityTierId($model->getPriorityTierId())->setName('SM1');
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        return $team->getId();
    }

    /**
     * @param array{clubId: string, seasonId: string} $ctx
     */
    private function thirdGym(array $ctx): string
    {
        $venue = $this->newVenue($ctx['clubId'], $ctx['seasonId'], 'Gymnase C');
        $this->em->persist($venue);
        $this->em->flush();

        return $venue->getId();
    }

    /**
     * @param array{clubId: string, seasonId: string} $ctx
     */
    private function createCoach(array $ctx, string $firstName): string
    {
        $coach = $this->newCoach($ctx['clubId'], $ctx['seasonId'], $firstName, 'Dupont');
        $this->em->persist($coach);
        $this->em->flush();

        return $coach->getId();
    }

    /**
     * @param array{clubId: string, seasonId: string} $ctx
     */
    private function link(array $ctx, string $teamId, string $coachId, TeamCoachRole $role): TeamCoach
    {
        $link = (new TeamCoach)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setTeamId($teamId)->setCoachId($coachId)->setRole($role);
        $this->em->persist($link);
        $this->em->flush();

        return $link;
    }

    /**
     * @param array{clubId: string, seasonId: string} $ctx
     */
    private function playIn(array $ctx, string $teamId, string $coachId, bool $active): void
    {
        $membership = (new CoachPlayerMembership)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setTeamId($teamId)->setCoachId($coachId)->setIsActive($active);
        $this->em->persist($membership);
        $this->em->flush();
    }

    /**
     * @param array{clubId: string, seasonId: string, scheduleId: string|null} $ctx
     */
    private function place(array $ctx, string $teamId, string $venueId, int $dayOfWeek, string $start, int $minutes, ?string $coachId = null, int $tolerance = 0): void
    {
        \assert(null !== $ctx['scheduleId']);
        $slot = (new ScheduleSlotTemplate)
            ->setClubId($ctx['clubId'])
            ->setSeasonId($ctx['seasonId'])
            ->setScheduleId($ctx['scheduleId'])
            ->setTeamId($teamId)
            ->setVenueId($venueId)
            ->setCoachId($coachId)
            ->setDayOfWeek($dayOfWeek)
            ->setStartTime(new DateTimeImmutable($start))
            ->setDurationMinutes($minutes)
            ->setCoachLateToleranceMinutes($tolerance);
        $this->em->persist($slot);
        $this->em->flush();
    }

    /**
     * @param array{clubId: string, seasonId: string} $ctx
     */
    private function travel(array $ctx, string $venueIdA, string $venueIdB, int $walkingMinutes): void
    {
        $venueA = $this->em->find(Venue::class, $venueIdA);
        $venueB = $this->em->find(Venue::class, $venueIdB);
        self::assertInstanceOf(Venue::class, $venueA);
        self::assertInstanceOf(Venue::class, $venueB);
        $row = VenueTravelTime::between($ctx['clubId'], $venueA->getSeasonId(), $venueA->getId(), $venueB->getId())->setWalkingMinutes($walkingMinutes);
        $this->em->persist($row);
        $this->em->flush();
    }
}
