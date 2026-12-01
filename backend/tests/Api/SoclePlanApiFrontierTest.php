<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Schedule;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Service\SchedulePlanProvisioner;
use App\Service\SeasonResolver;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 6, PR 8c, ligne 36 du plan) : le planning de saison se lit et s'écrit avec l'identifiant de son plan,
 * comme tout planning ; « plan nul » n'existe plus à l'API. Sur chaque route qui traduisait `schedulePlanId: null` en
 * planning de saison — grille, occupations, réservations une à une et d'un groupe, groupes mutualisés et leurs membres,
 * passerelles, règles de bien-être, règle de trajet, budget des séances seules :
 *  - écrire puis relire avec l'identifiant du plan de saison range la ligne sur ce plan et la rend avec cet identifiant ;
 *  - un `schedulePlanId` nul ou absent est refusé 422 « Le planning visé est obligatoire. », et rien n'est écrit ;
 *  - le plan d'un autre club est refusé comme un plan inconnu (même statut, même corps), et rien n'est écrit dans
 *    aucun des deux clubs ; la même requête avec le plan du club passe (témoin).
 * La version d'un planning de saison rend le vrai identifiant de son plan.
 *
 * NR d'axe *tenant isolation* et *planning lifecycle*, bloquant. Jumeaux cités, même refus sur d'autres routes : les
 * règles et passerelles d'un planning, {@see PlanRulesApiTest} ; les lignes d'un planning, {@see PlanLinesApiTest}.
 * Le décor passe par l'API (le geste du gestionnaire) ; la lecture en base n'est qu'un pointage.
 */
#[Group('integration')]
final class SoclePlanApiFrontierTest extends WebTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private const string PLAN_REQUIRED = 'Le planning visé est obligatoire.';

    /** Les tables des familles écrites par ces routes. */
    private const array TABLES = ['venue_training_slot', 'venue_occupancy', 'reservation', 'shared_training_block', 'shared_training_block_team', 'implicit_rule_setting', 'team_link'];

    /** Le plan inconnu : un identifiant de forme valide qu'aucun club ne porte. */
    private const string UNKNOWN_PLAN = '00000000-0000-4000-8000-0000000000c8';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private Season $season;

    private User $user;

    private Team $teamA;

    private Team $teamB;

    private Venue $venue;

    private Club $otherClub;

    private Season $otherSeason;

    private string $seasonPlan;

    private string $otherPlanId;

    private ?string $blockId = null;

    /**
     * Les routes d'écriture : [méthode, chemin, corps]. `{venue}`, `{teamA}`, `{teamB}`, `{block}` sont remplacés par
     * le décor ; le plan visé est ajouté au corps (ou à la requête pour un `DELETE`).
     *
     * @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>|null}>
     */
    public static function writeRoutes(): iterable
    {
        yield 'grille' => ['POST', '/api/venue_training_slots', ['venueId' => '{venue}', 'dayOfWeek' => 2, 'startTime' => '18:00', 'durationMinutes' => 90, 'capacity' => 1]];
        yield 'occupation' => ['POST', '/api/venue_occupancies', ['venueId' => '{venue}', 'dayOfWeek' => 3, 'startTime' => '14:00', 'durationMinutes' => 60, 'label' => 'École']];
        yield 'réservation' => ['POST', '/api/reservations', ['teamId' => '{teamA}', 'venueId' => '{venue}', 'dayOfWeek' => 4, 'startTime' => '18:00', 'durationMinutes' => 90]];
        yield 'réservation d\'un groupe' => ['POST', '/api/reservations/group', ['sharedTrainingBlockId' => '{block}', 'venueId' => '{venue}', 'dayOfWeek' => 5, 'startTime' => '18:00', 'durationMinutes' => 90]];
        yield 'groupe mutualisé' => ['POST', '/api/shared_training_blocks', ['teamIds' => ['{teamA}', '{teamB}'], 'commonSessions' => 1]];
        yield 'passerelle' => ['POST', '/api/team_links', ['teamAId' => '{teamA}', 'teamBId' => '{teamB}', 'linkType' => 'NOT_SIMULTANEOUS']];
        yield 'règle de bien-être' => ['PUT', '/api/implicit_rule_settings/coachRestDay', ['intensity' => 'PREFERRED', 'minRestDays' => 3]];
        yield 'règle de trajet' => ['PUT', '/api/venue_travel_rule_settings/travelTime', ['intensity' => 'HARD']];
        yield 'règle de bien-être remise au défaut' => ['DELETE', '/api/implicit_rule_settings/coachRestDay', null];
    }

    /**
     * Les routes de lecture : le plan visé va dans `?schedulePlanId=`.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function readRoutes(): iterable
    {
        yield 'grille' => ['/api/venue_training_slots'];
        yield 'occupations' => ['/api/venue_occupancies'];
        yield 'réservations' => ['/api/reservations'];
        yield 'règles de bien-être' => ['/api/implicit_rule_settings'];
        yield 'règle de trajet' => ['/api/venue_travel_rule_settings/travelTime'];
        yield 'budget des séances seules' => ['/api/team_solo_budgets'];
    }

    /** Écrire le planning de saison avec l'identifiant de son plan le range sur ce plan, et le relire rend cet identifiant. */
    public function testTheSeasonPlanIsWrittenAndReadWithTheIdOfItsPlan(): void
    {
        $plan = $this->seasonPlanId();
        $ids = $this->writeTheSocleThroughTheApi($plan);

        foreach (self::TABLES as $table) {
            $plans = $this->em->getConnection()->fetchFirstColumn(\sprintf('SELECT DISTINCT COALESCE(schedule_plan_id::text, \'nul\') FROM %s WHERE season_id = ?', $table), [$this->season->getId()]);
            self::assertSame([$plan], $plans, \sprintf('%s : la ligne écrite avec le plan de saison est rangée sur lui', $table));
        }

        foreach (['venue_training_slots' => $ids['slot'], 'venue_occupancies' => $ids['occupancy'], 'reservations' => $ids['reservation'], 'shared_training_blocks' => $ids['block']] as $route => $id) {
            $row = $this->memberOf('/api/' . $route . '?schedulePlanId=' . $plan, $id);
            self::assertSame($plan, $row['schedulePlanId'] ?? null, \sprintf('%s : une ligne du planning de saison se lit avec l\'identifiant de son plan', $route));
        }
        $block = $this->memberOf('/api/shared_training_blocks?schedulePlanId=' . $plan, $ids['block']);
        self::assertCount(2, \is_array($block['teamIds'] ?? null) ? $block['teamIds'] : [], 'le groupe se lit avec ses deux membres');

        $this->get('/api/implicit_rule_settings?schedulePlanId=' . $plan);
        $rules = $this->decode()['member'] ?? [];
        self::assertIsArray($rules);
        $coachRest = array_values(array_filter($rules, static fn (mixed $rule): bool => \is_array($rule) && 'coachRestDay' === ($rule['ruleKey'] ?? null)));
        self::assertSame(['PREFERRED', false], [$coachRest[0]['intensity'] ?? null, $coachRest[0]['isDefault'] ?? null], 'la règle de bien-être se relit sur le plan de saison');

        $this->get('/api/venue_travel_rule_settings/travelTime?schedulePlanId=' . $plan);
        self::assertSame(['HARD', false], [$this->decode()['intensity'] ?? null, $this->decode()['isDefault'] ?? null], 'la règle de trajet se relit sur le plan de saison');

        $this->get('/api/team_solo_budgets?schedulePlanId=' . $plan);
        self::assertResponseStatusCodeSame(200);
        $budgets = $this->decode()['member'] ?? [];
        self::assertIsArray($budgets);
        self::assertNotEmpty($budgets, 'témoin : le budget des séances seules sert les équipes du planning de saison');
        self::assertSame([$plan], array_values(array_unique(array_map(static fn (mixed $b): mixed => \is_array($b) ? ($b['schedulePlanId'] ?? null) : null, $budgets))), 'le budget se lit avec l\'identifiant du plan de saison');
    }

    /**
     * Un plan nul ou absent est refusé 422 « Le planning visé est obligatoire. », et rien n'est écrit.
     *
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('writeRoutes')]
    public function testAWriteWithoutAPlanIsRefused(string $method, string $path, ?array $body): void
    {
        $body = $this->resolve($body);
        $before = $this->fingerprint($this->club);

        $variants = null === $body ? ['absent' => null] : ['nul' => [...$body, 'schedulePlanId' => null], 'absent' => $body];
        foreach ($variants as $variant => $sent) {
            $this->send($method, $path, $sent);
            self::assertSame(422, $this->client->getResponse()->getStatusCode(), \sprintf('%s %s, plan %s : refusé 422 — %s', $method, $path, $variant, $this->client->getResponse()->getContent()));
            $this->assertBodySays(self::PLAN_REQUIRED, \sprintf('%s %s, plan %s', $method, $path, $variant));
        }

        self::assertSame($before, $this->fingerprint($this->club), 'rien n\'est écrit');
    }

    /**
     * Le plan d'un autre club est refusé comme un plan inconnu, sans rien écrire dans aucun des deux clubs ; la même
     * requête avec le plan de saison du club passe.
     *
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('writeRoutes')]
    public function testAWriteOnAPlanOfAnotherClubIsRefusedLikeAnUnknownPlan(string $method, string $path, ?array $body): void
    {
        $body = $this->resolve($body);
        $ours = $this->fingerprint($this->club);
        $theirs = $this->fingerprint($this->otherClub);

        $this->send($method, $path, $body, $this->otherSeasonPlanId());
        $foreign = $this->answerWithoutTrace();
        $this->send($method, $path, $body, self::UNKNOWN_PLAN);
        $unknown = $this->answerWithoutTrace();

        self::assertContains($foreign[0], [404, 422], \sprintf('%s %s : le plan d\'un autre club est refusé', $method, $path));
        self::assertSame($unknown, $foreign, \sprintf('%s %s : même statut, même corps qu\'un plan inconnu', $method, $path));
        self::assertSame($ours, $this->fingerprint($this->club), 'rien n\'est écrit chez nous');
        self::assertSame($theirs, $this->fingerprint($this->otherClub), 'rien n\'est écrit chez l\'autre club');

        if ('DELETE' === $method) {
            $this->send('PUT', $path, ['intensity' => 'PREFERRED', 'minRestDays' => 3], $this->seasonPlanId());
            self::assertResponseIsSuccessful('témoin : la règle est d\'abord réglée');
        }
        $this->send($method, $path, $body, $this->seasonPlanId());
        self::assertResponseIsSuccessful(\sprintf('témoin : %s %s passe avec le plan de saison du club — %s', $method, $path, $this->client->getResponse()->getContent()));
    }

    /** Lire sans plan est refusé 422 « Le planning visé est obligatoire. » ; lire le plan d'un autre club est refusé comme un plan inconnu. */
    #[DataProvider('readRoutes')]
    public function testAReadWithoutAPlanOrOnAPlanOfAnotherClubIsRefused(string $path): void
    {
        $this->get($path);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), \sprintf('%s sans plan : refusé 422 — %s', $path, $this->client->getResponse()->getContent()));
        $this->assertBodySays(self::PLAN_REQUIRED, $path . ' sans plan');

        $this->get($path . '?schedulePlanId=' . $this->otherSeasonPlanId());
        $foreign = $this->answerWithoutTrace();
        $this->get($path . '?schedulePlanId=' . self::UNKNOWN_PLAN);
        $unknown = $this->answerWithoutTrace();
        self::assertContains($foreign[0], [404, 422], $path . ' : le plan d\'un autre club est refusé, jamais servi vide');
        self::assertSame($unknown, $foreign, $path . ' : même statut, même corps qu\'un plan inconnu');

        $this->get($path . '?schedulePlanId=' . $this->seasonPlanId());
        self::assertResponseStatusCodeSame(200, 'témoin : la lecture du plan de saison du club passe');
    }

    public function testASocleVersionReadsTheRealIdOfItsPlan(): void
    {
        $this->scopeGucToClub($this->club->getId());
        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);
        $version = (new Schedule)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setName('V')->setStatus(ScheduleStatus::COMPLETED)->setSchedulePlanId($this->seasonPlanId());
        $this->em->persist($version);
        $provisioner->linkSchedule($version);
        $this->em->flush();

        $this->get('/api/schedules/' . $version->getId());

        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->seasonPlanId(), $this->decode()['schedulePlanId'] ?? null, 'la version du socle rend le vrai identifiant de son plan');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $this->club = (new Club)->setName('Frontière ' . $uid)->setSlug('frontiere-' . $uid)->setTimezone('Europe/Paris')
            ->setLocale('fr')->setOnboardingCompleted(true)->setFfbbClubCode(strtoupper(substr(md5($uid), 0, 3)) . strtoupper(substr(md5($uid), 3, 10)));
        $this->em->persist($this->club);
        $this->user = (new User)->setEmail('frontiere' . $uid . '@test.com')->setFirstName('F')->setLastName('Rontière');
        $this->user->setPasswordHash($hasher->hashPassword($this->user, 'pass'));
        $this->em->persist($this->user);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());
        $this->em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($this->user->getId())->setRole('admin')->setIsActive(true));
        $startYear = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $this->season = (new Season)->setClubId($this->club->getId())->setName((string) $startYear)
            ->setStartDate(new DateTimeImmutable($startYear . '-08-01'))->setEndDate(new DateTimeImmutable(($startYear + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($this->season);
        $this->em->flush();
        $this->seasonPlan = SeasonPlanOf::id(self::getContainer(), $this->season->getId());

        $this->teamA = $this->createTeam('U11F1');
        $this->teamB = $this->createTeam('U11F2');
        $this->venue = $this->newVenue($this->club->getId(), $this->season->getId(), 'Gymnase Nord');
        $this->venue->setCanSplit(true);
        $this->em->persist($this->venue);
        $this->em->flush();

        // L'autre club, sa saison et son plan de saison : la cible d'un identifiant forgé.
        $this->otherClub = (new Club)->setName('Voisin ' . $uid)->setSlug('voisin-' . $uid)->setTimezone('Europe/Paris')
            ->setLocale('fr')->setOnboardingCompleted(true)->setFfbbClubCode(strtoupper(substr(md5('v' . $uid), 0, 3)) . strtoupper(substr(md5('v' . $uid), 3, 10)));
        $this->em->persist($this->otherClub);
        $this->em->flush();
        $this->scopeGucToClub($this->otherClub->getId());
        $this->otherSeason = (new Season)->setClubId($this->otherClub->getId())->setName((string) $startYear)
            ->setStartDate(new DateTimeImmutable($startYear . '-08-01'))->setEndDate(new DateTimeImmutable(($startYear + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($this->otherSeason);
        $this->em->flush();
        $this->otherPlanId = SeasonPlanOf::id(self::getContainer(), $this->otherSeason->getId());
        $this->scopeGucToClub($this->club->getId());
        // Une requête réelle part d'une unité de travail vide : le plan de l'autre club, chargé par ce décor, ne doit pas
        // être servi depuis la mémoire à la première requête (qui partage ce conteneur), à travers le filtre du club.
        $this->em->clear();
    }

    /**
     * Le planning de saison saisi comme le gestionnaire le saisit, avec l'identifiant de son plan : un créneau, une
     * occupation, une réservation, un groupe mutualisé de deux équipes et sa réservation, une passerelle, une règle de
     * bien-être, la règle de trajet.
     *
     * @return array{slot: string, occupancy: string, reservation: string, block: string}
     */
    private function writeTheSocleThroughTheApi(string $plan): array
    {
        $ids = [
            'slot' => $this->post('/api/venue_training_slots', ['venueId' => $this->venue->getId(), 'dayOfWeek' => 2, 'startTime' => '18:00', 'durationMinutes' => 90, 'capacity' => 1, 'schedulePlanId' => $plan]),
            'occupancy' => $this->post('/api/venue_occupancies', ['venueId' => $this->venue->getId(), 'dayOfWeek' => 3, 'startTime' => '14:00', 'durationMinutes' => 60, 'label' => 'École', 'schedulePlanId' => $plan]),
            'reservation' => $this->post('/api/reservations', ['teamId' => $this->teamA->getId(), 'venueId' => $this->venue->getId(), 'dayOfWeek' => 4, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => $plan]),
            'block' => $this->post('/api/shared_training_blocks', ['teamIds' => [$this->teamA->getId(), $this->teamB->getId()], 'commonSessions' => 1, 'schedulePlanId' => $plan]),
        ];
        $this->send('POST', '/api/reservations/group', ['sharedTrainingBlockId' => $ids['block'], 'venueId' => $this->venue->getId(), 'dayOfWeek' => 5, 'startTime' => '18:00', 'durationMinutes' => 90], $plan);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->send('POST', '/api/team_links', ['teamAId' => $this->teamA->getId(), 'teamBId' => $this->teamB->getId(), 'linkType' => 'NOT_SIMULTANEOUS'], $plan);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->send('PUT', '/api/implicit_rule_settings/coachRestDay', ['intensity' => 'PREFERRED', 'minRestDays' => 3], $plan);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->send('PUT', '/api/venue_travel_rule_settings/travelTime', ['intensity' => 'HARD'], $plan);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->em->clear();

        return $ids;
    }

    /**
     * Envoie une écriture ; `$plan` va dans le corps (ou dans `?schedulePlanId=` pour un `DELETE`), et rien n'est
     * ajouté quand il est nul.
     *
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, string $path, ?array $body, ?string $plan = null): void
    {
        if ('DELETE' === $method) {
            $this->client->request('DELETE', $path . (null === $plan ? '' : '?schedulePlanId=' . $plan), [], [], $this->headers());

            return;
        }
        $payload = null === $plan ? ($body ?? []) : [...($body ?? []), 'schedulePlanId' => $plan];
        $this->client->request($method, $path, [], [], $this->headers(), json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    /**
     * Le corps d'une route, ses repères remplacés par le décor ; `{block}` crée le groupe mutualisé sur le plan de saison.
     *
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>|null
     */
    private function resolve(?array $body): ?array
    {
        if (null === $body) {
            return null;
        }
        $values = ['{venue}' => $this->venue->getId(), '{teamA}' => $this->teamA->getId(), '{teamB}' => $this->teamB->getId()];
        if (str_contains((string) json_encode($body), '{block}')) {
            $this->blockId ??= $this->post('/api/shared_training_blocks', ['teamIds' => [$this->teamA->getId(), $this->teamB->getId()], 'commonSessions' => 1, 'schedulePlanId' => $this->seasonPlanId()]);
            $values['{block}'] = $this->blockId;
        }
        $resolved = json_decode(strtr((string) json_encode($body, \JSON_THROW_ON_ERROR), $values), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($resolved);

        /* @var array<string, mixed> $resolved */
        return $resolved;
    }

    /**
     * L'empreinte des familles d'un club, table par table, lue sous son propre contexte (RLS).
     *
     * @return array<string, string>
     */
    private function fingerprint(Club $club): array
    {
        $season = $club === $this->club ? $this->season : $this->otherSeason;
        $this->scopeGucToClub($club->getId());
        $prints = [];
        foreach (self::TABLES as $table) {
            $print = $this->em->getConnection()->fetchOne(\sprintf('SELECT md5(COALESCE(string_agg(t::text, \',\' ORDER BY t::text), \'\')) FROM %s t WHERE t.season_id = ?', $table), [$season->getId()]);
            $prints[$table] = \is_string($print) ? $print : '';
        }
        $this->scopeGucToClub($this->club->getId());

        return $prints;
    }

    /** Le message figure dans le corps de la réponse, quelle que soit sa forme (violation, `detail`, `error`). */
    private function assertBodySays(string $message, string $context): void
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertStringContainsString($message, (string) json_encode($decoded, \JSON_UNESCAPED_UNICODE), $context . ' : la réponse nomme la cause');
    }

    /**
     * Statut et corps de la dernière réponse, sans la pile d'appels que l'environnement de test ajoute aux erreurs.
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

    private function otherSeasonPlanId(): string
    {
        return $this->otherPlanId;
    }

    /** @param array<string, mixed> $body */
    private function post(string $route, array $body): string
    {
        $this->client->request('POST', $route, [], [], $this->headers(), json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, $route . ' : ' . $this->client->getResponse()->getContent());
        $id = $this->decode()['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /** @return array<string, mixed> la ligne `$id` de la liste servie par `$route` */
    private function memberOf(string $route, string $id): array
    {
        $this->get($route);
        self::assertResponseStatusCodeSame(200);
        $members = $this->decode()['member'] ?? [];
        self::assertIsArray($members);
        foreach ($members as $member) {
            if (\is_array($member) && $id === ($member['id'] ?? null)) {
                /* @var array<string, mixed> $member */
                return $member;
            }
        }
        self::fail(\sprintf('%s : la ligne %s figure dans la liste du planning de saison', $route, $id));
    }

    private function get(string $route): void
    {
        $this->client->request('GET', $route, [], [], $this->headers());
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/ld+json',
        ];
    }

    /** @return array<string, mixed> */
    private function decode(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $data;
    }

    /** Le plan de saison du club, lu une fois au décor : un refus servi plus tôt peut avoir fermé l'unité de travail. */
    private function seasonPlanId(): string
    {
        return $this->seasonPlan;
    }

    private function createTeam(string $name): Team
    {
        $sport = $this->em->getRepository(Sport::class)->findOneBy(['isActive' => true]);
        if (!$sport instanceof Sport) {
            $uid = uniqid('', true);
            $sport = (new Sport)->setName('Basket ' . $uid)->setSlug('basket-' . $uid)->setIsActive(true);
            $this->em->persist($sport);
        }
        $category = (new SportCategory)->setClubId($this->club->getId())->setSportId($sport->getId())->setName('U11-' . uniqid('', true));
        $this->em->persist($category);
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSportCategoryId($category->getId())
            ->setPriorityTierId(3)->setName($name)->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        return $team;
    }
}
