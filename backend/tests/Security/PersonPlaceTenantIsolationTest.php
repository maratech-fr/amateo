<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Repository\CoachRepository;
use App\Service\TenantConnectionContext;
use App\Tests\Integration\Migration\PlaceConversionMigrationTest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * NR d'axe *tenant isolation*. Lot 6, PR 7a : l'identité d'un coach (nom, e-mail, téléphone) vit sur sa ligne de
 * saison ; un autre club ne la lit pas — ni en SQL brut, ni par la porte des adresses des coachs —, ne la modifie pas,
 * ne l'efface pas. Les cas de la fiche de personne du lot 3 (PR 2b : RLS de `person`, clé composée coach → fiche, un
 * rôle par saison) sont partis avec la table ; les clés composées vers `coach` posées par la PR 3 du lot 6 restent
 * gardées par `Security/StructureReferenceTenantIsolationTest` et `Integration/ForeignKeyMatchesDeclarationTest`.
 * Lot 3, PR 4 : le lieu d'un gymnase appartient à son club — un autre club ne le lit pas, ne le modifie pas, ne
 * l'efface pas ; un gymnase ne désigne que le lieu de son propre club ; un lieu sert au plus un gymnase par saison et
 * ne disparaît pas sous lui. PR 5 : un temps de trajet relie deux lieux du MÊME club (deux clés composées avec le
 * club, ON DELETE CASCADE), un par couple, sous la RLS de `place_travel_time`. (La PR 7b du lot 6 remplace ces cas
 * par `VenueTravelTimeTenantIsolationTest`.).
 *
 * Prouvé en SQL brut sur la connexion de l'application (`amateo_app`, sous RLS, aucune couche
 * applicative) : la RLS de `coach` et de `place`, la clé étrangère COMPOSÉE `(place_id, club_id)`. Une clé simple
 * laisserait passer un gymnase du club A pointant le lieu du club B : une vérification de clé étrangère ne voit pas
 * la RLS. dama annule chaque test (lignes et GUC).
 *
 * Jumeaux cités : {@see RlsIsolationTest::testEveryClubIdTableIsUnderForcedRls} (RLS forcée sur toute
 * table à `club_id`, `coach` et `place` comprises), {@see PlaceConversionMigrationTest} (le run qui crée les lieux).
 */
#[Group('phase1')]
#[Group('integration')]
final class PersonPlaceTenantIsolationTest extends KernelTestCase
{
    private Connection $connection;

    private TenantConnectionContext $guc;

    private string $clubA;

    private string $clubB;

    /**
     * Lot 6, PR 7a : le nom, l'e-mail et le téléphone d'un coach vivent sur sa ligne de saison. Un autre club ne la lit
     * pas, ni en SQL brut sous RLS, ni par la porte des adresses des coachs (`CoachRepository::emailsOfClub`, lue par
     * l'intercepteur des mails d'un club de démonstration), même appelée avec l'identifiant de l'autre club.
     */
    public function testAClubNeverReadsTheIdentityOfACoachOfAnotherClub(): void
    {
        [$coachA, $coachB] = $this->coachesOfBothClubs();
        $this->guc->setClubId($this->clubA);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM coach WHERE id = ?', [$coachB]), 'la ligne du coach du club B est invisible au club A');
        self::assertSame(['paul@club-a.fr'], $this->connection->fetchFirstColumn('SELECT email FROM coach WHERE id IN (?, ?)', [$coachA, $coachB]), 'témoin : le club A lit l\'e-mail de son propre coach');
        $repository = self::getContainer()->get(CoachRepository::class);
        self::assertSame([], $repository->emailsOfClub($this->clubB), 'la porte des adresses ne rend aucune adresse d\'un autre club');
        self::assertSame(['paul@club-a.fr'], $repository->emailsOfClub($this->clubA), 'témoin : elle rend celles du club du contexte');
    }

    /** Lot 6, PR 7a : un autre club ne corrige ni n'efface jamais la ligne d'un coach, identité comprise. */
    public function testAClubNeverModifiesOrErasesTheCoachOfAnotherClub(): void
    {
        [, $coachB] = $this->coachesOfBothClubs();
        $this->guc->setClubId($this->clubA);

        self::assertSame(0, $this->connection->executeStatement('UPDATE coach SET phone = ?, email = ? WHERE id = ?', ['0000000000', 'pirate@club-a.fr', $coachB]), 'UPDATE du coach d\'un autre club : zéro ligne');
        self::assertSame(0, $this->connection->executeStatement('DELETE FROM coach WHERE id = ?', [$coachB]), 'DELETE du coach d\'un autre club : zéro ligne');

        $this->guc->setClubId($this->clubB);
        self::assertSame(['Inès', 'ines@club-b.fr', '0611111111'], array_values($this->connection->fetchAssociative('SELECT first_name, email, phone FROM coach WHERE id = ?', [$coachB]) ?: []), 'le coach du club B est intact');
    }

    /** Lot 3, PR 4 : le lieu d'un gymnase (adresse, position) appartient à son club, comme la fiche d'une personne. */
    public function testAClubNeverReadsModifiesOrErasesThePlaceOfAnotherClub(): void
    {
        [$placeA, $placeB] = $this->placesOfBothClubs();
        $this->guc->setClubId($this->clubA);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM place WHERE id = ?', [$placeB]), 'le lieu du club B est invisible au club A');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM place WHERE id = ?', [$placeA]), 'témoin : le club A voit son propre lieu');
        self::assertSame(0, $this->connection->executeStatement('UPDATE place SET address = ? WHERE id = ?', ['ailleurs', $placeB]), 'UPDATE d\'un lieu d\'un autre club : zéro ligne');
        self::assertSame(0, $this->connection->executeStatement('DELETE FROM place WHERE id = ?', [$placeB]), 'DELETE d\'un lieu d\'un autre club : zéro ligne');

        $this->guc->setClubId($this->clubB);
        self::assertSame('2 place du Club B', $this->connection->fetchOne('SELECT address FROM place WHERE id = ?', [$placeB]), 'le lieu du club B est intact');
    }

    public function testAVenueCannotDesignateThePlaceOfAnotherClub(): void
    {
        [$placeA, $placeB] = $this->placesOfBothClubs();
        $this->guc->setClubId($this->clubA);

        self::assertSame('23503', $this->sqlStateOf(fn (): int => $this->insertVenue($this->clubA, $placeB)), 'un gymnase du club A ne pointe jamais le lieu du club B (clé composée avec le club)');
        self::assertNull($this->sqlStateOf(fn (): int => $this->insertVenue($this->clubA, $placeA)), 'témoin : un gymnase du club A pointe un lieu du club A');
    }

    public function testAPlaceHasOneVenuePerSeasonAndCannotVanishUnderIt(): void
    {
        [$placeA] = $this->placesOfBothClubs();
        $this->guc->setClubId($this->clubA);
        $season = $this->uuid();
        $this->insertVenue($this->clubA, $placeA, $season);

        self::assertSame('23505', $this->sqlStateOf(fn (): int => $this->insertVenue($this->clubA, $placeA, $season)), 'au plus un gymnase par lieu et par saison');
        self::assertNull($this->sqlStateOf(fn (): int => $this->insertVenue($this->clubA, $placeA)), 'témoin : le même lieu sert un gymnase d\'une autre saison');
        self::assertSame('23503', $this->sqlStateOf(fn (): int => $this->connection->executeStatement('DELETE FROM place WHERE id = ?', [$placeA])), 'un lieu pointé par un gymnase ne s\'efface pas (ON DELETE RESTRICT)');
    }

    /** La forme exacte de la clé gymnase → lieu : un autre club n'y entre que si la colonne du club fait partie de la référence. */
    public function testTheVenueToPlaceKeyIsCompositeWithTheClub(): void
    {
        $keys = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT
              (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(c.conkey) WITH ORDINALITY k(attnum, ord) JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.attnum) AS local_columns,
              (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(c.confkey) WITH ORDINALITY k(attnum, ord) JOIN pg_attribute a ON a.attrelid = c.confrelid AND a.attnum = k.attnum) AS referenced_columns,
              c.confdeltype AS on_delete
            FROM pg_constraint c
            WHERE c.contype = 'f' AND c.conrelid = 'public.venue'::regclass AND c.confrelid = 'public.place'::regclass
            SQL);

        self::assertSame([['local_columns' => 'place_id,club_id', 'referenced_columns' => 'id,club_id', 'on_delete' => 'r']], $keys, 'une seule clé venue → place : (place_id, club_id) → (id, club_id), ON DELETE RESTRICT');
    }

    /** Lot 3, PR 5 (abus) : un temps de trajet ne relie jamais un lieu du club A à un lieu du club B, dans un sens comme dans l'autre. */
    public function testATravelTimeCannotLinkThePlacesOfTwoClubs(): void
    {
        [, $placeB] = $this->placesOfBothClubs();
        // Deux lieux du club A rangés de part et d'autre du lieu du club B : chaque couple ci-dessous est rangé
        // « plus petit identifiant d'abord », le lieu étranger tombe tour à tour en second puis en premier.
        $lowA = $this->insertPlace($this->clubA, '00000000-0000-4000-8000-' . substr(bin2hex(random_bytes(6)), 0, 12));
        $highA = $this->insertPlace($this->clubA, 'ffffffff-0000-4000-8000-' . substr(bin2hex(random_bytes(6)), 0, 12));
        $this->guc->setClubId($this->clubA);

        self::assertSame('23503', $this->sqlStateOf(fn (): int => $this->insertTravelTime($this->clubA, $lowA, $placeB)), 'un temps du club A ne pointe jamais un lieu du club B en second (clé composée avec le club)');
        self::assertSame('23503', $this->sqlStateOf(fn (): int => $this->insertTravelTime($this->clubA, $placeB, $highA)), 'ni en premier');
        self::assertNull($this->sqlStateOf(fn (): int => $this->insertTravelTime($this->clubA, $lowA, $highA)), 'témoin : un temps relie deux lieux du club A');
    }

    /** Lot 3, PR 5 : le temps de trajet d'un club est invisible et intouchable par un autre ; il part avec son lieu. */
    public function testAClubNeverReadsModifiesOrErasesTheTravelTimeOfAnotherClub(): void
    {
        [, $placeB] = $this->placesOfBothClubs();
        [, $otherPlaceB] = $this->placesOfBothClubs();
        $this->guc->setClubId($this->clubB);
        $travelB = $this->uuid();
        $this->insertTravelTime($this->clubB, $placeB, $otherPlaceB, $travelB);
        $this->guc->setClubId($this->clubA);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM place_travel_time WHERE id = ?', [$travelB]), 'le temps du club B est invisible au club A');
        self::assertSame(0, $this->connection->executeStatement('UPDATE place_travel_time SET driving_minutes = 1 WHERE id = ?', [$travelB]), 'UPDATE d\'un temps d\'un autre club : zéro ligne');
        self::assertSame(0, $this->connection->executeStatement('DELETE FROM place_travel_time WHERE id = ?', [$travelB]), 'DELETE d\'un temps d\'un autre club : zéro ligne');

        $this->guc->setClubId($this->clubB);
        self::assertSame(12, (int) $this->connection->fetchOne('SELECT driving_minutes FROM place_travel_time WHERE id = ?', [$travelB]), 'le temps du club B est intact');
        $this->connection->executeStatement('DELETE FROM place WHERE id = ?', [$otherPlaceB]);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM place_travel_time WHERE id = ?', [$travelB]), 'le temps part avec l\'un de ses lieux (ON DELETE CASCADE)');
    }

    /** La forme exacte des deux clés temps de trajet → lieu, et un seul temps par couple et par club. */
    public function testTheTravelTimeToPlaceKeysAreCompositeWithTheClub(): void
    {
        $keys = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT
              (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(c.conkey) WITH ORDINALITY k(attnum, ord) JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.attnum) AS local_columns,
              (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(c.confkey) WITH ORDINALITY k(attnum, ord) JOIN pg_attribute a ON a.attrelid = c.confrelid AND a.attnum = k.attnum) AS referenced_columns,
              c.confdeltype AS on_delete
            FROM pg_constraint c
            WHERE c.contype = 'f' AND c.conrelid = 'public.place_travel_time'::regclass AND c.confrelid = 'public.place'::regclass
            ORDER BY local_columns
            SQL);

        self::assertSame([
            ['local_columns' => 'place_a_id,club_id', 'referenced_columns' => 'id,club_id', 'on_delete' => 'c'],
            ['local_columns' => 'place_b_id,club_id', 'referenced_columns' => 'id,club_id', 'on_delete' => 'c'],
        ], $keys, 'deux clés temps → lieu : (place_a_id, club_id) et (place_b_id, club_id) → (id, club_id), ON DELETE CASCADE');

        [$placeA] = $this->placesOfBothClubs();
        [$otherPlaceA] = $this->placesOfBothClubs();
        $this->guc->setClubId($this->clubA);
        $this->insertTravelTime($this->clubA, $placeA, $otherPlaceA);
        self::assertSame('23505', $this->sqlStateOf(fn (): int => $this->insertTravelTime($this->clubA, $placeA, $otherPlaceA)), 'un seul temps par couple de lieux');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->guc = self::getContainer()->get(TenantConnectionContext::class);

        $this->clubA = $this->insertClub('A');
        $this->clubB = $this->insertClub('B');
    }

    private function insertClub(string $tag): string
    {
        $id = $this->uuid();
        // `club` n'a pas de colonne club_id : hors RLS.
        $this->connection->executeStatement(
            'INSERT INTO club (id, version, created_at, updated_at, name, slug, timezone, locale, onboarding_completed, generation_count_season) VALUES (?, 1, now(), now(), ?, ?, \'Europe/Paris\', \'fr\', true, 0)',
            [$id, 'Fiches ' . $tag . ' ' . $id, 'fiches-' . $id],
        );

        return $id;
    }

    /**
     * Un coach dans chaque club, son identité sur sa ligne (lot 6, PR 7a), posé sous le contexte de son club. Hors de
     * `setUp` : les cas du lieu ne dépendent pas de la table `coach`.
     *
     * @return array{0: string, 1: string} [coach du club A, coach du club B]
     */
    private function coachesOfBothClubs(): array
    {
        $coaches = [];
        foreach ([[$this->clubA, 'Paul', 'paul@club-a.fr', '0600000000'], [$this->clubB, 'Inès', 'ines@club-b.fr', '0611111111']] as [$clubId, $firstName, $email, $phone]) {
            $this->guc->setClubId($clubId);
            $id = $this->uuid();
            $this->connection->executeStatement(
                'INSERT INTO coach (id, version, created_at, updated_at, club_id, season_id, first_name, last_name, email, phone, gender, is_active, is_employee, is_vehicled) VALUES (?, 1, now(), now(), ?, ?, ?, \'Test\', ?, ?, \'UNSPECIFIED\', true, false, false)',
                [$id, $clubId, $this->uuid(), $firstName, $email, $phone],
            );
            $coaches[] = $id;
        }
        $this->guc->clear();

        return [$coaches[0], $coaches[1]];
    }

    /**
     * Un lieu dans chaque club, posé sous le contexte de son club. Hors de `setUp` : les cas de la fiche
     * de personne ne dépendent pas de la table `place`.
     *
     * @return array{0: string, 1: string} [lieu du club A, lieu du club B]
     */
    private function placesOfBothClubs(): array
    {
        $places = [];
        foreach ([[$this->clubA, '1 place du Club A'], [$this->clubB, '2 place du Club B']] as [$clubId, $address]) {
            $this->guc->setClubId($clubId);
            $id = $this->uuid();
            $this->connection->executeStatement(
                'INSERT INTO place (id, version, created_at, updated_at, club_id, address, latitude, longitude) VALUES (?, 1, now(), now(), ?, ?, 45.7000000, 4.8000000)',
                [$id, $clubId, $address],
            );
            $places[] = $id;
        }
        $this->guc->clear();

        return [$places[0], $places[1]];
    }

    private function insertVenue(string $clubId, string $placeId, ?string $seasonId = null): int
    {
        return $this->connection->executeStatement(
            'INSERT INTO venue (id, version, created_at, updated_at, club_id, season_id, place_id, name, source, is_active) VALUES (?, 1, now(), now(), ?, ?, ?, \'Gymnase\', \'manual\', true)',
            [$this->uuid(), $clubId, $seasonId ?? $this->uuid(), $placeId],
        );
    }

    /** Un lieu à l'identifiant choisi, posé sous le contexte de son club. */
    private function insertPlace(string $clubId, string $id): string
    {
        $this->guc->setClubId($clubId);
        $this->connection->executeStatement(
            'INSERT INTO place (id, version, created_at, updated_at, club_id, address, latitude, longitude) VALUES (?, 1, now(), now(), ?, NULL, NULL, NULL)',
            [$id, $clubId],
        );
        $this->guc->clear();

        return $id;
    }

    /** Un temps de trajet entre deux lieux, couple rangé « plus petit identifiant de lieu d'abord » comme en base. */
    private function insertTravelTime(string $clubId, string $placeA, string $placeB, ?string $id = null): int
    {
        if (strcmp($placeA, $placeB) > 0) {
            [$placeA, $placeB] = [$placeB, $placeA];
        }

        return $this->connection->executeStatement(
            'INSERT INTO place_travel_time (id, version, created_at, updated_at, club_id, place_a_id, place_b_id, driving_minutes, driving_source) VALUES (?, 1, now(), now(), ?, ?, ?, 12, \'MANUAL\')',
            [$id ?? $this->uuid(), $clubId, $placeA, $placeB],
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
