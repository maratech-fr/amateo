<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamLink;
use App\Entity\User;
use App\Enum\SeasonStatus;
use App\Service\SeasonResolver;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse : une règle se règle dans un seul vocabulaire, `HARD` · `PREFERRED` · `OFF` (lot 9, PR 2, plan §5,
 * lignes 9 et 10) — une passerelle obligatoire s'écrit `HARD` et se relit `HARD` ; le mot du moteur, `MANDATORY`,
 * est refusé à l'entrée ; et « éteint » (`OFF`) n'est jamais l'intensité d'une contrainte, d'une règle de match ni
 * d'une passerelle (abus : une règle « éteinte » enregistrée partirait au moteur sous un mot qu'il ne lit pas).
 *
 * Le trajet entre gymnases porte ses deux cas dans {@see VenueTravelRuleSettingApiTest} (« Obligatoire » s'écrit
 * `HARD` et se relit ; `MANDATORY` refusé), maison de son API. La traduction vers le moteur (`HARD` → `MANDATORY`)
 * est gardée côté demande : `CrossStack/TeamLinkPayloadParityTest`, `CrossStack/VenueTravelTimePayloadParityTest`.
 * La base refuse aussi ces mots en écriture directe : `Integration/RuleIntensityCheckTest`.
 */
#[Group('integration')]
final class RuleIntensityTest extends WebTestCase
{
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private string $seasonPlanId = '';

    /** « Obligatoire » choisi pour une passerelle s'enregistre `HARD` et se relit `HARD`. */
    public function testAMandatoryBridgeIsStoredAsHardAndReadBack(): void
    {
        [$user, $teamA, $teamB] = $this->seed();

        $this->postJson($user, '/api/team_links', ['teamAId' => $teamA->getId(), 'teamBId' => $teamB->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'trainingIntensity' => 'HARD', 'schedulePlanId' => $this->seasonPlanId]);
        self::assertResponseStatusCodeSame(201, 'HARD est le mot de « Obligatoire » pour une passerelle');
        $id = $this->body()['id'] ?? null;
        self::assertIsString($id);

        $this->client->request('GET', '/api/team_links/' . $id, [], [], $this->authHeaders($user));
        self::assertResponseIsSuccessful();
        self::assertSame('HARD', $this->body()['trainingIntensity'] ?? null, 'la passerelle se relit HARD');
    }

    /**
     * Un mot hors du vocabulaire d'une règle active est refusé à l'entrée, sur le champ qui le porte, et rien n'est
     * écrit : `OFF` sur une contrainte, une règle de match, une passerelle ; `MANDATORY` (le mot du moteur) sur une
     * passerelle.
     */
    #[TestWith(['/api/constraints', 'ruleType', 'OFF'])]
    #[TestWith(['/api/match_constraints', 'ruleType', 'OFF'])]
    #[TestWith(['/api/team_links', 'trainingIntensity', 'OFF'])]
    #[TestWith(['/api/team_links', 'trainingIntensity', 'MANDATORY'])]
    public function testAWordOutsideTheActiveRuleVocabularyIsRefused(string $route, string $field, string $word): void
    {
        [$user, $teamA, $teamB, $club] = $this->seed();
        $bodies = [
            '/api/constraints' => ['name' => 'Pas le samedi', 'scope' => 'CLUB', 'family' => 'DAY', 'config' => ['forbiddenDays' => [6]], 'sortOrder' => 1],
            '/api/match_constraints' => ['daysOfWeek' => [6], 'kickoffMax' => '21:00'],
            '/api/team_links' => ['teamAId' => $teamA->getId(), 'teamBId' => $teamB->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $this->seasonPlanId],
        ];

        $this->postJson($user, $route, $bodies[$route] + [$field => $word]);

        self::assertResponseStatusCodeSame(422, \sprintf('« %s » n\'est pas une intensité de %s', $word, $route));
        $violations = $this->body()['violations'] ?? [];
        self::assertIsArray($violations);
        self::assertContains($field, array_column($violations, 'propertyPath'), \sprintf('le refus porte sur %s, pas sur un autre champ', $field));

        $this->scopeGucToClub($club->getId());
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(TeamLink::class)->count(['clubId' => $club->getId()]), 'aucune passerelle écrite');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @param array<string, mixed> $body */
    private function postJson(User $user, string $route, array $body): void
    {
        $this->client->request('POST', $route, [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /** @return array{0: User, 1: Team, 2: Team, 3: Club} un gestionnaire, deux équipes de sa saison en cours */
    private function seed(): array
    {
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('Rule Intensity Club');
        $club->setSlug('rule-intensity-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('RIN' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('rule-intensity-' . $uid . '@test.com');
        $user->setFirstName('R');
        $user->setLastName('I');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());

        $membership = new ClubUser;
        $membership->setClubId($club->getId());
        $membership->setUserId($user->getId());
        $membership->setRole('admin');
        $membership->setIsActive(true);
        $this->em->persist($membership);

        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName($year . '-' . ($year + 1));
        $season->setStartDate(new DateTimeImmutable($year . '-08-01'));
        $season->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->seasonPlanId = SeasonPlanOf::id(self::getContainer(), $season->getId());
        $this->em->flush();

        $teams = [];
        foreach (['SM1', 'SM2'] as $name) {
            $team = (new Team)->setClubId($club->getId())->setSeasonId($season->getId())->setName($name)
                ->setSportCategoryId('cccccccc-cccc-4ccc-8ccc-cccccccccccc')->setPriorityTierId(2);
            $this->em->persist($team);
            $teams[] = $team;
        }
        $this->em->flush();

        return [$user, $teams[0], $teams[1], $club];
    }

    /** @return array<mixed> */
    private function body(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /** @return array{HTTP_AUTHORIZATION: string} */
    private function authHeaders(User $user): array
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }
}
