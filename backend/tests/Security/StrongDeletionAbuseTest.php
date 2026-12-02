<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\FixtureStatus;
use App\Enum\LockLevel;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Tests\SeasonPlanOf;
use App\Tests\StrongDeletionDecorTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Chemins d'abus de la suppression forte (lot 6, PR 2, ligne 8 du plan) : le jeton d'un AUTRE objet ne confirme rien,
 * même quand les deux annonces se ressemblent ligne pour ligne ; l'objet d'un autre club répond le même 404 qu'un objet
 * inconnu, à l'annonce comme à la suppression, et rien n'est écrit chez lui ; un Membre ne supprime pas (403), jeton en
 * main ; une saison archivée refuse la suppression (409), même confirmée. Le créneau a les mêmes trois chemins d'abus que
 * le coach et le gymnase. Un identifiant de chemin mal formé répond le même 404 qu'un identifiant inconnu, sur chaque route
 * d'annonce, de suppression et de version touchée par le lot 6 (« Restes ») — jamais un 500 du refus de la base.
 *
 * Le contrat nominal (jeton absent, périmé, stable) : `Api/StrongDeletionTest`. Angles du sensible : abus, isolation.
 */
#[Group('integration')]
final class StrongDeletionAbuseTest extends WebTestCase
{
    use StrongDeletionDecorTrait;

    private KernelBrowser $client;

    /** La version du planning de saison qui porte les séances verrouillées des créneaux du décor. */
    private ?Schedule $slotVersion = null;

    /**
     * Deux coachs liés chacun à une équipe : leurs annonces sont identiques (une ligne « équipe coachée », les mêmes
     * plannings). Le jeton de l'un ne supprime pas l'autre — le cas qui fait rougir une empreinte qui oublie l'objet.
     */
    public function testATokenOfAnotherObjectDoesNotConfirm(): void
    {
        $camille = $this->deletionCoach('Camille', $this->deletionTeam('U13M1'));
        $dominique = $this->deletionCoach('Dominique', $this->deletionTeam('U15M1'));
        $tokenOfCamille = $this->impactOf('coaches', $camille->getId())['confirmToken'] ?? null;
        self::assertIsString($tokenOfCamille, 'l\'annonce de Camille sert un jeton');

        self::assertSame(409, $this->deleteObject('coaches', $dominique->getId(), $tokenOfCamille), 'le jeton de Camille ne confirme pas la suppression de Dominique');
        self::assertSame('impact_to_confirm', $this->responseJson()['code'] ?? null);
        self::assertTrue($this->rowExists('coach', $dominique->getId()), 'Dominique reste');
        self::assertTrue($this->rowExists('coach', $camille->getId()), 'Camille aussi');
    }

    /** Un gymnase d'un autre club, qui accueille un match : même 404 qu'un gymnase inconnu, à l'annonce et à la suppression. */
    public function testAnotherClubsObjectAnswersTheSame404AsAnUnknownOne(): void
    {
        $theirVenue = $this->deletionVenue('Gymnase de l\'autre club');
        $theirFixture = $this->deletionFixture($this->deletionTeam('SM1'), $theirVenue, FixtureStatus::PLACED);
        $theirClub = $this->club;
        $theirToken = $this->impactOf('venues', $theirVenue->getId())['confirmToken'] ?? 'jeton';
        self::assertIsString($theirToken);
        $this->seedDeletionClub('club-attaquant');
        $unknown = '00000000-0000-4000-8000-0000000000ab';

        foreach (['GET' => '/deletion-impact', 'DELETE' => '?confirm=' . rawurlencode($theirToken)] as $method => $suffix) {
            $this->client->request($method, '/api/venues/' . $theirVenue->getId() . $suffix, [], [], $this->deletionHeaders(null, null));
            $foreign = $this->answerWithoutTrace();
            $this->client->request($method, '/api/venues/' . $unknown . $suffix, [], [], $this->deletionHeaders(null, null));
            $missing = $this->answerWithoutTrace();
            self::assertSame(404, $foreign[0], $method . ' : le gymnase d\'un autre club est introuvable');
            self::assertSame($missing, $foreign, $method . ' : même statut, même corps qu\'un gymnase inconnu');
        }

        $this->club = $theirClub;
        self::assertTrue($this->rowExists('venue', $theirVenue->getId()), 'le gymnase de l\'autre club reste');
        self::assertTrue($this->rowExists('fixture', $theirFixture->getId()), 'son match aussi');
        $this->scopeGucToClub($theirClub->getId());
        self::assertSame($theirVenue->getId(), $this->em()->getConnection()->fetchOne('SELECT venue_id FROM fixture WHERE id = ?', [$theirFixture->getId()]), 'et il garde sa salle');
    }

    /** Un Membre lit l'annonce mais ne supprime pas, même avec son jeton. */
    public function testAMemberCannotDeleteEvenWithTheToken(): void
    {
        $coach = $this->deletionCoach('Camille', $this->deletionTeam('U15M1'));
        $member = $this->memberOfClub();
        $token = $this->impactOf('coaches', $coach->getId())['confirmToken'] ?? 'jeton';
        self::assertIsString($token);

        self::assertSame(403, $this->deleteObject('coaches', $coach->getId(), $token, $member), 'un Membre ne supprime pas');
        self::assertTrue($this->rowExists('coach', $coach->getId()));
    }

    /** Une saison archivée est en lecture seule : la suppression confirmée de son gymnase est refusée, rien n'est écrit. */
    public function testAnArchivedSeasonRefusesTheDeletionEvenConfirmed(): void
    {
        $current = $this->season;
        $archived = $this->archivedSeason();
        $this->season = $archived;
        $venue = $this->deletionVenue('Gymnase N-1');
        $fixture = $this->deletionFixture($this->deletionTeam('SM1'), $venue, FixtureStatus::VALIDATED, -300);
        $token = $this->impactOf('venues', $venue->getId(), null, $archived)['confirmToken'] ?? 'jeton';
        self::assertIsString($token);

        self::assertSame(409, $this->deleteObject('venues', $venue->getId(), $token, null, $archived), 'une saison archivée refuse la suppression, même confirmée');
        self::assertStringContainsString('Cette saison est archivée — elle est en lecture seule.', (string) $this->client->getResponse()->getContent(), 'le refus est celui de la saison archivée');
        self::assertTrue($this->rowExists('venue', $venue->getId()));
        self::assertSame($venue->getId(), $this->em()->getConnection()->fetchOne('SELECT venue_id FROM fixture WHERE id = ?', [$fixture->getId()]), 'son match garde sa salle');
        $this->season = $current;
    }

    /**
     * Deux créneaux du même mardi 18:00, chacun dans son gymnase, portent la même séance verrouillée : leurs annonces se
     * lisent ligne pour ligne pareilles. Le jeton de l'un ne supprime pas l'autre.
     */
    public function testATokenOfAnotherSlotDoesNotConfirm(): void
    {
        $team = $this->deletionTeam('U13M1');
        $north = $this->lockedSlot($this->deletionVenue('Gymnase Nord'), $team);
        $south = $this->lockedSlot($this->deletionVenue('Gymnase Sud'), $team);
        $tokenOfNorth = $this->impactOf('venue_training_slots', $north->getId())['confirmToken'] ?? null;
        self::assertIsString($tokenOfNorth, 'l\'annonce du créneau du Nord sert un jeton');

        self::assertSame(409, $this->deleteObject('venue_training_slots', $south->getId(), $tokenOfNorth), 'le jeton du Nord ne confirme pas la suppression du Sud');
        self::assertSame('impact_to_confirm', $this->responseJson()['code'] ?? null);
        self::assertTrue($this->rowExists('venue_training_slot', $south->getId()), 'le créneau du Sud reste');
        self::assertTrue($this->rowExists('venue_training_slot', $north->getId()), 'celui du Nord aussi');
    }

    /** Un créneau d'un autre club, qui porte une séance verrouillée : même 404 qu'un créneau inconnu, à l'annonce et à la suppression. */
    public function testAnotherClubsSlotAnswersTheSame404AsAnUnknownOne(): void
    {
        $theirSlot = $this->lockedSlot($this->deletionVenue('Gymnase de l\'autre club'), $this->deletionTeam('SM1'));
        $theirClub = $this->club;
        $theirToken = $this->impactOf('venue_training_slots', $theirSlot->getId())['confirmToken'] ?? 'jeton';
        self::assertIsString($theirToken);
        $this->seedDeletionClub('club-attaquant');
        $unknown = '00000000-0000-4000-8000-0000000000ac';

        foreach (['GET' => '/deletion-impact', 'DELETE' => '?confirm=' . rawurlencode($theirToken)] as $method => $suffix) {
            $this->client->request($method, '/api/venue_training_slots/' . $theirSlot->getId() . $suffix, [], [], $this->deletionHeaders(null, null));
            $foreign = $this->answerWithoutTrace();
            $this->client->request($method, '/api/venue_training_slots/' . $unknown . $suffix, [], [], $this->deletionHeaders(null, null));
            $missing = $this->answerWithoutTrace();
            self::assertSame(404, $foreign[0], $method . ' : le créneau d\'un autre club est introuvable');
            self::assertSame($missing, $foreign, $method . ' : même statut, même corps qu\'un créneau inconnu');
        }

        $this->club = $theirClub;
        self::assertTrue($this->rowExists('venue_training_slot', $theirSlot->getId()), 'le créneau de l\'autre club reste');
    }

    /** Un Membre lit l'annonce d'un créneau mais ne le supprime pas, même avec son jeton. */
    public function testAMemberCannotDeleteASlotEvenWithTheToken(): void
    {
        $slot = $this->lockedSlot($this->deletionVenue('Gymnase Nord'), $this->deletionTeam('U15M1'));
        $member = $this->memberOfClub();
        $token = $this->impactOf('venue_training_slots', $slot->getId())['confirmToken'] ?? 'jeton';
        self::assertIsString($token);

        self::assertSame(403, $this->deleteObject('venue_training_slots', $slot->getId(), $token, $member), 'un Membre ne supprime pas un créneau');
        self::assertTrue($this->rowExists('venue_training_slot', $slot->getId()));
    }

    /**
     * Un identifiant de chemin mal formé répond le même 404 qu'un identifiant inconnu : la base n'est jamais interrogée
     * avec une chaîne qu'elle refuserait (500).
     */
    #[DataProvider('routesReadingAPathId')]
    public function testAMalformedPathIdAnswersTheSame404AsAnUnknownOne(string $method, string $path): void
    {
        $this->client->request($method, \sprintf($path, '00000000-0000-4000-8000-0000000000ad'), [], [], $this->deletionHeaders(null, null), '{}');
        $unknown = $this->answerWithoutTrace();
        $this->client->request($method, \sprintf($path, 'pas-un-uuid'), [], [], $this->deletionHeaders(null, null), '{}');
        $malformed = $this->answerWithoutTrace();

        self::assertSame(404, $unknown[0], 'témoin : un identifiant inconnu est introuvable');
        self::assertSame($unknown, $malformed, 'un identifiant mal formé : même statut, même corps qu\'un identifiant inconnu');
    }

    /** @return iterable<string, array{string, string}> */
    public static function routesReadingAPathId(): iterable
    {
        foreach (['venues', 'teams', 'coaches', 'venue_training_slots', 'calendar_entries'] as $route) {
            yield 'annonce ' . $route => ['GET', '/api/' . $route . '/%s/deletion-impact'];
        }
        yield 'annonce de la grille' => ['GET', '/api/plan_venues/%s/grid-impact'];
        foreach (['venues', 'teams', 'coaches', 'venue_training_slots'] as $route) {
            yield 'suppression ' . $route => ['DELETE', '/api/' . $route . '/%s'];
        }
        yield 'charger' => ['POST', '/api/schedules/%s/load'];
        yield 'retravailler' => ['POST', '/api/schedules/%s/rework'];
        yield 'valider' => ['POST', '/api/schedules/%s/validate'];
        yield 'annonce de la validation' => ['GET', '/api/schedules/%s/validate-impact'];
        yield 'valider les modifications en attente' => ['POST', '/api/schedule_plans/%s/apply-pending-changes'];
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->seedDeletionClub('suppression-abus');
    }

    /**
     * Statut et corps de la dernière réponse, sans la pile d'appels que l'environnement de test ajoute aux erreurs (elle
     * cite la ligne du test, seule différence entre deux 404 identiques pour un client).
     *
     * @return array{0: int, 1: mixed}
     */
    private function answerWithoutTrace(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        if (\is_array($body)) {
            unset($body['trace']);
        }

        return [$this->client->getResponse()->getStatusCode(), $body];
    }

    /** La saison N-1 du club du décor, que `SeasonAccessGuard` met en lecture seule. */
    private function archivedSeason(): Season
    {
        $start = (int) $this->season->getStartDate()->format('Y') - 1;
        $this->scopeGucToClub($this->club->getId());
        $season = (new Season)->setClubId($this->club->getId())->setName((string) $start)
            ->setStartDate(new DateTimeImmutable($start . '-08-01'))->setEndDate(new DateTimeImmutable(($start + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em()->persist($season);
        $this->em()->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());

        return $season;
    }

    /** Un créneau du mardi 18:00 au gymnase donné, du planning de saison, qui porte la séance verrouillée de `$team`. */
    private function lockedSlot(Venue $venue, Team $team): VenueTrainingSlot
    {
        $this->scopeGucToClub($this->club->getId());
        $em = $this->em();
        $planId = SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $at = new DateTimeImmutable('18:00');
        $slot = (new VenueTrainingSlot)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId($planId)
            ->setVenueId($venue->getId())->setDayOfWeek(2)->setStartTime($at)->setDurationMinutes(90)->setCapacity(1);
        $em->persist($slot);
        $version = $this->slotVersion;
        if (!$version instanceof Schedule || $version->getSchedulePlanId() !== $planId) {
            $version = (new Schedule)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setName('V1')
                ->setSchedulePlanId($planId)->setStatus(ScheduleStatus::COMPLETED);
            $em->persist($version);
            $this->slotVersion = $version;
        }
        $em->flush();
        $em->persist((new ScheduleSlotTemplate)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setScheduleId($version->getId())->setTeamId($team->getId())->setVenueId($venue->getId())
            ->setDayOfWeek(2)->setStartTime($at)->setDurationMinutes(90)->setLockLevel(LockLevel::HARD));
        $em->flush();

        return $slot;
    }
}
