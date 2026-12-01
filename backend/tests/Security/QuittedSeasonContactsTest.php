<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Command\PurgeSeasonsCommand;
use App\Entity\Club;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Enum\AuditAction;
use App\Enum\CoachGender;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Service\SeasonResolver;
use App\Structure\QuittedSeasonContacts;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * Promesse (lot 6, PR 7c, ligne 50 du plan ; test d'abus RGPD, bloquant) : la tâche de nuit qui vide une saison quittée
 * de ses contacts (téléphone et e-mail des coachs, adresse et position des gymnases) ne touche jamais rien d'autre — ni
 * un autre club, ni la saison en cours, ni une saison future, ni un club qui ne prépare pas de saison suivante, ni une
 * démonstration à sa date simulée ; rejouée, elle n'écrit rien ; `--dry-run` compte sans écrire ; sa trace d'audit ne
 * porte que des identifiants et des comptes, jamais un nom ni une adresse.
 *
 * Jumeau : `features/une-saison-quittee-ne-garde-que-les-noms.feature` (le parcours de bout en bout, par l'API : jour 10,
 * jour 30, `--no-grace`, `--dry-run`, l'ancien planning et le bandeau). Ici, les gardes à nombreux cas, en SQL sous la
 * RLS de la connexion de l'application.
 *
 * Décor : chaque saison porte trois coachs (Paul Martin, téléphone et e-mail ; Léa Durand, téléphone seul, genre
 * féminin ; Sam Petit, sans contact), deux gymnases (le Gymnase Nord avec adresse et position ; le Gymnase Sud sans
 * rien), le temps de trajet Nord–Sud (12 minutes) et l'équipe U15F1 dont Paul est le coach principal. Saisons au
 * 1er août ; « la nuit » est le 1er septembre de la saison en cours, trente et un jours après son début.
 */
#[Group('phase1')]
#[Group('integration')]
final class QuittedSeasonContactsTest extends KernelTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private const string NORD_ADDRESS = '12 rue du Nord, 69100 Villeurbanne';

    private EntityManagerInterface $em;

    private Connection $connection;

    public function testTheNightLeavesOnlyTheNamesInTheQuittedSeasonAndKeepsTheCurrentAndFutureSeasonsWhole(): void
    {
        $year = $this->currentYear();
        [$club, $seasons] = $this->seedClub('A', [$year - 1, $year, $year + 1]);
        [$quitted, $current, $future] = $seasons;
        $before = $this->snapshot($club);

        $this->runPurge(['--club' => $club, '--date' => $year . '-09-01'])->assertCommandIsSuccessful();
        $after = $this->snapshot($club);

        foreach ([$current, $future] as $kept) {
            self::assertSame($before['coaches'][$kept], $after['coaches'][$kept], 'la saison en cours et la saison future gardent leurs coachs à l\'identique');
            self::assertSame($before['venues'][$kept], $after['venues'][$kept], 'et leurs gymnases');
        }

        self::assertSame([
            ['Léa', 'Durand', null, null, 'FEMALE'],
            ['Paul', 'Martin', null, null, 'UNSPECIFIED'],
            ['Sam', 'Petit', null, null, 'UNSPECIFIED'],
        ], $this->identities($after['coaches'][$quitted]), 'dans la saison quittée, chaque coach garde son nom et son genre, perd son téléphone et son e-mail');
        self::assertSame([
            ['Gymnase Nord', null, null, null],
            ['Gymnase Sud', null, null, null],
        ], $this->places($after['venues'][$quitted]), 'chaque gymnase garde son nom, perd son adresse et sa position');
        self::assertSame($before['travel'], $after['travel'], 'les temps de trajet restent, dans chaque saison');
        self::assertSame($before['teamCoaches'], $after['teamCoaches'], 'Paul entraîne toujours U15F1 dans chaque saison');

        $audits = $this->audits($club);
        self::assertCount(1, $audits, 'une trace d\'audit, une seule');
        self::assertSame('Season', $audits[0]['entity_type']);
        self::assertSame($quitted, $audits[0]['entity_id']);
        // `details` est un jsonb : Postgres range les clés à sa façon, l'ordre ne fait pas partie de la promesse.
        $details = json_decode((string) $audits[0]['details'], true);
        self::assertIsArray($details);
        ksort($details);
        self::assertSame(['coaches' => 2, 'seasonId' => $quitted, 'venues' => 1], $details, 'identifiants et comptes : Paul et Léa avaient un contact, Sam aucun ; le Gymnase Nord seul une adresse');
        // L'identifiant de la saison, déjà comparé à l'identique, sort du balayage : un UUID aléatoire peut contenir « 06 ».
        $scanned = (string) json_encode(array_diff_key($details, ['seasonId' => true]));
        foreach (['Paul', 'Martin', 'Léa', 'paul.', '06', 'rue du Nord', 'Gymnase'] as $leak) {
            self::assertStringNotContainsString($leak, $scanned, 'la trace ne porte ni un nom, ni un contact, ni une adresse');
        }
    }

    public function testAnotherClubIsNeverTouched(): void
    {
        $year = $this->currentYear();
        [$clubA] = $this->seedClub('A', [$year - 1, $year]);
        [$clubB, [$quittedB]] = $this->seedClub('B', [$year - 1, $year]);
        $beforeB = $this->snapshot($clubB);

        $this->runPurge(['--club' => $clubA, '--date' => $year . '-09-01'])->assertCommandIsSuccessful();
        self::assertSame($beforeB, $this->snapshot($clubB), 'la nuit du club A ne touche pas la saison quittée du club B');
        self::assertSame([], $this->audits($clubB));

        // Appel désigné avec la saison d'un autre club, sous le contexte de cet autre club (où sa ligne est visible) :
        // la clause du club tient seule.
        $this->scopeGucToClub($clubB);
        self::assertSame(['coaches' => 0, 'venues' => 0], $this->contacts()->clear($clubA, $quittedB));
        self::assertSame($beforeB, $this->snapshot($clubB), 'la saison d\'un autre club n\'est jamais vidée');
    }

    public function testReplayedTheNightWritesNothing(): void
    {
        $year = $this->currentYear();
        [$club, [$quitted]] = $this->seedClub('A', [$year - 1, $year]);

        $this->runPurge(['--club' => $club, '--date' => $year . '-09-01'])->assertCommandIsSuccessful();
        $afterFirst = $this->snapshot($club, withTuple: true);
        $this->runPurge(['--club' => $club, '--date' => $year . '-09-02'])->assertCommandIsSuccessful();

        self::assertSame($afterFirst, $this->snapshot($club, withTuple: true), 'la nuit suivante ne réécrit aucune ligne (une ligne réécrite change d\'emplacement, `ctid`)');
        self::assertCount(1, $this->audits($club), 'et n\'ajoute aucune trace');
        $this->scopeGucToClub($club);
        self::assertSame(['coaches' => 0, 'venues' => 0], $this->contacts()->clear($club, $quitted), 'il ne reste rien à vider');
    }

    /**
     * Promesse : la nuit qui supprime aussi une saison N-2 du même club marque quand même la saison quittée vidée (la
     * purge de N-2 vide l'unité de travail de Doctrine avant ce marquage) ; rejouée la même nuit, elle n'ajoute aucune
     * trace. Jumeau sans N-2 : `testReplayedTheNightWritesNothing`.
     */
    public function testTheNightThatAlsoDeletesAnOlderSeasonStillMarksTheQuittedSeasonCleared(): void
    {
        $year = $this->currentYear();
        [$club, [$older, $quitted]] = $this->seedClub('A', [$year - 2, $year - 1, $year]);

        $this->runPurge(['--club' => $club, '--date' => $year . '-09-01'])->assertCommandIsSuccessful();
        self::assertSame([], $this->seasonTransitionData($club, $older), 'la saison N-2 est supprimée cette nuit-là');
        self::assertArrayHasKey(QuittedSeasonContacts::CLEARED_AT, $this->seasonTransitionData($club, $quitted)[0] ?? [], 'la saison quittée est marquée vidée en base dès ce passage');

        $this->runPurge(['--club' => $club, '--date' => $year . '-09-01'])->assertCommandIsSuccessful();
        self::assertCount(1, $this->audits($club), 'rejouée la même nuit, la tâche n\'ajoute aucune trace');
    }

    public function testDryRunCountsWithoutWriting(): void
    {
        $year = $this->currentYear();
        [$club, [$quitted]] = $this->seedClub('A', [$year - 1, $year]);
        $before = $this->snapshot($club, withTuple: true);

        $this->runPurge(['--club' => $club, '--date' => $year . '-09-01', '--dry-run' => true])->assertCommandIsSuccessful();
        self::assertSame($before, $this->snapshot($club, withTuple: true), '`--dry-run` n\'écrit rien');
        self::assertSame([], $this->audits($club), 'ni aucune trace');

        $this->scopeGucToClub($club);
        self::assertSame(['coaches' => 2, 'venues' => 1], $this->contacts()->clear($club, $quitted, dryRun: true), 'il compte ce qu\'il viderait : Paul et Léa, le Gymnase Nord');
        self::assertSame($before, $this->snapshot($club, withTuple: true), 'toujours rien d\'écrit');
    }

    public function testAClubThatNeverPreparesItsNextSeasonIsNeverEmptied(): void
    {
        $year = $this->currentYear();
        [$club] = $this->seedClub('A', [$year]);
        $before = $this->snapshot($club);

        $this->runPurge(['--club' => $club, '--date' => ($year + 2) . '-09-01'])->assertCommandIsSuccessful();
        $this->runPurge(['--club' => $club, '--date' => ($year + 2) . '-09-01', '--no-grace' => true])->assertCommandIsSuccessful();

        self::assertSame($before, $this->snapshot($club), 'sa seule saison garde ses contacts, deux ans plus tard, même sans délai de grâce');
        self::assertSame([], $this->audits($club));
    }

    public function testADemoClubUnderSimulatedClockIsEmptiedOnlyAtTheRealDate(): void
    {
        $year = $this->currentYear();
        [$club, [$running]] = $this->seedClub('D', [$year, $year + 1]);
        // La démonstration vit le 15 septembre de la saison suivante : à sa date, la saison en cours serait quittée
        // depuis quarante-cinq jours. La tâche de nuit, elle, suit la vraie date (aucune option `--date`).
        $this->connection->executeStatement('UPDATE club SET is_demo = true, simulated_today = ? WHERE id = ?', [($year + 1) . '-09-15', $club]);
        $before = $this->snapshot($club);

        $this->runPurge(['--club' => $club])->assertCommandIsSuccessful();
        self::assertSame($before, $this->snapshot($club), 'à la vraie date, la saison en cours n\'est pas quittée : rien n\'est vidé');

        $this->runPurge(['--club' => $club, '--date' => ($year + 1) . '-09-15'])->assertCommandIsSuccessful();
        $after = $this->snapshot($club);
        self::assertSame([['Gymnase Nord', null, null, null], ['Gymnase Sud', null, null, null]], $this->places($after['venues'][$running]), 'la vraie date venue, elle est vidée comme toute autre');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
    }

    private function currentYear(): int
    {
        return SeasonResolver::seasonYear(new DateTimeImmutable('today'));
    }

    private function contacts(): QuittedSeasonContacts
    {
        return self::getContainer()->get(QuittedSeasonContacts::class);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runPurge(array $options): CommandTester
    {
        $tester = new CommandTester(self::getContainer()->get(PurgeSeasonsCommand::class));
        $tester->execute($options);
        $this->em->clear();

        return $tester;
    }

    /**
     * Un club, une saison par année de début (au 1er août), et dans chacune le décor du docblock.
     *
     * @param list<int> $years
     *
     * @return array{0: string, 1: list<string>}
     */
    private function seedClub(string $tag, array $years): array
    {
        $uid = uniqid('', true);
        $club = new Club()
            ->setName('Saison quittée ' . $tag)
            ->setSlug('saison-quittee-' . strtolower($tag) . '-' . $uid)
            ->setTimezone('Europe/Paris')
            ->setLocale('fr')
            ->setOnboardingCompleted(true)
            ->setFfbbClubCode('QSC' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);
        $this->em->flush();
        $clubId = $club->getId();
        $this->scopeGucToClub($clubId);

        $seasonIds = [];
        foreach ($years as $year) {
            $season = new Season()
                ->setClubId($clubId)
                ->setName($year . '-' . ($year + 1))
                ->setStartDate(new DateTimeImmutable($year . '-08-01'))
                ->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'))
                ->setStatus(SeasonStatus::ACTIVE)
                ->setTransitionData([]);
            $this->em->persist($season);
            $this->em->flush();
            $seasonId = $season->getId();
            $seasonIds[] = $seasonId;

            $paul = $this->newCoach($clubId, $seasonId, 'Paul', 'Martin')->setEmail('paul.' . $tag . $year . '@club.fr')->setPhone('0611' . $year);
            $this->newCoach($clubId, $seasonId, 'Léa', 'Durand')->setPhone('0622' . $year)->setGender(CoachGender::FEMALE);
            $this->newCoach($clubId, $seasonId, 'Sam', 'Petit');
            $nord = $this->newVenue($clubId, $seasonId, 'Gymnase Nord')->setAddress(self::NORD_ADDRESS)->setLatitude('45.7700000')->setLongitude('4.8800000');
            $sud = $this->newVenue($clubId, $seasonId, 'Gymnase Sud');
            $team = new Team()
                ->setClubId($clubId)
                ->setSeasonId($seasonId)
                ->setSportCategoryId('00000000-0000-4000-8000-0000000000c1')
                ->setPriorityTierId(3)
                ->setName('U15F1')
                ->setIsActive(true);
            $this->em->persist($team);
            $this->em->flush();
            $this->em->persist(new TeamCoach()->setClubId($clubId)->setSeasonId($seasonId)->setTeamId($team->getId())->setCoachId($paul->getId())->setRole(TeamCoachRole::MAIN));
            $this->em->flush();

            [$lo, $hi] = strcmp($nord->getId(), $sud->getId()) > 0 ? [$sud->getId(), $nord->getId()] : [$nord->getId(), $sud->getId()];
            $this->connection->executeStatement(
                'INSERT INTO venue_travel_time (id, version, created_at, updated_at, club_id, season_id, venue_a_id, venue_b_id, driving_minutes, driving_source) VALUES (?, 1, now(), now(), ?, ?, ?, ?, 12, \'MANUAL\')',
                [Uuid::v4()->toRfc4122(), $clubId, $seasonId, $lo, $hi],
            );
        }
        $this->em->clear();

        return [$clubId, $seasonIds];
    }

    /**
     * L'état du club, saison par saison, lu sous son contexte : coachs et gymnases (avec l'emplacement de chaque ligne
     * quand on veut prouver qu'aucune n'a été réécrite), temps de trajet, affectations.
     *
     * @return array{coaches: array<string, list<array<string, mixed>>>, venues: array<string, list<array<string, mixed>>>, travel: list<array<string, mixed>>, teamCoaches: list<array<string, mixed>>}
     */
    private function snapshot(string $clubId, bool $withTuple = false): array
    {
        $this->scopeGucToClub($clubId);
        $tuple = $withTuple ? 'ctid::text AS tuple, ' : '';
        $coaches = [];
        foreach ($this->connection->fetchAllAssociative('SELECT ' . $tuple . 'season_id, first_name, last_name, email, phone, gender FROM coach WHERE club_id = ? ORDER BY season_id, first_name', [$clubId]) as $row) {
            $coaches[(string) $row['season_id']][] = $row;
        }
        $venues = [];
        foreach ($this->connection->fetchAllAssociative('SELECT ' . $tuple . 'season_id, name, address, latitude, longitude FROM venue WHERE club_id = ? ORDER BY season_id, name', [$clubId]) as $row) {
            $venues[(string) $row['season_id']][] = $row;
        }

        return [
            'coaches' => $coaches,
            'venues' => $venues,
            'travel' => $this->connection->fetchAllAssociative('SELECT season_id, driving_minutes FROM venue_travel_time WHERE club_id = ? ORDER BY season_id', [$clubId]),
            'teamCoaches' => $this->connection->fetchAllAssociative('SELECT season_id, role FROM team_coach WHERE club_id = ? ORDER BY season_id', [$clubId]),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<list<mixed>>
     */
    private function identities(array $rows): array
    {
        return array_map(static fn (array $row): array => [$row['first_name'], $row['last_name'], $row['email'], $row['phone'], $row['gender']], $rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<list<mixed>>
     */
    private function places(array $rows): array
    {
        return array_map(static fn (array $row): array => [$row['name'], $row['address'], $row['latitude'], $row['longitude']], $rows);
    }

    /**
     * Le `transition_data` de la saison, relu en base sous le contexte du club : liste vide si la ligne n'existe plus.
     *
     * @return list<array<string, mixed>>
     */
    private function seasonTransitionData(string $clubId, string $seasonId): array
    {
        $this->scopeGucToClub($clubId);
        $raw = $this->connection->fetchFirstColumn('SELECT transition_data FROM season WHERE club_id = ? AND id = ?', [$clubId, $seasonId]);

        return array_map(static function (mixed $json): array {
            $data = json_decode((string) $json, true);
            self::assertIsArray($data);

            return $data;
        }, $raw);
    }

    /**
     * Les traces « contacts d'une saison vidés » du club.
     *
     * @return list<array<string, mixed>>
     */
    private function audits(string $clubId): array
    {
        $this->scopeGucToClub($clubId);

        return $this->connection->fetchAllAssociative(
            'SELECT entity_type, entity_id, details FROM audit_log WHERE club_id = ? AND action = ? ORDER BY occurred_at',
            [$clubId, AuditAction::SEASON_CONTACTS_CLEARED->value],
        );
    }
}
