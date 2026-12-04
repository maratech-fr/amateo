<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Controller\GroupReservationController;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Reservation;
use App\Entity\Season;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Service\ReservationGroupOccupancy;
use App\Service\SeasonResolver;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\CreatesPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * P2-46 PR-2 — la règle d'occupation exclusive + le rail d'écriture batch d'un entraînement
 * mutualisé, éprouvés dans les DEUX sens (chaque règle refuse à bon escient ET laisse passer le
 * cas sain). Axe structurant `constraint semantics` (§7.1) : la garde d'écriture est ce qui
 * empêche le solveur de sortir INFEASIBLE loin de sa cause (le constat vit côté moteur,
 * `engine/tests/semantic/test_shared_group_over_reserved_is_infeasible.py`).
 *
 * P2-51 PR-7 — le rail est ANCRÉ sur le {@see SharedTrainingBlock}, SEULE notion de mutualisation
 * (le modèle groupe K est retiré). Les tests `testBlock*` éprouvent les 5 gardes sur le BLOC,
 * l'éclatement en N réservations, l'atomicité sur échec, la portée et le tenant ; les gardes
 * génériques (saison archivée, id malformé, bornes, péremption) postent `sharedTrainingBlockId`.
 */
#[Group('phase1')]
#[Group('integration')]
final class GroupReservationApiTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesPeopleAndPlacesTrait;
    use CreatesPeriodPlanTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private User $user;

    private Season $season;

    private string $token;

    /** Le planning de saison : le planning visé se nomme, planning de saison compris (lot 6, PR 8c). */
    private string $seasonPlanId = '';

    // ── (a) EXCLUSIVITÉ ──────────────────────────────────────────────────────────

    // ── (b) RÉCIPROQUE ───────────────────────────────────────────────────────────

    // ── (c) PLAFOND K ────────────────────────────────────────────────────────────

    // ── (d) PLAFOND PAR MEMBRE ───────────────────────────────────────────────────

    // ── (e) CAPACITÉ (la dette, enfin gardée serveur) ────────────────────────────

    public function testIndividualReservationsAreCappedByTheSlotCapacity(): void
    {
        [$t1, $t2, $t3] = [$this->team(3), $this->team(3), $this->team(3)];
        $venue = $this->venue(true); // gymnase divisible
        $this->slot($venue->getId(), 2, '18:00', 2, null); // capacité 2

        $this->postIndividual($t1->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(201);
        // Sous la limite : la 2ᵉ passe.
        $this->postIndividual($t2->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(201);
        // Dépassement : la 3ᵉ est refusée.
        $this->postIndividual($t3->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('plein', $this->body());
        self::assertSame(2, $this->reservationCountOnCase($venue->getId(), 2, '18:00'));
    }

    public function testNonDivisibleVenueCapsIndividualReservationsAtOne(): void
    {
        [$t1, $t2] = [$this->team(3), $this->team(3)];
        $venue = $this->venue(false); // non divisible → capacité 1
        $this->slot($venue->getId(), 2, '18:00', 5, null); // capacity 5 stockée, mais canSplit=false ⇒ 1

        $this->postIndividual($t1->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(201);
        $this->postIndividual($t2->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(422, 'un gymnase non divisible plafonne à 1 quelle que soit la capacité du créneau');
    }

    // ── (g) BORNE DE DURÉE = LA JOURNÉE (lot 2 : plafond 300 retiré) ─────────────

    /**
     * Lot 2 — le plafond de durée a disparu (décision fondateur) : une réservation UNITAIRE peut
     * couvrir un événement de club (9h-17h = 480 min) tant qu'elle FINIT dans la journée. La seule
     * borne haute est « début + durée ≤ minuit », rendue en 422 nommé par `ReservationStateProcessor`.
     */
    public function testIndividualReservationCoversAClubEventButNeverPastMidnight(): void
    {
        $t1 = $this->team(3);
        $venue = $this->venue(false);
        $this->slot($venue->getId(), 2, '09:00', 1, null);
        $this->postReservationWithDuration($t1->getId(), $venue->getId(), 2, '09:00', 480);
        self::assertResponseStatusCodeSame(201, 'une réservation de 8 h finissant avant minuit est acceptée');

        $t2 = $this->team(3);
        $late = $this->venue(false);
        $this->slot($late->getId(), 3, '23:00', 1, null);
        $this->postReservationWithDuration($t2->getId(), $late->getId(), 3, '23:00', 120);
        self::assertResponseStatusCodeSame(422, 'une réservation qui finirait après minuit est refusée');
        self::assertStringContainsString('minuit', $this->body());
    }

    /**
     * Même règle, même borne pour le rail BATCH (un bloc mutualisé) : parité explicite avec le rail
     * unitaire et la saisie « Autre… » du front (`GroupReservationController`).
     */
    public function testBlockRailAcceptsALongCaseButRefusesPastMidnight(): void
    {
        $block = $this->block(null, [$this->team(2), $this->team(2)], 2);
        $venue = $this->venue(false);
        $this->postBlockWithDuration($block->getId(), $venue->getId(), 2, '09:00', 480);
        self::assertResponseStatusCodeSame(201, 'un bloc de 8 h finissant avant minuit est accepté');

        $block2 = $this->block(null, [$this->team(2), $this->team(2)], 2);
        $late = $this->venue(false);
        $this->postBlockWithDuration($block2->getId(), $late->getId(), 3, '23:00', 120);
        self::assertResponseStatusCodeSame(422, 'un bloc qui finirait après minuit est refusé');
        self::assertStringContainsString('minuit', $this->body());
    }

    // ── PORTÉE socle / période ───────────────────────────────────────────────────

    // ── TENANT ───────────────────────────────────────────────────────────────────

    // ── SAISON ARCHIVÉE ──────────────────────────────────────────────────────────

    public function testWritingOnAnArchivedSeasonIs409(): void
    {
        [$user, , $seasons] = $this->clubWithThreeSeasons();
        [$past] = $seasons;

        // Le listener SeasonReadonlyGuardListener (kernel.controller) refuse AVANT __invoke.
        $this->client->request('POST', '/api/reservations/group', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($user),
            'HTTP_X-Season-Id' => $past->getId(),
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'sharedTrainingBlockId' => '11111111-1111-4111-8111-111111111111',
            'venueId' => '22222222-2222-4222-8222-222222222222',
            'dayOfWeek' => 2, 'startTime' => '18:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(409);
    }

    // P4-266 — le test « l'écriture batch périme le planning COMPLETED » a été retiré : la
    // péremption « à régénérer » n'est plus un drapeau posé par un listener (supprimé), elle se
    // dérive de l'empreinte de structure (une réservation nourrit le payload /generate, donc le
    // hash servi par SchedulePlanStructureHashController). La divergence sur changement de
    // ressource est couverte par SchedulePlanStructureHashTest.

    // ── Parité de VALIDATION avec le rail unitaire (revue sécu 2026-08-23) ───────

    /**
     * Un identifiant MALFORMÉ ne doit jamais atteindre Postgres : les colonnes visées sont des
     * `uuid` natifs, où `WHERE id = 'abc'` lève un 22P02 — donc un 500 là où le rail unitaire
     * rend un 422 propre (`ReservationInput` porte `#[Assert\Uuid]`). Classe de défaut que le
     * dépôt documente DEUX fois (`AssertsSchedulePlanExistsTrait`,
     * `TenantFilterListener::findClubSeason`) et que ce rail réintroduisait.
     */
    public function testAMalformedIdentifierIsRefusedBeforeReachingPostgres(): void
    {
        [$t1, $t2] = [$this->team(2), $this->team(2)];
        $venue = $this->venue(false);
        $block = $this->block(null, [$t1, $t2], 2);

        foreach ([['abc', $venue->getId()], [$block->getId(), 'not-a-uuid'], ['', $venue->getId()]] as [$blockId, $venueId]) {
            $this->client->request('POST', '/api/reservations/group', [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
                'CONTENT_TYPE' => 'application/json',
            ], json_encode([
                'sharedTrainingBlockId' => $blockId,
                'venueId' => $venueId,
                'dayOfWeek' => 2, 'startTime' => '18:00',
            ], \JSON_THROW_ON_ERROR));

            self::assertResponseStatusCodeSame(400, \sprintf('id « %s »/« %s » : attendu 400, jamais un 500 Postgres', $blockId, $venueId));
        }
        self::assertCount(0, $this->em->getRepository(Reservation::class)->findBy(['clubId' => $this->club->getId()]));
    }

    /**
     * Les bornes de `dayOfWeek` et `durationMinutes` du rail unitaire (`#[Assert\Range]`)
     * s'appliquent AUSSI ici : sans elles, `dayOfWeek: 8` s'écrit en base et dégrade le solve
     * en SILENCE (le schéma moteur ne borne pas ce champ). Un rail batch ne peut pas être plus
     * permissif que son rail unitaire.
     */
    public function testOutOfRangeDayOrDurationIsRefused(): void
    {
        [$t1, $t2] = [$this->team(2), $this->team(2)];
        $venue = $this->venue(false);
        $block = $this->block(null, [$t1, $t2], 2);

        foreach ([['dayOfWeek' => 8], ['dayOfWeek' => 0], ['durationMinutes' => 5000], ['durationMinutes' => 5]] as $override) {
            $body = [
                'sharedTrainingBlockId' => $block->getId(),
                'venueId' => $venue->getId(),
                'dayOfWeek' => 2, 'startTime' => '18:00', 'durationMinutes' => 90,
            ];
            $this->client->request('POST', '/api/reservations/group', [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
                'CONTENT_TYPE' => 'application/json',
            ], json_encode(array_merge($body, $override), \JSON_THROW_ON_ERROR));

            self::assertResponseStatusCodeSame(422, \sprintf('%s hors bornes : attendu 422', array_key_first($override)));
        }
        self::assertCount(0, $this->em->getRepository(Reservation::class)->findBy(['clubId' => $this->club->getId()]));
    }

    // ── SEC-07 : parité stricte avec POST /reservations ──────────────────────────

    // ══════════════════════════════════════════════════════════════════════════════
    // P2-51 PR-5 — RÉ-ANCRAGE sur le BLOC (les 5 gardes à l'identique + éclatement + atomicité)
    // ══════════════════════════════════════════════════════════════════════════════

    /** Éclatement en N réservations (une par membre, même case) — rail bloc via `sharedTrainingBlockId`. */
    public function testBlockOnAnEmptyCaseExplodesIntoNReservations(): void
    {
        [$t1, $t2, $t3] = [$this->team(2), $this->team(2), $this->team(2)];
        $venue = $this->venue(false);
        $block = $this->block(null, [$t1, $t2, $t3], 2);

        $this->postBlock($block->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(3, $this->reservationCountOnCase($venue->getId(), 2, '18:00'), 'un bloc de 3 membres pose 3 réservations sur la même case');
    }

    public function testBlockRailStillPassesWhenMembersHaveNoSoloResidual(): void
    {
        // P2-60 — SF1+SF2, toutes leurs séances dans le bloc (R=0). La garde solo (règle f) ne
        // s'applique qu'au rail UNITAIRE : le rail BLOC reste passant, c'est l'unité de placement.
        [$t1, $t2] = [$this->team(1), $this->team(1)];
        $venue = $this->venue(false);
        $block = $this->block(null, [$t1, $t2], 1);

        $this->postBlock($block->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(201, 'le rail bloc reste passant même quand R(T)=0');
        self::assertSame(2, $this->reservationCountOnCase($venue->getId(), 2, '18:00'));
    }

    // ── (a) EXCLUSIVITÉ ──────────────────────────────────────────────────────────

    public function testBlockOnACaseAlreadyHoldingAReservationIsRefused(): void
    {
        [$t1, $t2, $t3] = [$this->team(2), $this->team(2), $this->team(2)];
        $venue = $this->venue(false);
        $block = $this->block(null, [$t1, $t2], 2);

        $this->postIndividual($t3->getId(), $venue->getId(), 3, '18:00', null);
        self::assertResponseStatusCodeSame(201);

        $this->postBlock($block->getId(), $venue->getId(), 3, '18:00', null);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('déjà occupé', $this->body());
        self::assertSame(1, $this->reservationCountOnCase($venue->getId(), 3, '18:00'));
    }

    // ── (b) RÉCIPROQUE — une case bloc-complète refuse l'individuelle ─────────────

    public function testIndividualOnACaseHoldingACompleteBlockIsRefused(): void
    {
        [$t1, $t2, $t3] = [$this->team(2), $this->team(2), $this->team(2)];
        $venue = $this->venue(false);
        $block = $this->block(null, [$t1, $t2], 1);

        $this->postBlock($block->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(201);

        $this->postIndividual($t3->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('mutualisé', $this->body());
        self::assertSame(2, $this->reservationCountOnCase($venue->getId(), 2, '18:00'));
    }

    // ── (c) PLAFOND `commonSessions` ─────────────────────────────────────────────

    public function testBlockBeyondItsCommonSessionsIsRefused(): void
    {
        [$t1, $t2] = [$this->team(3), $this->team(3)];
        $venue = $this->venue(false);
        $block = $this->block(null, [$t1, $t2], 1); // une seule séance commune

        $this->postBlock($block->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(201);

        $this->postBlock($block->getId(), $venue->getId(), 4, '18:00', null);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('séance', $this->body());
        self::assertStringContainsString('commune', $this->body());
        self::assertSame(0, $this->reservationCountOnCase($venue->getId(), 4, '18:00'));
    }

    // ── (d) PLAFOND PAR MEMBRE + ATOMICITÉ sur échec ─────────────────────────────

    public function testBlockPushingAMemberOverItsWeeklySessionsIsRefusedAtomically(): void
    {
        $t1 = $this->team(1); // une seule séance par semaine
        $t2 = $this->team(3);
        $venue = $this->venue(false);
        $block = $this->block(null, [$t1, $t2], 1);

        // P2-60 : t1 (R=0, membre du bloc) ne peut plus recevoir de réservation INDIVIDUELLE par
        // l'API (règle f). Sa réservation préalable est posée directement en base — c'est le plafond
        // par membre (d) du rail BLOC, et son atomicité, qu'on éprouve ici, pas le rail unitaire.
        $this->em->persist((new Reservation)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setTeamId($t1->getId())->setVenueId($venue->getId())
            ->setDayOfWeek(5)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        $this->em->flush();

        $this->postBlock($block->getId(), $venue->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('séances par semaine', $this->body());
        // Atomicité : ni t1 ni t2 n'a été écrit sur la case du bloc (le refus laisse ZÉRO ligne).
        self::assertSame(0, $this->reservationCountOnCase($venue->getId(), 2, '18:00'));
    }

    // ── PORTÉE socle / période ───────────────────────────────────────────────────

    public function testASocleBlockReservedInAPeriodIsRefusedForScopeMismatch(): void
    {
        [$t1, $t2] = [$this->team(2), $this->team(2)];
        $venue = $this->venue(false);
        $socleBlock = $this->block(null, [$t1, $t2], 2);
        $planId = $this->createPeriodPlan($this->club->getId(), $this->season->getId());

        $this->postBlock($socleBlock->getId(), $venue->getId(), 2, '18:00', $planId);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('n\'appartient pas à ce planning', $this->body());
        self::assertSame(0, $this->reservationCountOnCaseScoped($venue->getId(), 2, '18:00', $planId));
    }

    public function testAPeriodBlockReservedInItsOwnPeriodSucceeds(): void
    {
        [$t1, $t2] = [$this->team(2), $this->team(2)];
        $venue = $this->venue(false);
        $planId = $this->createPeriodPlan($this->club->getId(), $this->season->getId());
        $periodBlock = $this->block($planId, [$t1, $t2], 2);

        $this->postBlock($periodBlock->getId(), $venue->getId(), 2, '18:00', $planId);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $this->reservationCountOnCaseScoped($venue->getId(), 2, '18:00', $planId));
    }

    // ── TENANT ───────────────────────────────────────────────────────────────────

    public function testABlockOfAnotherClubIsInvisibleAndWritesNothing(): void
    {
        [$clubB, $seasonB] = $this->makeOtherClub();
        $this->scopeGucToClub($clubB->getId());
        $tb1 = $this->teamFor($clubB, $seasonB, 2);
        $tb2 = $this->teamFor($clubB, $seasonB, 2);
        $foreignBlock = $this->blockFor($clubB, $seasonB, null, [$tb1, $tb2], 2);
        $venueB = $this->venueFor($clubB, $seasonB, false);
        $this->em->flush();
        $this->scopeGucToClub($this->club->getId());

        $this->postBlock($foreignBlock->getId(), $venueB->getId(), 2, '18:00', null);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->reservationCountAll());
    }

    // ── SEC-07 : management exigé (rail bloc) ────────────────────────────────────

    public function testNonManagementMemberIsForbiddenOnTheBlockRail(): void
    {
        $editorToken = $this->addActiveMember($this->club->getId(), 'member');

        $this->client->request('POST', '/api/reservations/group', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $editorToken,
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'sharedTrainingBlockId' => '11111111-1111-4111-8111-111111111111',
            'venueId' => '22222222-2222-4222-8222-222222222222',
            'dayOfWeek' => 2, 'startTime' => '18:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);
    }

    // ══════════════════════════════════════════════════════════════════════════════
    // P4-128 n°1 — index UNIQUE de case : le dernier filet sous la garde amont (a)
    // ══════════════════════════════════════════════════════════════════════════════

    /**
     * PREUVE DB de `uniq_reservation_case_team` : deux réservations IDENTIQUES sur la même case,
     * toutes deux de SOCLE (schedule_plan_id NULL), DOIVENT collisionner. C'est précisément ce
     * qu'un index UNIQUE ordinaire LAISSERAIT passer (NULL ≠ NULL) et que `NULLS NOT DISTINCT`
     * rejette — la raison d'être du modificateur.
     */
    public function testLIndexUniqueRefuseLeDoublonDeCase(): void
    {
        $team = $this->team(2);
        $venue = $this->venue(false);

        $this->em->persist($this->rawReservation($team->getId(), $venue->getId(), 2, '18:00', null));
        $this->em->flush();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->persist($this->rawReservation($team->getId(), $venue->getId(), 2, '18:00', null));
        $this->em->flush();
    }

    /**
     * FOYER AVAL testé DIRECTEMENT : en HTTP SÉQUENTIEL la garde amont (a) refuse avant la base,
     * donc l'index ne se voit jamais par le chemin HTTP (piège `.claude/rules/backend.md`). On
     * simule la COURSE — un doublon déjà en base — et on appelle l'écriture atomique du
     * contrôleur : l'index lève, le foyer rend un 422 avec le MÊME message que la règle (a), et la
     * transaction laisse ZÉRO ligne orpheline.
     */
    public function testUneCourseSurLaMemeCaseRend422SansLigneOrpheline(): void
    {
        $t1 = $this->team(3);
        $t2 = $this->team(3);
        $venue = $this->venue(false);
        $this->block(null, [$t1, $t2], 1);

        // La COURSE : t1 occupe déjà la case (posé directement, la garde (a) ne l'a pas vu).
        $this->em->persist($this->rawReservation($t1->getId(), $venue->getId(), 2, '18:00', null));
        $this->em->flush();

        $controller = self::getContainer()->get(GroupReservationController::class);
        self::assertInstanceOf(GroupReservationController::class, $controller);

        $thrown = null;
        try {
            $controller->writeBlockReservationsAtomically(
                $this->club->getId(),
                $this->season->getId(),
                [$t1->getId(), $t2->getId()],
                $venue->getId(),
                2,
                new DateTimeImmutable('18:00'),
                90,
                SeasonPlanOf::id(self::getContainer(), $this->season->getId()),
            );
        } catch (UnprocessableEntityHttpException $e) {
            $thrown = $e;
        }

        self::assertInstanceOf(UnprocessableEntityHttpException::class, $thrown, 'la course sur la même case doit être refusée');
        self::assertSame(ReservationGroupOccupancy::SLOT_ALREADY_OCCUPIED, $thrown->getMessage(), 'le 422 réutilise le message de la règle (a)');

        // L'EntityManager est fermé par l'exception (flush échoué) : on le réinitialise pour les
        // assertions d'état. Le rollback au savepoint (DBAL 4) a préservé la transaction DAMA.
        $em = self::getContainer()->get('doctrine')->resetManager();
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->scopeGucToClub($this->club->getId());

        // Zéro ligne orpheline : la transaction a tout annulé, t2 n'a AUCUNE réservation…
        $t2Count = (int) $em->getRepository(Reservation::class)->createQueryBuilder('r')
            ->select('COUNT(r.id)')->where('r.teamId = :t')->setParameter('t', $t2->getId())
            ->getQuery()->getSingleScalarResult();
        self::assertSame(0, $t2Count, 'l\'écriture atomique n\'a laissé aucune ligne pour t2');

        // … et la case ne porte toujours QUE la réservation pré-existante de t1.
        $onCase = (int) $em->getRepository(Reservation::class)->createQueryBuilder('r')
            ->select('COUNT(r.id)')->where('r.venueId = :v')->andWhere('r.dayOfWeek = 2')
            ->setParameter('v', $venue->getId())->getQuery()->getSingleScalarResult();
        self::assertSame(1, $onCase, 'seule la réservation pré-existante demeure');
    }

    // ── E12 — l'API du bloc accepte et persiste le « Nom du groupe » optionnel (label) ──────────
    // Lot 2 (essai fondateur 30/10) — un groupe mutualisé a un `label` en base
    // ({@see SharedTrainingBlock::LABEL_MAX_LENGTH} = 40), SERVI en lecture ({@see SharedTrainingBlockResource::$label})
    // mais aucun écran ni le POST/PUT ne le SAISIT : {@see App\Dto\SharedTrainingBlockInput} ne porte
    // pas `label`, et le processor ne l'écrit jamais. ROUGE : un POST qui envoie `label` le voit
    // IGNORÉ (null en sortie) au lieu de persisté, et un label > 40 caractères n'est pas refusé.

    public function testTheBlockEndpointPersistsTheOptionalGroupLabel(): void
    {
        $t1 = $this->team(2);
        $t2 = $this->team(2);

        [$status, $body] = $this->postBlockResource(['teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1, 'schedulePlanId' => $this->seasonPlanId, 'label' => 'SM Shooting']);
        self::assertSame(201, $status, 'le bloc se crée : ' . json_encode($body, \JSON_UNESCAPED_UNICODE));
        self::assertSame('SM Shooting', $body['label'] ?? null, 'le POST accepte et persiste le nom du groupe (label)');

        $block = $this->em->getRepository(SharedTrainingBlock::class)->findOneBy(['clubId' => $this->club->getId()], ['createdAt' => 'DESC']);
        self::assertInstanceOf(SharedTrainingBlock::class, $block);
        self::assertSame('SM Shooting', $block->getLabel(), 'le label est écrit en base');
    }

    public function testTheBlockEndpointRefusesAnOverlongGroupLabel(): void
    {
        $t1 = $this->team(2);
        $t2 = $this->team(2);

        $tooLong = str_repeat('é', SharedTrainingBlock::LABEL_MAX_LENGTH + 1);
        [$status] = $this->postBlockResource(['teamIds' => [$t1->getId(), $t2->getId()], 'commonSessions' => 1, 'schedulePlanId' => $this->seasonPlanId, 'label' => $tooLong]);
        self::assertSame(422, $status, \sprintf('un nom de groupe > %d caractères est refusé (jamais une troncature/500)', SharedTrainingBlock::LABEL_MAX_LENGTH));
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $hasher = $container->get('security.user_password_hasher');

        $uid = uniqid('', true);

        $this->club = (new Club)
            ->setName('Grp Club ' . $uid)->setSlug('grp-club-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);

        $this->user = new User;
        $this->user->setEmail('grp' . $uid . '@test.com');
        $this->user->setFirstName('Grp');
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

        $this->token = $container->get(JWTTokenManagerInterface::class)->create($this->user);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function postBlockResource(array $payload): array
    {
        $this->client->request('POST', '/api/shared_training_blocks', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
            'HTTP_X-Season-Id' => $this->season->getId(),
            'CONTENT_TYPE' => 'application/json',
        ], json_encode($payload, \JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();
        $decoded = json_decode((string) $response->getContent(), true);

        return [$response->getStatusCode(), \is_array($decoded) ? $decoded : []];
    }

    private function rawReservation(string $teamId, string $venueId, int $dayOfWeek, string $startTime, ?string $planId): Reservation
    {
        return (new Reservation)
            ->setClubId($this->club->getId())
            ->setSeasonId($this->season->getId())
            ->setSchedulePlanId($planId ?? SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setTeamId($teamId)
            ->setVenueId($venueId)
            ->setDayOfWeek($dayOfWeek)
            ->setStartTime(new DateTimeImmutable($startTime))
            ->setDurationMinutes(90);
    }

    private function team(int $sessionsPerWeek): Team
    {
        $team = $this->teamFor($this->club, $this->season, $sessionsPerWeek);
        $this->em->flush();

        return $team;
    }

    private function teamFor(Club $club, Season $season, int $sessionsPerWeek): Team
    {
        $team = (new Team)
            ->setClubId($club->getId())->setSeasonId($season->getId())
            ->setSportCategoryId($this->uuid())->setPriorityTierId(3)
            ->setName('T' . substr($this->uuid(), 0, 6))->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => $sessionsPerWeek]]);

        return $team;
    }

    private function venue(bool $canSplit): Venue
    {
        $venue = $this->venueFor($this->club, $this->season, $canSplit);
        $this->em->flush();

        return $venue;
    }

    private function venueFor(Club $club, Season $season, bool $canSplit): Venue
    {
        $venue = $this->newVenue($club->getId(), $season->getId(), 'Gym ' . substr($this->uuid(), 0, 6))->setCanSplit($canSplit);
        $this->em->persist($venue);

        return $venue;
    }

    private function slot(string $venueId, int $dayOfWeek, string $startTime, int $capacity, ?string $planId): void
    {
        $slot = (new VenueTrainingSlot)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setVenueId($venueId)->setDayOfWeek($dayOfWeek)
            ->setStartTime(new DateTimeImmutable($startTime))->setDurationMinutes(90)
            ->setCapacity($capacity)->setSchedulePlanId($planId ?? SeasonPlanOf::id(self::getContainer(), $this->season->getId()));
        $this->em->persist($slot);
        $this->em->flush();
    }

    /**
     * @param list<Team> $teams
     */
    private function block(?string $planId, array $teams, int $commonSessions): SharedTrainingBlock
    {
        $block = $this->blockFor($this->club, $this->season, $planId, $teams, $commonSessions);
        $this->em->flush();

        return $block;
    }

    /**
     * @param list<Team> $teams
     */
    private function blockFor(Club $club, Season $season, ?string $planId, array $teams, int $commonSessions): SharedTrainingBlock
    {
        $block = (new SharedTrainingBlock)
            ->setClubId($club->getId())->setSeasonId($season->getId())
            ->setSchedulePlanId($planId ?? SeasonPlanOf::id(self::getContainer(), $season->getId()))->setCommonSessions($commonSessions);
        $this->em->persist($block);
        foreach ($teams as $team) {
            $member = (new SharedTrainingBlockTeam)
                ->setClubId($club->getId())->setSeasonId($season->getId())
                ->setSchedulePlanId($planId ?? SeasonPlanOf::id(self::getContainer(), $season->getId()))->setBlockId($block->getId())->setTeamId($team->getId());
            $this->em->persist($member);
        }

        return $block;
    }

    private function postBlock(string $blockId, string $venueId, int $dayOfWeek, string $startTime, ?string $planId): void
    {
        $this->client->request('POST', '/api/reservations/group', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'sharedTrainingBlockId' => $blockId,
            'venueId' => $venueId,
            'dayOfWeek' => $dayOfWeek,
            'startTime' => $startTime,
            'durationMinutes' => 90,
            'schedulePlanId' => $planId ?? $this->seasonPlanId,
        ], \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{0: Club, 1: Season}
     */
    private function makeOtherClub(): array
    {
        $uid = uniqid('b', true);
        $club = (new Club)
            ->setName('Other ' . $uid)->setSlug('other-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        // RLS : la saison s'insère sous le GUC de SON club — on bascule AVANT de la persister.
        $this->scopeGucToClub($club->getId());
        $this->em->persist($club);
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName('2025-2026');
        $season->setStartDate(new DateTimeImmutable('2025-09-01'));
        $season->setEndDate(new DateTimeImmutable('2026-06-30'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());

        return [$club, $season];
    }

    /**
     * @return array{0: User, 1: Club, 2: list<Season>}
     */
    private function clubWithThreeSeasons(): array
    {
        $uid = uniqid('r', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = (new Club)
            ->setName('Archived ' . $uid)->setSlug('archived-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('arch' . $uid . '@test.com');
        $user->setFirstName('Arch');
        $user->setLastName('Ived');
        $user->setPasswordHash($hasher->hashPassword($user, 'Password123!'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());

        $cu = new ClubUser;
        $cu->setClubId($club->getId());
        $cu->setUserId($user->getId());
        $cu->setRole('admin');
        $cu->setIsActive(true);
        $this->em->persist($cu);

        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $past = $this->seasonYear($club, $year - 1);
        $current = $this->seasonYear($club, $year);
        $draft = $this->seasonYear($club, $year + 1);
        $this->em->flush();

        return [$user, $club, [$past, $current, $draft]];
    }

    private function seasonYear(Club $club, int $startYear): Season
    {
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName((string) $startYear);
        $season->setStartDate(new DateTimeImmutable($startYear . '-08-01'));
        $season->setEndDate(new DateTimeImmutable(($startYear + 1) . '-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());

        return $season;
    }

    private function addActiveMember(string $clubId, string $role): string
    {
        $container = self::getContainer();
        $hasher = $container->get('security.user_password_hasher');
        $uid = substr(md5(uniqid('', true)), 0, 8);
        $user = new User;
        $user->setEmail($role . $uid . '@test.fr');
        $user->setFirstName('N');
        $user->setLastName('Member');
        $user->setPasswordHash($hasher->hashPassword($user, 'Password123!'));
        $this->em->persist($user);
        $membership = new ClubUser;
        $membership->setClubId($clubId);
        $membership->setUserId($user->getId());
        $membership->setRole($role);
        $membership->setIsActive(true);
        $this->em->persist($membership);
        $this->em->flush();

        return $container->get(JWTTokenManagerInterface::class)->create($user);
    }

    private function postIndividual(string $teamId, string $venueId, int $dayOfWeek, string $startTime, ?string $planId): void
    {
        $this->client->request('POST', '/api/reservations', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'teamId' => $teamId,
            'venueId' => $venueId,
            'dayOfWeek' => $dayOfWeek,
            'startTime' => $startTime,
            'durationMinutes' => 90,
            'schedulePlanId' => $planId ?? $this->seasonPlanId,
        ], \JSON_THROW_ON_ERROR));
    }

    private function postReservationWithDuration(string $teamId, string $venueId, int $dayOfWeek, string $startTime, int $durationMinutes): void
    {
        $this->client->request('POST', '/api/reservations', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'teamId' => $teamId,
            'venueId' => $venueId,
            'dayOfWeek' => $dayOfWeek,
            'startTime' => $startTime,
            'durationMinutes' => $durationMinutes,
            'schedulePlanId' => $this->seasonPlanId,
        ], \JSON_THROW_ON_ERROR));
    }

    private function postBlockWithDuration(string $blockId, string $venueId, int $dayOfWeek, string $startTime, int $durationMinutes): void
    {
        $this->client->request('POST', '/api/reservations/group', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'sharedTrainingBlockId' => $blockId,
            'venueId' => $venueId,
            'dayOfWeek' => $dayOfWeek,
            'startTime' => $startTime,
            'durationMinutes' => $durationMinutes,
            'schedulePlanId' => $this->seasonPlanId,
        ], \JSON_THROW_ON_ERROR));
    }

    /** Le message d'erreur DÉCODÉ (le corps JSON échappe l'unicode ; le front, lui, le rend décodé). */
    private function body(): string
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($decoded) && \is_string($decoded['error'] ?? null) ? $decoded['error'] : (string) $this->client->getResponse()->getContent();
    }

    private function reservationCountOnCase(string $venueId, int $dayOfWeek, string $startTime): int
    {
        return $this->reservationCountOnCaseScoped($venueId, $dayOfWeek, $startTime, null);
    }

    private function reservationCountOnCaseScoped(string $venueId, int $dayOfWeek, string $startTime, ?string $planId): int
    {
        $this->em->clear();
        $qb = $this->em->getRepository(Reservation::class)->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.venueId = :v')->andWhere('r.dayOfWeek = :d')->andWhere('r.startTime = :s')
            ->setParameter('v', $venueId)->setParameter('d', $dayOfWeek)
            ->setParameter('s', new DateTimeImmutable($startTime));
        if (null === $planId) {
            $qb->andWhere('r.schedulePlanId IN (SELECT sp.id FROM App\Entity\SchedulePlan sp WHERE sp.type = \'SEASON\')');
        } else {
            $qb->andWhere('r.schedulePlanId = :p')->setParameter('p', $planId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function reservationCountAll(): int
    {
        $this->em->clear();

        return (int) $this->em->getRepository(Reservation::class)->createQueryBuilder('r')
            ->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
