<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\CalendarEntry;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\SeasonStatus;
use App\Service\ClubGenerationLock;
use App\Service\MatchPlacementLock;
use App\Service\SchedulePlanProvisioner;
use App\Service\SeasonResolver;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\StrongDeletionDecorTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Redis;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 6, PR 8b, ligne 34 du plan, abus ; contrat §5 « PR 8b ») : les règles et les passerelles d'un planning se
 * lisent et s'écrivent par `/api/constraints` et `/api/team_links` en nommant le plan, et seul un gestionnaire du club,
 * sur une saison ouverte, y écrit. Le plan ou la copie d'un autre club répond le même 404 qu'un plan ou une copie
 * inconnus, en lecture comme en écriture ; un Membre lit, n'écrit pas (403) ; une saison archivée refuse (409), y
 * compris quand l'en-tête nomme une saison ouverte et que le plan visé est celui de la saison archivée ; l'ancienne
 * route des coches de période, `/api/constraint_period_overrides`, n'existe plus (404). Rien n'est écrit sur un refus.
 *
 * Lot 6, PR 8b2 (ligne 52 du plan, contrat A3) : « Reprendre les règles du planning de saison »
 * (`POST /api/schedule_plans/{id}/retake-season-rules`) suit les mêmes gardes — plan d'un autre club 404 identique, Membre
 * 403, saison archivée 409 — plus le planning de saison lui-même (422) et une génération ou un placement en cours (409
 * `generation_in_progress`) ; seul ce que le planning de saison a validé est repris. Le geste de bout en bout (février
 * remis au planning de saison, sa fermeture datée gardée, Pâques intactes, la génération qui en tient compte) :
 * `chaque-planning-vit-dans-sa-bulle.feature`, scénario « Reprendre les règles du planning de saison… ».
 *
 * Le geste de bout en bout (modifier, éteindre, supprimer une règle dans une période, et la génération qui en
 * tient compte) : `chaque-planning-vit-dans-sa-bulle.feature` ; les passerelles d'une période, au plan :
 * `Integration/Plans/PeriodLinksAreItsOwnTest`. Les sweeps d'accès (`MemberWriteSweepTest`,
 * `AccessDeclarationSweepTest`) couvrent toute route d'écriture ; celui-ci fixe le contrat des routes par plan.
 *
 * Décor : un club dont la seule saison est la saison passée (ouverte tant qu'aucune saison ne contient aujourd'hui), deux
 * équipes liées par une passerelle et une règle de tout le club, saisies par le gestionnaire au planning de saison,
 * puis des vacances de février et de Pâques nées après elles : chacune porte une copie de la règle et de la passerelle.
 *
 * Bloquant (axe *tenant isolation*, routes neuves par plan) : step `Blocking suite` de `ci.yml` et
 * `docs/testing/blocking-tests.md`.
 */
#[Group('phase1')]
#[Group('integration')]
final class PlanRulesApiTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use StrongDeletionDecorTrait;

    private const string UNKNOWN = '00000000-0000-4000-8000-0000000000cd';

    /** « Reprendre les règles du planning de saison » (lot 6, PR 8b2, contrat A3). */
    private const string RETAKE = '/api/schedule_plans/%s/retake-season-rules';

    private KernelBrowser $client;

    private string $seasonPlanId;

    private string $february;

    private string $easter;

    private Team $sm1;

    private Team $sm2;

    private Team $u15;

    /** La règle « pas le dimanche » du planning de saison, et sa copie dans février. */
    private string $ruleId;

    private string $ruleCopy;

    /** La passerelle SM1 ↔ SM2 du planning de saison, et sa copie dans février. */
    private string $linkId;

    private string $linkCopy;

    /** Lire les règles ou les passerelles du plan d'un autre club : le même 404 qu'un plan inconnu, au corps près. */
    public function testReadingAnotherClubsPlanAnswersTheSame404AsAnUnknownPlan(): void
    {
        $mine = [$this->seasonPlanId, $this->february];
        $this->seedDeletionClub('regles-du-plan-lecteur');

        foreach (['constraints', 'team_links'] as $route) {
            $this->client->request('GET', '/api/' . $route . '?schedulePlanId=' . self::UNKNOWN, [], [], $this->deletionHeaders(null, null));
            $unknown = $this->answerWithoutTrace();
            self::assertSame(404, $unknown[0], $route . ' : un plan inconnu répond 404');
            foreach ($mine as $planId) {
                $this->client->request('GET', '/api/' . $route . '?schedulePlanId=' . $planId, [], [], $this->deletionHeaders(null, null));
                self::assertSame($unknown, $this->answerWithoutTrace(), $route . ' : le plan d\'un autre club répond comme un plan inconnu');
            }
        }
    }

    /**
     * Modifier, éteindre ou supprimer la copie d'un autre club, supprimer sa passerelle, créer une passerelle dans son
     * plan : le même 404 qu'une copie ou un plan inconnus, et rien n'est écrit, ni chez lui ni chez celui qui essaie.
     */
    public function testWritingIntoAnotherClubsPlanAnswersTheSame404AndWritesNothing(): void
    {
        $victim = $this->club;
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);
        $this->seedDeletionClub('regles-du-plan-attaquant');
        $x1 = $this->deletionTeam('X1');
        $x2 = $this->deletionTeam('X2');
        $attackerPlan = SeasonPlanOf::id(self::getContainer(), $this->season->getId());

        $writes = [
            'modifier la copie' => ['PUT', '/api/constraints/%s', $this->ruleCopy, $this->ruleBody(['isActive' => false, 'name' => 'détournée'])],
            'supprimer la copie' => ['DELETE', '/api/constraints/%s', $this->ruleCopy, null],
            'supprimer la passerelle' => ['DELETE', '/api/team_links/%s', $this->linkCopy, null],
        ];
        foreach ($writes as $gesture => [$method, $path, $theirs, $body]) {
            $this->send($method, \sprintf($path, self::UNKNOWN), $body);
            $unknown = $this->answerWithoutTrace();
            $this->send($method, \sprintf($path, $theirs), $body);
            self::assertSame(404, $unknown[0], $gesture . ' : une cible inconnue répond 404');
            self::assertSame($unknown, $this->answerWithoutTrace(), $gesture . ' : la cible d\'un autre club répond comme une cible inconnue');
        }

        $link = ['teamAId' => $x1->getId(), 'teamBId' => $x2->getId(), 'linkType' => 'NOT_SIMULTANEOUS'];
        $this->send('POST', '/api/team_links', [...$link, 'schedulePlanId' => self::UNKNOWN]);
        $unknown = $this->answerWithoutTrace();
        $this->send('POST', '/api/team_links', [...$link, 'schedulePlanId' => $this->february]);
        self::assertSame(404, $unknown[0], 'créer une passerelle dans un plan inconnu répond 404');
        self::assertSame($unknown, $this->answerWithoutTrace(), 'créer une passerelle dans le plan d\'un autre club répond comme dans un plan inconnu');
        self::assertSame(0, $this->linkCount($attackerPlan), 'la passerelle refusée n\'est pas rangée chez celui qui essaie');

        $this->club = $victim;
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'aucune règle ni passerelle du club visé n\'est écrite');
    }

    /** Un Membre lit les règles et les passerelles de la période, telles qu'elle les porte ; il ne les écrit pas. */
    public function testAMemberReadsThePlanRulesButCannotWriteThem(): void
    {
        $member = $this->memberOfClub();
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        $rules = $this->listOf('constraints', $this->february, $member);
        self::assertSame(200, $this->httpStatus(), 'un Membre lit les règles de février');
        $copy = $this->itemWithId($rules, $this->ruleCopy);
        self::assertNotNull($copy, 'février sert sa copie de la règle');
        self::assertSame([$this->february, $this->ruleId], [$copy['schedulePlanId'] ?? null, $copy['copiedFromId'] ?? null], 'la copie dit son plan et son origine');
        self::assertNull($this->itemWithId($rules, $this->ruleId), 'février ne sert pas la règle du planning de saison');

        $links = $this->listOf('team_links', $this->february, $member);
        self::assertSame(200, $this->httpStatus(), 'un Membre lit les passerelles de février');
        self::assertSame([$this->linkCopy], array_column($links, 'id'), 'février sert sa copie de la passerelle, et elle seule');

        $writes = [
            ['PUT', '/api/constraints/' . $this->ruleCopy, $this->ruleBody(['isActive' => false])],
            ['DELETE', '/api/constraints/' . $this->ruleCopy, null],
            ['DELETE', '/api/team_links/' . $this->linkCopy, null],
            ['POST', '/api/team_links', ['teamAId' => $this->sm1->getId(), 'teamBId' => $this->u15->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $this->february]],
        ];
        foreach ($writes as [$method, $url, $body]) {
            $this->send($method, $url, $body, $member);
            self::assertSame(403, $this->httpStatus(), $method . ' ' . $url . ' : un Membre n\'écrit pas');
        }
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');
    }

    /** Une saison archivée est en lecture seule : modifier, supprimer une copie ou créer une passerelle dans sa période est refusé. */
    public function testAnArchivedSeasonRefusesEveryWriteOnItsPlans(): void
    {
        $archived = $this->season;
        $this->openTheCurrentSeason();
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        $writes = [
            ['PUT', '/api/constraints/' . $this->ruleCopy, $this->ruleBody(['isActive' => false])],
            ['DELETE', '/api/constraints/' . $this->ruleCopy, null],
            ['DELETE', '/api/team_links/' . $this->linkCopy, null],
            ['POST', '/api/team_links', ['teamAId' => $this->sm1->getId(), 'teamBId' => $this->u15->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $this->february]],
        ];
        foreach ($writes as [$method, $url, $body]) {
            $this->send($method, $url, $body, null, $archived);
            self::assertSame(409, $this->httpStatus(), $method . ' ' . $url . ' : une saison archivée refuse');
        }
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');
    }

    /**
     * L'en-tête nomme la saison ouverte, le plan visé est une période de la saison archivée : refusé, et rien n'est écrit,
     * ni dans la période archivée, ni au planning de la saison ouverte (le plan nommé n'est jamais remplacé par un autre).
     */
    public function testAPlanOfTheArchivedSeasonCannotBeWrittenFromTheOpenSeason(): void
    {
        $current = $this->openTheCurrentSeason();
        $archived = $this->season;
        $this->season = $current;
        $a = $this->deletionTeam('SM1 ouverte');
        $b = $this->deletionTeam('SM2 ouverte');
        $currentPlan = SeasonPlanOf::id(self::getContainer(), $current->getId());
        $this->season = $archived;
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter, $currentPlan]);

        $this->send('POST', '/api/team_links', ['teamAId' => $a->getId(), 'teamBId' => $b->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $this->february], null, $current);
        self::assertContains($this->httpStatus(), [404, 409], 'créer une passerelle dans une période de la saison archivée est refusé');
        $this->send('PUT', '/api/constraints/' . $this->ruleCopy, $this->ruleBody(['isActive' => false]), null, $current);
        self::assertContains($this->httpStatus(), [404, 409], 'modifier une copie de la saison archivée est refusé');
        $this->send('DELETE', '/api/team_links/' . $this->linkCopy, null, null, $current);
        self::assertContains($this->httpStatus(), [404, 409], 'supprimer une passerelle de la saison archivée est refusé');

        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter, $currentPlan]), 'rien n\'est écrit, ni dans la saison archivée, ni dans la saison ouverte');
    }

    /** L'ancienne route des coches de période n'existe plus : lire ou écrire par elle répond 404, et la copie ne bouge pas. */
    public function testTheFormerPeriodRulesRouteIsGone(): void
    {
        $this->client->request('GET', '/api/constraint_period_overrides?schedulePlanId=' . $this->february, [], [], $this->deletionHeaders(null, null));
        self::assertSame(404, $this->httpStatus(), 'la liste de l\'ancienne route n\'existe plus');
        $this->send('PUT', '/api/constraint_period_overrides/' . $this->ruleCopy, ['isActive' => false]);
        self::assertSame(404, $this->httpStatus(), 'l\'écriture de l\'ancienne route n\'existe plus');
        self::assertTrue($this->isActive($this->ruleCopy), 'la copie garde sa coche');
    }

    /**
     * Abus (lot 6, PR 8b, revue de sécurité F1) : une copie de période ne change jamais d'entrée de calendrier. La dater
     * de l'entrée de Pâques la ferait sortir des règles de février et entrer dans la sélection datée de Pâques, sous le
     * même identifiant émis au moteur que la copie de Pâques. Refusé 422, rien n'est écrit, et la liste de Pâques ne la
     * sert pas ; témoin : la même copie, renvoyée avec sa propre entrée (aucune, comme la ligne servie), s'écrit.
     */
    public function testACopyNeverMovesToAnotherCalendarEntry(): void
    {
        $easterEntry = $this->entryOf($this->easter);
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        $this->send('PUT', '/api/constraints/' . $this->ruleCopy, $this->ruleBody(['calendarEntryId' => $easterEntry]));

        self::assertSame(422, $this->httpStatus(), 'une copie ne se date pas d\'une autre entrée : ' . $this->client->getResponse()->getContent());
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT calendar_entry_id FROM "constraint" WHERE id = ?', [$this->ruleCopy]), 'la copie reste sans entrée, dans février');
        self::assertNull($this->itemWithId($this->listOf('constraints', $this->easter), $this->ruleCopy), 'Pâques ne sert pas la copie de février');

        $this->send('PUT', '/api/constraints/' . $this->ruleCopy, $this->ruleBody(['calendarEntryId' => null, 'isActive' => false]));
        self::assertSame(200, $this->httpStatus(), 'témoin : la copie renvoyée avec sa propre entrée s\'écrit — ' . $this->client->getResponse()->getContent());
        self::assertFalse($this->isActive($this->ruleCopy), 'témoin : la coche est écrite');
    }

    /**
     * Abus (revue de sécurité F1) : un `calendarEntryId` qui n'est pas un identifiant, sur une copie de période comme sur
     * une règle du planning de saison, est refusé proprement (400 ou 422, jamais 500 ni détail SQL), et rien n'est écrit.
     */
    public function testAMalformedCalendarEntryIdIsRefusedCleanly(): void
    {
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        foreach (['la copie de février' => $this->ruleCopy, 'la règle du planning de saison' => $this->ruleId] as $what => $id) {
            $this->send('PUT', '/api/constraints/' . $id, $this->ruleBody(['calendarEntryId' => 'pas-un-identifiant']));
            self::assertContains($this->httpStatus(), [400, 422], $what . ' : un identifiant mal formé est refusé proprement — ' . $this->client->getResponse()->getContent());
        }
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');
    }

    /**
     * Lot 6, PR 8b2 (ligne 52 du plan, abus) : « Reprendre les règles du planning de saison » sur le plan d'un autre club
     * répond le même 404 qu'un plan inconnu, et rien n'est écrit, ni chez lui ni chez celui qui essaie.
     */
    public function testRetakingSeasonRulesInAnotherClubsPlanAnswersTheSame404AndWritesNothing(): void
    {
        $victim = $this->club;
        $this->dimTheFebruaryCopy();
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);
        $this->seedDeletionClub('regles-du-plan-repreneur');
        $attackerPlan = SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $attackerBefore = $this->rulesAndLinksOf([$attackerPlan]);

        $this->send('POST', \sprintf(self::RETAKE, self::UNKNOWN), []);
        $unknown = $this->answerWithoutTrace();
        self::assertSame(404, $unknown[0], 'reprendre dans un plan inconnu répond 404');
        foreach ([$this->february, $this->seasonPlanId] as $theirs) {
            $this->send('POST', \sprintf(self::RETAKE, $theirs), []);
            self::assertSame($unknown, $this->answerWithoutTrace(), 'reprendre dans le plan d\'un autre club répond comme dans un plan inconnu');
        }
        self::assertSame($attackerBefore, $this->rulesAndLinksOf([$attackerPlan]), 'rien n\'est écrit chez celui qui essaie');

        $this->club = $victim;
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit chez le club visé');
    }

    /** Lot 6, PR 8b2 (ligne 52) : un Membre ne reprend pas les règles du planning de saison (403), et rien n'est écrit. */
    public function testAMemberCannotRetakeSeasonRules(): void
    {
        $member = $this->memberOfClub();
        $this->dimTheFebruaryCopy();
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        $this->send('POST', \sprintf(self::RETAKE, $this->february), [], $member);

        self::assertSame(403, $this->httpStatus(), 'un Membre ne reprend pas les règles');
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');
    }

    /** Lot 6, PR 8b2 (ligne 52) : reprendre les règles du planning de saison dans le planning de saison lui-même n'a pas de sens : 422, rien n'est écrit. */
    public function testRetakingSeasonRulesIntoTheSeasonPlanIsRefused(): void
    {
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        $this->send('POST', \sprintf(self::RETAKE, $this->seasonPlanId), []);

        self::assertSame(422, $this->httpStatus(), 'le planning de saison ne reprend pas ses propres règles — ' . $this->client->getResponse()->getContent());
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');
    }

    /**
     * Lot 6, PR 8b2 (ligne 52) : dans une saison archivée, reprendre est refusé (409), que l'en-tête nomme la saison
     * archivée ou la saison ouverte ; rien n'est écrit.
     */
    public function testAnArchivedSeasonRefusesToRetakeSeasonRules(): void
    {
        $this->dimTheFebruaryCopy();
        $archived = $this->season;
        $current = $this->openTheCurrentSeason();
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        $this->send('POST', \sprintf(self::RETAKE, $this->february), [], null, $archived);
        self::assertSame(409, $this->httpStatus(), 'une saison archivée refuse la reprise — ' . $this->client->getResponse()->getContent());
        $this->send('POST', \sprintf(self::RETAKE, $this->february), [], null, $current);
        self::assertContains($this->httpStatus(), [404, 409], 'depuis la saison ouverte, reprendre dans une période de la saison archivée est refusé');

        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');
    }

    /**
     * Lot 6, PR 8b2 (ligne 51, variante de la ligne 52 ; décision 11) : seul ce que le planning de saison a VALIDÉ est
     * repris. La règle et la passerelle validées reviennent dans février, telles qu'en saison (la copie éteinte et
     * renommée dans février est remplacée) ; une règle saisie depuis au planning de saison, sans valider, n'arrive pas.
     * La réponse compte ce qui est repris : 1 règle, 1 passerelle. Pâques et le planning de saison ne bougent pas.
     */
    public function testOnlyWhatTheSeasonPlanValidatedIsRetaken(): void
    {
        $this->settleSeasonPlan($this->season);
        $this->dimTheFebruaryCopy();
        $this->send('DELETE', '/api/team_links/' . $this->linkCopy, null);
        self::assertSame(204, $this->httpStatus(), 'décor : la passerelle se supprime dans février');
        $this->send('POST', '/api/constraints', [
            'name' => 'Toutes les équipes · pas le samedi', 'scope' => 'CLUB', 'family' => 'DAY', 'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [6]], 'isActive' => true,
        ]);
        self::assertSame(201, $this->httpStatus(), 'décor : une règle se saisit au planning de saison, sans valider — ' . $this->client->getResponse()->getContent());
        $pending = $this->createdId();
        $untouched = $this->rulesAndLinksOf([$this->seasonPlanId, $this->easter]);

        $this->send('POST', \sprintf(self::RETAKE, $this->february), []);

        self::assertSame(200, $this->httpStatus(), 'reprendre les règles du planning de saison — ' . $this->client->getResponse()->getContent());
        self::assertSame(['rules' => 1, 'links' => 1], $this->responseJson(), 'la reprise compte 1 règle et 1 passerelle');
        self::assertSame('', $this->copyIn($this->february, 'constraint', $pending), 'la règle saisie sans valider n\'arrive pas dans février');
        $copy = $this->itemWithId($this->listOf('constraints', $this->february), $this->ruleCopy);
        self::assertNotNull($copy, 'février sert de nouveau la copie de la règle validée');
        self::assertSame(['Toutes les équipes · pas le dimanche', true, $this->ruleId], [$copy['name'] ?? null, $copy['isActive'] ?? null, $copy['copiedFromId'] ?? null], 'la copie reprend le nom et la coche du planning de saison');
        self::assertSame([$this->linkCopy], array_column($this->listOf('team_links', $this->february), 'id'), 'la passerelle supprimée dans février revient, seule');
        self::assertSame($untouched, $this->rulesAndLinksOf([$this->seasonPlanId, $this->easter]), 'ni le planning de saison ni Pâques ne changent');
    }

    /**
     * Lot 6, PR 8b2 (contrat A3) : une génération ou un placement de matchs du club en cours refuse la reprise (409
     * `generation_in_progress`), rien n'est écrit et le verrou reste à qui le tient.
     */
    public function testRetakingSeasonRulesIsRefusedWhileAGenerationOrAPlacementRuns(): void
    {
        $this->settleSeasonPlan($this->season);
        $this->dimTheFebruaryCopy();
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);
        $clubId = $this->club->getId();
        $locks = [
            'schedule_generation:club:' . $clubId => static fn (): ?string => self::getContainer()->get(ClubGenerationLock::class)->acquire($clubId, 60),
            'match_placement:club:' . $clubId => static fn (): ?string => self::getContainer()->get(MatchPlacementLock::class)->acquire($clubId, 60),
        ];
        foreach ($locks as $key => $acquire) {
            $held = $acquire();
            self::assertIsString($held, 'décor : le verrou ' . $key . ' est libre');

            $this->send('POST', \sprintf(self::RETAKE, $this->february), []);

            self::assertSame(409, $this->httpStatus(), $key . ' tenu : la reprise est refusée — ' . $this->client->getResponse()->getContent());
            self::assertSame('generation_in_progress', $this->responseJson()['code'] ?? null);
            self::assertSame($held, $this->redis()->get($key), 'le verrou reste à qui le tient');
            $this->redis()->del($key);
        }
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');
    }

    protected function tearDown(): void
    {
        if (isset($this->club)) {
            // DEL ciblé des seules clés du club du décor — jamais FLUSHALL.
            $this->redis()->del('schedule_generation:club:' . $this->club->getId());
            $this->redis()->del('match_placement:club:' . $this->club->getId());
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->seedDeletionClub('regles-du-plan', -1);
        $this->seasonPlanId = SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $this->sm1 = $this->deletionTeam('SM1');
        $this->sm2 = $this->deletionTeam('SM2');
        $this->u15 = $this->deletionTeam('U15');

        $this->send('POST', '/api/constraints', [
            'name' => 'Toutes les équipes · pas le dimanche', 'scope' => 'CLUB', 'family' => 'DAY', 'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [7]], 'isActive' => true,
        ]);
        self::assertSame(201, $this->httpStatus(), 'décor : la règle se saisit au planning de saison — ' . $this->client->getResponse()->getContent());
        $this->ruleId = $this->createdId();
        $this->send('POST', '/api/team_links', ['teamAId' => $this->sm1->getId(), 'teamBId' => $this->sm2->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $this->seasonPlanId]);
        self::assertSame(201, $this->httpStatus(), 'décor : la passerelle se saisit au planning de saison — ' . $this->client->getResponse()->getContent());
        $this->linkId = $this->createdId();

        $year = (int) $this->season->getStartDate()->format('Y') + 1;
        $this->february = $this->holidayPlan('Vacances de février', $year . '-02-16');
        $this->easter = $this->holidayPlan('Vacances de Pâques', $year . '-04-13');
        $this->ruleCopy = $this->copyIn($this->february, 'constraint', $this->ruleId);
        $this->linkCopy = $this->copyIn($this->february, 'team_link', $this->linkId);
        self::assertNotSame('', $this->copyIn($this->easter, 'constraint', $this->ruleId), 'décor : Pâques porte aussi sa copie de la règle');
    }

    /** Des vacances de la saison du décor, nées par le geste du serveur après la règle et la passerelle ; rend leur plan. */
    private function holidayPlan(string $title, string $start): string
    {
        $this->scopeGucToClub($this->club->getId());
        $monday = new DateTimeImmutable($start);
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle($title)
            ->setStartDate($monday)->setEndDate($monday->modify('+6 days'));
        $this->em()->persist($entry);
        $this->em()->flush();
        $planId = self::getContainer()->get(SchedulePlanProvisioner::class)->provisionPeriodPlan($entry->getId());
        self::assertIsString($planId);
        $this->em()->flush();

        return $planId;
    }

    /**
     * Février s'écarte du planning de saison : sa copie de la règle est renommée et éteinte. Une reprise l'y ramènerait ;
     * un refus la laisse ainsi (témoin de « rien n'est écrit »).
     */
    private function dimTheFebruaryCopy(): void
    {
        $this->send('PUT', '/api/constraints/' . $this->ruleCopy, $this->ruleBody(['name' => 'Février · pas le dimanche', 'isActive' => false]));
        self::assertSame(200, $this->httpStatus(), 'décor : la copie de février se modifie — ' . $this->client->getResponse()->getContent());
        self::assertFalse($this->isActive($this->ruleCopy), 'décor : la copie de février est éteinte');
    }

    /** Lecture DIRECTE de Redis : la sonde ne dépend pas du code des verrous qu'elle surveille. */
    private function redis(): Redis
    {
        $parts = parse_url((string) ($_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? 'redis://redis:6379/0'));
        \assert(\is_array($parts) && isset($parts['host']));
        $redis = new Redis;
        $redis->connect($parts['host'], (int) ($parts['port'] ?? 6379));
        if (isset($parts['pass'])) {
            $redis->auth($parts['pass']);
        }
        $database = ltrim((string) ($parts['path'] ?? ''), '/');
        if (ctype_digit($database)) {
            $redis->select((int) $database);
        }

        return $redis;
    }

    /** La saison qui contient aujourd'hui : la saison du décor devient alors archivée (lecture seule). */
    private function openTheCurrentSeason(): Season
    {
        $this->scopeGucToClub($this->club->getId());
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $current = (new Season)->setClubId($this->club->getId())->setName($year . '-' . ($year + 1))
            ->setStartDate(new DateTimeImmutable($year . '-08-01'))->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em()->persist($current);
        $this->em()->flush();
        SeasonPlanOf::id(self::getContainer(), $current->getId());

        return $current;
    }

    /**
     * Le corps complet d'une écriture de la règle du décor (un corps incomplet serait refusé 422 avant toute garde).
     *
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function ruleBody(array $changes): array
    {
        return [
            'name' => 'Toutes les équipes · pas le dimanche', 'scope' => 'CLUB', 'family' => 'DAY', 'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [7]], 'isActive' => true, ...$changes,
        ];
    }

    /** La copie, rangée dans le plan, d'une règle ou d'une passerelle d'origine (SQL de pointage) ; `''` sans elle. */
    private function copyIn(string $planId, string $table, string $originId): string
    {
        $this->scopeGucToClub($this->club->getId());
        $id = $this->em()->getConnection()->fetchOne(\sprintf('SELECT id FROM "%s" WHERE schedule_plan_id = ? AND copied_from_id = ?', $table), [$planId, $originId]);

        return \is_string($id) ? $id : '';
    }

    /**
     * Les règles et les passerelles des plans nommés, telles qu'en base, sous le club du décor.
     *
     * @param list<string> $planIds
     *
     * @return array<string, mixed>
     */
    private function rulesAndLinksOf(array $planIds): array
    {
        $this->scopeGucToClub($this->club->getId());
        $connection = $this->em()->getConnection();
        $state = [];
        foreach ($planIds as $planId) {
            $state[$planId] = [
                'rules' => $connection->fetchAllAssociative('SELECT id, name, config, is_active FROM "constraint" WHERE schedule_plan_id = ? ORDER BY id', [$planId]),
                'links' => $connection->fetchAllAssociative('SELECT id, team_a_id, team_b_id, link_type FROM team_link WHERE schedule_plan_id = ? ORDER BY id', [$planId]),
            ];
        }

        return $state;
    }

    private function linkCount(string $planId): int
    {
        $this->scopeGucToClub($this->club->getId());

        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM team_link WHERE schedule_plan_id = ?', [$planId]);
    }

    /** L'entrée de calendrier d'un plan de période (SQL de pointage). */
    private function entryOf(string $planId): string
    {
        $this->scopeGucToClub($this->club->getId());
        $entry = $this->em()->getConnection()->fetchOne('SELECT calendar_entry_id FROM schedule_plan WHERE id = ?', [$planId]);
        self::assertIsString($entry);

        return $entry;
    }

    private function isActive(string $ruleId): bool
    {
        $this->scopeGucToClub($this->club->getId());

        return (bool) $this->em()->getConnection()->fetchOne('SELECT is_active FROM "constraint" WHERE id = ?', [$ruleId]);
    }

    /**
     * La liste d'un plan, lue par la route (collection simple ou Hydra).
     *
     * @return list<array<string, mixed>>
     */
    private function listOf(string $route, string $planId, ?User $as = null): array
    {
        $this->client->request('GET', '/api/' . $route . '?schedulePlanId=' . $planId, [], [], $this->deletionHeaders($as, null));
        $json = $this->responseJson();
        $rows = \is_array($json['member'] ?? null) ? $json['member'] : $json;

        return array_values(array_filter($rows, \is_array(...)));
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>|null
     */
    private function itemWithId(array $items, string $id): ?array
    {
        foreach ($items as $item) {
            if ($id === ($item['id'] ?? null)) {
                return $item;
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $method, string $url, ?array $body, ?User $as = null, ?Season $season = null): void
    {
        $this->client->request($method, $url, [], [], $this->deletionHeaders($as, $season), null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function createdId(): string
    {
        $id = $this->responseJson()['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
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
