<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\PriorityTier;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\User;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamLevel;
use App\Plans\PlanComposition;
use App\Service\SchedulePlanProvisioner;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\ConfirmsStrongDeletionTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[Group('integration')]
final class TeamApiTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use ConfirmsStrongDeletionTrait;
    use CreatesReferencedStructureTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private UserPasswordHasherInterface $passwordHasher;

    private Club $club;

    private User $user;

    private Season $season;

    private Sport $sport;

    private SportCategory $sportCategory;

    private PriorityTier $priorityTier;

    private KernelBrowser $client;

    /** @return iterable<string, array{int}> */
    public static function outOfRangeDailyCaps(): iterable
    {
        yield '0' => [0];
        yield '5' => [5];
        yield '99' => [99];
    }

    public function testCreateTeam(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $client->request('POST', '/api/teams', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'U11 Boys',
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
            'gender' => 'M',
            'sessionsPerWeek' => 2,
            'isActive' => true,
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(201);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertArrayHasKey('id', $data);
        self::assertSame('U11 Boys', $data['name']);
        self::assertSame('M', $data['gender']);
        self::assertSame(2, $data['sessionsPerWeek']);
        // Lot 6, PR 4 (contrat §5) : la participation vit sur la ligne du plan, `isActive` n'est plus servi.
        self::assertArrayNotHasKey('isActive', $data);
    }

    public function testTierOrderIsWritableOnCreate(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $client->request('POST', '/api/teams', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Ranked',
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
            'tierOrder' => 5,
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(201);
        self::assertSame(5, json_decode((string) $client->getResponse()->getContent(), true)['tierOrder']);
    }

    /**
     * P4-25 — deux éditeurs de la même fiche : le second ne doit pas écraser en silence.
     *
     * ⚑ `processPut` remplaçait tous les champs éditables sans regarder la colonne
     * `version`. Deux onglets, ou un cache react-query périmé de 30 s, et la seconde
     * écriture effaçait la première **sans un mot** — le premier éditeur ne l'apprend
     * jamais, le second ne sait pas qu'il a effacé quelque chose.
     *
     * ⚠ Le mécanisme Doctrine existait déjà (`#[ORM\Version]` sur 30 entités) mais n'était
     * jamais ENGAGÉ : le processeur recharge l'entité juste avant d'écrire, donc la version
     * concorde toujours au flush. Une protection présente et inerte — pire qu'absente,
     * puisqu'on croit l'avoir.
     *
     * Les trois cas vont ensemble : sans `If-Match` rien ne change (aucune écriture
     * existante ne casse), avec la version courante ça passe, avec une version périmée
     * c'est un 409 qui dit quoi faire.
     *
     * ⚠ Bearer à CHAQUE requête : le firewall est stateless, `loginUser` ne survit pas
     * d'un appel au suivant (gotcha maison, mesuré ici en 401 sur le second appel).
     */
    public function testAStaleWriterIsRefusedInsteadOfOverwritingSilently(): void
    {
        $client = $this->client;
        $team = $this->createTeam('Concurrent');

        $manager = self::getContainer()->get(JWTTokenManagerInterface::class);
        \assert($manager instanceof JWTTokenManagerInterface);
        $token = $manager->create($this->user);

        $headers = [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/ld+json',
        ];
        $uri = \sprintf('/api/teams/%s', $team->getId());
        $body = fn (string $name): string => json_encode([
            'name' => $name,
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
        ], \JSON_THROW_ON_ERROR);

        // 1. Sans If-Match : comportement inchangé. C'est ce qui permet de câbler le front
        //    écran par écran sans casser les 30 entités d'un coup.
        $client->request('PUT', $uri, [], [], $headers, $body('Premier'));
        self::assertResponseIsSuccessful('sans If-Match, une écriture doit passer comme avant');
        $stale = (int) json_decode((string) $client->getResponse()->getContent(), true)['version'];

        // 2. Avec la version courante : accepté — et la version avance.
        $client->request('PUT', $uri, [], [], [...$headers, 'HTTP_IF_MATCH' => (string) $stale], $body('Second'));
        self::assertResponseIsSuccessful('la version courante doit être acceptée');
        $fresh = (int) json_decode((string) $client->getResponse()->getContent(), true)['version'];
        self::assertGreaterThan($stale, $fresh, 'une écriture réelle doit faire avancer la version, sinon le verrou ne verrouille rien');

        // 3. Avec la version que le PREMIER éditeur avait lue : refusé. C'est exactement le
        //    scénario des deux onglets — sa page est restée sur l'ancienne version.
        $client->request('PUT', $uri, [], [], [...$headers, 'HTTP_IF_MATCH' => (string) $stale], $body('Ecrasement'));
        self::assertSame(409, $client->getResponse()->getStatusCode(), 'une version périmée doit être REFUSÉE, jamais écraser silencieusement');
        self::assertStringContainsString('Rechargez', (string) $client->getResponse()->getContent(), 'le 409 doit dire quoi faire, pas seulement qu\'il y a conflit');
    }

    public function testTierOrderIsWritableOnUpdate(): void
    {
        $client = $this->client;
        $team = $this->createTeam('Ranked');
        $client->loginUser($this->user);

        $client->request('PUT', \sprintf('/api/teams/%s', $team->getId()), [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Ranked',
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
            'tierOrder' => 2,
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        self::assertSame(2, json_decode((string) $client->getResponse()->getContent(), true)['tierOrder']);
    }

    public function testListTeams(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $this->createTeam('Team Alpha');
        $this->createTeam('Team Beta');

        $client->request('GET', '/api/teams', [], [], [
        ]);

        self::assertResponseStatusCodeSame(200);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertArrayHasKey('member', $data);
        self::assertCount(2, $data['member']);
    }

    public function testGetTeam(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $team = $this->createTeam('Test Team');

        $client->request('GET', \sprintf('/api/teams/%s', $team->getId()), [], [], [
        ]);

        self::assertResponseStatusCodeSame(200);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame($team->getId(), $data['id']);
        self::assertSame('Test Team', $data['name']);
    }

    public function testUpdateTeam(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $team = $this->createTeam('Original Name');

        $client->request('PUT', \sprintf('/api/teams/%s', $team->getId()), [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Updated Name',
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
            'gender' => 'F',
            'sessionsPerWeek' => 3,
            'isActive' => false,
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(200);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame('Updated Name', $data['name']);
        self::assertSame('F', $data['gender']);
        self::assertSame(3, $data['sessionsPerWeek']);
        // Lot 6, PR 4 (contrat §5) : `isActive` envoyé est ignoré — ni servi, ni écrit ; l'équipe participe toujours au
        // planning de saison (sa case est la ligne du plan, `PlanLinesApiTest`).
        self::assertArrayNotHasKey('isActive', $data);
        self::assertTrue((bool) $this->em->getConnection()->fetchOne(
            'SELECT l.participates FROM plan_team l JOIN schedule_plan p ON p.id = l.schedule_plan_id WHERE l.team_id = ? AND p.type = \'SEASON\'',
            [$team->getId()],
        ), 'isActive envoyé ne décoche pas l\'équipe du planning de saison');
    }

    public function testDeleteTeam(): void
    {
        $client = $this->client;

        $team = $this->createTeam('To Delete');
        $teamId = $team->getId();

        // Lot 6, PR 2 — deux requêtes (l'annonce, puis la suppression confirmée) : un vrai JWT, pas `loginUser`.
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user)];
        $client->request('DELETE', \sprintf('/api/teams/%s', $teamId) . $this->confirmQueryFor($client, 'teams', $teamId, $server), [], [], $server);

        self::assertResponseStatusCodeSame(204);

        $deleted = $this->em->getRepository(Team::class)->find($teamId);
        self::assertNull($deleted);
    }

    public function testTenantIsolation(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $otherClub = $this->createClub('Other Club');
        $otherSeason = $this->createSeason($otherClub);
        $otherSportCategory = $this->createSportCategory($otherClub, $this->sport);
        $otherTeam = new Team;
        $otherTeam->setClubId($otherClub->getId());
        $otherTeam->setSeasonId($otherSeason->getId());
        $otherTeam->setSportCategoryId($otherSportCategory->getId());
        $otherTeam->setPriorityTierId($this->priorityTier->getId());
        $otherTeam->setName('Other Club Team');
        $otherTeam->setIsActive(true);
        $this->ensureReferencedStructureOf($otherTeam);
        $this->em->persist($otherTeam);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($otherTeam->getSeasonId(), [$otherTeam->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        $ownTeam = $this->createTeam('Own Team');

        $client->request('GET', '/api/teams', [], [], [
        ]);

        self::assertResponseStatusCodeSame(200);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertArrayHasKey('member', $data);
        self::assertCount(1, $data['member']);
        self::assertSame($ownTeam->getId(), $data['member'][0]['id']);
    }

    public function testBulkReorderPersistsTierAndOrderAtomically(): void
    {
        $client = $this->client;
        $a = $this->createTeam('Alpha');
        $b = $this->createTeam('Bravo');
        $client->loginUser($this->user);

        $client->request('POST', '/api/teams/reorder', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['items' => [
            ['id' => $a->getId(), 'priorityTierId' => $this->priorityTier->getId(), 'tierOrder' => 3],
            ['id' => $b->getId(), 'priorityTierId' => $this->priorityTier->getId(), 'tierOrder' => 1],
        ]], \JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $this->em->clear();
        self::assertSame(3, $this->em->getRepository(Team::class)->find($a->getId())?->getTierOrder());
        self::assertSame(1, $this->em->getRepository(Team::class)->find($b->getId())?->getTierOrder());
    }

    public function testLevelIsWritableAndReadable(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $client->request('POST', '/api/teams', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Regional Team',
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
            'level' => 'REGIONAL',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(201);
        self::assertSame('REGIONAL', json_decode((string) $client->getResponse()->getContent(), true)['level']);
    }

    /**
     * DOC-3 (arbitré fondateur 2026-07-31) — CE TEST A CHANGÉ DE SENS. Il gardait
     * « level: null efface » ; or un PUT qui OMET `level` est indiscernable d'un PUT
     * qui l'efface (`?string` des deux côtés) : renommer une équipe par un client
     * minimal effaçait son niveau — donc son tag NIVEAU du payload solveur — en
     * silence. Nouveau contrat, aligné sur forcedVenueId/matchDay/minSessionsOverride :
     * ABSENT (ou null) = ON GARDE. Effacer un niveau par l'API devient impossible — assumé.
     */
    public function testAbsentLevelKeepsTheCurrentValueOnUpdate(): void
    {
        $client = $this->client;
        $team = $this->createTeam('Leveled');
        $team->setLevel(TeamLevel::REGIONAL);
        $this->em->flush();
        $client->loginUser($this->user);

        // Rename WITHOUT the level key — the minimal client the old contract broke.
        $client->request('PUT', \sprintf('/api/teams/%s', $team->getId()), [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Leveled Renamed',
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $this->em->clear();
        $fresh = $this->em->getRepository(Team::class)->find($team->getId());
        self::assertSame('Leveled Renamed', $fresh?->getName());
        self::assertSame(TeamLevel::REGIONAL, $fresh?->getLevel(), 'un PUT sans `level` garde le niveau — le renommage ne l\'efface plus');
        // Le témoin « une valeur EXPLICITE agit toujours » n'est pas dupliqué ici :
        // `EngagedTeamGuardTest::testAnEngagedTeamCannotChangeLevel` prouve qu'un
        // `level` explicite atteint la garde (409) — le champ n'est pas devenu inerte.
    }

    /**
     * Un client qui envoie encore le lien de saison retiré (`parentTeamId`, ENG-60) reçoit la
     * réponse normale : la clé est ignorée en silence, jamais servie en retour.
     */
    public function testARetiredSeasonLinkSentToTheApiIsIgnored(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $client->request('POST', '/api/teams', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'U13 Filles 1',
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
            'parentTeamId' => '55555555-5555-4555-8555-555555555555',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(201);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame('U13 Filles 1', $data['name']);
        self::assertArrayNotHasKey('parentTeamId', $data, 'le lien de saison n\'est plus servi');
    }

    public function testInvalidLevelIsRejected(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $client->request('POST', '/api/teams', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Bad Level',
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
            'level' => 'REGIONALE',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    /** Le plafond de séances par jour est borné à 1..4 : hors bornes, 422 avec la phrase dite, rien n'est écrit. */
    #[DataProvider('outOfRangeDailyCaps')]
    public function testADailyCapOutsideOneToFourIsRefused(int $cap): void
    {
        $team = $this->createTeam('Bornée');

        $this->putTeam($team, ['maxSessionsPerDay' => $cap]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Le nombre de séances par jour doit être compris entre 1 et 4.', $this->responseText());
        $this->em->clear();
        self::assertSame(1, self::getContainer()->get(PlanComposition::class)->socleLinesOf([$team->getId()])[$team->getId()]->getMaxSessionsPerDay());
    }

    /** Une équipe créée sans le champ s'entraîne au plus une fois par jour ; avec le champ, la valeur est écrite et relue. */
    public function testADailyCapIsOneByDefaultAndWritableOnCreate(): void
    {
        foreach ([[[], 1], [['maxSessionsPerDay' => 3], 3]] as [$extra, $expected]) {
            $this->client->request('POST', '/api/teams', [], [], $this->bearerHeaders(), json_encode([
                'name' => 'Nouvelle ' . $expected,
                'sportCategoryId' => $this->sportCategory->getId(),
                'priorityTierId' => $this->priorityTier->getId(),
                ...$extra,
            ], \JSON_THROW_ON_ERROR));

            self::assertResponseStatusCodeSame(201);
            self::assertSame($expected, json_decode((string) $this->client->getResponse()->getContent(), true)['maxSessionsPerDay'] ?? null);
        }
    }

    /** Un PUT qui ne porte pas le champ garde le plafond en place (renommer n'efface pas le réglage). */
    public function testAbsentDailyCapKeepsTheCurrentValueOnUpdate(): void
    {
        $team = $this->createTeam('Deux par jour');
        $this->putTeam($team, ['maxSessionsPerDay' => 2]);
        self::assertResponseStatusCodeSame(200);

        $this->putTeam($team, ['name' => 'Deux par jour, renommée']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, json_decode((string) $this->client->getResponse()->getContent(), true)['maxSessionsPerDay'] ?? null);
    }

    /**
     * Planning de saison en vigueur : renvoyer la MÊME valeur est accepté (un formulaire qui renvoie tout ne casse pas), et créer une
     * équipe reste libre. Rouvrir le planning puis changer la valeur : accepté. (Le refus d'un changement sous planning en vigueur est
     * prouvé par le scénario `une-equipe-s-entraine-deux-fois-le-meme-jour.feature`.).
     */
    public function testUnderAValidatedSeasonPlanTheSameValueAndACreationPassAndReopeningFreesTheCap(): void
    {
        $team = $this->createTeam('Sous socle');
        $this->putTeam($team, ['maxSessionsPerDay' => 2]);
        self::assertResponseStatusCodeSame(200);
        $plan = $this->settleSeasonPlan($this->season);

        $this->putTeam($team, ['maxSessionsPerDay' => 2]);
        self::assertResponseStatusCodeSame(200, 'même valeur sous planning en vigueur');

        $this->client->request('POST', '/api/teams', [], [], $this->bearerHeaders(), json_encode([
            'name' => 'Créée sous socle',
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
            'maxSessionsPerDay' => 2,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, 'créer une équipe reste libre');

        self::getContainer()->get(SchedulePlanProvisioner::class)->releaseSchedule($plan->getId());
        $this->putTeam($team, ['maxSessionsPerDay' => 3]);
        self::assertResponseStatusCodeSame(200, 'planning rouvert : le plafond se change');
        self::assertSame(3, json_decode((string) $this->client->getResponse()->getContent(), true)['maxSessionsPerDay'] ?? null);
    }

    /**
     * Hors planning en vigueur, baisser 2 → 1 n'est jamais refusé, même avec un doublé libre déjà placé ce jour-là dans la version
     * chargée : le doublé reste jusqu'à la génération suivante.
     */
    public function testLoweringTheCapOverAPlacedDoubleIsAccepted(): void
    {
        $team = $this->createTeam('Doublée');
        $this->putTeam($team, ['maxSessionsPerDay' => 2]);
        self::assertResponseStatusCodeSame(200);
        $schedule = (new Schedule)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setName('Chargée')->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($schedule);
        $this->em->flush();
        $this->ensureVenueRow($this->club->getId(), $this->club->getId(), $this->season->getId());
        foreach (['10:00', '18:00'] as $start) {
            $this->em->persist((new ScheduleSlotTemplate)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setScheduleId($schedule->getId())
                ->setTeamId($team->getId())->setVenueId($this->club->getId())->setDayOfWeek(1)->setStartTime(new DateTimeImmutable($start))->setDurationMinutes(90));
        }
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE schedule_plan SET lock_source_schedule_id = ? WHERE season_id = ? AND type = \'SEASON\'', [$schedule->getId(), $this->season->getId()]);

        $this->putTeam($team, ['maxSessionsPerDay' => 1]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, json_decode((string) $this->client->getResponse()->getContent(), true)['maxSessionsPerDay'] ?? null);
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->passwordHasher = $container->get('security.user_password_hasher');

        $uid = uniqid('', true);

        $this->club = new Club;
        $this->club->setName('Team Test Club');
        $this->club->setSlug('team-test-' . $uid);
        $this->club->setTimezone('Europe/Paris');
        $this->club->setLocale('fr');
        $this->club->setOnboardingCompleted(true);
        $this->club->setFfbbClubCode('TMT' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($this->club);

        $this->sport = new Sport;
        $this->sport->setName('Basketball');
        $this->sport->setSlug('bball-' . $uid);
        $this->sport->setIsActive(true);
        $this->em->persist($this->sport);

        $this->user = new User;
        $this->user->setEmail('team' . $uid . '@test.com');
        $this->user->setFirstName('Team');
        $this->user->setLastName('Tester');
        $this->user->setPasswordHash($this->passwordHasher->hashPassword($this->user, 'pass'));
        $this->em->persist($this->user);

        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());

        $cu = new ClubUser;
        $cu->setClubId($this->club->getId());
        $cu->setUserId($this->user->getId());
        $cu->setRole('admin');
        $cu->setIsActive(true);
        $this->em->persist($cu);

        $this->season = new Season;
        $this->season->setClubId($this->club->getId());
        $this->season->setName('2025-2026');
        $this->season->setStartDate(new DateTimeImmutable('2025-09-01'));
        $this->season->setEndDate(new DateTimeImmutable('2026-06-30'));
        $this->season->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);

        $this->sportCategory = new SportCategory;
        $this->sportCategory->setClubId($this->club->getId());
        $this->sportCategory->setSportId($this->sport->getId());
        $this->sportCategory->setName('U11');
        $this->sportCategory->setIsCustom(false);
        $this->sportCategory->setSortOrder(0);
        $this->em->persist($this->sportCategory);

        $existing = $this->em->getRepository(PriorityTier::class)->find(1);
        if ($existing instanceof PriorityTier) {
            $this->priorityTier = $existing;
        } else {
            $this->priorityTier = new PriorityTier;
            $this->priorityTier->setId(1);
            $this->priorityTier->setLabel('S');
            $this->priorityTier->setName('Senior');
            $this->priorityTier->setColor('#FF0000');
            $this->priorityTier->setOrToolsWeight(100);
            $this->priorityTier->setDefaultMinSessions(2);
            $this->em->persist($this->priorityTier);
        }

        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());
    }

    private function createClub(string $name = 'Test Club'): Club
    {
        $club = new Club;
        $club->setName($name . ' ' . uniqid());
        $club->setSlug('test-club-' . uniqid());
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);

        $this->em->persist($club);
        $this->em->flush();

        return $club;
    }

    private function createUser(): User
    {
        $user = new User;
        $user->setEmail('test-' . uniqid() . '@example.com');
        $user->setFirstName('Test');
        $user->setLastName('User');
        $user->setPasswordHash($this->passwordHasher->hashPassword($user, 'Password123!'));

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function createClubUser(Club $club, User $user): void
    {
        $this->scopeGucToClub($club->getId());
        $clubUser = new ClubUser;
        $clubUser->setClubId($club->getId());
        $clubUser->setUserId($user->getId());
        $clubUser->setRole('admin');
        $clubUser->setIsActive(true);

        $this->ensureReferencedStructureOf($clubUser);

        $this->em->persist($clubUser);
        $this->em->flush();
    }

    private function createSeason(Club $club): Season
    {
        $this->scopeGucToClub($club->getId());
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName('2025-2026');
        $season->setStartDate(new DateTimeImmutable('2025-09-01'));
        $season->setEndDate(new DateTimeImmutable('2026-06-30'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);

        $this->em->persist($season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());

        return $season;
    }

    private function createSport(): Sport
    {
        $sport = new Sport;
        $sport->setName('Basketball');
        $sport->setSlug('basketball-' . uniqid());
        $sport->setIsActive(true);

        $this->ensureReferencedStructureOf($sport);

        $this->em->persist($sport);
        $this->em->flush();

        return $sport;
    }

    private function createSportCategory(Club $club, Sport $sport): SportCategory
    {
        $this->scopeGucToClub($club->getId());
        $category = new SportCategory;
        $category->setClubId($club->getId());
        $category->setSportId($sport->getId());
        $category->setName('U11');
        $category->setIsCustom(false);
        $category->setSortOrder(0);

        $this->ensureReferencedStructureOf($category);

        $this->em->persist($category);
        $this->em->flush();

        return $category;
    }

    private function createPriorityTier(): PriorityTier
    {
        $existing = $this->em->getRepository(PriorityTier::class)->find(1);
        if ($existing instanceof PriorityTier) {
            return $existing;
        }

        $tier = new PriorityTier;
        $tier->setId(1);
        $tier->setLabel('S');
        $tier->setName('Senior');
        $tier->setColor('#FF0000');
        $tier->setOrToolsWeight(100);
        $tier->setDefaultMinSessions(2);

        $this->ensureReferencedStructureOf($tier);

        $this->em->persist($tier);
        $this->em->flush();

        return $tier;
    }

    /**
     * PUT minimal d'une équipe, plus les champs donnés.
     *
     * @param array<string, mixed> $extra
     */
    private function putTeam(Team $team, array $extra): void
    {
        $this->client->request('PUT', \sprintf('/api/teams/%s', $team->getId()), [], [], $this->bearerHeaders(), json_encode([
            'name' => $team->getName(),
            'sportCategoryId' => $this->sportCategory->getId(),
            'priorityTierId' => $this->priorityTier->getId(),
            ...$extra,
        ], \JSON_THROW_ON_ERROR));
    }

    /**
     * ⚠ Bearer à CHAQUE requête : le firewall est stateless, `loginUser` ne survit pas d'un appel au suivant.
     *
     * @return array<string, string>
     */
    private function bearerHeaders(): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user),
            'CONTENT_TYPE' => 'application/ld+json',
        ];
    }

    /** Le corps de la réponse, lettres accentuées en clair (pour chercher une phrase dans les violations). */
    private function responseText(): string
    {
        return json_encode(json_decode((string) $this->client->getResponse()->getContent(), true), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    private function createTeam(string $name): Team
    {
        $this->scopeGucToClub($this->club->getId());
        $team = new Team;
        $team->setClubId($this->club->getId());
        $team->setSeasonId($this->season->getId());
        $team->setSportCategoryId($this->sportCategory->getId());
        $team->setPriorityTierId($this->priorityTier->getId());
        $team->setName($name);
        $team->setIsActive(true);

        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        return $team;
    }
}
