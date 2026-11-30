<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\CalendarEntry;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\SeasonStatus;
use App\Service\SchedulePlanProvisioner;
use App\Tests\SeasonPlanOf;
use App\Tests\StrongDeletionDecorTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 6, PR 4, ligne 20 du plan, contrat §5) : les cases « participe » d'un planning se lisent et s'écrivent
 * par `/api/plan_teams` et `/api/plan_venues`, planning de saison compris, et une case écrite dans un plan n'écrit
 * aucune autre ligne (ADR-0008 : aucune case n'en commande une autre). Gardes : la ligne d'un autre club répond le même
 * 404 qu'une ligne inconnue ; un Membre lit mais n'écrit pas (403) ; une saison archivée refuse (409) ; séances et
 * plafond hors bornes, réglage de fermeture sur le planning de saison : 422 ; lire sans plan : 400.
 *
 * Huit cas. Les sweeps d'accès (`MemberWriteSweepTest`, `SeasonReadonlyTest`) couvrent toute route d'écriture neuve ;
 * celui-ci fixe le contrat de ces deux-là. Le geste de bout en bout (décocher puis générer, la bulle) :
 * `generation-du-planning-de-saison.feature`, `chaque-planning-vit-dans-sa-bulle.feature`.
 */
#[Group('integration')]
final class PlanLinesApiTest extends WebTestCase
{
    use StrongDeletionDecorTrait;

    private KernelBrowser $client;

    private string $seasonPlanId;

    private Team $sm1;

    private Team $u17f;

    private Venue $nord;

    private Venue $sud;

    /** Le planning de saison sert une ligne par équipe et une par gymnase, cochées, au contrat. */
    public function testTheSeasonPlanServesOneLinePerTeamAndPerVenue(): void
    {
        $teams = $this->linesOf('plan_teams', $this->seasonPlanId);
        self::assertSame(200, $this->httpStatus(), 'les lignes d\'équipe du planning de saison se lisent');
        self::assertEqualsCanonicalizing([$this->sm1->getId(), $this->u17f->getId()], array_column($teams, 'teamId'), 'une ligne par équipe de la saison');
        foreach ($teams as $line) {
            self::assertEqualsCanonicalizing(['id', 'schedulePlanId', 'teamId', 'participates', 'sessionsPerWeek', 'maxSessionsPerDay', 'source'], array_keys(array_diff_key($line, array_flip(['@id', '@type']))), 'la ligne d\'équipe au contrat');
            self::assertSame([$this->seasonPlanId, true, 2, 1], [$line['schedulePlanId'], $line['participates'], $line['sessionsPerWeek'], $line['maxSessionsPerDay']], 'cochée, aux séances du planning de saison');
        }

        $venues = $this->linesOf('plan_venues', $this->seasonPlanId);
        self::assertSame(200, $this->httpStatus(), 'les lignes de gymnase du planning de saison se lisent');
        self::assertEqualsCanonicalizing([$this->nord->getId(), $this->sud->getId()], array_column($venues, 'venueId'), 'une ligne par gymnase de la saison, au planning de saison aussi');
        foreach ($venues as $line) {
            self::assertEqualsCanonicalizing(['id', 'schedulePlanId', 'venueId', 'participates', 'closureLifted', 'dayOverrides'], array_keys(array_diff_key($line, array_flip(['@id', '@type']))), 'la ligne de gymnase au contrat');
            self::assertSame([$this->seasonPlanId, true, false, null], [$line['schedulePlanId'], $line['participates'], $line['closureLifted'], $line['dayOverrides']], 'cochée, sans réglage de fermeture');
        }
    }

    /** Décocher une équipe, puis un gymnase, du planning de saison n'écrit que leur ligne : les vacances ne bougent pas. */
    public function testUncheckingInTheSeasonPlanWritesThatLineOnly(): void
    {
        $holiday = $this->holidayPlan();
        $holidayBefore = $this->rows($holiday);
        $teamLine = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());
        $venueLine = $this->lineId('plan_venues', $this->seasonPlanId, 'venueId', $this->sud->getId());

        $this->put('plan_teams', $teamLine, ['participates' => false]);
        self::assertSame(200, $this->httpStatus(), 'décocher une équipe du planning de saison répond 200');
        self::assertFalse($this->responseJson()['participates'] ?? null, 'la ligne rendue est décochée');
        $this->put('plan_venues', $venueLine, ['participates' => false]);
        self::assertSame(200, $this->httpStatus(), 'décocher un gymnase du planning de saison répond 200');
        self::assertFalse($this->responseJson()['participates'] ?? null, 'la ligne rendue est décochée');

        self::assertSame(['team' => false, 'venue' => false], ['team' => $this->participates('plan_team', $teamLine), 'venue' => $this->participates('plan_venue', $venueLine)], 'les deux lignes du planning de saison sont décochées en base');
        self::assertSame($holidayBefore, $this->rows($holiday), 'aucune ligne des vacances n\'est écrite');
    }

    /** La ligne d'un autre club répond le même 404 qu'une ligne inconnue, en lecture de son plan comme en écriture, et rien n'est écrit. */
    public function testALineOfAnotherClubAnswersTheSame404AsAnUnknownOne(): void
    {
        $theirTeamLine = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());
        $theirVenueLine = $this->lineId('plan_venues', $this->seasonPlanId, 'venueId', $this->sud->getId());
        $theirClub = $this->club;
        $this->seedDeletionClub('lignes-attaquant');
        $unknown = '00000000-0000-4000-8000-0000000000ab';

        foreach (['plan_teams' => $theirTeamLine, 'plan_venues' => $theirVenueLine] as $route => $theirs) {
            $this->put($route, $theirs, ['participates' => false]);
            $foreign = $this->answerWithoutTrace();
            $this->put($route, $unknown, ['participates' => false]);
            $missing = $this->answerWithoutTrace();
            self::assertSame(404, $foreign[0], $route . ' : la ligne d\'un autre club est introuvable');
            self::assertSame($missing, $foreign, $route . ' : même statut, même corps qu\'une ligne inconnue');
        }

        $this->club = $theirClub;
        $this->scopeGucToClub($theirClub->getId());
        self::assertTrue($this->participates('plan_team', $theirTeamLine), 'la ligne d\'équipe de l\'autre club reste cochée');
        self::assertTrue($this->participates('plan_venue', $theirVenueLine), 'sa ligne de gymnase aussi');
    }

    /** Un Membre lit les lignes, ne les écrit pas. */
    public function testAMemberReadsButCannotWrite(): void
    {
        $member = $this->memberOfClub();
        $teamLine = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());

        $this->linesOf('plan_teams', $this->seasonPlanId, $member);
        self::assertSame(200, $this->httpStatus(), 'un Membre lit les lignes du planning de saison');
        $this->put('plan_teams', $teamLine, ['participates' => false], $member);
        self::assertSame(403, $this->httpStatus(), 'un Membre ne décoche pas');
        self::assertTrue($this->participates('plan_team', $teamLine), 'rien n\'est écrit');
    }

    /** Une saison archivée est en lecture seule : décocher une de ses lignes est refusé, rien n'est écrit. */
    public function testAnArchivedSeasonRefusesTheWrite(): void
    {
        $archived = $this->archivedSeasonWithATeam();
        $planId = SeasonPlanOf::id(self::getContainer(), $archived->getId());
        $line = $this->lineId('plan_teams', $planId, 'teamId', null, $archived);

        $this->put('plan_teams', $line, ['participates' => false], null, $archived);

        self::assertSame(409, $this->httpStatus(), 'une saison archivée refuse la case');
        self::assertTrue($this->participates('plan_team', $line), 'rien n\'est écrit');
    }

    /** Séances par semaine 1 à 7, séances par jour 1 à 4 : hors bornes, 422 et rien n'est écrit ; dans les bornes, 200. */
    public function testOutOfBoundsValuesAreRefused(): void
    {
        $line = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->sm1->getId());

        foreach ([['sessionsPerWeek' => 0], ['sessionsPerWeek' => 8], ['maxSessionsPerDay' => 0], ['maxSessionsPerDay' => 5]] as $body) {
            $this->put('plan_teams', $line, $body);
            self::assertSame(422, $this->httpStatus(), json_encode($body, \JSON_THROW_ON_ERROR) . ' est refusé');
        }
        self::assertSame([2, 1], $this->values($line), 'rien n\'est écrit');

        $this->put('plan_teams', $line, ['sessionsPerWeek' => 7, 'maxSessionsPerDay' => 4]);
        self::assertSame(200, $this->httpStatus(), 'témoin : les bornes elles-mêmes passent');
        self::assertSame([7, 4], $this->values($line));
    }

    /** Lever la fermeture ou poser un masque de jours sur une ligne du planning de saison : 422 ; sur une ligne de période, 200. */
    public function testClosureSettingsOnTheSeasonPlanAreRefused(): void
    {
        $seasonLine = $this->lineId('plan_venues', $this->seasonPlanId, 'venueId', $this->nord->getId());

        foreach ([['closureLifted' => true], ['dayOverrides' => ['3' => 'CLOSED']]] as $body) {
            $this->put('plan_venues', $seasonLine, $body);
            self::assertSame(422, $this->httpStatus(), json_encode($body, \JSON_THROW_ON_ERROR) . ' est refusé au planning de saison');
        }
        self::assertSame(['closure_lifted' => false, 'day_overrides' => null], $this->em()->getConnection()->fetchAssociative('SELECT closure_lifted, day_overrides FROM plan_venue WHERE id = ?', [$seasonLine]), 'rien n\'est écrit');

        $holidayLine = $this->lineId('plan_venues', $this->holidayPlan(), 'venueId', $this->nord->getId());
        $this->put('plan_venues', $holidayLine, ['closureLifted' => true]);
        self::assertSame(200, $this->httpStatus(), 'témoin : sur une ligne de période, la fermeture se lève');
    }

    /** Lire les lignes sans nommer le plan : 400. */
    public function testReadingWithoutAPlanIsRefused(): void
    {
        foreach (['plan_teams', 'plan_venues'] as $route) {
            $this->client->request('GET', '/api/' . $route, [], [], $this->deletionHeaders(null, null));
            self::assertSame(400, $this->httpStatus(), $route . ' sans plan est refusé');
        }
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->seedDeletionClub('lignes-du-plan');
        $this->seasonPlanId = SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $this->sm1 = $this->deletionTeam('SM1');
        $this->u17f = $this->deletionTeam('U17F1');
        $this->nord = $this->deletionVenue('Gymnase Nord');
        $this->sud = $this->deletionVenue('Gymnase Sud');
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());
    }

    /**
     * Des vacances à venir de la saison du décor, nées par le geste du serveur ; rend leur plan.
     */
    private function holidayPlan(): string
    {
        $start = new DateTimeImmutable($this->season->getStartDate()->format('Y') . '-10-19');
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Vacances de la Toussaint')
            ->setStartDate($start)->setEndDate($start->modify('+4 days'));
        $this->em()->persist($entry);
        $this->em()->flush();
        $planId = self::getContainer()->get(SchedulePlanProvisioner::class)->provisionPeriodPlan($entry->getId());
        self::assertIsString($planId);
        $this->em()->flush();

        return $planId;
    }

    /** La saison N-1 du club, que `SeasonAccessGuard` met en lecture seule, avec une équipe. */
    private function archivedSeasonWithATeam(): Season
    {
        $current = $this->season;
        $start = (int) $current->getStartDate()->format('Y') - 1;
        $this->scopeGucToClub($this->club->getId());
        $archived = (new Season)->setClubId($this->club->getId())->setName((string) $start)
            ->setStartDate(new DateTimeImmutable($start . '-08-01'))->setEndDate(new DateTimeImmutable(($start + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em()->persist($archived);
        $this->em()->flush();
        SeasonPlanOf::id(self::getContainer(), $archived->getId());
        $this->season = $archived;
        $this->deletionTeam('SM1 N-1');
        $this->season = $current;

        return $archived;
    }

    /**
     * Les lignes d'un plan, lues par la route (collection simple ou Hydra).
     *
     * @return list<array<string, mixed>>
     */
    private function linesOf(string $route, string $planId, ?User $as = null, ?Season $season = null): array
    {
        $this->client->request('GET', '/api/' . $route . '?schedulePlanId=' . $planId, [], [], $this->deletionHeaders($as, $season));
        $json = $this->responseJson();
        $rows = \is_array($json['member'] ?? null) ? $json['member'] : $json;

        return array_values(array_filter($rows, \is_array(...)));
    }

    /** L'identifiant de la ligne d'un objet dans un plan, lu par la route (la première si `$value` est nul). */
    private function lineId(string $route, string $planId, string $field, ?string $value, ?Season $season = null): string
    {
        foreach ($this->linesOf($route, $planId, null, $season) as $line) {
            if (null === $value || $value === ($line[$field] ?? null)) {
                self::assertIsString($line['id'] ?? null);

                return $line['id'];
            }
        }
        self::fail(\sprintf('%s : aucune ligne pour %s dans le plan %s (HTTP %d)', $route, $value ?? 'un objet', $planId, $this->httpStatus()));
    }

    /** @param array<string, mixed> $body */
    private function put(string $route, string $id, array $body, ?User $as = null, ?Season $season = null): void
    {
        $this->client->request('PUT', '/api/' . $route . '/' . $id, [], [], [...$this->deletionHeaders($as, $season), 'CONTENT_TYPE' => 'application/ld+json'], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    private function participates(string $table, string $lineId): bool
    {
        return (bool) $this->em()->getConnection()->fetchOne(\sprintf('SELECT participates FROM %s WHERE id = ?', $table), [$lineId]);
    }

    /** @return array{0: int, 1: int} séances par semaine, séances par jour */
    private function values(string $lineId): array
    {
        $row = $this->em()->getConnection()->fetchAssociative('SELECT sessions_per_week, max_sessions_per_day FROM plan_team WHERE id = ?', [$lineId]);
        self::assertIsArray($row);

        return [(int) $row['sessions_per_week'], (int) $row['max_sessions_per_day']];
    }

    /**
     * Toutes les lignes d'équipe et de gymnase d'un plan, telles qu'en base.
     *
     * @return array{teams: list<array<string, mixed>>, venues: list<array<string, mixed>>}
     */
    private function rows(string $planId): array
    {
        $connection = $this->em()->getConnection();

        return [
            'teams' => $connection->fetchAllAssociative('SELECT id, participates, sessions_per_week, max_sessions_per_day FROM plan_team WHERE schedule_plan_id = ? ORDER BY id', [$planId]),
            'venues' => $connection->fetchAllAssociative('SELECT id, participates, closure_lifted, day_overrides FROM plan_venue WHERE schedule_plan_id = ? ORDER BY id', [$planId]),
        ];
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

        return [$this->httpStatus(), $body];
    }
}
