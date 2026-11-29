<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\User;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse : une règle de match du club saisie par l'API est lue par l'alerte de cohérence
 * (`GET /api/match-constraints/coherence`) : un créneau idéal qui la viole est rendu sous cette règle.
 *
 * Le croisement lui-même est gardé par `ClubRuleCoherenceCheckerTest` (vérificateur nourri à la main) ; ici, la
 * lecture des règles stockées par le contrôleur.
 */
#[Group('integration')]
final class ClubRuleCoherenceApiTest extends WebTestCase
{
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private Season $season;

    private string $token;

    public function testAnIdealSlotViolatingAStrictClubRuleIsReportedUnderThatRule(): void
    {
        $team = $this->team();
        $rule = $this->requestJson('POST', '/api/match_constraints', ['ruleType' => 'HARD', 'daysOfWeek' => [6], 'kickoffMax' => '21:00']);
        self::assertResponseStatusCodeSame(201);
        $this->requestJson('POST', '/api/team_match_habits', ['teamId' => $team, 'dayOfWeek' => 6, 'kickoffTime' => '21:30', 'week' => 'A']);
        self::assertResponseStatusCodeSame(201);

        $coherence = $this->requestJson('GET', '/api/match-constraints/coherence');

        self::assertResponseStatusCodeSame(200);
        self::assertSame($rule['id'] ?? null, $coherence['byRule'][0]['ruleId'] ?? null, 'le créneau idéal du samedi 21h30 viole « pas après 21h » le samedi');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $passwordHasher = $container->get('security.user_password_hasher');

        $uid = uniqid('', true);
        $this->club = (new Club)->setName('Coherence Club')->setSlug('coherence-' . $uid)->setTimezone('Europe/Paris')
            ->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);

        $user = (new User)->setEmail('coherence-' . $uid . '@test.com')->setFirstName('C')->setLastName('R');
        $user->setPasswordHash($passwordHasher->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());

        $this->em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($user->getId())->setRole('admin')->setIsActive(true));

        $this->season = (new Season)->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($this->season);
        $this->em->flush();

        $this->token = $container->get(JWTTokenManagerInterface::class)->create($user);
    }

    /**
     * @param array<string, mixed>|null $payload
     *
     * @return array<string, mixed>
     */
    private function requestJson(string $method, string $uri, ?array $payload = null): array
    {
        $this->client->request($method, $uri, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
            'CONTENT_TYPE' => 'application/ld+json',
        ], null === $payload ? null : json_encode($payload, \JSON_THROW_ON_ERROR));

        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private function team(): string
    {
        $team = (new Team)
            ->setClubId($this->club->getId())
            ->setSeasonId($this->season->getId())
            ->setSportCategoryId('99999999-9999-4999-8999-999999999999')
            ->setPriorityTierId(3)
            ->setName('U13M1')
            ->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        return (string) $team->getId();
    }
}
