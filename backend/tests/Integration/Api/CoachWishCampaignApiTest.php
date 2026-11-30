<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Coach;
use App\Entity\CoachWish;
use App\Entity\CoachWishCampaign;
use App\Entity\CoachWishToken;
use App\Entity\SchedulePlan;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\SchedulePlanType;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Tests\ConfirmsStrongDeletionTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Campagne de collecte (feature #10, lot C2) : l'API management (SEC-07) crée une campagne
 * par période, synchronise UN token par coach du périmètre (jamais supprimé), reflète le
 * périmètre COURANT dans ses compteurs, et à la suppression tue les tokens sans toucher la
 * todo-list C1 (les CoachWish survivent).
 */
#[Group('phase1')]
final class CoachWishCampaignApiTest extends WebTestCase
{
    use ConfirmsStrongDeletionTrait;
    use CreatesPeopleAndPlacesTrait {
        newCoach as private newPersonCoach;
    }
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private Season $season;

    private string $jwt;

    /** Vacances mère, fenêtre lun 2026-02-16 → dim 2026-03-01 (2 semaines). */
    private CalendarEntry $mother;

    private Team $teamA;

    private Team $teamB;

    private Coach $coachA;

    private Coach $coachB;

    public function testResourceExposesTeamsCandidatesAndOpenState(): void
    {
        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(201);

        self::assertTrue($body['open']);
        self::assertSame([$this->teamA->getId()], $body['coaches'][0]['teamIds']);
        self::assertSame([[
            'teamId' => $this->teamA->getId(),
            'recipientCoachId' => $this->coachA->getId(),
            'candidates' => [['coachId' => $this->coachA->getId(), 'firstName' => 'Maxime', 'lastName' => 'Durand']],
        ]], $body['teams']);
    }

    public function testAClosedCampaignSaysSo(): void
    {
        $created = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        $this->scopeGucToClub($this->club->getId());
        $campaign = $this->em->getRepository(CoachWishCampaign::class)->find($created['id']);
        self::assertInstanceOf(CoachWishCampaign::class, $campaign);
        $campaign->setDeadline(new DateTimeImmutable('2020-01-06'));
        $this->em->flush();

        $this->client->request('GET', '/api/coach_wish_campaigns/' . $created['id'], [], [], $this->headers());
        self::assertFalse(json_decode((string) $this->client->getResponse()->getContent(), true)['open']);
    }

    public function testASecondMainGetsNoTokenAtCreationAndAnAssistantNever(): void
    {
        $julie = $this->newCoach('Julie', 'Petit');
        $benoit = $this->newCoach('Benoît', 'Roux');
        $this->em->flush();
        $this->addLink($this->teamA, $julie, TeamCoachRole::MAIN, '+1 day');
        $this->addLink($this->teamA, $benoit, TeamCoachRole::ASSISTANT, '+1 day');
        $this->backdateLinkOf($this->coachA);

        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(201);

        self::assertSame([$this->coachA->getId()], array_column($body['coaches'], 'coachId'), 'un seul destinataire par équipe');
        self::assertSame(1, $body['totalCoachCount']);
        self::assertCount(1, $this->em->getRepository(CoachWishToken::class)->findBy(['campaignId' => $body['id']]));
    }

    public function testLinkingAMainToATeamWithoutOneServesHimAtOnce(): void
    {
        $orphan = $this->newTeam('U9');
        $this->em->flush();
        $body = $this->post($this->payload(['teamIds' => [$orphan->getId()]]));
        self::assertResponseStatusCodeSame(201);
        self::assertSame(0, $body['totalCoachCount']);

        $this->client->request('POST', '/api/team_coaches', [], [], $this->headers(), json_encode(['teamId' => $orphan->getId(), 'coachId' => $this->coachB->getId(), 'role' => 'MAIN'], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        self::assertSame([$orphan->getId()], $this->coachRow($body['id'], $this->coachB)['teamIds'] ?? null, 'lié après l\'ouverture : son jeton naît sans autre geste');
    }

    public function testRemovingTheRecipientsLinkFallsBackToTheNextMain(): void
    {
        $julie = $this->newCoach('Julie', 'Petit');
        $this->em->flush();
        $this->addLink($this->teamA, $julie, TeamCoachRole::MAIN, '+1 day');
        $this->backdateLinkOf($this->coachA);
        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));

        $link = $this->em->getRepository(TeamCoach::class)->findOneBy(['teamId' => $this->teamA->getId(), 'coachId' => $this->coachA->getId()]);
        self::assertInstanceOf(TeamCoach::class, $link);
        $this->client->request('DELETE', '/api/team_coaches/' . $link->getId(), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        self::assertSame([$this->teamA->getId()], $this->coachRow($body['id'], $julie)['teamIds'] ?? null, 'le suivant répond désormais');
        self::assertNull($this->coachRow($body['id'], $this->coachA), 'l\'ancien sort de la liste');
    }

    public function testDeletingTheRecipientCoachServesTheNextMain(): void
    {
        $julie = $this->newCoach('Julie', 'Petit');
        $this->em->flush();
        $this->addLink($this->teamA, $julie, TeamCoachRole::MAIN, '+1 day');
        $this->backdateLinkOf($this->coachA);
        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        $tokensOf = fn (): int => (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM coach_wish_token WHERE coach_id = ?', [$this->coachA->getId()]);
        self::assertSame(1, $tokensOf(), 'témoin : le coach destinataire a son jeton de doléance');

        $this->client->request('DELETE', '/api/coaches/' . $this->coachA->getId() . $this->confirmQueryFor($this->client, 'coaches', $this->coachA->getId(), $this->headers()), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        self::assertSame(0, $tokensOf(), 'lot 6, PR 3 : le jeton du coach supprimé part avec lui (clé composée en cascade)');
        self::assertSame([$this->teamA->getId()], $this->coachRow($body['id'], $julie)['teamIds'] ?? null);
    }

    public function testPostCreatesCampaignAndOneTokenPerCoachOfRetainedTeams(): void
    {
        // teamA (coachA) retenue ; teamB (coachB) NON → un seul token, celui de coachA.
        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(201);
        self::assertCount(1, $body['coaches']);
        self::assertSame($this->coachA->getId(), $body['coaches'][0]['coachId']);
        self::assertSame('Maxime', $body['coaches'][0]['firstName']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $body['coaches'][0]['token'], 'token 64 hex en clair');
        self::assertNull($body['coaches'][0]['respondedAt']);
        self::assertSame(1, $body['totalCoachCount']);
        self::assertSame(0, $body['respondedCoachCount']);
        self::assertSame(0, $body['openWishCount']);

        // Un vrai token en base, unique (campagne, coach).
        $this->scopeGucToClub($this->club->getId());
        $tokens = $this->em->getRepository(CoachWishToken::class)->findBy(['campaignId' => $body['id']]);
        self::assertCount(1, $tokens);
    }

    public function testDuplicateCampaignForSamePeriodIsRejectedWith422(): void
    {
        $this->post($this->payload());
        self::assertResponseStatusCodeSame(201);
        $this->post($this->payload());
        self::assertResponseStatusCodeSame(422);
        // P4-126 — le motif voyage jusque dans le corps (un 422 muet rendrait `violations: []`).
        self::assertStringContainsString('Une collecte existe déjà pour cette période — modifiez-la.', (string) $this->client->getResponse()->getContent());
    }

    public function testCampaignOnANonHolidayPeriodIsRejectedWith422(): void
    {
        $closure = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::CLOSURE)->setTitle('Fermeture')
            ->setStartDate(new DateTimeImmutable('2026-02-16'))->setEndDate(new DateTimeImmutable('2026-02-22'));
        $this->em->persist($closure);
        $this->em->flush();

        $this->post($this->payload(['calendarEntryId' => $closure->getId()]));
        self::assertResponseStatusCodeSame(422);
    }

    public function testWeekOutsideTheHolidayWindowIsRejectedWith422(): void
    {
        $this->post($this->payload(['weeks' => ['2026-03-30']])); // lundi bien après la fenêtre
        self::assertResponseStatusCodeSame(422);
    }

    public function testCampaignRefusedWhenThePeriodHasNoPlanning(): void
    {
        // P2-63 PR 4 (Q8, fondateur 2026-10-09) — « la demande de doléance doit se faire avec
        // un planning en cours ». Sans AUCUN planning sur la période, la création est refusée.
        $bare = $this->holidayMother('2026-04-06', '2026-04-12'); // aucun plan matérialisé
        $this->post($this->payload(['calendarEntryId' => $bare->getId(), 'weeks' => ['2026-04-06'], 'teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('pas encore de planning de vacances', (string) $this->client->getResponse()->getContent());
    }

    public function testAWeekNotCoveredByAnyPlanningIsRejectedWith422(): void
    {
        // Période de 2 semaines dont SEULE la première est planifiée : choisir aussi la seconde
        // (fenêtre OK, mais sans planning) est refusé — les semaines dérivent des plannings.
        $period = $this->holidayMother('2026-04-06', '2026-04-19'); // lundis 04-06 et 04-13
        $this->seedWeekPlan($period, '2026-04-06', '2026-04-12'); // seule la semaine 1 est planifiée

        $this->post($this->payload(['calendarEntryId' => $period->getId(), 'weeks' => ['2026-04-06', '2026-04-13'], 'teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('pas encore de planning de vacances', (string) $this->client->getResponse()->getContent());

        // La semaine PLANIFIÉE seule passe.
        $this->post($this->payload(['calendarEntryId' => $period->getId(), 'weeks' => ['2026-04-06'], 'teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(201);
    }

    public function testExistingCampaignRemainsReadableRegardlessOfPlanning(): void
    {
        // D-f (fondateur 2026-10-09 : « on ne touche pas aux collectes existantes ») — une
        // campagne déjà en base, portant une semaine qu'aucun planning ne couvre, reste
        // LISIBLE telle quelle (compat lecture seule) ; seule l'écriture passe au régime dérivé.
        $this->scopeGucToClub($this->club->getId());
        $legacy = (new CoachWishCampaign)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setCalendarEntryId($this->mother->getId())->setDeadline(new DateTimeImmutable('2027-06-30'))
            ->setWeeks(['2026-02-02'])->setTeamIds([$this->teamA->getId()]); // semaine qu'aucun planning ne couvre
        $this->em->persist($legacy);
        $this->em->flush();
        $this->em->clear();

        $this->client->request('GET', '/api/coach_wish_campaigns/' . $legacy->getId(), [], [], $this->headers());
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['2026-02-02'], $body['weeks'], 'la campagne existante est servie intacte, sans re-validation du régime dérivé');
    }

    public function testPutAddingATeamAddsAMissingTokenWithoutTouchingExistingOnes(): void
    {
        $created = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(201);
        $tokenA = $created['coaches'][0]['token'];

        // On élargit à teamB → token de coachB ajouté, celui de coachA INCHANGÉ.
        $this->client->request('PUT', '/api/coach_wish_campaigns/' . $created['id'], [], [], $this->headers(), json_encode($this->payload([
            'teamIds' => [$this->teamA->getId(), $this->teamB->getId()],
        ]), \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(2, $body['totalCoachCount']);

        $byCoach = [];
        foreach ($body['coaches'] as $c) {
            $byCoach[$c['coachId']] = $c['token'];
        }
        self::assertSame($tokenA, $byCoach[$this->coachA->getId()], 'le token déjà émis ne change jamais');
        self::assertArrayHasKey($this->coachB->getId(), $byCoach);
    }

    public function testOpenWishCountReflectsUntreatedWishesOfThePeriod(): void
    {
        $this->seedWish($this->teamA->getId(), '2026-02-16', false); // à traiter
        $this->seedWish($this->teamA->getId(), '2026-02-23', true);  // déjà traité

        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $body['openWishCount'], 'seules les doléances done=false comptent');
    }

    public function testRespondedCoachCountReflectsTokenRespondedAt(): void
    {
        $created = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(201);

        // On simule une réponse : respondedAt posé sur le token.
        $this->scopeGucToClub($this->club->getId());
        $token = $this->em->getRepository(CoachWishToken::class)->findOneBy(['campaignId' => $created['id']]);
        self::assertNotNull($token);
        $token->markResponded(new DateTimeImmutable);
        $this->em->flush();
        $this->em->clear();

        $this->client->request('GET', '/api/coach_wish_campaigns/' . $created['id'], [], [], $this->headers());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(1, $body['respondedCoachCount']);
        self::assertNotNull($body['coaches'][0]['respondedAt']);
    }

    public function testDeletingTheMotherEntryCascadesToCampaignAndTokens(): void
    {
        $created = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(201);

        $this->client->request('DELETE', '/api/calendar_entries/' . $this->mother->getId(), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertNull($this->em->getRepository(CoachWishCampaign::class)->find($created['id']), 'la campagne part avec la période mère');
        self::assertCount(0, $this->em->getRepository(CoachWishToken::class)->findBy(['campaignId' => $created['id']]));
    }

    /**
     * Un Membre LIT les campagnes (états de réponse, adresses des coachs) mais jamais
     * `coaches[].token` : le jeton est le secret du lien public — le servir au Membre lui
     * permettrait d'usurper un coach (revue #10 C2). Inversion de l'ancien « 403 à la lecture ».
     * Angle jumeau, cité : `MemberReadsAreSideEffectFreeTest::testCoachPersonalLinkIsServedToManagersOnly`
     * (item + collection, témoin gestionnaire) — sécurité, les deux angles coexistent.
     */
    public function testNonManagementMemberReadsCampaignsButNeverTheirTokens(): void
    {
        $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(201);

        $jwt = $this->memberJwt('member');
        $this->client->request('GET', '/api/coach_wish_campaigns', [], [], [
            'HTTP_X-Season-Id' => $this->season->getId(),
            'HTTP_AUTHORIZATION' => 'Bearer ' . $jwt,
            'CONTENT_TYPE' => 'application/ld+json',
        ]);
        self::assertResponseStatusCodeSame(200, 'un Membre lit les campagnes');
        self::assertStringNotContainsString('"token"', (string) $this->client->getResponse()->getContent(), 'le jeton d\'un coach est servi à un Membre');
    }

    public function testOpenWishCountIsScopedToTheCampaignTeams(): void
    {
        // Revue #10 C2 : « N à traiter » ne compte QUE les équipes de la campagne — une saisie
        // « au nom de » sur une équipe hors campagne ne doit pas gonfler le badge.
        $this->seedWish($this->teamA->getId(), '2026-02-16', false); // dans la campagne
        $this->seedWish($this->teamB->getId(), '2026-02-16', false); // HORS campagne (teamA seule)

        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId()]]));
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $body['openWishCount'], 'seule la doléance d’une équipe de la campagne compte');
    }

    /** Une équipe supprimée sort de la Sollicitation tout de suite : ni dans la collecte, ni sur un coach, et le coach qui n'avait qu'elle disparaît de la liste. */
    public function testADeletedTeamLeavesTheManagerViewAtOnce(): void
    {
        $doomed = $this->doomedTeamOfCoachA();
        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId(), $this->teamB->getId(), $doomed->getId()]]));
        self::assertResponseStatusCodeSame(201);
        self::assertContains($doomed->getId(), $this->coachRow($body['id'], $this->coachA)['teamIds'] ?? [], 'témoin : l\'équipe est bien servie avant la suppression');

        $this->deleteTeam($this->teamB);
        $this->deleteTeam($doomed);

        $resource = $this->campaignResource($body['id']);
        self::assertSame([$this->teamA->getId()], $resource['teamIds']);
        self::assertSame([$this->teamA->getId()], array_column($resource['teams'], 'teamId'));
        self::assertSame([$this->teamA->getId()], $this->coachRow($body['id'], $this->coachA)['teamIds'] ?? null);
        self::assertNull($this->coachRow($body['id'], $this->coachB), 'son unique équipe est partie : plus personne à solliciter chez lui');
        self::assertSame(1, $resource['totalCoachCount']);
    }

    /** Même promesse sur une collecte à date passée : la règle du destinataire n'y rejoue plus, l'équipe morte n'y reste pas pour autant. */
    public function testADeletedTeamLeavesAClosedCampaignToo(): void
    {
        $doomed = $this->doomedTeamOfCoachA();
        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId(), $doomed->getId()]]));
        self::assertResponseStatusCodeSame(201);
        $this->closeCampaign($body['id']);

        $this->deleteTeam($doomed);

        $resource = $this->campaignResource($body['id']);
        self::assertFalse($resource['open'], 'témoin : la collecte est bien close');
        self::assertSame([$this->teamA->getId()], $resource['teamIds']);
        self::assertSame([$this->teamA->getId()], array_column($resource['teams'], 'teamId'));
        self::assertSame([$this->teamA->getId()], $this->coachRow($body['id'], $this->coachA)['teamIds'] ?? null);
    }

    /** Une équipe supprimée perdue par le coach ne remet pas à zéro la réponse qu'il a déjà donnée pour ses autres équipes. */
    public function testADeletedTeamKeepsTheAnswerOfItsCoach(): void
    {
        $doomed = $this->doomedTeamOfCoachA();
        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId(), $doomed->getId()]]));
        $token = $this->coachRow($body['id'], $this->coachA)['token'] ?? '';
        $this->publicPost($token, ['submissions' => [['teamId' => $this->teamA->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => null]]]);
        self::assertResponseIsSuccessful();

        $this->deleteTeam($doomed);

        self::assertNotNull($this->coachRow($body['id'], $this->coachA)['respondedAt'] ?? null);
    }

    /** Le lien d'un coach ne propose plus une équipe supprimée, ni comme équipe à remplir ni comme partenaire. */
    public function testThePublicPageNoLongerShowsADeletedTeam(): void
    {
        $doomed = $this->doomedTeamOfCoachA();
        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId(), $doomed->getId()]]));
        $token = $this->coachRow($body['id'], $this->coachA)['token'] ?? '';
        self::assertContains($doomed->getId(), array_column($this->publicGet($token)['teams'], 'id'), 'témoin : proposée avant la suppression');

        $this->deleteTeam($doomed);

        $context = $this->publicGet($token);
        self::assertSame([$this->teamA->getId()], array_column($context['teams'], 'id'));
        self::assertSame([$this->teamA->getId()], array_column($context['partnerTeams'], 'id'));
    }

    /** Un lien déjà ouvert qui poste sur une équipe supprimée reçoit 422, rien n'est écrit et le coach n'est pas noté « a répondu ». */
    public function testAPublicSubmitOnADeletedTeamIsRefusedWithoutWriting(): void
    {
        $doomed = $this->doomedTeamOfCoachA();
        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId(), $doomed->getId()]]));
        $token = $this->coachRow($body['id'], $this->coachA)['token'] ?? '';
        $this->deleteTeam($doomed);

        $this->publicPost($token, ['submissions' => [['teamId' => $doomed->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => null]]]);

        self::assertResponseStatusCodeSame(422);
        $this->scopeGucToClub($this->club->getId());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM coach_wish WHERE team_id = :t', ['t' => $doomed->getId()]), 'aucune doléance sur une équipe morte');
        self::assertNull($this->coachRow($body['id'], $this->coachA)['respondedAt'] ?? null, 'un refus ne compte pas comme une réponse');
    }

    /** Une équipe supprimée n'est plus un partenaire de mutualisation acceptable : 422, rien d'écrit. */
    public function testAPublicMutualizationWithADeletedPartnerIsRefusedWithoutWriting(): void
    {
        $doomed = $this->doomedTeamOfCoachA();
        $body = $this->post($this->payload(['teamIds' => [$this->teamA->getId(), $doomed->getId()]]));
        $token = $this->coachRow($body['id'], $this->coachA)['token'] ?? '';
        $this->deleteTeam($doomed);

        $this->publicPost($token, ['submissions' => [], 'mutualizations' => [['teamId' => $this->teamA->getId(), 'partnerTeamIds' => [$doomed->getId()], 'sharedSlots' => 1]]]);

        self::assertResponseStatusCodeSame(422);
        $this->scopeGucToClub($this->club->getId());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM coach_wish_mutualization WHERE team_id = :t', ['t' => $this->teamA->getId()]));
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $hasher = $container->get('security.user_password_hasher');
        $uid = uniqid('', true);

        $this->club = (new Club)->setName('CWC ' . $uid)->setSlug('cwc-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);
        $user = (new User)->setEmail('cwc' . $uid . '@test.com')->setFirstName('C')->setLastName('W');
        $user->setPasswordHash($hasher->hashPassword($user, 'Password123!'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());
        $this->em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($user->getId())->setRole('admin')->setIsActive(true));
        $this->season = (new Season)->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);

        $this->teamA = $this->newTeam('SM1');
        $this->teamB = $this->newTeam('SF1');
        $this->coachA = $this->newCoach('Maxime', 'Durand');
        $this->coachB = $this->newCoach('Mara', 'Petit');
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());

        // coachA → teamA (MAIN) · coachB → teamB (MAIN).
        $this->em->persist((new TeamCoach)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setTeamId($this->teamA->getId())->setCoachId($this->coachA->getId())->setRole(TeamCoachRole::MAIN));
        $this->em->persist((new TeamCoach)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setTeamId($this->teamB->getId())->setCoachId($this->coachB->getId())->setRole(TeamCoachRole::MAIN));
        $this->em->flush();

        $this->mother = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Vacances')
            ->setStartDate(new DateTimeImmutable('2026-02-16'))->setEndDate(new DateTimeImmutable('2026-03-01'));
        $this->em->persist($this->mother);
        $this->em->flush();

        // P2-63 PR 4 (Q8) — la collecte ne couvre que des semaines PLANIFIÉES : on matérialise
        // les deux plannings de semaine de la période (scindée) pour que le payload par défaut
        // (lundis 02-16 et 02-23) passe la garde dérivée.
        $this->seedWeekPlan($this->mother, '2026-02-16', '2026-02-22');
        $this->seedWeekPlan($this->mother, '2026-02-23', '2026-03-01');

        $this->jwt = $container->get(JWTTokenManagerInterface::class)->create($user);
    }

    private function addLink(Team $team, Coach $coach, TeamCoachRole $role, string $createdAt): void
    {
        $this->scopeGucToClub($this->club->getId());
        $this->em->persist((new TeamCoach)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setTeamId($team->getId())->setCoachId($coach->getId())->setRole($role)->setCreatedAt(new DateTimeImmutable($createdAt)));
        $this->em->flush();
    }

    private function backdateLinkOf(Coach $coach): void
    {
        $this->scopeGucToClub($this->club->getId());
        $link = $this->em->getRepository(TeamCoach::class)->findOneBy(['coachId' => $coach->getId()]);
        self::assertInstanceOf(TeamCoach::class, $link);
        $link->setCreatedAt(new DateTimeImmutable('-1 year'));
        $this->em->flush();
    }

    /** Une équipe de plus au coach A, seul principal : celle que le test supprimera. */
    private function doomedTeamOfCoachA(): Team
    {
        $this->scopeGucToClub($this->club->getId());
        $team = $this->newTeam('U9M1');
        $this->em->flush();
        $this->addLink($team, $this->coachA, TeamCoachRole::MAIN, 'now');

        return $team;
    }

    /** Le geste réel du gestionnaire : la suppression par l'API, cascade comprise. */
    private function deleteTeam(Team $team): void
    {
        $this->client->request('DELETE', '/api/teams/' . $team->getId() . $this->confirmQueryFor($this->client, 'teams', $team->getId(), $this->headers()), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);
    }

    private function closeCampaign(string $campaignId): void
    {
        $this->scopeGucToClub($this->club->getId());
        $campaign = $this->em->getRepository(CoachWishCampaign::class)->find($campaignId);
        self::assertInstanceOf(CoachWishCampaign::class, $campaign);
        $campaign->setDeadline(new DateTimeImmutable('2020-01-06'));
        $this->em->flush();
    }

    /** @return array<string, mixed> */
    private function campaignResource(string $campaignId): array
    {
        $this->client->request('GET', '/api/coach_wish_campaigns/' . $campaignId, [], [], $this->headers());
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @return array<string, mixed> */
    private function publicGet(string $token): array
    {
        $this->client->request('GET', '/api/coach-wishes/public/' . $token);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @param array<string, mixed> $body */
    private function publicPost(string $token, array $body): void
    {
        $this->client->request('POST', '/api/coach-wishes/public/' . $token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * La ligne d'un coach dans la campagne relue par l'API, ou null s'il n'y figure pas.
     *
     * @return array<string, mixed>|null
     */
    private function coachRow(string $campaignId, Coach $coach): ?array
    {
        $this->client->request('GET', '/api/coach_wish_campaigns/' . $campaignId, [], [], $this->headers());
        self::assertResponseIsSuccessful();
        foreach (json_decode((string) $this->client->getResponse()->getContent(), true)['coaches'] as $row) {
            if ($row['coachId'] === $coach->getId()) {
                return $row;
            }
        }

        return null;
    }

    /** Matérialise une semaine-enfant planifiée (entrée + plan HOLIDAY ancré au lundi). */
    private function seedWeekPlan(CalendarEntry $mother, string $monday, string $sunday): void
    {
        $child = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Semaine ' . $monday)
            ->setStartDate(new DateTimeImmutable($monday))->setEndDate(new DateTimeImmutable($sunday))
            ->setParentEntryId($mother->getId());
        $this->em->persist($child);

        $plan = (new SchedulePlan)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setType(SchedulePlanType::HOLIDAY)->setName('Semaine ' . $monday)
            ->setStartDate(new DateTimeImmutable($monday))->setEndDate(new DateTimeImmutable($sunday))
            ->setCalendarEntryId($child->getId());
        $this->em->persist($plan);
        $this->em->flush();
    }

    private function holidayMother(string $start, string $end): CalendarEntry
    {
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Vacances')
            ->setStartDate(new DateTimeImmutable($start))->setEndDate(new DateTimeImmutable($end));
        $this->em->persist($entry);
        $this->em->flush();

        return $entry;
    }

    private function memberJwt(string $role): string
    {
        $container = self::getContainer();
        $hasher = $container->get('security.user_password_hasher');
        $uid = uniqid('', true);
        $user = (new User)->setEmail('m' . $uid . '@test.com')->setFirstName('M')->setLastName('R');
        $user->setPasswordHash($hasher->hashPassword($user, 'Password123!'));
        $this->em->persist($user);
        $this->em->flush();
        $this->scopeGucToClub($this->club->getId());
        $this->em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($user->getId())->setRole($role)->setIsActive(true));
        $this->em->flush();

        return $container->get(JWTTokenManagerInterface::class)->create($user);
    }

    private function newTeam(string $name): Team
    {
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSportCategoryId('11111111-1111-4111-8111-111111111111')->setPriorityTierId(1)->setName($name);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId());

        return $team;
    }

    private function newCoach(string $first, string $last): Coach
    {
        $coach = $this->newPersonCoach($this->club->getId(), $this->season->getId(), $first, $last);
        $this->em->persist($coach);

        return $coach;
    }

    private function seedWish(string $teamId, string $weekStart, bool $done): string
    {
        $wish = (new CoachWish)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setCalendarEntryId($this->mother->getId())->setTeamId($teamId)->setCoachId($this->coachA->getId())
            ->setWeekStart(new DateTimeImmutable($weekStart . ' 00:00:00'))->setSlotsWanted(2)->setUnavailableDays([])->setComment(null)->setDone($done);
        $this->em->persist($wish);
        $this->em->flush();

        return $wish->getId();
    }

    /**
     * Envoie le corps donné en POST et renvoie la réponse décodée.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(array $body): array
    {
        $this->client->request('POST', '/api/coach_wish_campaigns', [], [], $this->headers(), json_encode($body, \JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /**
     * @param array<string, mixed> $over
     *
     * @return array<string, mixed>
     */
    private function payload(array $over = []): array
    {
        return array_merge([
            'calendarEntryId' => $this->mother->getId(),
            'deadline' => '2027-06-30',
            'weeks' => ['2026-02-16', '2026-02-23'],
            'teamIds' => [$this->teamA->getId(), $this->teamB->getId()],
        ], $over);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'HTTP_X-Season-Id' => $this->season->getId(),
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->jwt,
            'CONTENT_TYPE' => 'application/ld+json',
        ];
    }
}
