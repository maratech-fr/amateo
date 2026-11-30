<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Season;
use App\Enum\FixtureStatus;
use App\Enum\SeasonStatus;
use App\Tests\SeasonPlanOf;
use App\Tests\StrongDeletionDecorTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Chemins d'abus de la suppression forte (lot 6, PR 2, ligne 8 du plan) : le jeton d'un AUTRE objet ne confirme rien,
 * même quand les deux annonces se ressemblent ligne pour ligne ; l'objet d'un autre club répond le même 404 qu'un objet
 * inconnu, à l'annonce comme à la suppression, et rien n'est écrit chez lui ; un Membre ne supprime pas (403), jeton en
 * main ; une saison archivée refuse la suppression (409), même confirmée.
 *
 * Le contrat nominal (jeton absent, périmé, stable) : `Api/StrongDeletionTest`. Angles du sensible : abus, isolation.
 */
#[Group('integration')]
final class StrongDeletionAbuseTest extends WebTestCase
{
    use StrongDeletionDecorTrait;

    private KernelBrowser $client;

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
}
