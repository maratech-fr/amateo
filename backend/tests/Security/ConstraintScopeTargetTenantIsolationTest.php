<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\User;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Service\SeasonResolver;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * NR d'axe *tenant isolation*, test d'abus (lot 6, Restes A1) : une règle de planning (`/api/constraints`) ne vise
 * jamais l'équipe, l'entraîneur ni le gymnase d'un autre club. La cible est jugée sur l'état FINAL, à la création comme
 * à la correction : une cible étrangère est inconnue (422 nommé par portée), rien n'est écrit, la cible enregistrée ne
 * bouge pas. Une règle de tout le club ne garde aucune cible ; une fermeture de gymnase garde son propre message.
 *
 * La colonne `scope_target_id` désigne, selon la portée, une équipe, un coach ou un gymnase : aucune clé étrangère ne
 * peut la tenir, seule la route la tient. Jumeau cité, le geste de bout en bout et une autre saison du même club :
 * `features/un-club-ne-voit-jamais-un-autre-club.feature`, plan « Une règle ne vise jamais … ».
 *
 * Bloquant : step `Blocking suite` de `ci.yml` et `docs/testing/blocking-tests.md`.
 */
#[Group('phase1')]
#[Group('integration')]
final class ConstraintScopeTargetTenantIsolationTest extends WebTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private const array MESSAGES = [
        'TEAM' => 'Équipe inconnue pour ce club.',
        'COACH' => 'Entraîneur inconnu pour ce club.',
        'FACILITY' => 'Gymnase inconnu pour ce club.',
    ];

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /** @var array{club: Club, user: User, season: Season, TEAM: string, COACH: string, FACILITY: string} */
    private array $a;

    /** @var array{club: Club, user: User, season: Season, TEAM: string, COACH: string, FACILITY: string} */
    private array $b;

    /** @return iterable<string, array{0: string, 1: string}> portée × geste */
    public static function scopesAndGestures(): iterable
    {
        foreach (['TEAM', 'COACH', 'FACILITY'] as $scope) {
            foreach (['POST', 'PUT'] as $gesture) {
                yield \sprintf('%s en %s', $scope, $gesture) => [$scope, $gesture];
            }
        }
    }

    /**
     * Une règle d'une portée (équipe, entraîneur, gymnase) ne vise jamais l'objet d'un autre club : 422 au message de la
     * portée, ni à la création (rien d'écrit) ni à la correction (la cible enregistrée reste la sienne). Témoin : la même
     * règle vers l'objet du club passe.
     */
    #[DataProvider('scopesAndGestures')]
    public function testARuleNeverTargetsTheObjectOfAnotherClub(string $scope, string $gesture): void
    {
        $foreign = $this->b[$scope];
        $own = $this->a[$scope];

        if ('POST' === $gesture) {
            $this->send('POST', '/api/constraints', $this->ruleOf($scope, $foreign));
            $this->assertRefusedWith(self::MESSAGES[$scope]);
            self::assertSame(0, $this->rulesOfATargeting($foreign), 'rien n\'est écrit');

            $this->send('POST', '/api/constraints', $this->ruleOf($scope, $own));
            self::assertResponseStatusCodeSame(201, 'témoin : la même règle vers l\'objet du club passe');

            return;
        }

        $this->send('POST', '/api/constraints', $this->ruleOf($scope, $own));
        self::assertResponseStatusCodeSame(201, 'témoin : la règle vers l\'objet du club passe');
        $ruleId = $this->createdId();

        $this->send('PUT', '/api/constraints/' . $ruleId, $this->ruleOf($scope, $foreign));
        $this->assertRefusedWith(self::MESSAGES[$scope]);
        self::assertSame($own, $this->targetOf($ruleId), 'la cible enregistrée reste celle du club');
    }

    /**
     * Une règle de tout le club ne vise rien : une cible envoyée à la création est effacée sans refus, comme à la
     * correction (même invariant sur les deux gestes).
     */
    public function testAClubRuleCreatedWithATargetLosesIt(): void
    {
        $this->send('POST', '/api/constraints', [
            'name' => 'Pas le samedi', 'scope' => 'CLUB', 'scopeTargetId' => $this->a['TEAM'],
            'family' => 'DAY', 'ruleType' => 'HARD', 'config' => ['forbiddenDays' => [6]], 'isActive' => true,
        ]);
        self::assertResponseStatusCodeSame(201);
        $ruleId = $this->createdId();

        self::assertNull($this->targetOf($ruleId), 'une règle de club ne garde aucune cible en base');
    }

    /**
     * Une fermeture de gymnase visant le gymnase d'un autre club garde son propre message, jamais celui de la garde
     * générique des cibles ; rien n'est écrit.
     */
    public function testAClosureOfAForeignVenueKeepsItsOwnMessage(): void
    {
        $year = (int) $this->a['season']->getStartDate()->format('Y');
        $this->send('POST', '/api/constraints', [
            'name' => 'Fermeture visant B', 'scope' => 'FACILITY', 'scopeTargetId' => $this->b['FACILITY'], 'family' => 'FACILITY', 'ruleType' => 'HARD',
            'config' => ['type' => 'venue_closed', 'startDate' => $year . '-10-01', 'endDate' => $year . '-10-07'], 'isActive' => true,
        ]);

        $this->assertRefusedWith('Le gymnase de cette fermeture est inconnu du club.');
        self::assertSame(0, $this->rulesOfATargeting($this->b['FACILITY']), 'rien n\'est écrit');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->a = $this->seedClub('A');
        $this->b = $this->seedClub('B');
    }

    /**
     * Une règle de la portée, la plus simple que le solveur lise, vers la cible donnée.
     *
     * @return array<string, mixed>
     */
    private function ruleOf(string $scope, string $target): array
    {
        return ['name' => 'Règle ' . $scope, 'scope' => $scope, 'scopeTargetId' => $target, 'isActive' => true] + match ($scope) {
            'TEAM' => ['family' => 'TIME', 'ruleType' => 'HARD', 'config' => ['minStartTime' => '20:00']],
            'COACH' => ['family' => 'COACH_AVAILABILITY', 'ruleType' => 'HARD', 'config' => ['unavailableDays' => [5]]],
            default => ['family' => 'FACILITY', 'ruleType' => 'PREFERRED', 'config' => ['minAtVenueCount' => 1]],
        };
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $uri, array $body): void
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->a['user']);
        $this->client->request($method, $uri, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function assertRefusedWith(string $message): void
    {
        self::assertResponseStatusCodeSame(422, (string) $this->client->getResponse()->getContent());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertStringContainsString($message, (string) json_encode($body, \JSON_UNESCAPED_UNICODE), 'le refus nomme la cible inconnue');
    }

    private function createdId(): string
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertIsString($data['id'] ?? null);

        return $data['id'];
    }

    /** Les règles du club A qui visent l'objet donné, lues sous son contexte. */
    private function rulesOfATargeting(string $target): int
    {
        $this->scopeGucToClub($this->a['club']->getId());
        $count = (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM "constraint" WHERE scope_target_id = ?', [$target]);
        $this->clearGuc();

        return $count;
    }

    /** La cible enregistrée d'une règle du club A, lue en base sous son contexte. */
    private function targetOf(string $ruleId): ?string
    {
        $this->scopeGucToClub($this->a['club']->getId());
        $target = self::getContainer()->get(Connection::class)->fetchOne('SELECT scope_target_id FROM "constraint" WHERE id = ?', [$ruleId]);
        $this->clearGuc();

        return \is_string($target) ? $target : null;
    }

    /**
     * Un club, son gestionnaire, sa saison en cours (et son planning de saison), une équipe, un entraîneur et un gymnase.
     *
     * @return array{club: Club, user: User, season: Season, TEAM: string, COACH: string, FACILITY: string}
     */
    private function seedClub(string $tag): array
    {
        $uid = uniqid('', true);
        $club = (new Club)->setName('Cibles ' . $tag . ' ' . $uid)->setSlug('cibles-' . strtolower($tag) . '-' . md5($uid))
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true)
            ->setFfbbClubCode(strtoupper(substr(md5($uid), 0, 3)) . strtoupper(substr(md5($uid), 3, 10)));
        $this->em->persist($club);
        $user = (new User)->setEmail('cibles-' . strtolower($tag) . $uid . '@test.com')->setFirstName('G')->setLastName('Estionnaire');
        $user->setPasswordHash('x');
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());
        $this->em->persist((new ClubUser)->setClubId($club->getId())->setUserId($user->getId())->setRole('admin')->setIsActive(true));
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $season = (new Season)->setClubId($club->getId())->setName((string) $year)
            ->setStartDate(new DateTimeImmutable($year . '-08-01'))->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());
        $team = (new Team)->setClubId($club->getId())->setSeasonId($season->getId())->setSportCategoryId('33333333-3333-3333-3333-333333333333')
            ->setPriorityTierId(1)->setName('SM1 ' . $tag)->setIsActive(true);
        $this->em->persist($team);
        $coach = $this->newCoach($club->getId(), $season->getId(), 'Anna', $tag)->setIsActive(true);
        $this->em->persist($coach);
        $venue = $this->newVenue($club->getId(), $season->getId(), 'Gymnase ' . $tag);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($season->getId());
        $this->em->flush();
        $this->clearGuc();

        return ['club' => $club, 'user' => $user, 'season' => $season, 'TEAM' => $team->getId(), 'COACH' => $coach->getId(), 'FACILITY' => $venue->getId()];
    }
}
