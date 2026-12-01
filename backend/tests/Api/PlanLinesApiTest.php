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
 * Les sweeps d'accès (`MemberWriteSweepTest`, `SeasonReadonlyTest`) couvrent toute route d'écriture neuve ;
 * celui-ci fixe le contrat de ces deux-là. Le geste de bout en bout (décocher puis générer, la bulle) :
 * `generation-du-planning-de-saison.feature`, `chaque-planning-vit-dans-sa-bulle.feature`.
 *
 * Lot 6, PR 8c (ligne 37 du plan, contrat §5) : les gestes de grille d'un gymnase passent sur sa ligne de plan.
 * `POST /api/plan_venues/{id}/reset-grid` (« Reprendre la grille du planning de saison ») et `…/clear-grid` (« Vider »)
 * répondent 200 sur une ligne de période et n'agissent que sur ce gymnase de cette période ; sur le planning de saison,
 * 422 et rien n'est touché ; la ligne d'un autre club, le même 404 qu'une ligne inconnue. Les routes d'exception
 * `/api/team_period_overrides` et `/api/venue_period_overrides` répondent 404.
 *
 * Lot 6, PR 8d (ligne 54 du plan, contrat A3) : l'annonce de « Décocher » (`GET /api/plan_teams/{id}/uncheck-impact`)
 * dit ce qui concerne l'équipe dans ce planning, lue par un Membre aussi, le même 404 pour un autre club ; réserver pour
 * une équipe décochée est refusé 422. Le geste de bout en bout (décocher, générer, recocher) :
 * `chaque-planning-vit-dans-sa-bulle.feature`, scénario « Décocher une équipe… ».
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
        $this->slot($this->seasonPlanId, $this->sud, 2, '18:00');
        $theirGrid = $this->slotsOf($this->seasonPlanId, $this->sud);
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

        // PR 8c : les gestes de grille aussi. Sa ligne est celle de son planning de saison : le 404 passe avant le 422
        // du planning de saison, sinon le refus dirait que la ligne existe ailleurs.
        foreach (['reset-grid', 'clear-grid'] as $action) {
            $this->gridAction($theirVenueLine, $action);
            $foreign = $this->answerWithoutTrace();
            $this->gridAction($unknown, $action);
            $missing = $this->answerWithoutTrace();
            self::assertSame(404, $foreign[0], $action . ' : la ligne d\'un autre club est introuvable');
            self::assertSame($missing, $foreign, $action . ' : même statut, même corps qu\'une ligne inconnue');
        }

        $this->club = $theirClub;
        $this->scopeGucToClub($theirClub->getId());
        self::assertTrue($this->participates('plan_team', $theirTeamLine), 'la ligne d\'équipe de l\'autre club reste cochée');
        self::assertTrue($this->participates('plan_venue', $theirVenueLine), 'sa ligne de gymnase aussi');
        self::assertSame($theirGrid, $this->slotsOf($this->seasonPlanId, $this->sud), 'sa grille est intacte');
    }

    /** Lot 6, PR 8c : les routes d'exception de période répondent 404, et rien n'est écrit. */
    public function testThePeriodOverrideRoutesAnswer404(): void
    {
        $holiday = $this->holidayPlan();
        $before = $this->rows($holiday);

        foreach ([
            ['GET', '/api/team_period_overrides?schedulePlanId=' . $holiday, null],
            ['POST', '/api/team_period_overrides', ['schedulePlanId' => $holiday, 'teamId' => $this->u17f->getId(), 'isActive' => false]],
            ['GET', '/api/venue_period_overrides?schedulePlanId=' . $holiday, null],
            ['POST', '/api/venue_period_overrides', ['schedulePlanId' => $holiday, 'venueId' => $this->nord->getId(), 'mode' => 'DISABLED']],
            ['POST', '/api/venue_period_overrides/reset-grid', ['schedulePlanId' => $holiday, 'venueId' => $this->nord->getId()]],
            ['POST', '/api/venue_period_overrides/clear-grid', ['schedulePlanId' => $holiday, 'venueId' => $this->nord->getId()]],
        ] as [$method, $path, $body]) {
            $this->client->request($method, $path, [], [], $this->deletionHeaders(null, null), null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
            self::assertSame(404, $this->httpStatus(), \sprintf('%s %s : la route d\'exception n\'existe plus', $method, $path));
        }

        self::assertSame($before, $this->rows($holiday), 'rien n\'est écrit');
    }

    /**
     * Lot 6, PR 8c : « Reprendre la grille du planning de saison » sur la ligne d'un gymnase d'une période répond 200 ; la
     * grille de ce gymnase dans la période redevient celle du planning de saison (le créneau saisi à la main part), les
     * autres gymnases de la période ne bougent pas.
     */
    public function testResetGridOnAPeriodLineTakesTheSeasonGridBack(): void
    {
        $this->slot($this->seasonPlanId, $this->nord, 2, '18:00');
        $this->slot($this->seasonPlanId, $this->nord, 4, '19:30');
        $this->slot($this->seasonPlanId, $this->sud, 3, '18:00');
        $holiday = $this->holidayPlan();
        $this->slot($holiday, $this->nord, 5, '10:00');
        $sudBefore = $this->slotsOf($holiday, $this->sud);
        self::assertCount(3, $this->slotsOf($holiday, $this->nord), 'témoin : la période porte la copie de saison et le créneau saisi à la main');

        $this->gridAction($this->lineId('plan_venues', $holiday, 'venueId', $this->nord->getId()), 'reset-grid');

        self::assertSame(200, $this->httpStatus(), 'reprendre la grille d\'un gymnase de période répond 200 — ' . $this->excerpt());
        self::assertSame($this->slotsOf($this->seasonPlanId, $this->nord), $this->slotsOf($holiday, $this->nord), 'la grille du gymnase redevient celle du planning de saison');
        self::assertSame($sudBefore, $this->slotsOf($holiday, $this->sud), 'les autres gymnases de la période ne bougent pas');
    }

    /**
     * Lot 6, PR 8c : « Vider » la grille d'un gymnase d'une période répond 200 ; ce gymnase n'a plus aucun créneau dans la
     * période, les autres gymnases et le planning de saison ne bougent pas ; rejoué, il répond pareil (une action, pas un état).
     */
    public function testClearGridOnAPeriodLineEmptiesThatVenueOnly(): void
    {
        $this->slot($this->seasonPlanId, $this->nord, 2, '18:00');
        $this->slot($this->seasonPlanId, $this->sud, 3, '18:00');
        $holiday = $this->holidayPlan();
        $seasonBefore = $this->slotsOf($this->seasonPlanId, $this->nord);
        $sudBefore = $this->slotsOf($holiday, $this->sud);
        self::assertNotEmpty($this->slotsOf($holiday, $this->nord), 'témoin : la période porte la copie de saison');
        $line = $this->lineId('plan_venues', $holiday, 'venueId', $this->nord->getId());

        for ($i = 0; $i < 2; ++$i) {
            $this->gridAction($line, 'clear-grid');
            self::assertSame(200, $this->httpStatus(), 'vider la grille d\'un gymnase de période répond 200, rejoué aussi — ' . $this->excerpt());
        }

        self::assertSame([], $this->slotsOf($holiday, $this->nord), 'le gymnase n\'a plus aucun créneau dans la période');
        self::assertSame($sudBefore, $this->slotsOf($holiday, $this->sud), 'les autres gymnases de la période ne bougent pas');
        self::assertSame($seasonBefore, $this->slotsOf($this->seasonPlanId, $this->nord), 'le planning de saison ne bouge pas');
    }

    /** Lot 6, PR 8c : les gestes de grille sur une ligne du planning de saison répondent 422, et sa grille ne bouge pas. */
    public function testGridActionsOnTheSeasonPlanAreRefused(): void
    {
        $this->slot($this->seasonPlanId, $this->nord, 2, '18:00');
        $before = $this->slotsOf($this->seasonPlanId, $this->nord);
        self::assertNotEmpty($before, 'témoin : le planning de saison a une grille');
        $line = $this->lineId('plan_venues', $this->seasonPlanId, 'venueId', $this->nord->getId());

        foreach (['reset-grid', 'clear-grid'] as $action) {
            $this->gridAction($line, $action);
            self::assertSame(422, $this->httpStatus(), $action . ' sur le planning de saison est refusé — ' . $this->excerpt());
        }

        self::assertSame($before, $this->slotsOf($this->seasonPlanId, $this->nord), 'la grille du planning de saison ne bouge pas');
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
        // PR 8c : la route d'exception partie, le masque de jours d'une période ne s'écrit plus que par sa ligne.
        $this->put('plan_venues', $holidayLine, ['dayOverrides' => ['3' => 'CLOSED']]);
        self::assertSame(200, $this->httpStatus(), 'sur une ligne de période, le masque de jours se pose');
        self::assertSame(['3' => 'CLOSED'], json_decode((string) $this->em()->getConnection()->fetchOne('SELECT day_overrides::text FROM plan_venue WHERE id = ?', [$holidayLine]), true), 'le masque est rangé sur la ligne de la période');
    }

    /**
     * Lot 6, PR 8c (contrat §5) : lire les lignes sans nommer le plan, ou avec un plan vide, est refusé 422 « Le planning
     * visé est obligatoire. » ; un identifiant mal formé reste 400 (garde des paramètres UUID).
     */
    public function testReadingWithoutAPlanIsRefused(): void
    {
        foreach (['plan_teams', 'plan_venues'] as $route) {
            foreach (['' => 'absent', '?schedulePlanId=' => 'vide'] as $query => $variant) {
                $this->client->request('GET', '/api/' . $route . $query, [], [], $this->deletionHeaders(null, null));
                self::assertSame(422, $this->httpStatus(), \sprintf('%s, plan %s : refusé 422', $route, $variant));
                self::assertStringContainsString('Le planning visé est obligatoire.', (string) json_encode(json_decode((string) $this->client->getResponse()->getContent(), true), \JSON_UNESCAPED_UNICODE), $route . ' : la réponse nomme la cause');
            }
            $this->client->request('GET', '/api/' . $route . '?schedulePlanId=pas-un-uuid', [], [], $this->deletionHeaders(null, null));
            self::assertSame(400, $this->httpStatus(), $route . ' : un identifiant mal formé reste 400');
        }
    }

    /**
     * Lot 6, PR 8c (porté de l'ancien `TeamPeriodOverrideApiTest`) : la ligne d'une équipe dans une période se règle par
     * sa ligne de plan — coche, séances par semaine, séances par jour — et se relit telle quelle ; le plafond par jour y
     * est borné à 1..4 comme au planning de saison ; la ligne du planning de saison ne bouge pas.
     */
    public function testAPeriodTeamLineRoundTripsItsSettingsWithinBounds(): void
    {
        $holiday = $this->holidayPlan();
        $line = $this->lineId('plan_teams', $holiday, 'teamId', $this->sm1->getId());
        $seasonBefore = $this->rows($this->seasonPlanId)['teams'];

        $this->put('plan_teams', $line, ['participates' => false, 'sessionsPerWeek' => 1, 'maxSessionsPerDay' => 3]);
        self::assertSame(200, $this->httpStatus(), 'la ligne de période se règle — ' . $this->excerpt());
        $read = array_values(array_filter($this->linesOf('plan_teams', $holiday), static fn (array $l): bool => $line === ($l['id'] ?? null)));
        self::assertSame([false, 1, 3], [$read[0]['participates'] ?? null, $read[0]['sessionsPerWeek'] ?? null, $read[0]['maxSessionsPerDay'] ?? null], 'la ligne se relit telle que réglée');

        foreach ([0, 5] as $cap) {
            $this->put('plan_teams', $line, ['maxSessionsPerDay' => $cap]);
            self::assertSame(422, $this->httpStatus(), \sprintf('%d séances par jour dans une période est refusé', $cap));
        }
        self::assertSame([1, 3], $this->values($line), 'rien n\'est écrit');
        self::assertSame($seasonBefore, $this->rows($this->seasonPlanId)['teams'], 'la ligne du planning de saison ne bouge pas');
    }

    /**
     * Lot 6, PR 8d (ligne 54 du plan, contrat A3) : l'annonce de « Décocher » (`GET /api/plan_teams/{id}/uncheck-impact`)
     * dit, ligne par ligne, ce qui concerne l'équipe dans CE planning et ce qu'il en advient — sa réservation retirée,
     * sa règle en sommeil ; une équipe que rien ne concerne a une annonce vide ; lire l'annonce n'écrit rien.
     */
    public function testTheUncheckAnnouncementSaysWhatConcernsTheTeamInThisPlan(): void
    {
        $reservation = $this->reserve($this->u17f, $this->nord, 2, '18:00');
        $this->teamRule($this->u17f);
        $line = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());

        $this->uncheckImpact($line);

        self::assertSame(200, $this->httpStatus(), 'l\'annonce de « Décocher » se lit — ' . $this->excerpt());
        $impact = $this->responseJson();
        self::assertSame(1, $this->lineCount($impact, 'plan_team_reservation'), 'l\'annonce compte 1 créneau réservé');
        self::assertSame(1, $this->lineCount($impact, 'plan_team_rule'), 'l\'annonce compte 1 règle');
        self::assertSame(['plan_team_reservation' => 'removed', 'plan_team_rule' => 'dormant'], $this->effects($impact), 'la réservation est retirée, la règle dort ; rien d\'autre ne s\'annonce');
        self::assertTrue($this->rowExists('reservation', $reservation), 'lire l\'annonce ne retire rien');
        self::assertTrue($this->participates('plan_team', $line), 'lire l\'annonce ne décoche pas');

        $this->uncheckImpact($this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->sm1->getId()));
        self::assertSame(200, $this->httpStatus(), 'témoin : l\'annonce d\'une équipe que rien ne concerne se lit');
        self::assertSame([], $this->responseJson()['lines'] ?? null, 'rien ne concerne SM1 : l\'annonce est vide (la fenêtre ne s\'ouvre pas)');
    }

    /** Lot 6, PR 8d : l'annonce de « Décocher » sur la ligne d'un autre club répond le même 404 qu'une ligne inconnue. */
    public function testTheUncheckAnnouncementOfAnotherClubAnswersTheSame404AsAnUnknownOne(): void
    {
        $this->reserve($this->u17f, $this->nord, 2, '18:00');
        $theirs = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());
        $this->uncheckImpact($theirs);
        self::assertSame(200, $this->httpStatus(), 'témoin : sous son club, l\'annonce de cette ligne se lit — ' . $this->excerpt());
        $this->seedDeletionClub('annonce-attaquant');

        $this->uncheckImpact($theirs);
        $foreign = $this->answerWithoutTrace();
        $this->uncheckImpact('00000000-0000-4000-8000-0000000000ab');
        $missing = $this->answerWithoutTrace();

        self::assertSame(404, $foreign[0], 'l\'annonce de la ligne d\'un autre club est introuvable');
        self::assertSame($missing, $foreign, 'même statut, même corps qu\'une ligne inconnue : rien ne fuit de ce qui la concerne');
    }

    /** Lot 6, PR 8d : un Membre lit l'annonce de « Décocher » mais ne décoche pas ; la réservation de l'équipe reste. */
    public function testAMemberReadsTheUncheckAnnouncementButCannotUncheck(): void
    {
        $reservation = $this->reserve($this->u17f, $this->nord, 2, '18:00');
        $member = $this->memberOfClub();
        $line = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());

        $this->uncheckImpact($line, $member);
        self::assertSame(200, $this->httpStatus(), 'un Membre lit l\'annonce — ' . $this->excerpt());
        self::assertSame(1, $this->lineCount($this->responseJson(), 'plan_team_reservation'), 'il y lit le créneau réservé');

        $this->put('plan_teams', $line, ['participates' => false], $member);
        self::assertSame(403, $this->httpStatus(), 'un Membre ne décoche pas');
        self::assertTrue($this->participates('plan_team', $line), 'la case reste cochée');
        self::assertTrue($this->rowExists('reservation', $reservation), 'la réservation reste');
    }

    /**
     * Lot 6, PR 8d (annexe 2, C3) : réserver un créneau pour une équipe décochée de ce planning est refusé 422, avec le
     * texte qui dit quoi faire ; rien n'est écrit. Témoin : la même réservation passe pour une équipe cochée.
     */
    public function testBookingForAnUncheckedTeamIsRefused(): void
    {
        $this->put('plan_teams', $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId()), ['participates' => false]);
        self::assertSame(200, $this->httpStatus(), 'décor : U17F1 est décochée du planning de saison');

        $this->postReservation($this->u17f, $this->nord, 2, '18:00');

        self::assertSame(422, $this->httpStatus(), 'réserver pour une équipe décochée est refusé — ' . $this->excerpt());
        self::assertStringContainsString(
            'Cette équipe ne participe pas à ce planning : cochez-la avant de lui réserver un créneau.',
            (string) json_encode($this->responseJson(), \JSON_UNESCAPED_UNICODE),
            'le refus dit quoi faire',
        );
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM reservation WHERE team_id = ?', [$this->u17f->getId()]), 'rien n\'est écrit');
        $this->reserve($this->sm1, $this->nord, 2, '18:00');
    }

    /**
     * Lot 6, PR 8d (annexe 2, E4) : décocher une équipe à qui il reste un créneau réservé exige le jeton de l'annonce
     * lue — sans lui, 409 `impact_to_confirm` comme la suppression d'équipe, avec l'annonce à jour, et rien n'est
     * retiré ni décoché ; avec lui, la case se décoche et la réservation part.
     */
    public function testUncheckingATeamThatLosesAReservationRequiresTheAnnouncementToken(): void
    {
        $reservation = $this->reserve($this->u17f, $this->nord, 2, '18:00');
        $line = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());

        $this->uncheck($line, null);

        self::assertSame(409, $this->httpStatus(), 'sans le jeton de l\'annonce, décocher est refusé — ' . $this->excerpt());
        self::assertSame('impact_to_confirm', $this->responseJson()['code'] ?? null, 'même refus que la suppression d\'équipe non confirmée');
        self::assertIsArray($this->responseJson()['impact'] ?? null, 'le refus rend l\'annonce à jour');
        self::assertTrue($this->participates('plan_team', $line), 'la case reste cochée');
        self::assertTrue($this->rowExists('reservation', $reservation), 'la réservation reste');

        $this->uncheck($line, $this->uncheckToken($line));
        self::assertSame(200, $this->httpStatus(), 'avec le jeton de l\'annonce, la case se décoche — ' . $this->excerpt());
        self::assertFalse($this->participates('plan_team', $line), 'la case est décochée');
        self::assertFalse($this->rowExists('reservation', $reservation), 'la réservation est partie');
    }

    /**
     * Lot 6, PR 8d (annexe 2, E4) : un jeton lu avant qu'une réservation de l'équipe s'ajoute ne confirme plus — l'annonce
     * a changé, 409 `impact_to_confirm`, rien n'est retiré ; relue, l'annonce sert le jeton qui décoche.
     */
    public function testAnUncheckTokenReadBeforeANewReservationNoLongerConfirms(): void
    {
        $first = $this->reserve($this->u17f, $this->nord, 2, '18:00');
        $line = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());
        $stale = $this->uncheckToken($line);
        $second = $this->reserve($this->u17f, $this->nord, 3, '18:00');

        $this->uncheck($line, $stale);

        self::assertSame(409, $this->httpStatus(), 'un jeton périmé ne décoche pas — ' . $this->excerpt());
        self::assertSame('impact_to_confirm', $this->responseJson()['code'] ?? null);
        self::assertTrue($this->participates('plan_team', $line), 'la case reste cochée');
        self::assertTrue($this->rowExists('reservation', $first) && $this->rowExists('reservation', $second), 'les deux réservations restent');

        $this->uncheck($line, $this->uncheckToken($line));
        self::assertSame(200, $this->httpStatus(), 'témoin : le jeton de l\'annonce relue décoche — ' . $this->excerpt());
    }

    /**
     * Lot 6, PR 8d (revue de sécurité, F2) : le jeton engage les réservations annoncées, pas leur nombre — lu quand
     * l'annonce disait le créneau du mardi, il ne retire pas celui du mercredi posé à sa place (même compte, « 1 créneau
     * réservé ») : 409 `impact_to_confirm`, rien n'est retiré ni décoché.
     */
    public function testAnUncheckTokenDoesNotConfirmAnotherReservationOfTheSameCount(): void
    {
        $announced = $this->reserve($this->u17f, $this->nord, 2, '18:00');
        $line = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());
        $stale = $this->uncheckToken($line);
        $this->client->request('DELETE', '/api/reservations/' . $announced, [], [], $this->deletionHeaders(null, null));
        self::assertSame(204, $this->httpStatus(), 'décor : la réservation annoncée est retirée — ' . $this->excerpt());
        $unannounced = $this->reserve($this->u17f, $this->nord, 3, '18:00');
        $this->uncheckImpact($line);
        self::assertSame(1, $this->lineCount($this->responseJson(), 'plan_team_reservation'), 'décor : l\'annonce dit toujours 1 créneau réservé');

        $this->uncheck($line, $stale);

        self::assertSame(409, $this->httpStatus(), 'un jeton lu pour une autre réservation ne décoche pas — ' . $this->excerpt());
        self::assertSame('impact_to_confirm', $this->responseJson()['code'] ?? null, 'même refus qu\'un jeton périmé');
        self::assertTrue($this->participates('plan_team', $line), 'la case reste cochée');
        self::assertTrue($this->rowExists('reservation', $unannounced), 'la réservation jamais annoncée reste');
    }

    /**
     * Lot 6, PR 8d (revue de sécurité, F2) : le jeton engage sa ligne — celui de l'annonce de SM1, à l'annonce identique
     * (1 créneau réservé), ne décoche pas U17F1 : 409 `impact_to_confirm`, rien n'est retiré ni décoché.
     */
    public function testTheUncheckTokenOfAnotherLineDoesNotConfirmThisOne(): void
    {
        $reservation = $this->reserve($this->u17f, $this->nord, 2, '18:00');
        $this->reserve($this->sm1, $this->sud, 2, '18:00');
        $line = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());
        $otherToken = $this->uncheckToken($this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->sm1->getId()));

        $this->uncheck($line, $otherToken);

        self::assertSame(409, $this->httpStatus(), 'le jeton d\'une autre ligne ne décoche pas — ' . $this->excerpt());
        self::assertSame('impact_to_confirm', $this->responseJson()['code'] ?? null);
        self::assertTrue($this->participates('plan_team', $line), 'la case reste cochée');
        self::assertTrue($this->rowExists('reservation', $reservation), 'la réservation reste');
    }

    /**
     * Lot 6, PR 8d (annexe 2, E4) : une équipe à qui rien n'est retiré (sa règle ne fait que dormir) se décoche sans jeton —
     * le jeton n'est exigé que s'il y a quelque chose à retirer.
     */
    public function testUncheckingATeamThatOnlyHasDormantThingsNeedsNoToken(): void
    {
        $this->teamRule($this->u17f);
        $line = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());

        $this->uncheck($line, null);

        self::assertSame(200, $this->httpStatus(), 'rien à retirer : décocher passe sans jeton — ' . $this->excerpt());
        self::assertFalse($this->participates('plan_team', $line), 'la case est décochée');
    }

    /**
     * Lot 6, PR 8d (annexe 2, C4) : dans un groupe de trois, décocher une équipe annonce qu'elle en sort et que le groupe
     * continue (pas « en sommeil »), et que sa part de la réservation de groupe est retirée ; décochée sur le jeton, seule
     * sa part part, les deux autres membres gardent la leur. Variante retirée des `Exemples` du scénario « Décocher une
     * équipe… » de `chaque-planning-vit-dans-sa-bulle.feature` (A12), qui garde le groupe de deux.
     */
    public function testInAGroupOfThreeSheLeavesTheGroupAndOnlyHerShareOfItsReservationGoes(): void
    {
        $members = [$this->u17f, $this->sm1, $this->deletionTeam('U15F1')];
        $this->client->request('POST', '/api/shared_training_blocks', [], [], $this->deletionHeaders(null, null), json_encode(['teamIds' => array_map(static fn (Team $team): string => $team->getId(), $members), 'commonSessions' => 1, 'schedulePlanId' => $this->seasonPlanId], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->httpStatus(), 'décor : le groupe de trois s\'écrit — ' . $this->excerpt());
        $blockId = $this->responseJson()['id'] ?? null;
        self::assertIsString($blockId);
        $this->client->request('POST', '/api/reservations/group', [], [], $this->deletionHeaders(null, null), json_encode(['sharedTrainingBlockId' => $blockId, 'venueId' => $this->sud->getId(), 'dayOfWeek' => 3, 'startTime' => '19:30', 'durationMinutes' => 90, 'schedulePlanId' => $this->seasonPlanId], \JSON_THROW_ON_ERROR));
        self::assertContains($this->httpStatus(), [200, 201], 'décor : le groupe est réservé — ' . $this->excerpt());
        $line = $this->lineId('plan_teams', $this->seasonPlanId, 'teamId', $this->u17f->getId());

        $this->uncheckImpact($line);

        self::assertSame(200, $this->httpStatus(), 'l\'annonce de « Décocher » se lit — ' . $this->excerpt());
        self::assertSame(['plan_team_group_left' => 'dormant', 'plan_team_group_reservation' => 'removed'], $this->effects($this->responseJson()), 'elle sort du groupe, qui continue ; sa part de la réservation de groupe est retirée ; rien d\'autre ne s\'annonce');

        $this->uncheck($line, $this->uncheckToken($line));
        self::assertSame(200, $this->httpStatus(), 'sur le jeton de l\'annonce, la case se décoche — ' . $this->excerpt());
        $kept = [];
        foreach ($members as $team) {
            $kept[$team->getName()] = (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM reservation WHERE schedule_plan_id = ? AND team_id = ?', [$this->seasonPlanId, $team->getId()]);
        }
        self::assertSame(['U17F1' => 0, 'SM1' => 1, 'U15F1' => 1], $kept, 'seule sa part de la réservation de groupe part ; les deux autres membres gardent la leur');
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

    /** Un geste de grille (`reset-grid`, `clear-grid`) sur une ligne de gymnase. */
    private function gridAction(string $lineId, string $action): void
    {
        $this->client->request('POST', '/api/plan_venues/' . $lineId . '/' . $action, [], [], [...$this->deletionHeaders(null, null), 'CONTENT_TYPE' => 'application/ld+json'], '{}');
    }

    /** L'annonce de « Décocher » d'une ligne d'équipe. */
    private function uncheckImpact(string $lineId, ?User $as = null): void
    {
        $this->client->request('GET', '/api/plan_teams/' . $lineId . '/uncheck-impact', [], [], $this->deletionHeaders($as, null));
    }

    /** Décoche une ligne d'équipe, avec le jeton de l'annonce s'il est donné (`?confirm=`). */
    private function uncheck(string $lineId, ?string $confirm): void
    {
        $query = null === $confirm ? '' : '?confirm=' . rawurlencode($confirm);
        $this->client->request('PUT', '/api/plan_teams/' . $lineId . $query, [], [], [...$this->deletionHeaders(null, null), 'CONTENT_TYPE' => 'application/ld+json'], json_encode(['participates' => false], \JSON_THROW_ON_ERROR));
    }

    /** Le jeton servi par l'annonce de « Décocher » d'une ligne d'équipe. */
    private function uncheckToken(string $lineId): string
    {
        $this->uncheckImpact($lineId);
        self::assertSame(200, $this->httpStatus(), 'l\'annonce de « Décocher » se lit — ' . $this->excerpt());
        $token = $this->responseJson()['confirmToken'] ?? null;
        self::assertIsString($token, 'l\'annonce sert un jeton');
        self::assertNotSame('', $token, 'l\'annonce sert un jeton non vide');

        return $token;
    }

    /** Une réservation d'équipe au planning de saison, par l'API. */
    private function postReservation(Team $team, Venue $venue, int $day, string $start): void
    {
        $this->client->request('POST', '/api/reservations', [], [], $this->deletionHeaders(null, null), json_encode(['teamId' => $team->getId(), 'venueId' => $venue->getId(), 'dayOfWeek' => $day, 'startTime' => $start, 'durationMinutes' => 90, 'schedulePlanId' => $this->seasonPlanId], \JSON_THROW_ON_ERROR));
    }

    /** Une réservation posée, son identifiant rendu ; lève si l'API refuse. */
    private function reserve(Team $team, Venue $venue, int $day, string $start): string
    {
        $this->postReservation($team, $venue, $day, $start);
        self::assertSame(201, $this->httpStatus(), 'décor : la réservation s\'écrit — ' . $this->excerpt());
        $id = $this->responseJson()['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /** Une règle d'équipe (« pas avant 19:00 », souhaitée) au planning de saison, par l'API. */
    private function teamRule(Team $team): void
    {
        $this->client->request('POST', '/api/constraints', [], [], $this->deletionHeaders(null, null), json_encode(['name' => 'Pas avant 19:00', 'scope' => 'TEAM', 'scopeTargetId' => $team->getId(), 'family' => 'TIME', 'ruleType' => 'PREFERRED', 'config' => ['minStartTime' => '19:00'], 'isActive' => true, 'schedulePlanId' => $this->seasonPlanId], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->httpStatus(), 'décor : la règle s\'écrit — ' . $this->excerpt());
    }

    /**
     * L'effet de chaque ligne d'une annonce, par clé.
     *
     * @param array<string, mixed> $impact
     *
     * @return array<string, mixed>
     */
    private function effects(array $impact): array
    {
        $effects = [];
        foreach (\is_array($impact['lines'] ?? null) ? $impact['lines'] : [] as $line) {
            if (\is_array($line) && \is_string($line['key'] ?? null)) {
                $effects[$line['key']] = $line['effect'] ?? null;
            }
        }
        ksort($effects);

        return $effects;
    }

    /** Un créneau d'entraînement saisi par l'API dans un plan. */
    private function slot(string $planId, Venue $venue, int $day, string $start): void
    {
        $this->client->request('POST', '/api/venue_training_slots', [], [], $this->deletionHeaders(null, null), json_encode(['venueId' => $venue->getId(), 'dayOfWeek' => $day, 'startTime' => $start, 'durationMinutes' => 90, 'capacity' => 1, 'schedulePlanId' => $planId], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->httpStatus(), 'décor : le créneau s\'écrit — ' . $this->excerpt());
    }

    /**
     * La grille d'un gymnase dans un plan, telle qu'en base : jour, heure, durée.
     *
     * @return list<array<string, mixed>>
     */
    private function slotsOf(string $planId, Venue $venue): array
    {
        return $this->em()->getConnection()->fetchAllAssociative('SELECT day_of_week, start_time, duration_minutes FROM venue_training_slot WHERE schedule_plan_id = ? AND venue_id = ? ORDER BY day_of_week, start_time, duration_minutes', [$planId, $venue->getId()]);
    }

    /** Le début de la dernière réponse, pour un message d'échec lisible (une page d'erreur HTML est longue). */
    private function excerpt(): string
    {
        return substr(strip_tags((string) $this->client->getResponse()->getContent()), 0, 300);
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
