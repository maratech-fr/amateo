<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Repository\CoachRepository;
use App\Service\TenantConnectionContext;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * NR d'axe *tenant isolation*. Lot 6, PR 7a : l'identité d'un coach (nom, e-mail, téléphone) vit sur sa ligne de
 * saison ; un autre club ne la lit pas — ni en SQL brut, ni par la porte des adresses des coachs —, ne la modifie pas,
 * ne l'efface pas. Les clés composées vers `coach` posées par la PR 3 du lot 6 sont gardées par
 * `Security/StructureReferenceTenantIsolationTest` et `Integration/ForeignKeyMatchesDeclarationTest`.
 *
 * Lot 6, PR 7b : les cas du lieu au club et du temps de trajet entre deux lieux (lot 3, PR 4 et 5) sont partis avec
 * `place` et `place_travel_time` ; le temps de trajet de saison, entre deux gymnases, est gardé par
 * {@see VenueTravelTimeTenantIsolationTest}. Ce fichier ne garde que l'identité du coach (ancien nom :
 * `PersonPlaceTenantIsolationTest`).
 *
 * Prouvé en SQL brut sur la connexion de l'application (`amateo_app`, sous RLS, aucune couche applicative). dama annule
 * chaque test (lignes et GUC).
 *
 * Jumeau cité : {@see RlsIsolationTest::testEveryClubIdTableIsUnderForcedRls} (RLS forcée sur toute table à `club_id`,
 * `coach` comprise).
 */
#[Group('phase1')]
#[Group('integration')]
final class CoachIdentityTenantIsolationTest extends KernelTestCase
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
            [$id, 'Coachs ' . $tag . ' ' . $id, 'coachs-' . $id],
        );

        return $id;
    }

    /**
     * Un coach dans chaque club, son identité sur sa ligne (lot 6, PR 7a), posé sous le contexte de son club.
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

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
