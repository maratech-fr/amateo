<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Coach;
use App\Entity\Fixture;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\FixtureHomeAway;
use App\Enum\FixtureStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Service\SeasonResolver;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Décor des tests de la suppression forte (lot 6, PR 2) : un club, son gestionnaire et sa saison du calendrier, posés à
 * l'EntityManager (SQL de pointage permis par la charte) ; équipes, gymnases, coachs, liens et matchs de ce club ; les
 * gestes de la fenêtre de suppression par l'API (`GET …/deletion-impact`, `DELETE …?confirm=`).
 *
 * Le test qui l'utilise est un `WebTestCase` qui déclare `private KernelBrowser $client` (créé dans son `setUp`, avant
 * `seedDeletionClub`).
 *
 * @phpstan-require-extends WebTestCase
 */
trait StrongDeletionDecorTrait
{
    use CreatesCompetitionsTrait;
    use CreatesPeopleAndPlacesTrait;
    use StagesFixturesTrait;
    use TenantGucTrait;

    private Club $club;

    private Season $season;

    private User $manager;

    /**
     * Un club, son gestionnaire actif et une saison : celle du calendrier (`$startYearOffset = 0`) ou une saison archivée
     * (`-1`, la saison N-1 que `SeasonAccessGuard` met en lecture seule). Le plan de saison est provisionné.
     */
    private function seedDeletionClub(string $prefix, int $startYearOffset = 0): void
    {
        $em = $this->em();
        $uid = uniqid('', true);
        $this->club = (new Club)->setName($prefix . ' ' . $uid)->setSlug($prefix . '-' . str_replace('.', '', $uid))
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $em->persist($this->club);
        $this->manager = (new User)->setEmail($prefix . str_replace('.', '', $uid) . '@test.com')->setFirstName('Gestion')->setLastName('Naire')->setPasswordHash('x');
        $em->persist($this->manager);
        $em->flush();

        $this->scopeGucToClub($this->club->getId());
        $em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($this->manager->getId())->setRole('admin')->setIsActive(true));
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today')) + $startYearOffset;
        $this->season = (new Season)->setClubId($this->club->getId())->setName((string) $year)
            ->setStartDate(new DateTimeImmutable($year . '-08-01'))->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $em->persist($this->season);
        $em->flush();
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());
    }

    /** Un Membre actif (lecture seule) du club du décor. */
    private function memberOfClub(): User
    {
        $em = $this->em();
        $member = (new User)->setEmail('membre' . str_replace('.', '', uniqid('', true)) . '@test.com')->setFirstName('Léa')->setLastName('Membre')->setPasswordHash('x');
        $em->persist($member);
        $em->flush();
        $this->scopeGucToClub($this->club->getId());
        $em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($member->getId())->setRole('member')->setIsActive(true));
        $em->flush();

        return $member;
    }

    private function deletionTeam(string $name): Team
    {
        $this->scopeGucToClub($this->club->getId());
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSportCategoryId('33333333-3333-3333-3333-333333333333')->setPriorityTierId(1)->setName($name)->setIsActive(true);
        $this->em()->persist($team);
        $this->em()->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em()->flush();

        return $team;
    }

    private function deletionVenue(string $name): Venue
    {
        $this->scopeGucToClub($this->club->getId());
        $venue = $this->newVenue($this->club->getId(), $this->season->getId(), $name);
        $this->em()->flush();

        return $venue;
    }

    /** Un coach du club ; lié à `$team` (coach principal) quand elle est donnée. */
    private function deletionCoach(string $firstName, ?Team $team = null): Coach
    {
        $this->scopeGucToClub($this->club->getId());
        $coach = $this->newCoach($this->club->getId(), $this->season->getId(), $firstName, 'Coach');
        $this->em()->flush();
        if ($team instanceof Team) {
            $this->em()->persist((new TeamCoach)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
                ->setTeamId($team->getId())->setCoachId($coach->getId())->setRole(TeamCoachRole::MAIN));
            $this->em()->flush();
        }

        return $coach;
    }

    /**
     * Un match de `$team` d'un championnat suivi par la fédération (source FBI), au stade voulu ; à domicile au gymnase
     * donné (coup d'envoi 15:30), à l'extérieur sans gymnase. `$daysFromToday` négatif = déjà joué.
     */
    private function deletionFixture(Team $team, ?Venue $venue, FixtureStatus $stage, int $daysFromToday = 14): Fixture
    {
        $this->scopeGucToClub($this->club->getId());
        $competition = $this->fbiCompetitionFor($team->getId(), 'Championnat ' . uniqid('', true));
        $this->scopeGucToClub($this->club->getId());
        $fixture = (new Fixture)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setTeamId($team->getId())
            ->setCompetitionId($competition->getId())
            ->setMatchDate(new DateTimeImmutable(\sprintf('today %+d days', $daysFromToday)))
            ->setHomeAway($venue instanceof Venue ? FixtureHomeAway::HOME : FixtureHomeAway::AWAY)->setOpponentLabel('AS Voisins');
        if ($venue instanceof Venue) {
            $fixture->setVenueId($venue->getId())->setKickoffTime(new DateTimeImmutable('15:30'));
        }
        $em = $this->em();
        $this->stageFixture($fixture, $stage, new DateTimeImmutable, $em);
        $em->persist($fixture);
        $em->flush();

        return $fixture;
    }

    /**
     * L'annonce servie à la fenêtre de suppression.
     *
     * @param 'teams'|'venues'|'coaches'|'venue_training_slots' $route
     *
     * @return array<string, mixed>
     */
    private function impactOf(string $route, string $id, ?User $as = null, ?Season $season = null): array
    {
        $this->client->request('GET', \sprintf('/api/%s/%s/deletion-impact', $route, $id), [], [], $this->deletionHeaders($as, $season));
        self::assertResponseIsSuccessful(\sprintf('témoin : l\'annonce de suppression de %s/%s se lit', $route, $id));

        return $this->responseJson();
    }

    /**
     * Le geste « Supprimer » : sans jeton quand `$confirm` est `null`.
     *
     * @param 'teams'|'venues'|'coaches'|'venue_training_slots' $route
     */
    private function deleteObject(string $route, string $id, ?string $confirm = null, ?User $as = null, ?Season $season = null): int
    {
        $query = null === $confirm ? '' : '?confirm=' . rawurlencode($confirm);
        $this->client->request('DELETE', \sprintf('/api/%s/%s%s', $route, $id, $query), [], [], $this->deletionHeaders($as, $season));

        return $this->client->getResponse()->getStatusCode();
    }

    /** @return array<string, mixed> */
    private function responseJson(): array
    {
        $json = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($json) ? $json : [];
    }

    /** Une ligne vivante, lue sous le club du décor (RLS). */
    private function rowExists(string $table, string $id): bool
    {
        $this->scopeGucToClub($this->club->getId());

        return 1 === (int) $this->em()->getConnection()->fetchOne(\sprintf('SELECT COUNT(*) FROM "%s" WHERE id = ?', $table), [$id]);
    }

    /**
     * Le compte de la ligne de clé `$key` d'une annonce, `null` sans elle.
     *
     * @param array<string, mixed> $impact
     */
    private function lineCount(array $impact, string $key): ?int
    {
        foreach (\is_array($impact['lines'] ?? null) ? $impact['lines'] : [] as $line) {
            if (\is_array($line) && $key === ($line['key'] ?? null)) {
                return \is_int($line['count'] ?? null) ? $line['count'] : null;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private function deletionHeaders(?User $as, ?Season $season): array
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($as ?? $this->manager);

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_X_SEASON_ID' => ($season ?? $this->season)->getId(), 'CONTENT_TYPE' => 'application/json'];
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
