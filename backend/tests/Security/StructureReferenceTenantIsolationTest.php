<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Club;
use App\Entity\Coach;
use App\Entity\Team;
use App\Entity\Venue;
use App\Tests\Architecture\ForeignKeyMatchesDeclarationTest;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\TenantGucTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * NR d'axe *tenant isolation*, test d'abus (lot conception 6, PR 3, ligne 12 du plan) : une ligne d'un club ne désigne
 * jamais l'équipe, le gymnase ou le coach d'un autre club, ni un objet qui n'existe pas — la base la refuse
 * (SQLSTATE 23503), quel que soit le code qui l'écrit.
 *
 * Prouvé en SQL brut sur la connexion de l'application (`amateo_app`, sous RLS, aucune couche applicative), le
 * contexte posé sur le club A : la RLS ne vérifie que la colonne `club_id` de la ligne écrite, jamais la cible de ses
 * autres colonnes — sans clé composée `(colonne, club_id) → cible (id, club_id)`, une ligne du club A qui désigne
 * l'équipe du club B passe. Une colonne par cible, représentative des trente que la règle couvre ; chaque cas a son
 * témoin (la même ligne vers l'objet du club A passe). dama annule chaque test.
 *
 * Contrainte d'un autre club (quatrième cible du plan) : aucune colonne déclarée à une seule cible ne désigne une
 * contrainte hors des exclusions de l'écart E2 (`plan_constraint`, table inerte ; `copied_from_id`, KEEP) ; aucun cas
 * ne s'écrit ici tant qu'une telle colonne n'existe pas — l'unicité `(id, club_id)` de `constraint` est gardée par le
 * jumeau.
 *
 * Angle jumeau, cité : {@see ForeignKeyMatchesDeclarationTest} (chaque colonne déclarée a sa clé, de la forme du plan,
 * dans les deux sens) — ici le refus éprouvé, là la forme de toutes les clés.
 *
 * Bloquant (step `Blocking suite` de `ci.yml`, `docs/testing/blocking-tests.md`).
 */
#[Group('phase1')]
#[Group('integration')]
final class StructureReferenceTenantIsolationTest extends KernelTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private const string FOREIGN_KEY_VIOLATION = '23503';

    private Connection $connection;

    private string $clubA;

    private string $seasonA;

    private Team $teamA;

    private Team $teamB;

    private Venue $venueA;

    private Venue $venueB;

    private Coach $coachA;

    private Coach $coachB;

    public function testARowNeverDesignatesTheTeamOfAnotherClub(): void
    {
        $this->scopeGucToClub($this->clubA);

        self::assertSame(self::FOREIGN_KEY_VIOLATION, $this->sqlStateOf(fn (): int => $this->insertMatchHabit($this->teamB->getId())), 'une habitude de match du club A ne désigne jamais l\'équipe du club B');
        self::assertSame(self::FOREIGN_KEY_VIOLATION, $this->sqlStateOf(fn (): int => $this->insertMatchHabit($this->uuid())), 'ni une équipe qui n\'existe pas');
        self::assertNull($this->sqlStateOf(fn (): int => $this->insertMatchHabit($this->teamA->getId())), 'témoin : elle désigne l\'équipe du club A');
    }

    public function testARowNeverDesignatesTheVenueOfAnotherClub(): void
    {
        $this->scopeGucToClub($this->clubA);

        self::assertSame(self::FOREIGN_KEY_VIOLATION, $this->sqlStateOf(fn (): int => $this->insertMatchWindow($this->venueB->getId())), 'une fenêtre de match du club A ne désigne jamais le gymnase du club B');
        self::assertSame(self::FOREIGN_KEY_VIOLATION, $this->sqlStateOf(fn (): int => $this->insertMatchWindow($this->uuid())), 'ni un gymnase qui n\'existe pas');
        self::assertNull($this->sqlStateOf(fn (): int => $this->insertMatchWindow($this->venueA->getId())), 'témoin : elle désigne le gymnase du club A');
    }

    public function testARowNeverDesignatesTheCoachOfAnotherClub(): void
    {
        $this->scopeGucToClub($this->clubA);

        self::assertSame(self::FOREIGN_KEY_VIOLATION, $this->sqlStateOf(fn (): int => $this->insertTeamCoach($this->teamA->getId(), $this->coachB->getId())), 'un coach d\'équipe du club A ne désigne jamais le coach du club B');
        self::assertSame(self::FOREIGN_KEY_VIOLATION, $this->sqlStateOf(fn (): int => $this->insertTeamCoach($this->teamA->getId(), $this->uuid())), 'ni un coach qui n\'existe pas');
        self::assertNull($this->sqlStateOf(fn (): int => $this->insertTeamCoach($this->teamA->getId(), $this->coachA->getId())), 'témoin : il désigne le coach du club A');
    }

    /** Une ligne existante du club A ne se ré-attache pas non plus à l'objet du club B : la clé se vérifie aussi à la mise à jour. */
    public function testAnExistingRowIsNeverRepointedToTheTeamOfAnotherClub(): void
    {
        $this->scopeGucToClub($this->clubA);
        $habit = $this->uuid();
        self::assertSame(1, $this->connection->executeStatement($this->matchHabitInsert(), [$habit, $this->clubA, $this->seasonA, $this->teamA->getId()]), 'témoin : l\'habitude du club A existe');

        self::assertSame(self::FOREIGN_KEY_VIOLATION, $this->sqlStateOf(fn (): int => $this->connection->executeStatement('UPDATE team_match_habit SET team_id = ? WHERE id = ?', [$this->teamB->getId(), $habit])), 'elle ne passe jamais à l\'équipe du club B');
        self::assertSame($this->teamA->getId(), $this->connection->fetchOne('SELECT team_id FROM team_match_habit WHERE id = ?', [$habit]), 'elle garde l\'équipe du club A');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);

        $this->clubA = $this->persistClub('A');
        $this->seasonA = $this->uuid();
        $clubB = $this->persistClub('B');
        $seasonB = $this->uuid();

        [$this->teamA, $this->venueA, $this->coachA] = $this->structureOf($this->clubA, $this->seasonA);
        [$this->teamB, $this->venueB, $this->coachB] = $this->structureOf($clubB, $seasonB);
        $this->clearGuc();
    }

    private function persistClub(string $tag): string
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $uid = str_replace('.', '', uniqid('', true));
        $club = (new Club)->setName('Références ' . $tag . ' ' . $uid)->setSlug('references-' . strtolower($tag) . '-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $em->persist($club);
        $em->flush();

        return $club->getId();
    }

    /**
     * Une équipe, un gymnase et un coach du club, posés sous son contexte.
     *
     * @return array{0: Team, 1: Venue, 2: Coach}
     */
    private function structureOf(string $clubId, string $seasonId): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->scopeGucToClub($clubId);
        $team = (new Team)->setClubId($clubId)->setSeasonId($seasonId)
            ->setSportCategoryId('33333333-3333-3333-3333-333333333333')->setPriorityTierId(1)->setName('SM1');
        $em->persist($team);
        $venue = $this->newVenue($clubId, $seasonId, 'Gymnase Nord');
        $coach = $this->newCoach($clubId, $seasonId, 'Paul', 'Coach');
        $em->flush();

        return [$team, $venue, $coach];
    }

    private function matchHabitInsert(): string
    {
        return 'INSERT INTO team_match_habit (id, version, created_at, updated_at, club_id, season_id, team_id, day_of_week, kickoff_time) VALUES (?, 1, now(), now(), ?, ?, ?, 6, \'15:30\')';
    }

    private function insertMatchHabit(string $teamId): int
    {
        return $this->connection->executeStatement($this->matchHabitInsert(), [$this->uuid(), $this->clubA, $this->seasonA, $teamId]);
    }

    private function insertMatchWindow(string $venueId): int
    {
        return $this->connection->executeStatement(
            'INSERT INTO venue_match_window (id, version, created_at, updated_at, club_id, season_id, venue_id, day_of_week, start_time, end_time) VALUES (?, 1, now(), now(), ?, ?, ?, 6, \'13:00\', \'20:00\')',
            [$this->uuid(), $this->clubA, $this->seasonA, $venueId],
        );
    }

    private function insertTeamCoach(string $teamId, string $coachId): int
    {
        return $this->connection->executeStatement(
            'INSERT INTO team_coach (id, version, created_at, updated_at, club_id, season_id, team_id, coach_id, role) VALUES (?, 1, now(), now(), ?, ?, ?, ?, \'MAIN\')',
            [$this->uuid(), $this->clubA, $this->seasonA, $teamId, $coachId],
        );
    }

    /** SQLSTATE du refus d'une écriture jouée dans un point de sauvegarde annulé, ou null si elle passe. */
    private function sqlStateOf(callable $write): ?string
    {
        $this->connection->beginTransaction();
        try {
            $write();

            return null;
        } catch (DriverException $refusal) {
            return $refusal->getSQLState();
        } finally {
            $this->connection->rollBack();
        }
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
