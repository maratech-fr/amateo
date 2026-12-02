<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Coach;
use App\Entity\CoachWish;
use App\Entity\CoachWishCampaign;
use App\Entity\CoachWishMutualization;
use App\Entity\CoachWishToken;
use App\Entity\Constraint;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\TeamLink;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\RuleIntensity;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Enum\TeamLinkType;
use App\Plans\PlanComposition;
use App\Service\CoachWishTransferService;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Page publique de collecte (feature #10, lot C2) — axe AUTH & TENANT (§7.1) : le club vient
 * du TOKEN, jamais d'un input ; le périmètre d'écriture est borné ; jamais de 401 ; une
 * doléance ne franchit jamais la frontière club. Même famille d'invariants que
 * RlsIsolationTest — d'où le groupe phase1.
 */
#[Group('phase1')]
final class PublicCoachWishTest extends WebTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private Season $season;

    private CalendarEntry $mother;

    private Team $team;

    private Coach $coach;

    private CoachWishCampaign $campaign;

    private string $token;

    public function testGetReturnsContextAndPrefillsExistingWishes(): void
    {
        // Une doléance saisie « au nom de » (par le gestionnaire) doit pré-remplir la page.
        $this->seedWish($this->team->getId(), '2026-02-16', 2, [3], 'Note manager', wishedDays: [2]);

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Maxime', $body['coachFirstName']);
        self::assertSame('2027-06-30', $body['deadline']);
        // D2 PR A — les bornes de la période mère sont exposées (format ISO comme `deadline`),
        // pour la pastille « Vacances du … au … » de la page publique.
        self::assertSame('2026-02-16', $body['periodStart']);
        self::assertSame('2026-03-01', $body['periodEnd']);
        // Et RIEN de plus que le contrat attendu (la page publique ne voit que ce périmètre).
        // D2 PR B — ajout de partnerTeams / teamLinks / mutualizations (demande de mutualisation).
        self::assertSame(
            ['coachFirstName', 'periodTitle', 'periodStart', 'periodEnd', 'deadline', 'weeks', 'teams', 'partnerTeams', 'teamLinks', 'wishes', 'absencesElsewhere', 'mutualizations', 'respondedAt'],
            array_keys($body),
        );
        self::assertSame(['2026-02-16', '2026-02-23'], $body['weeks']);
        self::assertSame([[
            'id' => $this->team->getId(),
            'name' => 'SM1',
            'staff' => [['coachId' => $this->coach->getId(), 'firstName' => 'Maxime', 'lastName' => 'Durand', 'role' => 'MAIN']],
        ]], $body['teams']);
        self::assertCount(1, $body['wishes']);
        self::assertSame(2, $body['wishes'][0]['slotsWanted']);
        self::assertSame([3], $body['wishes'][0]['unavailableDays']);
        self::assertSame([2], $body['wishes'][0]['wishedDays'], 'les jours souhaités sont pré-remplis');
        self::assertArrayNotHasKey('done', $body['wishes'][0], 'le drapeau done n’est jamais exposé');
    }

    public function testUnknownAndMalformedTokensReturnIdentical404(): void
    {
        $this->client->request('GET', '/api/coach-wishes/public/not-a-valid-token');
        self::assertResponseStatusCodeSame(404);
        $malformed = (string) $this->client->getResponse()->getContent();

        $this->client->request('GET', '/api/coach-wishes/public/' . str_repeat('a', 64));
        self::assertResponseStatusCodeSame(404);
        self::assertSame($malformed, (string) $this->client->getResponse()->getContent(), 'inconnu et malformé répondent à l’identique');
    }

    public function testNeverReturns401(): void
    {
        foreach (['not-a-token', str_repeat('a', 64), $this->token] as $t) {
            $this->client->request('GET', '/api/coach-wishes/public/' . $t);
            self::assertNotSame(401, $this->client->getResponse()->getStatusCode());
        }
    }

    public function testExpiredDeadlineReturns410AndExtensionRevivesTheLink(): void
    {
        $this->setDeadline('2020-01-06'); // un lundi bien passé
        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseStatusCodeSame(410);

        // Le gestionnaire étend la deadline → le MÊME lien répond de nouveau.
        $this->setDeadline(new DateTimeImmutable('+1 year')->format('Y-m-d'));
        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
    }

    public function testSubmitUpsertsWithCoachClubAndSeasonAndResetsDone(): void
    {
        // Une doléance déjà traitée (done=true) : la re-soumission du coach la remet « à traiter ».
        $this->seedWish($this->team->getId(), '2026-02-16', 1, [], null, true);

        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 3, 'unavailableDays' => [5], 'comment' => 'Réponse du coach']],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        $wish = $this->em->getRepository(CoachWish::class)->findOneBy(['calendarEntryId' => $this->mother->getId(), 'teamId' => $this->team->getId(), 'weekStart' => new DateTimeImmutable('2026-02-16 00:00:00')]);
        self::assertNotNull($wish);
        self::assertSame(3, $wish->getSlotsWanted());
        self::assertSame($this->coach->getId(), $wish->getCoachId());
        self::assertSame($this->club->getId(), $wish->getClubId());
        self::assertSame($this->season->getId(), $wish->getSeasonId());
        self::assertFalse($wish->isDone(), 'la re-soumission remet « à traiter »');

        // Le token porte l'horodatage de réponse.
        $token = $this->em->getRepository(CoachWishToken::class)->findOneByToken($this->token);
        self::assertNotNull($token?->getRespondedAt());
    }

    public function testSubmitPersistsWishedDaysAsInformativeOnly(): void
    {
        // P4-312 — un jour SOUHAITÉ (positif) part et se persiste, en plus des indisponibilités.
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [3], 'wishedDays' => [2, 4], 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        $wish = $this->em->getRepository(CoachWish::class)->findOneBy(['calendarEntryId' => $this->mother->getId(), 'teamId' => $this->team->getId(), 'weekStart' => new DateTimeImmutable('2026-02-16 00:00:00')]);
        self::assertNotNull($wish);
        self::assertSame([2, 4], $wish->getWishedDays());
        self::assertSame([3], $wish->getUnavailableDays());
    }

    public function testSubmitPersistsKeepSeasonSlotsAsABareBoolean(): void
    {
        // P2-63 B — « garder mes créneaux habituels » : booléen NU transmis/persisté, aucune
        // exposition d'horaires de saison. Défaut false ; coché → true.
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'keepSeasonSlots' => true, 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        $wish = $this->em->getRepository(CoachWish::class)->findOneBy(['calendarEntryId' => $this->mother->getId(), 'teamId' => $this->team->getId(), 'weekStart' => new DateTimeImmutable('2026-02-16 00:00:00')]);
        self::assertNotNull($wish);
        self::assertTrue($wish->keepsSeasonSlots(), 'le drapeau « garder ses créneaux » est persisté');

        // Et le GET le ré-expose (ré-affichage), toujours comme un booléen nu.
        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($body['wishes'][0]['keepSeasonSlots']);
    }

    public function testKeepSeasonSlotsIsBoundedToTokenPerimeter(): void
    {
        // Chemin d'abus §3bis #3 : le drapeau « garder mes créneaux » n'élargit RIEN. Une
        // soumission qui le coche pour une équipe HORS du périmètre du token est refusée (422),
        // rien d'écrit — la garde de périmètre s'applique AVANT de lire le booléen.
        $foreignTeam = $this->newTeam('U13'); // existe, mais hors campagne + pas au coach
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $foreignTeam->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'keepSeasonSlots' => true, 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWish::class)->findBy(['teamId' => $foreignTeam->getId()]), 'cocher « garder ses créneaux » ne franchit pas le périmètre du token');
    }

    public function testPublicContextExposesNoSeasonSlots(): void
    {
        // Chemin d'abus §3bis #4 : la page publique ne doit JAMAIS exposer la grille de saison.
        // Le volet B n'ajoute qu'un booléen nu DANS chaque doléance — aucun horaire, aucun
        // gymnase, aucune clé de créneau de saison, ni au niveau du contexte ni dans wishes.
        $this->seedWish($this->team->getId(), '2026-02-16', 2, [3], 'Note', wishedDays: [2]);

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        // Le contexte garde EXACTEMENT ses clés (aucune clé de grille ajoutée par le volet B).
        self::assertSame(
            ['coachFirstName', 'periodTitle', 'periodStart', 'periodEnd', 'deadline', 'weeks', 'teams', 'partnerTeams', 'teamLinks', 'wishes', 'absencesElsewhere', 'mutualizations', 'respondedAt'],
            array_keys($body),
        );
        // Une doléance n'expose que son souhait + les drapeaux NUS — jamais un horaire/gymnase,
        // jamais un nom ou un identifiant de coach (option A : `byAnotherCoach` est un BOOLÉEN).
        self::assertSame(
            ['teamId', 'weekStart', 'slotsWanted', 'unavailableDays', 'staffUnavailability', 'wishedDays', 'comment', 'keepSeasonSlots', 'byAnotherCoach'],
            array_keys($body['wishes'][0]),
        );
        self::assertFalse($body['wishes'][0]['keepSeasonSlots'], 'drapeau nu, défaut false');
    }

    public function testGetWarnsWhenAnotherCoachRespondedWithoutExposingTheirName(): void
    {
        // Option A (fondateur 2026-10-10) — équipe co-coachée : une doléance saisie par UN AUTRE
        // coach (Julie) pour (équipe × semaine) est signalée `byAnotherCoach` à Maxime, pour le
        // prévenir que son envoi remplacera celle de Julie. On n'expose JAMAIS le prénom ni l'id
        // de Julie : juste sa saisie déjà pré-remplie + le booléen.
        $julie = $this->newCoach($this->club->getId(), $this->season->getId(), 'Julie', 'Martin');
        $this->em->persist($julie);
        $this->em->flush();
        $wish = (new CoachWish)->setCalendarEntryId($this->mother->getId())->setTeamId($this->team->getId())
            ->setWeekStart(new DateTimeImmutable('2026-02-16 00:00:00'))->setCoachId($julie->getId())
            ->setSlotsWanted(2)->setUnavailableDays([2])->setComment('indispo mardi');
        $wish->setClubId($this->club->getId());
        $wish->setSeasonId($this->season->getId());
        $this->em->persist($wish);
        $this->em->flush();

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
        $raw = (string) $this->client->getResponse()->getContent();
        $body = json_decode($raw, true);

        self::assertCount(1, $body['wishes']);
        self::assertTrue($body['wishes'][0]['byAnotherCoach'], 'la saisie d’un autre coach est signalée');
        self::assertSame([2], $body['wishes'][0]['unavailableDays'], 'la saisie de l’autre coach est pré-remplie');
        // Aucune donnée personnelle de l'autre coach : ni prénom, ni id.
        self::assertStringNotContainsString('Julie', $raw, 'le prénom de l’autre coach n’est jamais exposé');
        self::assertStringNotContainsString($julie->getId(), $raw, 'l’id de l’autre coach n’est jamais exposé');
    }

    public function testGetNeverExposesAWishForATeamOutsideTheTokenPerimeter(): void
    {
        // Abus §3bis — la page publique à jeton n'expose QUE les doléances des équipes du
        // périmètre du jeton (ses équipes ∩ campagne). Une doléance d'une équipe que ce coach
        // n'encadre pas ne doit JAMAIS fuiter par le contexte GET.
        $otherTeam = $this->newTeam('U15'); // existe, mais pas d'encadrement par Maxime
        $wish = (new CoachWish)->setCalendarEntryId($this->mother->getId())->setTeamId($otherTeam->getId())
            ->setWeekStart(new DateTimeImmutable('2026-02-16 00:00:00'))->setCoachId(null)
            ->setSlotsWanted(5)->setUnavailableDays([1]);
        $wish->setClubId($this->club->getId());
        $wish->setSeasonId($this->season->getId());
        $this->em->persist($wish);
        $this->em->flush();

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        foreach ($body['wishes'] as $exposed) {
            self::assertNotSame($otherTeam->getId(), $exposed['teamId'], 'une doléance hors périmètre ne doit jamais être exposée');
        }
    }

    public function testSubmitRejectsADayBothWishedAndUnavailableWithoutWriting(): void
    {
        // P4-312 — un jour ne peut pas être à la fois souhaité ET indisponible : 422, rien d'écrit.
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [3], 'wishedDays' => [3], 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        // `JsonResponse` échappe les non-ASCII (`ê`…) : on décode avant d'asserter le motif.
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Un jour ne peut pas être à la fois souhaité et indisponible.', $body['error']);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWish::class)->findBy(['teamId' => $this->team->getId()]), 'rien écrit sur un conflit souhaité ∩ indisponible');
    }

    public function testSubmitRejectsATeamOutsideThePerimeterWithoutWriting(): void
    {
        $foreignTeam = $this->newTeam('U13'); // existe, mais hors campagne + pas au coach
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $foreignTeam->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWish::class)->findBy(['teamId' => $foreignTeam->getId()]), 'rien écrit hors périmètre');
    }

    public function testSubmitRejectsAWeekOutsideTheCampaign(): void
    {
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-03-30', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    public function testAnArchivedSeasonClosesTheLink(): void
    {
        // Revue #10 C2 : le chemin public n'a pas de JWT, `SeasonAccessGuard` ne peut pas
        // intercepter — une saison archivée (lecture seule) doit fermer le lien (410),
        // jamais laisser écrire dans une saison gelée.
        $this->scopeGucToClub($this->club->getId());
        $this->season->setStatus(SeasonStatus::ARCHIVED);
        $this->em->flush();

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseStatusCodeSame(410);

        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(410);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWish::class)->findBy(['teamId' => $this->team->getId()]), 'rien écrit dans une saison archivée');
    }

    public function testACalendarRolledSeasonClosesTheLinkEvenWhenStatusStaysActive(): void
    {
        // Revue sécu #10 C2 : le read-only d'une saison est DÉRIVÉ DU CALENDRIER (pivot
        // 15-juillet), pas du statut (jamais posé à 'archived' au roulement). La saison de la
        // campagne (2025) est encore 'active' mais, une saison 2026 existant, elle est gelée
        // → le lien public doit fermer (410), comme le chemin authentifié via _season_readonly.
        $this->scopeGucToClub($this->club->getId());
        $next = (new Season)->setClubId($this->club->getId())->setName('2026-2027')
            ->setStartDate(new DateTimeImmutable('2026-09-01'))->setEndDate(new DateTimeImmutable('2027-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($next);
        SeasonPlanOf::id(self::getContainer(), $next->getId());
        $this->em->flush();
        self::assertSame(SeasonStatus::ACTIVE, $this->season->getStatus(), 'la saison de la campagne reste active (statut jamais roulé)');

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseStatusCodeSame(410);

        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(410);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWish::class)->findBy(['teamId' => $this->team->getId()]), 'rien écrit dans une saison gelée par le calendrier');
    }

    public function testAnOversizedSubmissionsArrayIsRejected(): void
    {
        // Revue sécu #10 C2 : borne de cardinalité AVANT itération — un tableau géant sur un
        // endpoint sans login est refusé (abus O(N)).
        $items = array_fill(0, 201, ['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 1, 'unavailableDays' => [], 'comment' => null]);
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['submissions' => $items], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    public function testDuplicateTeamWeekSubmissionsMergeInsteadOf500(): void
    {
        // Revue #10 C2 : deux lignes du même (équipe, semaine) partageraient la clé naturelle
        // de CoachWish (violation d'unicité → 500). On déduplique, la dernière l'emporte.
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [
                ['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => 'premier'],
                ['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 5, 'unavailableDays' => [], 'comment' => 'dernier'],
            ],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        $rows = $this->em->getRepository(CoachWish::class)->findBy(['calendarEntryId' => $this->mother->getId(), 'teamId' => $this->team->getId(), 'weekStart' => new DateTimeImmutable('2026-02-16 00:00:00')]);
        self::assertCount(1, $rows, 'une seule ligne pour (équipe, semaine)');
        self::assertSame(5, $rows[0]->getSlotsWanted(), 'la dernière soumission l’emporte');
    }

    public function testAWeekNoLongerIntersectingTheShrunkPeriodIsRejected(): void
    {
        // Revue #10 C2 : `campaign.weeks` est un instantané. Si le gestionnaire raccourcit la
        // période après le lancement, une semaine encore listée mais hors de la fenêtre doit
        // être refusée à l'écriture (parité avec le chemin authentifié `assertValidAnchor`).
        $this->scopeGucToClub($this->club->getId());
        $this->mother->setEndDate(new DateTimeImmutable('2026-02-20')); // la 2e semaine (23/02) ne recoupe plus
        $this->em->flush();

        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-23', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWish::class)->findBy(['weekStart' => new DateTimeImmutable('2026-02-23 00:00:00')]), 'rien écrit hors fenêtre');
    }

    public function testATokenOfClubANeverWritesIntoClubB(): void
    {
        // Le token du club courant ne peut jamais faire écrire une doléance dans un AUTRE
        // club : le club vient du token, l'équipe ciblée doit être du périmètre du token.
        [$otherClubId, $otherTeamId] = $this->seedIntruderClub();
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $otherTeamId, 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        $this->em->clear();
        $this->scopeGucToClub($otherClubId);
        self::assertCount(0, $this->em->getRepository(CoachWish::class)->findBy(['teamId' => $otherTeamId]), 'aucune doléance n’a franchi la frontière club');
    }

    public function testSimulatedClockClosesALinkWhoseDeadlineIsStillInTheRealFuture(): void
    {
        // P4-16 — la page publique (pas de `_club_id` en requête) suit l'horloge DU club via
        // ClubDay. Deadline DANS LE FUTUR réel : à l'heure réelle le lien serait OUVERT, mais
        // l'horloge du club calée APRÈS la deadline le ferme (410). Red si ClubDay ignore
        // simulated_today (il resterait ouvert — comparaison au jour RÉEL).
        $this->setDeadline('2030-05-10');
        $this->setSimulatedToday('2030-05-11'); // lendemain de la deadline, sous l'horloge du club

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseStatusCodeSame(410, 'horloge du club après la deadline → lien fermé, bien que la deadline soit dans le futur réel');
    }

    public function testSimulatedClockReopensALinkWhoseDeadlineIsAlreadyInTheRealPast(): void
    {
        // Miroir : deadline DANS LE PASSÉ réel → à l'heure réelle le lien serait FERMÉ, mais
        // l'horloge du club calée LE JOUR de la deadline (incluse) le rouvre (200). Red si
        // ClubDay ignore simulated_today (il resterait fermé — comparaison au jour RÉEL).
        $this->setDeadline('2020-01-06');
        $this->setSimulatedToday('2020-01-06'); // le jour même, deadline incluse

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
    }

    public function testPartnerTeamsExposeOnlyCampaignTeams(): void
    {
        // D2 PR B — `partnerTeams` = les équipes de la CAMPAGNE (le front retire l'équipe
        // courante par bloc). Une équipe du club HORS campagne n'y figure jamais.
        $partner = $this->newTeam('SF1');
        $outside = $this->newTeam('U13'); // du club, mais pas dans la campagne
        $this->addTeamToCampaign($partner->getId());

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        $partnerIds = array_column($body['partnerTeams'], 'id');
        self::assertContains($this->team->getId(), $partnerIds, 'l’équipe de la campagne y figure');
        self::assertContains($partner->getId(), $partnerIds, 'l’autre équipe de la campagne y figure');
        self::assertNotContains($outside->getId(), $partnerIds, 'une équipe hors campagne n’y figure jamais');
        // La page ne voit que le périmètre : partnerTeams = exactement les équipes de la campagne.
        self::assertCount(2, $partnerIds);
    }

    /**
     * Page publique à jeton (lot 11, T14) : les passerelles montrées au coach sont les cases COCHÉES du planning visé par
     * la collecte (ici le planning de saison, faute de planning de la période), et seulement leur couple — ni intensité,
     * ni identifiant de case. Une passerelle décochée dans ce planning n'existe pas pour la page.
     */
    public function testOnlyTheCheckedLinksOfTheTargetedPlanReachThePage(): void
    {
        $checkedPartner = $this->newTeam('SF1');
        $uncheckedPartner = $this->newTeam('U15');
        $this->addTeamToCampaign($checkedPartner->getId());
        $this->addTeamToCampaign($uncheckedPartner->getId());
        $checked = $this->structureLink($this->team->getId(), $checkedPartner->getId());
        $unchecked = $this->structureLink($this->team->getId(), $uncheckedPartner->getId());
        $this->em->getConnection()->executeStatement(
            'UPDATE plan_team_link SET participates = false WHERE team_link_id = ? AND schedule_plan_id = ?',
            [$unchecked->getId(), SeasonPlanOf::id(self::getContainer(), $this->season->getId())],
        );

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertSame(
            [['teamAId' => $checked->getTeamAId(), 'teamBId' => $checked->getTeamBId()]],
            $body['teamLinks'],
            'la passerelle cochée du planning visé, son couple seul ; la décochée est absente',
        );
    }

    public function testSubmitUpsertsAMutualizationWithCoachClubAndSeason(): void
    {
        $partner = $this->newTeam('SF1');
        $this->addTeamToCampaign($partner->getId());

        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [],
            'mutualizations' => [['teamId' => $this->team->getId(), 'partnerTeamIds' => [$partner->getId()], 'sharedSlots' => 1]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        $row = $this->em->getRepository(CoachWishMutualization::class)->findOneBy(['calendarEntryId' => $this->mother->getId(), 'teamId' => $this->team->getId()]);
        self::assertNotNull($row);
        self::assertSame([$partner->getId()], $row->getPartnerTeamIds());
        self::assertSame(1, $row->getSharedSlots());
        self::assertSame($this->coach->getId(), $row->getCoachId());
        self::assertSame($this->club->getId(), $row->getClubId());
        self::assertSame($this->season->getId(), $row->getSeasonId());
        self::assertFalse($row->isDone());
    }

    public function testResubmittingAMutualizationWithNoPartnerDeletesTheLine(): void
    {
        $partner = $this->newTeam('SF1');
        $this->addTeamToCampaign($partner->getId());
        // Une mutualisation déjà posée.
        $this->seedMutualization($this->team->getId(), [$partner->getId()], 1);

        // Resoumission à 0 partenaire → la ligne est SUPPRIMÉE (le coach ne mutualise plus).
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [],
            'mutualizations' => [['teamId' => $this->team->getId(), 'partnerTeamIds' => [], 'sharedSlots' => 0]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWishMutualization::class)->findBy(['teamId' => $this->team->getId()]), 'la ligne a été supprimée');
    }

    public function testMutualizationRejectsAPartnerTeamOfAnotherClubWithoutWriting(): void
    {
        [, $otherTeamId] = $this->seedIntruderClub();
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [],
            'mutualizations' => [['teamId' => $this->team->getId(), 'partnerTeamIds' => [$otherTeamId], 'sharedSlots' => 1]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Équipe partenaire hors de la collecte.', $body['error']);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWishMutualization::class)->findBy(['teamId' => $this->team->getId()]), 'rien écrit sur un partenaire d’un autre club');
    }

    public function testMutualizationPartnerProbingGetsAUniform422(): void
    {
        // Un partenaire d'un AUTRE club et un partenaire du club MAIS hors campagne rendent le
        // MÊME corps 422 : impossible de distinguer « existe ailleurs » de « hors campagne ».
        // On sème les deux équipes AVANT toute requête (chaque requête vide le GUC en finally).
        [, $otherTeamId] = $this->seedIntruderClub();
        $insideClubOutsideCampaign = $this->newTeam('U13'); // du club, pas dans la campagne

        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [],
            'mutualizations' => [['teamId' => $this->team->getId(), 'partnerTeamIds' => [$otherTeamId], 'sharedSlots' => 1]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        $otherClubBody = (string) $this->client->getResponse()->getContent();

        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [],
            'mutualizations' => [['teamId' => $this->team->getId(), 'partnerTeamIds' => [$insideClubOutsideCampaign->getId()], 'sharedSlots' => 1]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        self::assertSame($otherClubBody, (string) $this->client->getResponse()->getContent(), 'sonde du périmètre : corps 422 identique');
    }

    public function testAnOversizedMutualizationsArrayIsRejected(): void
    {
        $items = array_fill(0, 201, ['teamId' => $this->team->getId(), 'partnerTeamIds' => [], 'sharedSlots' => 0]);
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [],
            'mutualizations' => $items,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    public function testTheStaffListsMainsThenAssistantsWithFourFieldsOnly(): void
    {
        // Le jeton expose des noms de l'équipe : exactement 4 champs, jamais un email.
        $benoit = $this->staffMember('Benoît', TeamCoachRole::ASSISTANT, 'benoit-prive@test.fr');
        $julie = $this->staffMember('Julie', TeamCoachRole::MAIN, 'julie-prive@test.fr');

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
        $raw = (string) $this->client->getResponse()->getContent();
        $staff = json_decode($raw, true)['teams'][0]['staff'];

        self::assertSame([$this->coach->getId(), $julie->getId(), $benoit->getId()], array_column($staff, 'coachId'), 'principaux puis adjoints');
        foreach ($staff as $member) {
            self::assertSame(['coachId', 'firstName', 'lastName', 'role'], array_keys($member));
        }
        self::assertStringNotContainsString('prive@test.fr', $raw);
    }

    public function testPrefillDropsTheLineOfSomeoneWhoLeftTheTeam(): void
    {
        $gone = $this->unlinkedCoach('Emma');
        $wish = $this->seedStaffWish($this->team, [['coachId' => $this->coach->getId(), 'days' => [4]], ['coachId' => $gone->getId(), 'days' => [2]]]);
        self::assertNotNull($wish);

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertSame([['coachId' => $this->coach->getId(), 'days' => [4]]], $body['wishes'][0]['staffUnavailability'], 'la personne partie n\'est plus pré-remplie');
    }

    public function testAbsencesElsewhereGiveDaysOnlyAndFilterOnTheOtherTeamsCurrentStaff(): void
    {
        // Maxime a dit « pas jeudi » sur une AUTRE équipe. Nora y figure aussi, mais n'en fait plus partie.
        $nora = $this->staffMember('Nora', TeamCoachRole::ASSISTANT, null);
        $other = $this->newTeam('U13');
        $this->em->persist((new TeamCoach)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setTeamId($other->getId())->setCoachId($this->coach->getId())->setRole(TeamCoachRole::MAIN));
        $this->em->flush();
        $this->seedStaffWish($other, [['coachId' => $this->coach->getId(), 'days' => [4]], ['coachId' => $nora->getId(), 'days' => [2]]]);

        $this->client->request('GET', '/api/coach-wishes/public/' . $this->token);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertSame([[
            'teamId' => $this->team->getId(),
            'weekStart' => '2026-02-16',
            'coachId' => $this->coach->getId(),
            'days' => [4],
        ]], $body['absencesElsewhere'], 'des jours, jamais le nom de l\'autre équipe ; Nora, partie de U13, est écartée');
        self::assertStringNotContainsString('U13', (string) $this->client->getResponse()->getContent());
    }

    public function testSubmitPersistsNormalizedStaffLines(): void
    {
        $benoit = $this->staffMember('Benoît', TeamCoachRole::ASSISTANT, null);

        $this->submitStaff([
            ['coachId' => $this->coach->getId(), 'days' => [1]],
            ['coachId' => $benoit->getId(), 'days' => [5, 2, 5]],
            ['coachId' => $this->coach->getId(), 'days' => [4]],
        ]);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        $wish = $this->em->getRepository(CoachWish::class)->findOneBy(['teamId' => $this->team->getId()]);
        self::assertNotNull($wish);
        self::assertEqualsCanonicalizing([
            ['coachId' => $this->coach->getId(), 'days' => [4]],
            ['coachId' => $benoit->getId(), 'days' => [2, 5]],
        ], $wish->getStaffUnavailability());
    }

    public function testAStaffLineForACoachOutsideTheTeamIsRefusedWithoutWriting(): void
    {
        // Abus : autre équipe du club, autre club, inconnu — même 422, sonde impossible, rien d'écrit.
        $sameClub = $this->unlinkedCoach('Zoé');
        [, , $foreignCoachId] = $this->seedIntruderClubWithCoach();
        $bodies = [];
        foreach ([$sameClub->getId(), $foreignCoachId, '77777777-7777-4777-8777-777777777777'] as $coachId) {
            $this->submitStaff([['coachId' => $coachId, 'days' => [4]]]);
            self::assertResponseStatusCodeSame(422);
            $bodies[] = (string) $this->client->getResponse()->getContent();
        }
        self::assertCount(1, array_unique($bodies), 'corps 422 identique');
        self::assertSame('Coach hors de l\'équipe.', json_decode($bodies[0], true)['error']);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWish::class)->findBy(['teamId' => $this->team->getId()]), 'rien écrit');
    }

    public function testMalformedAndOversizedStaffLinesAreRefusedWithoutWriting(): void
    {
        $this->submitStaff([['coachId' => 12, 'days' => [4]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Ligne de staff invalide.', json_decode((string) $this->client->getResponse()->getContent(), true)['error']);

        $this->submitStaff([['coachId' => $this->coach->getId(), 'days' => [8]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Jour invalide.', json_decode((string) $this->client->getResponse()->getContent(), true)['error']);

        $this->submitStaff(array_fill(0, 51, ['coachId' => $this->coach->getId(), 'days' => [4]]));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Trop de lignes de staff.', json_decode((string) $this->client->getResponse()->getContent(), true)['error']);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWish::class)->findBy(['teamId' => $this->team->getId()]), 'rien écrit');
    }

    public function testATokenWithoutTeamsCannotWrite(): void
    {
        // Adjoint ou ex-destinataire : le lien répond, sans équipe, et n'écrit jamais — même lié à l'équipe.
        $former = (new CoachWishToken)->setCampaignId($this->campaign->getId())->setClubId($this->club->getId())
            ->setCoachId($this->staffMember('Benoît', TeamCoachRole::ASSISTANT, null)->getId())->setTeamIds([]);
        $this->em->persist($former);
        $this->em->flush();
        $secret = $former->getToken();

        $this->client->request('GET', '/api/coach-wishes/public/' . $secret);
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode((string) $this->client->getResponse()->getContent(), true)['teams']);

        $this->client->request('POST', '/api/coach-wishes/public/' . $secret, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertCount(0, $this->em->getRepository(CoachWish::class)->findBy(['teamId' => $this->team->getId()]), 'rien écrit');
    }

    public function testPublicSubmissionAloneNeverWritesPlanObjects(): void
    {
        // §8.4 — le SEUL chemin d'écriture non authentifié (page à jeton) ne crée JAMAIS d'objet de
        // plan : une soumission publique ne pose que des SOUHAITS. Aucun override, aucune contrainte
        // de transfert, même quand elle porte volume + indisponibilités + jours souhaités.
        $linesBefore = $this->teamLines();
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 3, 'unavailableDays' => [4], 'wishedDays' => [1], 'comment' => 'x']],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertSame($linesBefore, $this->teamLines(), 'une soumission publique ne touche aucune ligne de plan de l\'équipe');
        self::assertSame([], $this->em->getRepository(Constraint::class)->findBy(['source' => CoachWishTransferService::SOURCE]), 'une soumission publique ne crée aucune contrainte de plan');
    }

    public function testPublicPostCannotIncludeATeamInThePlan(): void
    {
        // §8.4 — inclure une équipe au plan est un geste GESTIONNAIRE (le transfert) : la page
        // publique ne le peut pas. Même pour une équipe de SON périmètre, une soumission n'active
        // rien au plan (aucune ligne de plan ne bouge) — seul « Transférer au planning » le fait.
        $linesBefore = $this->teamLines();
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertSame($linesBefore, $this->teamLines(), 'la page publique n\'inclut jamais une équipe au plan');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $c = self::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $hasher = $c->get('security.user_password_hasher');
        $uid = uniqid('', true);

        // SEC-30 — les tests d'échéance sous horloge simulée (setSimulatedToday) exigent
        // un club démo : la date simulée n'est honorée/persistable que pour is_demo = true.
        $this->club = (new Club)->setName('PCW ' . $uid)->setSlug('pcw-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true)->setIsDemo(true);
        $this->em->persist($this->club);
        $user = (new User)->setEmail('pcw' . $uid . '@test.com')->setFirstName('P')->setLastName('W');
        $user->setPasswordHash($hasher->hashPassword($user, 'Password123!'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());
        $this->em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($user->getId())->setRole('admin')->setIsActive(true));
        $this->season = (new Season)->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());

        $this->team = $this->newTeam('SM1');
        $this->coach = $this->newCoach($this->club->getId(), $this->season->getId(), 'Maxime', 'Durand');
        $this->em->persist($this->coach);
        $this->em->flush();
        $this->em->persist((new TeamCoach)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setTeamId($this->team->getId())->setCoachId($this->coach->getId())->setRole(TeamCoachRole::MAIN));

        $this->mother = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Toussaint')
            ->setStartDate(new DateTimeImmutable('2026-02-16'))->setEndDate(new DateTimeImmutable('2026-03-01'));
        $this->em->persist($this->mother);

        $this->campaign = (new CoachWishCampaign)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setCalendarEntryId($this->mother->getId())->setDeadline(new DateTimeImmutable('2027-06-30'))
            ->setWeeks(['2026-02-16', '2026-02-23'])->setTeamIds([$this->team->getId()]);
        $this->em->persist($this->campaign);

        $tokenEntity = (new CoachWishToken)->setCampaignId($this->campaign->getId())->setCoachId($this->coach->getId())->setClubId($this->club->getId())->setTeamIds([$this->team->getId()]);
        $this->em->persist($tokenEntity);
        $this->em->flush();
        $this->token = $tokenEntity->getToken();
    }

    /**
     * Les lignes de l'équipe dans chaque plan (lot 4, PR 3a), colonne par colonne.
     *
     * @return list<array<string, mixed>>
     */
    private function teamLines(): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT * FROM plan_team WHERE team_id = ? ORDER BY id', [$this->team->getId()]);
    }

    /** @param list<array<string, mixed>> $lines */
    private function submitStaff(array $lines): void
    {
        $this->client->request('POST', '/api/coach-wishes/public/' . $this->token, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'submissions' => [['teamId' => $this->team->getId(), 'weekStart' => '2026-02-16', 'slotsWanted' => 2, 'unavailableDays' => [], 'staffUnavailability' => $lines, 'comment' => null]],
        ], \JSON_THROW_ON_ERROR));
    }

    private function unlinkedCoach(string $firstName): Coach
    {
        $this->scopeGucToClub($this->club->getId());
        $coach = $this->newCoach($this->club->getId(), $this->season->getId(), $firstName, 'Test');
        $this->em->persist($coach);
        $this->em->flush();

        return $coach;
    }

    private function staffMember(string $firstName, TeamCoachRole $role, ?string $email): Coach
    {
        $coach = $this->unlinkedCoach($firstName);
        $this->managedCoach($coach)->setEmail($email);
        $this->em->persist((new TeamCoach)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            // Date explicite : la colonne est à la seconde, le lien du setUp et celui-ci tomberaient à égalité.
            ->setTeamId($this->team->getId())->setCoachId($coach->getId())->setRole($role)->setCreatedAt(new DateTimeImmutable('+1 day')));
        $this->em->flush();

        return $coach;
    }

    /** @param list<array{coachId: string, days: list<int>}> $lines */
    private function seedStaffWish(Team $team, array $lines): CoachWish
    {
        $this->scopeGucToClub($this->club->getId());
        $wish = (new CoachWish)->setCalendarEntryId($this->mother->getId())->setTeamId($team->getId())
            ->setWeekStart(new DateTimeImmutable('2026-02-16 00:00:00'))->setCoachId($this->coach->getId())
            ->setSlotsWanted(1)->setStaffUnavailability($lines);
        $wish->setClubId($this->club->getId());
        $wish->setSeasonId($this->season->getId());
        $this->em->persist($wish);
        $this->em->flush();

        return $wish;
    }

    /** @return array{0: string, 1: string, 2: string} clubId, teamId, coachId de l'intrus */
    private function seedIntruderClubWithCoach(): array
    {
        [$clubId, $teamId] = $this->seedIntruderClub();
        $this->scopeGucToClub($clubId);
        $seasonId = $this->em->getConnection()->fetchOne('SELECT season_id FROM team WHERE id = :id', ['id' => $teamId]);
        $coach = $this->newCoach($clubId, (string) $seasonId, 'Intrus', 'Test');
        $this->em->persist($coach);
        $this->em->flush();
        $this->scopeGucToClub($this->club->getId());

        return [$clubId, $teamId, $coach->getId()];
    }

    /**
     * Une passerelle de structure (lot 11 : sans plan) ; ses cases naissent par `ensureLines`, cochées dans un planning
     * en préparation.
     */
    private function structureLink(string $teamX, string $teamY): TeamLink
    {
        $this->scopeGucToClub($this->club->getId());
        $teams = [$teamX, $teamY];
        sort($teams);
        $link = (new TeamLink)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setTeamAId($teams[0])->setTeamBId($teams[1])->setLinkType(TeamLinkType::NOT_SIMULTANEOUS)->setTrainingIntensity(RuleIntensity::PREFERRED);
        $this->em->persist($link);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($this->season->getId());
        $this->em->flush();

        return $link;
    }

    private function newTeam(string $name): Team
    {
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSportCategoryId('11111111-1111-4111-8111-111111111111')->setPriorityTierId(1)->setName($name);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId());
        $this->em->flush();

        return $team;
    }

    /**
     * @param list<int> $days
     * @param list<int> $wishedDays
     */
    private function seedWish(string $teamId, string $weekStart, int $slots, array $days, ?string $comment, bool $done = false, array $wishedDays = []): void
    {
        $wish = (new CoachWish)->setCalendarEntryId($this->mother->getId())->setTeamId($teamId)
            ->setWeekStart(new DateTimeImmutable($weekStart . ' 00:00:00'))->setCoachId($this->coach->getId())
            ->setSlotsWanted($slots)->setUnavailableDays($days)->setWishedDays($wishedDays)->setComment($comment)->setDone($done);
        $wish->setClubId($this->club->getId());
        $wish->setSeasonId($this->season->getId());
        $this->em->persist($wish);
        $this->em->flush();
    }

    private function addTeamToCampaign(string $teamId): void
    {
        // Une requête publique a pu vider le GUC (finally clear) : le re-poser avant le flush.
        $this->scopeGucToClub($this->club->getId());
        $this->campaign->setTeamIds([...$this->campaign->getTeamIds(), $teamId]);
        $this->em->flush();
    }

    /**
     * @param list<string> $partnerTeamIds
     */
    private function seedMutualization(string $teamId, array $partnerTeamIds, int $sharedSlots): void
    {
        $this->scopeGucToClub($this->club->getId());
        $m = (new CoachWishMutualization)->setCalendarEntryId($this->mother->getId())->setTeamId($teamId)
            ->setCoachId($this->coach->getId())->setPartnerTeamIds($partnerTeamIds)->setSharedSlots($sharedSlots);
        $m->setClubId($this->club->getId());
        $m->setSeasonId($this->season->getId());
        $this->em->persist($m);
        $this->em->flush();
    }

    private function setSimulatedToday(?string $ymd): void
    {
        // `club` n'a pas de RLS → UPDATE direct, un seul mutation+requête par test (pas d'état
        // partagé entre requêtes, le client rebâtit le noyau à chaque appel).
        $this->club->setSimulatedToday(null === $ymd ? null : new DateTimeImmutable($ymd . ' 00:00:00'));
        $this->em->flush();
    }

    private function setDeadline(string $ymd): void
    {
        // Une requête publique a pu vider le GUC (finally clear) : le re-poser avant le
        // flush, sinon l'UPDATE de la campagne (RLS) est bloqué.
        $this->scopeGucToClub($this->club->getId());
        $this->campaign->setDeadline(new DateTimeImmutable($ymd . ' 00:00:00'));
        $this->em->flush();
    }

    /**
     * @return array{0: string, 1: string} clubId, teamId de l'intrus
     */
    private function seedIntruderClub(): array
    {
        $uid = uniqid('', true);
        $club = (new Club)->setName('Intrus ' . $uid)->setSlug('intrus-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($club);
        $this->em->flush();
        $this->scopeGucToClub($club->getId());
        $season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        SeasonPlanOf::id(self::getContainer(), $season->getId());
        $team = (new Team)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setSportCategoryId('22222222-2222-4222-8222-222222222222')->setPriorityTierId(1)->setName('Intrus');
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId());
        $this->em->flush();
        $this->scopeGucToClub($this->club->getId());

        return [$club->getId(), $team->getId()];
    }
}
