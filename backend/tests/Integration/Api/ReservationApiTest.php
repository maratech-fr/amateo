<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Constraint;
use App\Entity\PlanVenue;
use App\Entity\Reservation;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\Team;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\LockLevel;
use App\Enum\RuleIntensity;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Tests\CreatesPeriodPlanTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('phase1')]
final class ReservationApiTest extends WebTestCase
{
    use CreatesPeriodPlanTrait;
    use CreatesReferencedStructureTrait;
    use TenantGucTrait;

    private const VENUE = '22222222-2222-4222-8222-222222222222';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private User $user;

    private Season $season;

    private string $token;

    /** Le planning de saison : le planning visé se nomme, planning de saison compris (lot 6, PR 8c). */
    private string $seasonPlanId = '';

    public function testCreateListAndDeleteBaseReservation(): void
    {
        $id = $this->post(null);
        self::assertResponseStatusCodeSame(201);

        // The season plan listing returns the base reservation.
        $this->get(null);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->members());

        // A period-overlay listing excludes the base one.
        $this->get('44444444-4444-4444-8444-444444444444');
        self::assertCount(0, $this->members());

        // Delete → gone from the base listing.
        $this->client->request('DELETE', '/api/reservations/' . $id, [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);
        $this->get(null);
        self::assertCount(0, $this->members());
    }

    public function testDeletingReservationPurgesItsMaterialisedHardTemplate(): void
    {
        // A reservation gets echoed HARD and materialised by ScheduleResultImporter
        // as a durable ScheduleSlotTemplate. Deleting the reservation must undo the
        // pin — else findBaseSlotTemplates re-injects it forever.
        $start = new DateTimeImmutable('20:30');
        $reservation = (new Reservation)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setTeamId('11111111-1111-4111-8111-111111111111')
            ->setVenueId('22222222-2222-4222-8222-222222222222')
            ->setDayOfWeek(2)->setStartTime($start)->setDurationMinutes(120);
        $template = (new ScheduleSlotTemplate)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setScheduleId($this->season->getId())
            ->setTeamId('11111111-1111-4111-8111-111111111111')
            ->setVenueId('22222222-2222-4222-8222-222222222222')
            ->setDayOfWeek(2)->setStartTime($start)->setDurationMinutes(120)
            ->setLockLevel(LockLevel::HARD);
        $this->em->persist($reservation);
        $this->em->persist($template);
        $this->em->flush();
        $templateId = $template->getId();

        $this->client->request('DELETE', '/api/reservations/' . $reservation->getId(), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        self::assertNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($templateId), 'the materialised HARD pin must be purged with the reservation');
    }

    public function testOverlayReservationIsScopedToItsEntry(): void
    {
        $planId = $this->createPeriodPlan($this->club->getId(), $this->season->getId());
        $this->post($planId);
        self::assertResponseStatusCodeSame(201);

        $this->get($planId);
        self::assertCount(1, $this->members());

        // Not visible on the season plan.
        $this->get(null);
        self::assertCount(0, $this->members());
    }

    // ── P2-37 D3 : on ne réserve pas un gymnase que la période rend indisponible ──

    public function testReservationOnAFullyClosedVenueIsRefused(): void
    {
        // Entrée lun 2026-10-19 → dim 2026-10-25, gymnase fermé sur TOUTE la fenêtre.
        $planId = $this->closedPeriodPlan('2026-10-19', '2026-10-25', '2026-10-19', '2026-10-25', 'Gymnase indisponible');

        $this->post($planId); // dayOfWeek 2 (mardi) — peu importe, tout est fermé
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Gymnase indisponible', (string) $this->client->getResponse()->getContent());
    }

    public function testReservationOnAClosedDayIsRefused(): void
    {
        // Fermeture du SEUL mardi 2026-10-20 (dayOfWeek 2) : le couple (gymnase, mardi) est fermé.
        $planId = $this->closedPeriodPlan('2026-10-19', '2026-10-25', '2026-10-20', '2026-10-20', 'Mardi fermé');

        $this->post($planId); // dayOfWeek 2 = mardi
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Mardi fermé', (string) $this->client->getResponse()->getContent());
    }

    public function testReservationOnAnOpenDayOfAPartiallyClosedVenueSucceeds(): void
    {
        // Même fermeture du mardi, mais on réserve le MERCREDI (dayOfWeek 3) : jour ouvert.
        $planId = $this->closedPeriodPlan('2026-10-19', '2026-10-25', '2026-10-20', '2026-10-20', 'Mardi fermé');

        $this->client->request('POST', '/api/reservations', [], [], $this->headers(), json_encode([
            'teamId' => '11111111-1111-4111-8111-111111111111',
            'venueId' => self::VENUE,
            'dayOfWeek' => 3,
            'startTime' => '20:30',
            'durationMinutes' => 120,
            'schedulePlanId' => $planId,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
    }

    // ── Indispo INFORMATIVE (fondateur 2026-08-18) : le masque du plan fait foi ──

    public function testReservationOnADayReopenedByTheMaskSucceeds(): void
    {
        // Le mardi est fermé par l'indisponibilité déclarée, mais le gestionnaire l'a ROUVERT
        // (masque OPEN) : la réservation du mardi passe — l'incident n'est plus qu'informatif.
        $planId = $this->closedPeriodPlan('2026-10-19', '2026-10-25', '2026-10-20', '2026-10-20', 'Mardi fermé');
        $this->mask($planId, [2 => 'OPEN']);

        $this->post($planId); // dayOfWeek 2 = mardi, rouvert
        self::assertResponseStatusCodeSame(201, 'un jour rouvert OPEN redevient réservable');
    }

    public function testReservationOnADayManuallyClosedByTheMaskIsRefused(): void
    {
        // Aucune indisponibilité déclarée, mais le gestionnaire a DÉCOCHÉ le mardi (masque CLOSED).
        $planId = $this->createPeriodPlan($this->club->getId(), $this->season->getId(), $this->openEntry('2026-10-19', '2026-10-25'));
        $this->mask($planId, [2 => 'CLOSED']);

        $this->post($planId); // dayOfWeek 2 = mardi, décoché
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('décoché', (string) $this->client->getResponse()->getContent(), 'la cause « jour décoché » est distinguée de l’indisponibilité déclarée');
    }

    // ── P2-60 : l'unité de placement est le bloc — garde de réservation INDIVIDUELLE (règle f) ──

    public function testIndividualReservationForATeamWithNoSoloResidualIsRefused(): void
    {
        // SF1+SF2 mutualisées, toutes les séances dans le bloc socle : R(SF1)=0 → réserver SF1
        // seule est un geste sans objet, refusé à la source (le moteur le rendrait INFEASIBLE).
        $t1 = $this->makeTeam(1);
        $t2 = $this->makeTeam(1);
        $this->makeBlock(null, [$t1, $t2], 1);

        self::assertSame(422, $this->postTeam($t1->getId(), 3, '18:00', null));
        // E7 (ADAPTÉ — je suis propriétaire de ce test) — le message « catastrophique » du fondateur
        // (« s'entraîne uniquement en groupe … réservez le groupe ») est remplacé par un message FACTUEL
        // qui dit le BUDGET de séances, l'OCCUPATION par les groupes (noms) et une action. Cœur
        // SURFACE-AGNOSTIQUE (hors import : la suggestion d'action est à trancher par le fondateur, non
        // assertée ici). ROUGE sur fc13679db : {@see \App\Service\ReservationGroupOccupancy::soloOnlyBlockMessage}.
        $errorBody = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('uniquement en groupe', $errorBody, 'E7 : l\'ancienne phrase disparaît');
        self::assertStringNotContainsString('réservez le groupe', $errorBody, 'E7 : plus de « réservez le groupe plutôt qu\'un créneau »');
        self::assertStringContainsString($t1->getName(), $errorBody, 'E7 : le message nomme l\'équipe en cause');
        self::assertStringContainsString('séance', $errorBody, 'E7 : le message dit le budget de séances de l\'équipe');
        self::assertStringContainsString($t2->getName(), $errorBody, 'E7 : le message nomme l\'occupation par les groupes (composition)');
    }

    public function testIndividualReservationBeyondThePartialResidualIsRefused(): void
    {
        // R(SM3) = 2 − 1 = 1 : un créneau individuel passe, le second dépasse le résidu.
        $t1 = $this->makeTeam(2);
        $t2 = $this->makeTeam(2);
        $this->makeBlock(null, [$t1, $t2], 1);

        self::assertSame(201, $this->postTeam($t1->getId(), 3, '18:00', null));
        self::assertSame(422, $this->postTeam($t1->getId(), 4, '18:00', null));
        self::assertStringContainsString('possible(s)', (string) $this->client->getResponse()->getContent());
    }

    public function testAReservationCompletingABlockCaseIsAllowedEvenAtZeroResidual(): void
    {
        // t2 a R=0 (toutes ses séances en bloc), mais REJOINDRE t1 sur la même case COMPLÈTE le
        // bloc : la réservation n'est plus individuelle, elle n'est pas opposée au résidu.
        $t1 = $this->makeTeam(2); // R(t1)=1
        $t2 = $this->makeTeam(1); // R(t2)=0
        $this->makeBlock(null, [$t1, $t2], 1);

        self::assertSame(201, $this->postTeam($t1->getId(), 3, '18:00', null));
        self::assertSame(201, $this->postTeam($t2->getId(), 3, '18:00', null), 'la N-ième équipe complète la case bloc : autorisée');
    }

    public function testATeamOutsideAnyBlockIsCappedAtItsSessions(): void
    {
        // Hors bloc : R = S = 2. Deux créneaux passent, le troisième dépasse.
        $t = $this->makeTeam(2);

        self::assertSame(201, $this->postTeam($t->getId(), 3, '18:00', null));
        self::assertSame(201, $this->postTeam($t->getId(), 4, '18:00', null));
        self::assertSame(422, $this->postTeam($t->getId(), 5, '18:00', null));
        self::assertStringContainsString('possible(s)', (string) $this->client->getResponse()->getContent());
    }

    public function testSocleAndPeriodScopesAreIndependent(): void
    {
        // Bloc SOCLE {t1,t2}@1 (R socle(t1)=0), mais AUCUN bloc dans le plan de période : R(t1)=1.
        $t1 = $this->makeTeam(1);
        $t2 = $this->makeTeam(1);
        $this->makeBlock(null, [$t1, $t2], 1);

        self::assertSame(422, $this->postTeam($t1->getId(), 3, '18:00', null), 'socle : R=0, refusé');

        $planId = $this->createPeriodPlan($this->club->getId(), $this->season->getId());
        // Une période de vacances ne coche d'office que le Fanion et les équipes importantes : on coche t1, sinon sa
        // réservation serait refusée pour une autre raison (équipe décochée, lot 6 PR 8d).
        self::getContainer()->get(PlanComposition::class)->lineOf($planId, $t1->getId())->setParticipating(true);
        $this->em->flush();
        self::assertSame(201, $this->postTeam($t1->getId(), 3, '18:00', $planId), 'période sans bloc : R=1, passé');
    }

    // ── P2-62 : on ne retire jamais une équipe d'un groupe, on supprime le groupe ──
    // Supprimer une réservation posée sur une case « bloc-complète » emporte TOUTE la case (les
    // réservations des membres du bloc + leurs verrous HARD matérialisés) ; l'individuelle survit.

    public function testDeletingABlockCompleteReservationEmptiesTheWholeCase(): void
    {
        $sf1 = $this->makeTeam(3);
        $sf2 = $this->makeTeam(3);
        $this->makeBlock(null, [$sf1, $sf2], 1);

        // Case mardi 19:00 « bloc-complète » : l'ensemble réservé {SF1, SF2} == les membres du bloc.
        $r1 = $this->persistReservation($sf1->getId(), 2, '19:00', null);
        $tpl1 = $this->persistHardTemplate($sf1->getId(), 2, '19:00');
        $r2 = $this->persistReservation($sf2->getId(), 2, '19:00', null);
        $tpl2 = $this->persistHardTemplate($sf2->getId(), 2, '19:00');

        // (b) une réservation INDIVIDUELLE de SF1 sur une AUTRE case (jeudi 18:00) : pas bloc-complète.
        $solo = $this->persistReservation($sf1->getId(), 4, '18:00', null);

        $r1Id = $r1->getId();
        $r2Id = $r2->getId();
        $soloId = $solo->getId();

        // (a) DELETE de SF2 emporte toute la case + les deux verrous HARD.
        $this->client->request('DELETE', '/api/reservations/' . $r2Id, [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        self::assertNull($this->em->getRepository(Reservation::class)->find($r2Id), 'la réservation supprimée a disparu');
        self::assertNull($this->em->getRepository(Reservation::class)->find($r1Id), 'la sœur de la case bloc-complète est emportée');
        self::assertNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($tpl1), 'le verrou HARD de la sœur est purgé');
        self::assertNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($tpl2), 'le verrou HARD de la réservation supprimée est purgé');

        // (b) l'individuelle sur l'autre case survit.
        self::assertNotNull($this->em->getRepository(Reservation::class)->find($soloId), 'la réservation individuelle d\'une autre case survit');

        // (d) DELETE d'une sœur DÉJÀ emportée → 404, la boucle front le tolère.
        $this->client->request('DELETE', '/api/reservations/' . $r1Id, [], [], $this->headers());
        self::assertResponseStatusCodeSame(404);
    }

    public function testDeletingAnIndividualReservationOnANonCompleteCaseRemovesOnlyIt(): void
    {
        // (c) Bloc {SF1, SF2} déclaré, mais SF1 réservée SEULE sur sa case (jeudi 18:00) :
        // l'ensemble réservé {SF1} n'égale pas les membres → case NON complète → suppression solo.
        $sf1 = $this->makeTeam(3);
        $sf2 = $this->makeTeam(3);
        $this->makeBlock(null, [$sf1, $sf2], 1);

        $solo = $this->persistReservation($sf1->getId(), 4, '18:00', null);
        $other = $this->persistReservation($sf2->getId(), 5, '20:00', null);
        $soloId = $solo->getId();
        $otherId = $other->getId();

        $this->client->request('DELETE', '/api/reservations/' . $soloId, [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        self::assertNull($this->em->getRepository(Reservation::class)->find($soloId), 'l\'individuelle se supprime seule');
        self::assertNotNull($this->em->getRepository(Reservation::class)->find($otherId), 'aucune autre réservation n\'est touchée');
    }

    // ── Lot 4bis : créneau LIBRE nommé (réservation sans équipe) ──

    public function testCreateFreeSlotReservation(): void
    {
        $status = $this->postBody(['label' => 'Loto du club', 'venueId' => self::VENUE, 'dayOfWeek' => 2, 'startTime' => '20:30', 'durationMinutes' => 90, 'schedulePlanId' => null]);
        self::assertSame(201, $status);

        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertNull($body['teamId'] ?? null, 'un créneau libre ne cible aucune équipe');
        self::assertSame('Loto du club', $body['label'] ?? null);
    }

    public function testFreeSlotCreationRequiresManager(): void
    {
        $viewerToken = $this->viewerToken();

        self::assertSame(403, $this->postBody(['label' => 'Loto du club', 'venueId' => self::VENUE, 'dayOfWeek' => 2, 'startTime' => '20:30', 'durationMinutes' => 90, 'schedulePlanId' => null], $viewerToken), 'poser un créneau libre est réservé aux gestionnaires');
    }

    public function testSecondFreeSlotOnSameCaseIsRefused(): void
    {
        self::assertSame(201, $this->postBody(['label' => 'Loto du club', 'venueId' => self::VENUE, 'dayOfWeek' => 2, 'startTime' => '20:30', 'durationMinutes' => 90, 'schedulePlanId' => null]));
        // « un max par case » : le second créneau libre sur la MÊME case est refusé à la source (422).
        self::assertSame(422, $this->postBody(['label' => 'Autre évènement', 'venueId' => self::VENUE, 'dayOfWeek' => 2, 'startTime' => '20:30', 'durationMinutes' => 90, 'schedulePlanId' => null]));
        self::assertStringContainsString('qu’un', (string) $this->client->getResponse()->getContent());
    }

    public function testFreeSlotLabelBounds(): void
    {
        // 41 caractères : au-delà de la borne (max 40) → 422.
        self::assertSame(422, $this->postBody(['label' => str_repeat('x', 41), 'venueId' => self::VENUE, 'dayOfWeek' => 3, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => null]));
        // 40 caractères pile : accepté.
        self::assertSame(201, $this->postBody(['label' => str_repeat('x', 40), 'venueId' => self::VENUE, 'dayOfWeek' => 3, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => null]));
    }

    public function testTeamAndLabelAreExclusive(): void
    {
        // Les deux renseignés → 422 (XOR).
        self::assertSame(422, $this->postBody(['teamId' => '11111111-1111-4111-8111-111111111111', 'label' => 'Loto', 'venueId' => self::VENUE, 'dayOfWeek' => 4, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => null]));
        self::assertStringContainsString('pas les deux', (string) $this->client->getResponse()->getContent());
        // Aucun des deux → 422 (une réservation doit viser une cible).
        self::assertSame(422, $this->postBody(['venueId' => self::VENUE, 'dayOfWeek' => 4, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => null]));
        self::assertStringContainsString('équipe ou nommer un créneau libre', (string) $this->client->getResponse()->getContent());
    }

    public function testFreeSlotRefusedOnFullCase(): void
    {
        // Case non divisible (capacité 1) : une équipe l'occupe → un créneau libre y est refusé (plein).
        self::assertSame(201, $this->postBody(['teamId' => '11111111-1111-4111-8111-111111111111', 'venueId' => self::VENUE, 'dayOfWeek' => 5, 'startTime' => '19:00', 'durationMinutes' => 90, 'schedulePlanId' => null]));
        self::assertSame(422, $this->postBody(['label' => 'Loto du club', 'venueId' => self::VENUE, 'dayOfWeek' => 5, 'startTime' => '19:00', 'durationMinutes' => 90, 'schedulePlanId' => null]));
        self::assertStringContainsString('plein', (string) $this->client->getResponse()->getContent());
    }

    // ── Chantier H : tolérance d'arrivée tardive, posée par un PATCH limité à CE champ ──

    public function testPatchSetsCoachLateToleranceWithinBounds(): void
    {
        // Le gestionnaire tolère un retard sur CETTE séance : PATCH limité au seul champ, 0..30.
        $reservation = $this->makeTeamReservation();
        self::assertSame(200, $this->patchTolerance($reservation->getId(), ['coachLateToleranceMinutes' => 30]));

        $this->em->clear();
        $fresh = $this->em->getRepository(Reservation::class)->find($reservation->getId());
        self::assertInstanceOf(Reservation::class, $fresh);
        self::assertSame(30, $fresh->getCoachLateToleranceMinutes(), 'la tolérance posée doit être persistée');

        // Retrait : 0 (défaut) est un cran valide.
        self::assertSame(200, $this->patchTolerance($reservation->getId(), ['coachLateToleranceMinutes' => 0]));
    }

    public function testPatchRejectsAToleranceOutsideZeroThirty(): void
    {
        // Plafond métier 30 (fondateur) : 31, 1000 et −1 sont refusés 422.
        $reservation = $this->makeTeamReservation();
        self::assertSame(422, $this->patchTolerance($reservation->getId(), ['coachLateToleranceMinutes' => 31]));
        self::assertSame(422, $this->patchTolerance($reservation->getId(), ['coachLateToleranceMinutes' => 1000]));
        self::assertSame(422, $this->patchTolerance($reservation->getId(), ['coachLateToleranceMinutes' => -1]));
    }

    public function testPatchToleranceOnAFreeSlotIsRejected(): void
    {
        // Un créneau LIBRE (teamId null) n'a pas de coach à faire arriver en retard : 422.
        $free = (new Reservation)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setTeamId(null)->setLabel('Loto du club')
            ->setVenueId(self::VENUE)->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('20:30'))->setDurationMinutes(90);
        $this->em->persist($free);
        $this->em->flush();

        self::assertSame(422, $this->patchTolerance($free->getId(), ['coachLateToleranceMinutes' => 15]));
    }

    public function testPatchToleranceOnAnotherClubsReservationIs404(): void
    {
        // Isolation tenant : la réservation d'un AUTRE club est invisible → 404 (byte-identique à
        // « inexistante »), jamais 403 qui révélerait son existence.
        $otherId = $this->otherClubReservationId();
        self::assertSame(404, $this->patchTolerance($otherId, ['coachLateToleranceMinutes' => 15]));
    }

    public function testPatchIsLimitedToTheToleranceFieldAndNeverMovesTheReservation(): void
    {
        // Le PATCH ne touche QUE la tolérance : une tentative de changer l'équipe ou le gymnase par
        // le même PATCH ne déplace jamais la réservation (champ non mutable par ce rail).
        $reservation = $this->makeTeamReservation();
        $this->patchTolerance($reservation->getId(), [
            'coachLateToleranceMinutes' => 15,
            'teamId' => '99999999-9999-4999-8999-999999999999',
            'venueId' => '88888888-8888-4888-8888-888888888888',
        ]);

        $this->em->clear();
        $fresh = $this->em->getRepository(Reservation::class)->find($reservation->getId());
        self::assertInstanceOf(Reservation::class, $fresh);
        self::assertSame('11111111-1111-4111-8111-111111111111', $fresh->getTeamId(), 'le PATCH ne déplace jamais l\'équipe');
        self::assertSame(self::VENUE, $fresh->getVenueId(), 'le PATCH ne déplace jamais le gymnase');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $hasher = $container->get('security.user_password_hasher');

        $uid = uniqid('', true);

        $this->club = (new Club)
            ->setName('Res Club ' . $uid)
            ->setSlug('res-club-' . $uid)
            ->setTimezone('Europe/Paris')
            ->setLocale('fr')
            ->setOnboardingCompleted(true);
        $this->em->persist($this->club);

        $this->user = new User;
        $this->user->setEmail('res' . $uid . '@test.com');
        $this->user->setFirstName('Res');
        $this->user->setLastName('Tester');
        $this->user->setPasswordHash($hasher->hashPassword($this->user, 'Password123!'));
        $this->em->persist($this->user);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());

        $cu = new ClubUser;
        $cu->setClubId($this->club->getId());
        $cu->setUserId($this->user->getId());
        $cu->setRole('admin');
        $cu->setIsActive(true);
        $this->em->persist($cu);

        $this->season = new Season;
        $this->season->setClubId($this->club->getId());
        $this->season->setName('2025-2026');
        $this->season->setStartDate(new DateTimeImmutable('2025-09-01'));
        $this->season->setEndDate(new DateTimeImmutable('2026-06-30'));
        $this->season->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);
        $this->em->flush();
        $this->seasonPlanId = SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        // L'équipe et le gymnase que les réservations du décor désignent.
        $this->ensureTeamRow('11111111-1111-4111-8111-111111111111', $this->club->getId(), $this->season->getId());
        $this->ensureVenueRow(self::VENUE, $this->club->getId(), $this->season->getId());
        $container->get(PlanComposition::class)->ensureLines($this->season->getId());

        $this->token = $container->get(JWTTokenManagerInterface::class)->create($this->user);
    }

    private function makeTeamReservation(): Reservation
    {
        $reservation = (new Reservation)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setTeamId('11111111-1111-4111-8111-111111111111')
            ->setVenueId(self::VENUE)->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('20:30'))->setDurationMinutes(90);
        $this->em->persist($reservation);
        $this->em->flush();

        return $reservation;
    }

    /** Crée une réservation sous un AUTRE club (GUC basculé puis restauré) et rend son id. */
    private function otherClubReservationId(): string
    {
        $uid = uniqid('other', true);
        $other = (new Club)->setName('Autre ' . $uid)->setSlug('autre-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        // Toutes les écritures de l'autre club se font SOUS SA portée tenant (sinon la RLS refuse).
        $this->scopeGucToClub($other->getId());
        $this->em->persist($other);
        $season = new Season;
        $season->setClubId($other->getId())->setName('2025-2026');
        $season->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        // L'équipe et le gymnase de l'autre club, les siens (une ligne ne désigne jamais l'objet d'un autre club).
        $otherTeamId = $this->makeUuid();
        $otherVenueId = $this->makeUuid();
        $this->ensureTeamRow($otherTeamId, $other->getId(), $season->getId());
        $this->ensureVenueRow($otherVenueId, $other->getId(), $season->getId());
        $reservation = (new Reservation)
            ->setClubId($other->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setTeamId($otherTeamId)
            ->setVenueId($otherVenueId)->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('20:30'))->setDurationMinutes(90);
        $this->em->persist($reservation);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());
        // Restaure la portée tenant du test (le client rejoue le JWT de ce club).
        $this->scopeGucToClub($this->club->getId());

        return $reservation->getId();
    }

    /**
     * PATCH `application/merge-patch+json` de la tolérance ; rend le code HTTP.
     *
     * @param array<string, mixed> $body
     */
    private function patchTolerance(string $id, array $body, ?string $token = null): int
    {
        $this->client->request('PATCH', '/api/reservations/' . $id, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->token),
            'CONTENT_TYPE' => 'application/merge-patch+json',
        ], json_encode($body, \JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * Un plan de période dont l'entrée porte une fermeture datée du gymnase self::VENUE.
     * Retourne le planId à ancrer sur la réservation.
     */
    private function closedPeriodPlan(string $entryStart, string $entryEnd, string $closureStart, string $closureEnd, string $title): string
    {
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle($title)
            ->setStartDate(new DateTimeImmutable($entryStart))->setEndDate(new DateTimeImmutable($entryEnd));
        $this->em->persist($entry);
        $constraint = (new Constraint)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setName($title)
            ->setScope(ConstraintScope::FACILITY)->setScopeTargetId(self::VENUE)
            ->setFamily(ConstraintFamily::FACILITY)->setRuleType(RuleIntensity::HARD)
            ->setCalendarEntryId($entry->getId());
        $constraint->setConfig(['type' => 'venue_closed', 'startDate' => $closureStart, 'endDate' => $closureEnd]);
        $this->em->persist($constraint);
        $this->em->flush();

        return $this->createPeriodPlan($this->club->getId(), $this->season->getId(), $entry->getId());
    }

    /** Une entrée de période SANS fermeture — pour éprouver le masque manuel seul. */
    private function openEntry(string $entryStart, string $entryEnd): string
    {
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Période ouverte')
            ->setStartDate(new DateTimeImmutable($entryStart))->setEndDate(new DateTimeImmutable($entryEnd));
        $this->em->persist($entry);
        $this->em->flush();

        return $entry->getId();
    }

    /**
     * Pose le masque manuel du gymnase self::VENUE sur ce plan (jour ISO → OPEN|CLOSED).
     *
     * @param array<int, string> $dayOverrides
     */
    private function mask(string $schedulePlanId, array $dayOverrides): void
    {
        // Le gymnase existe : le plan né a déjà sa ligne, le masque s'y pose.
        $override = $this->em->getRepository(PlanVenue::class)->findOneBy(['schedulePlanId' => $schedulePlanId, 'venueId' => self::VENUE])
            ?? (new PlanVenue)
                ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
                ->setSchedulePlanId($schedulePlanId)->setVenueId(self::VENUE);
        $override->setDayOverrides($dayOverrides);
        $this->em->persist($override);
        $this->em->flush();
    }

    /** @return array<string, string> */
    private function headers(?string $token = null): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->token),
            'CONTENT_TYPE' => 'application/ld+json',
        ];
    }

    /**
     * POST /api/reservations avec un corps libre (lot 4bis), renvoie le code HTTP.
     *
     * @param array<string, mixed> $body
     */
    private function postBody(array $body, ?string $token = null): int
    {
        if (\array_key_exists('schedulePlanId', $body)) {
            $body['schedulePlanId'] ??= $this->seasonPlanId;
        }
        $this->client->request('POST', '/api/reservations', [], [], $this->headers($token), json_encode($body, \JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    /** Un membre VIEWER (rôle non-gestionnaire) du même club, et son jeton. */
    private function viewerToken(): string
    {
        $container = self::getContainer();
        $hasher = $container->get('security.user_password_hasher');
        $uid = uniqid('', true);

        $viewer = new User;
        $viewer->setEmail('viewer' . $uid . '@test.com');
        $viewer->setFirstName('View');
        $viewer->setLastName('Only');
        $viewer->setPasswordHash($hasher->hashPassword($viewer, 'Password123!'));
        $this->em->persist($viewer);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());
        $cu = new ClubUser;
        $cu->setClubId($this->club->getId());
        $cu->setUserId($viewer->getId());
        $cu->setRole('member');
        $cu->setIsActive(true);
        $this->em->persist($cu);
        $this->em->flush();

        return $container->get(JWTTokenManagerInterface::class)->create($viewer);
    }

    /** $schedulePlanId : null = réservation du planning de saison ; set = propre à ce plan (lot C3). */
    private function post(?string $schedulePlanId): string
    {
        $this->client->request('POST', '/api/reservations', [], [], $this->headers(), json_encode([
            'teamId' => '11111111-1111-4111-8111-111111111111',
            'venueId' => '22222222-2222-4222-8222-222222222222',
            'dayOfWeek' => 2,
            'startTime' => '20:30',
            'durationMinutes' => 120,
            'schedulePlanId' => $schedulePlanId ?? $this->seasonPlanId,
        ], \JSON_THROW_ON_ERROR));

        return (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['id'] ?? '');
    }

    private function get(?string $schedulePlanId): void
    {
        $query = '?schedulePlanId=' . ($schedulePlanId ?? $this->seasonPlanId);
        $this->client->request('GET', '/api/reservations' . $query, [], [], $this->headers());
    }

    private function makeTeam(int $sessionsPerWeek): Team
    {
        $team = (new Team)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSportCategoryId($this->makeUuid())->setPriorityTierId(3)
            ->setName('T' . substr($this->makeUuid(), 0, 6))->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => $sessionsPerWeek]]);
        $this->em->flush();

        return $team;
    }

    /**
     * @param list<Team> $teams
     */
    private function makeBlock(?string $planId, array $teams, int $commonSessions): void
    {
        $block = (new SharedTrainingBlock)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSchedulePlanId($planId ?? SeasonPlanOf::id(self::getContainer(), $this->season->getId()))->setCommonSessions($commonSessions);
        $this->em->persist($block);
        foreach ($teams as $team) {
            $member = (new SharedTrainingBlockTeam)
                ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
                ->setSchedulePlanId($planId ?? SeasonPlanOf::id(self::getContainer(), $this->season->getId()))->setBlockId($block->getId())->setTeamId($team->getId());
            $this->em->persist($member);
        }
        $this->em->flush();
    }

    private function persistReservation(string $teamId, int $dayOfWeek, string $startTime, ?string $schedulePlanId): Reservation
    {
        $reservation = (new Reservation)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setTeamId($teamId)->setVenueId(self::VENUE)
            ->setDayOfWeek($dayOfWeek)->setStartTime(new DateTimeImmutable($startTime))
            ->setDurationMinutes(90)->setSchedulePlanId($schedulePlanId ?? SeasonPlanOf::id(self::getContainer(), $this->season->getId()));
        $this->em->persist($reservation);
        $this->em->flush();

        return $reservation;
    }

    private function persistHardTemplate(string $teamId, int $dayOfWeek, string $startTime): string
    {
        $template = (new ScheduleSlotTemplate)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setScheduleId($this->season->getId())
            ->setTeamId($teamId)->setVenueId(self::VENUE)
            ->setDayOfWeek($dayOfWeek)->setStartTime(new DateTimeImmutable($startTime))
            ->setDurationMinutes(90)->setLockLevel(LockLevel::HARD);
        $this->em->persist($template);
        $this->em->flush();

        return $template->getId();
    }

    private function postTeam(string $teamId, int $dayOfWeek, string $startTime, ?string $schedulePlanId): int
    {
        $this->client->request('POST', '/api/reservations', [], [], $this->headers(), json_encode([
            'teamId' => $teamId,
            'venueId' => self::VENUE,
            'dayOfWeek' => $dayOfWeek,
            'startTime' => $startTime,
            'durationMinutes' => 90,
            'schedulePlanId' => $schedulePlanId ?? $this->seasonPlanId,
        ], \JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    private function makeUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** @return array<int, array<string, mixed>> */
    private function members(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        return $body['member'] ?? $body['hydra:member'] ?? [];
    }
}
