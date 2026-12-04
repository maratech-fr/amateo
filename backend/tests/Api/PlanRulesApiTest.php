<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\CalendarEntry;
use App\Entity\PlanTeamLink;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamLink;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\SeasonStatus;
use App\Enum\TeamLinkType;
use App\Service\ClubGenerationLock;
use App\Service\MatchPlacementLock;
use App\Service\ScheduleConstraintBuilder;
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
 * Promesse (lot 6, PR 8b, ligne 34 du plan, abus ; contrat §5 « PR 8b ») : les règles d'un planning se lisent et
 * s'écrivent par `/api/constraints` en nommant le plan, et seul un gestionnaire du club, sur une saison ouverte, y écrit.
 * Le plan ou la copie d'un autre club répond le même 404 qu'un plan ou une copie inconnus, en lecture comme en écriture ;
 * un Membre lit, n'écrit pas (403) ; une saison archivée refuse (409), y compris quand l'en-tête nomme une saison ouverte
 * et que le plan visé est celui de la saison archivée ; l'ancienne route des coches de période,
 * `/api/constraint_period_overrides`, n'existe plus (404). Rien n'est écrit sur un refus.
 *
 * Lot 11, PR 1 (abus, plan §7 et §11) : une passerelle vit dans la STRUCTURE de la saison, jamais dans un planning.
 * La créer ou la lister en nommant un plan (le planning de saison, une période, le plan d'un autre club ou un plan
 * inconnu) répond le même 422, sans dire si le plan existe, et rien n'est écrit ; ses deux équipes ne se changent plus
 * (422, vers une équipe du club comme d'un autre club) ; une saison en porte 50 au plus. La demande d'entraînement que
 * ces passerelles produisent : `CrossStack/TeamLinkPayloadParityTest` ; le geste de bout en bout :
 * `les-passerelles-vivent-dans-la-structure.feature`.
 *
 * Lot 6, PR 8b2 (ligne 52 du plan, contrat A3) : « Reprendre les règles du planning de saison »
 * (`POST /api/schedule_plans/{id}/retake-season-rules`) suit les mêmes gardes — plan d'un autre club 404 identique, Membre
 * 403, saison archivée 409 — plus le planning de saison lui-même (422) et une génération ou un placement en cours (409
 * `generation_in_progress`) ; seul ce que le planning de saison a validé est repris. Le geste de bout en bout (février
 * remis au planning de saison, sa fermeture datée gardée, Pâques intactes, la génération qui en tient compte) :
 * `chaque-planning-vit-dans-sa-bulle.feature`, scénario « Reprendre les règles du planning de saison… ».
 *
 * Lot 11, PR 2 (plan §5 « Backend, PR 2 », abus §11) : la case d'une passerelle dans un planning
 * (`/api/plan_team_links`) se lit en nommant le plan et s'écrit seule — sa coche et son intensité, préférée ou
 * obligatoire (`PREFERRED`/`HARD`, le vocabulaire de `/api/team_links`) ; elle ne se crée ni ne se supprime par l'API.
 * Mêmes gardes que les règles : plan ou case d'un autre club = le 404 d'une cible inconnue, Membre 403, saison archivée
 * 409 (forme sans tirets de l'identifiant comprise), un identifiant mal formé refusé proprement. « Reprendre » remet
 * case et intensité de la période à celles du planning de saison en vigueur, à défaut sa case de travail (T11). Le
 * geste de bout en bout : `les-passerelles-vivent-dans-la-structure.feature` (C2, la demande par planning) et
 * `chaque-planning-vit-dans-sa-bulle.feature` (C5, « Reprendre »).
 *
 * Le geste de bout en bout (modifier, éteindre, supprimer une règle dans une période, et la génération qui en
 * tient compte) : `chaque-planning-vit-dans-sa-bulle.feature`. Les sweeps d'accès (`MemberWriteSweepTest`,
 * `AccessDeclarationSweepTest`) couvrent toute route d'écriture ; celui-ci fixe le contrat des routes par plan.
 *
 * Décor : un club dont la seule saison est la saison passée (ouverte tant qu'aucune saison ne contient aujourd'hui), deux
 * équipes liées par une passerelle de structure et une règle de tout le club saisie au planning de saison, puis des
 * vacances de février et de Pâques nées après elles : chacune porte une copie de la règle et la case de la passerelle.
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

    /** La passerelle SM1 ↔ SM2 de la structure de la saison. */
    private string $linkId;

    /** Lire les règles ou les cases de passerelle du plan d'un autre club : le même 404 qu'un plan inconnu, au corps près. */
    public function testReadingAnotherClubsPlanAnswersTheSame404AsAnUnknownPlan(): void
    {
        $mine = [$this->seasonPlanId, $this->february];
        $this->seedDeletionClub('regles-du-plan-lecteur');

        foreach (['constraints', 'plan_team_links'] as $route) {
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
     * Modifier, éteindre ou supprimer la copie d'un autre club, supprimer ou modifier sa passerelle, décocher ou durcir sa
     * case dans un planning : le même 404 qu'une cible inconnue, et rien n'est écrit, ni chez lui ni chez celui qui essaie.
     */
    public function testWritingIntoAnotherClubsPlanAnswersTheSame404AndWritesNothing(): void
    {
        $victim = $this->club;
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);
        $this->seedDeletionClub('regles-du-plan-attaquant');
        $x1 = $this->deletionTeam('X1');
        $x2 = $this->deletionTeam('X2');
        $attackerSeason = $this->season->getId();

        $link = ['teamAId' => $x1->getId(), 'teamBId' => $x2->getId(), 'linkType' => 'NOT_SIMULTANEOUS'];
        $writes = [
            'modifier la copie' => ['PUT', '/api/constraints/%s', $this->ruleCopy, $this->ruleBody(['isActive' => false, 'name' => 'détournée'])],
            'supprimer la copie' => ['DELETE', '/api/constraints/%s', $this->ruleCopy, null],
            'supprimer la passerelle' => ['DELETE', '/api/team_links/%s', $this->linkId, null],
            'modifier la passerelle' => ['PUT', '/api/team_links/%s', $this->linkId, $link],
            'décocher la case de février' => ['PUT', '/api/plan_team_links/%s', $this->caseIn($this->february), ['participates' => false]],
            'durcir la case du planning de saison' => ['PUT', '/api/plan_team_links/%s', $this->caseIn($this->seasonPlanId), ['trainingIntensity' => 'HARD']],
        ];
        foreach ($writes as $gesture => [$method, $path, $theirs, $body]) {
            $this->send($method, \sprintf($path, self::UNKNOWN), $body);
            $unknown = $this->answerWithoutTrace();
            $this->send($method, \sprintf($path, $theirs), $body);
            self::assertSame(404, $unknown[0], $gesture . ' : une cible inconnue répond 404');
            self::assertSame($unknown, $this->answerWithoutTrace(), $gesture . ' : la cible d\'un autre club répond comme une cible inconnue');
        }
        self::assertSame(0, $this->linkCountOfSeason($attackerSeason), 'aucune passerelle n\'est rangée chez celui qui essaie');

        $this->club = $victim;
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'aucune règle, passerelle ni case du club visé n\'est écrite');
    }

    /**
     * Lot 11 (C4, abus) : une passerelle se crée dans la structure, jamais dans un planning. La créer en nommant un plan
     * (le planning de saison, une période, le plan d'un autre club, un plan inconnu) répond le même 422, au corps près,
     * sans dire si le plan existe ni à qui il est ; la lister en nommant un plan aussi. Rien n'est écrit. Témoin : la
     * même passerelle, sans plan, se crée.
     */
    public function testALinkIsNeverCreatedNorListedInAPlan(): void
    {
        $victimPlan = $this->february;
        $this->seedDeletionClub('passerelle-dans-un-plan');
        $x1 = $this->deletionTeam('X1');
        $x2 = $this->deletionTeam('X2');
        $season = $this->season->getId();
        $ownPlan = SeasonPlanOf::id(self::getContainer(), $season);
        $link = ['teamAId' => $x1->getId(), 'teamBId' => $x2->getId(), 'linkType' => 'NOT_SIMULTANEOUS'];

        $this->send('POST', '/api/team_links', [...$link, 'schedulePlanId' => self::UNKNOWN]);
        $unknown = $this->answerWithoutTrace();
        self::assertSame(422, $unknown[0], 'créer une passerelle dans un plan inconnu répond 422 — ' . $this->client->getResponse()->getContent());
        self::assertStringContainsString(
            'Une passerelle se crée dans la structure du club, pas dans un planning.',
            json_encode($unknown[1], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            'le refus dit où une passerelle se crée',
        );
        foreach (['son planning de saison' => $ownPlan, 'le plan d\'un autre club' => $victimPlan] as $what => $planId) {
            $this->send('POST', '/api/team_links', [...$link, 'schedulePlanId' => $planId]);
            self::assertSame($unknown, $this->answerWithoutTrace(), 'créer une passerelle dans ' . $what . ' répond comme dans un plan inconnu');
            $this->client->request('GET', '/api/team_links?schedulePlanId=' . $planId, [], [], $this->deletionHeaders(null, null));
            self::assertSame(422, $this->httpStatus(), 'lister les passerelles de ' . $what . ' répond 422');
        }
        self::assertSame(0, $this->linkCountOfSeason($season), 'aucune passerelle n\'est créée');

        $this->send('POST', '/api/team_links', $link);
        self::assertSame(201, $this->httpStatus(), 'témoin : la même passerelle, sans plan, se crée — ' . $this->client->getResponse()->getContent());
        self::assertSame(1, $this->linkCountOfSeason($season), 'témoin : elle est rangée dans la saison');
    }

    /**
     * Lot 11 (T1, abus) : les deux équipes d'une passerelle ne se changent pas — la case de chaque planning porte ce
     * couple. Changer une équipe, vers une équipe du club ou d'un autre club, répond 422 et rien n'est écrit. Témoin :
     * le même couple, renvoyé avec un autre type, s'écrit.
     */
    public function testTheTwoTeamsOfALinkNeverChange(): void
    {
        [$club, $season, $manager] = [$this->club, $this->season, $this->manager];
        $this->seedDeletionClub('passerelle-couple-etranger');
        $foreign = $this->deletionTeam('Étrangère');
        [$this->club, $this->season, $this->manager] = [$club, $season, $manager];
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        foreach (['une équipe du club' => $this->u15, 'une équipe d\'un autre club' => $foreign] as $what => $other) {
            $this->send('PUT', '/api/team_links/' . $this->linkId, ['teamAId' => $this->sm1->getId(), 'teamBId' => $other->getId(), 'linkType' => 'NOT_SIMULTANEOUS']);
            self::assertSame(422, $this->httpStatus(), 'changer le couple vers ' . $what . ' est refusé — ' . $this->client->getResponse()->getContent());
            self::assertStringContainsString('supprimez-la et créez-en une autre', (string) $this->client->getResponse()->getContent(), 'le refus dit quoi faire, vers ' . $what);
        }
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');

        $this->send('PUT', '/api/team_links/' . $this->linkId, ['teamAId' => $this->sm2->getId(), 'teamBId' => $this->sm1->getId(), 'linkType' => 'BACK_TO_BACK']);
        self::assertSame(200, $this->httpStatus(), 'témoin : le même couple, dans l\'autre sens, avec un autre type, s\'écrit — ' . $this->client->getResponse()->getContent());
    }

    /**
     * Lot 11 (T1) : une saison porte 50 passerelles au plus, quel que soit le nombre de ses plannings — la 51ᵉ est
     * refusée 422 et n'est pas écrite. Témoin : la 50ᵉ se crée. Le miroir du plafond du moteur :
     * `CrossStack/TeamLinkPayloadParityTest::testWriteCapMirrorsTheEngineEdgeCap`.
     */
    public function testASeasonCarriesFiftyLinksAtMost(): void
    {
        $teams = [$this->sm1, $this->sm2, $this->u15];
        for ($i = 1; $i <= 8; ++$i) {
            $teams[] = $this->deletionTeam('Équipe ' . $i);
        }
        $couples = [];
        foreach ($teams as $a => $teamA) {
            foreach (\array_slice($teams, $a + 1) as $teamB) {
                if ([$this->sm1, $this->sm2] !== [$teamA, $teamB]) {
                    $couples[] = [$teamA->getId(), $teamB->getId()];
                }
            }
        }
        $this->scopeGucToClub($this->club->getId());
        foreach (\array_slice($couples, 0, 48) as [$a, $b]) {
            [$a, $b] = strcasecmp($a, $b) < 0 ? [$a, $b] : [$b, $a];
            $this->em()->persist((new TeamLink)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
                ->setTeamAId($a)->setTeamBId($b)->setLinkType(TeamLinkType::NOT_SIMULTANEOUS));
        }
        $this->em()->flush();
        self::assertSame(49, $this->linkCountOfSeason($this->season->getId()), 'décor : 49 passerelles dans la saison');

        $this->send('POST', '/api/team_links', ['teamAId' => $couples[48][0], 'teamBId' => $couples[48][1], 'linkType' => 'NOT_SIMULTANEOUS']);
        self::assertSame(201, $this->httpStatus(), 'témoin : la 50ᵉ se crée — ' . $this->client->getResponse()->getContent());
        $this->send('POST', '/api/team_links', ['teamAId' => $couples[49][0], 'teamBId' => $couples[49][1], 'linkType' => 'NOT_SIMULTANEOUS']);
        self::assertSame(422, $this->httpStatus(), 'la 51ᵉ est refusée — ' . $this->client->getResponse()->getContent());
        self::assertSame(50, $this->linkCountOfSeason($this->season->getId()), 'la 51ᵉ n\'est pas écrite');
    }

    /**
     * Un Membre lit les règles de la période, les passerelles de la structure et leurs cases dans la période ; il n'écrit
     * ni les unes, ni les autres, ni les cases.
     */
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

        $this->client->request('GET', '/api/team_links?seasonId=' . $this->season->getId(), [], [], $this->deletionHeaders($member, null));
        self::assertSame(200, $this->httpStatus(), 'un Membre lit les passerelles de la structure');
        $links = $this->responseJson();
        $links = \is_array($links['member'] ?? null) ? $links['member'] : $links;
        self::assertSame([$this->linkId], array_column($links, 'id'), 'la structure sert sa passerelle, et elle seule');
        $cases = $this->listOf('plan_team_links', $this->february, $member);
        self::assertSame(200, $this->httpStatus(), 'un Membre lit les cases de passerelle de février');
        self::assertSame([$this->caseIn($this->february)], array_column($cases, 'id'), 'février sert la case de sa passerelle, et elle seule');

        $writes = [
            ['PUT', '/api/plan_team_links/' . $this->caseIn($this->february), ['participates' => false]],
            ['PUT', '/api/constraints/' . $this->ruleCopy, $this->ruleBody(['isActive' => false])],
            ['DELETE', '/api/constraints/' . $this->ruleCopy, null],
            ['DELETE', '/api/team_links/' . $this->linkId, null],
            ['POST', '/api/team_links', ['teamAId' => $this->sm1->getId(), 'teamBId' => $this->u15->getId(), 'linkType' => 'NOT_SIMULTANEOUS']],
        ];
        foreach ($writes as [$method, $url, $body]) {
            $this->send($method, $url, $body, $member);
            self::assertSame(403, $this->httpStatus(), $method . ' ' . $url . ' : un Membre n\'écrit pas');
        }
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');
    }

    /**
     * Une saison archivée est en lecture seule : modifier, supprimer une copie de sa période, supprimer ou créer une
     * passerelle de sa structure, décocher ou durcir la case d'une passerelle dans l'un de ses plannings est refusé.
     */
    public function testAnArchivedSeasonRefusesEveryWriteOnItsPlans(): void
    {
        $archived = $this->season;
        $this->openTheCurrentSeason();
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        $writes = [
            ['PUT', '/api/plan_team_links/' . $this->caseIn($this->february), ['participates' => false]],
            ['PUT', '/api/plan_team_links/' . $this->caseIn($this->seasonPlanId), ['trainingIntensity' => 'HARD']],
            ['PUT', '/api/constraints/' . $this->ruleCopy, $this->ruleBody(['isActive' => false])],
            ['DELETE', '/api/constraints/' . $this->ruleCopy, null],
            ['DELETE', '/api/team_links/' . $this->linkId, null],
            ['POST', '/api/team_links', ['teamAId' => $this->sm1->getId(), 'teamBId' => $this->u15->getId(), 'linkType' => 'NOT_SIMULTANEOUS']],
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
     * La case d'une passerelle de la saison archivée non plus, sous son identifiant comme sous sa forme sans tirets, que
     * la base lit comme le même identifiant : la garde de saison ne se contourne pas par l'écriture de l'identifiant.
     */
    public function testAPlanOfTheArchivedSeasonCannotBeWrittenFromTheOpenSeason(): void
    {
        $current = $this->openTheCurrentSeason();
        $currentPlan = SeasonPlanOf::id(self::getContainer(), $current->getId());
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter, $currentPlan]);

        $this->send('PUT', '/api/constraints/' . $this->ruleCopy, $this->ruleBody(['isActive' => false]), null, $current);
        self::assertContains($this->httpStatus(), [404, 409], 'modifier une copie de la saison archivée est refusé');
        foreach ([$this->caseIn($this->february), str_replace('-', '', $this->caseIn($this->february))] as $caseId) {
            $this->send('PUT', '/api/plan_team_links/' . $caseId, ['participates' => false], null, $current);
            self::assertContains($this->httpStatus(), [404, 409], 'décocher la case ' . $caseId . ' d\'une période archivée est refusé — ' . $this->client->getResponse()->getContent());
        }
        $this->send('DELETE', '/api/team_links/' . $this->linkId, null, null, $current);
        self::assertContains($this->httpStatus(), [404, 409], 'supprimer une passerelle de la saison archivée est refusé');

        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter, $currentPlan]), 'rien n\'est écrit, ni dans la saison archivée, ni dans la saison ouverte');
    }

    /**
     * Lot 11, PR 2 (contrat §5) : la case d'une passerelle s'écrit dans son seul planning, et la demande de ce planning
     * suit tout de suite, même mise en cache. Décocher la case du planning de saison la retire de la demande du planning
     * de saison (déjà construite, donc en cache) ; passer celle de février en obligatoire la fait partir `MANDATORY` dans
     * la demande de février ; Pâques ne bouge pas. Les cases se lisent par plan (sans plan : le planning de saison), sans
     * le couple d'équipes, que porte la passerelle. Angle nommé : le contrat de la route et l'invalidation du cache ; le
     * jumeau de bout en bout, sans cache prouvé (l'enregistrement des demandes purge avant de composer), est C2,
     * `les-passerelles-vivent-dans-la-structure.feature`, « Décocher ou durcir une passerelle dans un planning… ».
     */
    public function testACaseIsWrittenInItsOwnPlanAndItsDemandFollowsAtOnce(): void
    {
        $seasonCase = $this->caseIn($this->seasonPlanId);
        $februaryCase = $this->caseIn($this->february);
        $easterBefore = $this->rulesAndLinksOf([$this->easter])[$this->easter]['cases'];

        $listed = $this->itemWithId($this->listOf('plan_team_links', $this->february), $februaryCase);
        self::assertSame(200, $this->httpStatus(), 'février sert ses cases de passerelle');
        self::assertSame(
            ['id' => $februaryCase, 'schedulePlanId' => $this->february, 'teamLinkId' => $this->linkId, 'participates' => true, 'trainingIntensity' => 'PREFERRED'],
            array_intersect_key($listed ?? [], array_flip(['id', 'schedulePlanId', 'teamLinkId', 'participates', 'trainingIntensity'])),
            'la case de février dit son plan, sa passerelle, sa coche et son intensité',
        );
        self::assertArrayNotHasKey('teamAId', $listed ?? [], 'la case ne sert pas le couple d\'équipes');
        self::assertArrayNotHasKey('teamBId', $listed ?? [], 'la case ne sert pas le couple d\'équipes');
        $this->client->request('GET', '/api/plan_team_links', [], [], $this->deletionHeaders(null, null));
        self::assertSame(200, $this->httpStatus(), 'sans plan nommé, les cases se lisent');
        $json = $this->responseJson();
        self::assertSame([$seasonCase], array_column(\is_array($json['member'] ?? null) ? $json['member'] : $json, 'id'), 'sans plan nommé : les cases du planning de saison');

        self::assertContains($this->linkId, array_column($this->demandOf($this->seasonPlanId), 'id'), 'décor : la demande du planning de saison porte la passerelle, et elle est en cache');
        $this->setCase($seasonCase, false, 'PREFERRED');
        self::assertContains($this->linkId, array_column($this->demandOf($this->seasonPlanId), 'id'), 'témoin : une écriture qui ne passe pas par l\'application laisse la demande en cache');
        $this->setCase($seasonCase, true, 'PREFERRED');

        $this->send('PUT', '/api/plan_team_links/' . $seasonCase, ['participates' => false]);
        self::assertSame(200, $this->httpStatus(), 'décocher la passerelle au planning de saison — ' . $this->client->getResponse()->getContent());
        self::assertSame([$seasonCase, false, 'PREFERRED'], [$this->responseJson()['id'] ?? null, $this->responseJson()['participates'] ?? null, $this->responseJson()['trainingIntensity'] ?? null], 'la réponse sert la case écrite');
        $this->send('PUT', '/api/plan_team_links/' . $februaryCase, ['trainingIntensity' => 'HARD']);
        self::assertSame(200, $this->httpStatus(), 'passer la passerelle en obligatoire dans février — ' . $this->client->getResponse()->getContent());

        self::assertSame([false, 'PREFERRED'], $this->caseState($seasonCase), 'la case du planning de saison est décochée, son intensité intacte');
        self::assertSame([true, 'HARD'], $this->caseState($februaryCase), 'la case de février est obligatoire, toujours cochée');
        self::assertSame($easterBefore, $this->rulesAndLinksOf([$this->easter])[$this->easter]['cases'], 'Pâques ne bouge pas');
        self::assertNotContains($this->linkId, array_column($this->demandOf($this->seasonPlanId), 'id'), 'la demande du planning de saison ne porte plus la passerelle : le cache a suivi');
        self::assertSame(
            [['id' => $this->linkId, 'teamAId' => $this->linkTeams()[0], 'teamBId' => $this->linkTeams()[1], 'intensity' => 'MANDATORY']],
            $this->demandOf($this->february),
            'la demande de février porte la passerelle, obligatoire',
        );
    }

    /**
     * Lot 11, PR 2 (abus, §6) : une case de passerelle naît avec son planning ou sa passerelle, jamais par l'API — la créer
     * ou la supprimer est refusé ; son intensité n'a que deux valeurs, préférée ou obligatoire — « éteinte » ou une valeur
     * inconnue répond 422. Rien n'est écrit. Témoin : la même case, passée en obligatoire, s'écrit.
     */
    public function testACaseIsNeitherCreatedNorDeletedAndHasTwoIntensities(): void
    {
        $februaryCase = $this->caseIn($this->february);
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        $this->send('POST', '/api/plan_team_links', ['schedulePlanId' => $this->february, 'teamLinkId' => $this->linkId, 'participates' => true, 'trainingIntensity' => 'PREFERRED']);
        self::assertContains($this->httpStatus(), [404, 405, 422], 'une case ne se crée pas par l\'API — ' . $this->client->getResponse()->getContent());
        $this->send('DELETE', '/api/plan_team_links/' . $februaryCase, null);
        self::assertContains($this->httpStatus(), [404, 405, 422], 'une case ne se supprime pas par l\'API — ' . $this->client->getResponse()->getContent());
        foreach (['OFF', 'TRES_FORT'] as $intensity) {
            $this->send('PUT', '/api/plan_team_links/' . $februaryCase, ['trainingIntensity' => $intensity]);
            self::assertSame(422, $this->httpStatus(), 'l\'intensité « ' . $intensity . ' » est refusée — ' . $this->client->getResponse()->getContent());
        }
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');

        $this->send('PUT', '/api/plan_team_links/' . $februaryCase, ['trainingIntensity' => 'HARD']);
        self::assertSame(200, $this->httpStatus(), 'témoin : la même case, passée en obligatoire, s\'écrit — ' . $this->client->getResponse()->getContent());
        self::assertSame([true, 'HARD'], $this->caseState($februaryCase), 'témoin : l\'intensité est écrite');
    }

    /**
     * Lot 11, PR 2 (abus) : un identifiant de plan ou de case qui n'en est pas un est refusé proprement (400 ou 404, jamais
     * 500 ni détail SQL), et rien n'est écrit. Témoin : les cases de février se lisent.
     */
    public function testAMalformedPlanOrCaseIdIsRefusedCleanly(): void
    {
        $before = $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]);

        $this->client->request('GET', '/api/plan_team_links?schedulePlanId=pas-un-identifiant', [], [], $this->deletionHeaders(null, null));
        self::assertContains($this->httpStatus(), [400, 404], 'lire les cases d\'un plan mal nommé est refusé proprement — ' . $this->client->getResponse()->getContent());
        $this->send('PUT', '/api/plan_team_links/pas-un-identifiant', ['participates' => false]);
        self::assertContains($this->httpStatus(), [400, 404], 'écrire une case mal nommée est refusé proprement — ' . $this->client->getResponse()->getContent());
        self::assertSame($before, $this->rulesAndLinksOf([$this->seasonPlanId, $this->february, $this->easter]), 'rien n\'est écrit');

        $this->listOf('plan_team_links', $this->february);
        self::assertSame(200, $this->httpStatus(), 'témoin : les cases de février se lisent');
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
     * repris. La règle validée revient dans février, telle qu'en saison (la copie éteinte et renommée dans février est
     * remplacée) ; une règle saisie depuis au planning de saison, sans valider, n'arrive pas. La réponse compte les
     * règles reprises : 1. Pâques et le planning de saison ne bougent pas.
     *
     * Lot 11, T11 : la case de chaque passerelle revient aussi. SM1 ↔ SM2, cochée et préférée dans la version validée,
     * décochée et passée en obligatoire dans février : recochée, préférée. SM2 ↔ U15, créée depuis la validation (pas de
     * case en vigueur), décochée au planning de saison et cochée dans février : décochée, comme la case de travail du
     * planning de saison. La réponse compte les cases remises : 2. Le geste de bout en bout : C5,
     * `chaque-planning-vit-dans-sa-bulle.feature`.
     */
    public function testOnlyWhatTheSeasonPlanValidatedIsRetaken(): void
    {
        self::assertSame([true, 'PREFERRED'], $this->caseState($this->caseIn($this->seasonPlanId)), 'décor : SM1 ↔ SM2 est cochée et préférée au planning de saison');
        $this->settleSeasonPlan($this->season);
        $this->dimTheFebruaryCopy();
        $this->setCase($this->caseIn($this->february), false, 'HARD');
        $this->send('POST', '/api/team_links', ['teamAId' => $this->sm2->getId(), 'teamBId' => $this->u15->getId(), 'linkType' => 'NOT_SIMULTANEOUS']);
        self::assertSame(201, $this->httpStatus(), 'décor : une passerelle se crée après la validation — ' . $this->client->getResponse()->getContent());
        $sinceLink = $this->createdId();
        $this->setCase(PlanTeamLink::lineId($this->seasonPlanId, $sinceLink), false, 'PREFERRED');
        $this->setCase(PlanTeamLink::lineId($this->february, $sinceLink), true, 'PREFERRED');
        $this->send('POST', '/api/constraints', [
            'name' => 'Toutes les équipes · pas le samedi', 'scope' => 'CLUB', 'family' => 'DAY', 'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [6]], 'isActive' => true,
        ]);
        self::assertSame(201, $this->httpStatus(), 'décor : une règle se saisit au planning de saison, sans valider — ' . $this->client->getResponse()->getContent());
        $pending = $this->createdId();
        $untouched = $this->rulesAndLinksOf([$this->seasonPlanId, $this->easter]);

        $this->send('POST', \sprintf(self::RETAKE, $this->february), []);

        self::assertSame(200, $this->httpStatus(), 'reprendre les règles du planning de saison — ' . $this->client->getResponse()->getContent());
        self::assertSame(1, $this->responseJson()['rules'] ?? null, 'la reprise compte 1 règle');
        self::assertSame(2, $this->responseJson()['links'] ?? null, 'la reprise compte les 2 cases de passerelle remises');
        self::assertSame([true, 'PREFERRED'], $this->caseState($this->caseIn($this->february)), 'SM1 ↔ SM2 revient dans février telle que la version validée la porte : cochée, préférée');
        self::assertSame([false, 'PREFERRED'], $this->caseState(PlanTeamLink::lineId($this->february, $sinceLink)), 'SM2 ↔ U15, sans case en vigueur, revient telle que la case de travail du planning de saison : décochée');
        self::assertSame('', $this->copyIn($this->february, 'constraint', $pending), 'la règle saisie sans valider n\'arrive pas dans février');
        $copy = $this->itemWithId($this->listOf('constraints', $this->february), $this->ruleCopy);
        self::assertNotNull($copy, 'février sert de nouveau la copie de la règle validée');
        self::assertSame(['Toutes les équipes · pas le dimanche', true, $this->ruleId], [$copy['name'] ?? null, $copy['isActive'] ?? null, $copy['copiedFromId'] ?? null], 'la copie reprend le nom et la coche du planning de saison');
        self::assertSame($untouched, $this->rulesAndLinksOf([$this->seasonPlanId, $this->easter]), 'ni le planning de saison ni Pâques ne changent');
    }

    /**
     * NR lot 12 (axe planning lifecycle) : après la validation, une règle saisie au planning de saison ne vaut, à la
     * reprise d'une période, que si elle désigne une équipe créée depuis — elle arrive avec elle. Une règle saisie sur
     * SM2, équipe validée, et une indisponibilité d'un coach validé attendent la validation : ni l'une ni l'autre
     * n'arrive dans février. Jumeau, cité : `InForceTest::testAfterValidationALineBornSinceCountsOnlyWhenItDesignatesATeamOrVenueCreatedSince`
     * (la règle de lecture, famille par famille) ; ici, le geste « Reprendre » qui la sert.
     */
    public function testARuleBornSinceTheValidationIsRetakenOnlyOnAStructureBornSince(): void
    {
        $coach = $this->deletionCoach('Lou', $this->sm2);
        $this->settleSeasonPlan($this->season);
        $this->send('POST', '/api/teams', ['name' => 'U17 F', 'sportCategoryId' => '33333333-3333-3333-3333-333333333333', 'priorityTierId' => 1]);
        self::assertSame(201, $this->httpStatus(), 'décor : une équipe se crée après la validation — ' . $this->client->getResponse()->getContent());
        $u17 = $this->createdId();
        $rules = [
            'U17 F' => ['scope' => 'TEAM', 'scopeTargetId' => $u17, 'family' => 'TIME', 'ruleType' => 'HARD', 'config' => ['minStartTime' => '18:00']],
            'SM2' => ['scope' => 'TEAM', 'scopeTargetId' => $this->sm2->getId(), 'family' => 'TIME', 'ruleType' => 'HARD', 'config' => ['minStartTime' => '18:00']],
            'Lou' => ['scope' => 'COACH', 'scopeTargetId' => $coach->getId(), 'family' => 'COACH_AVAILABILITY', 'ruleType' => 'HARD', 'config' => ['unavailableDays' => [5]]],
        ];
        $ids = [];
        foreach ($rules as $label => $rule) {
            $this->send('POST', '/api/constraints', ['name' => $label . ' · depuis la validation', 'isActive' => true] + $rule);
            self::assertSame(201, $this->httpStatus(), 'décor : la règle ' . $label . ' se saisit au planning de saison, sans valider — ' . $this->client->getResponse()->getContent());
            $ids[$label] = $this->createdId();
        }

        $this->send('POST', \sprintf(self::RETAKE, $this->february), []);

        self::assertSame(200, $this->httpStatus(), 'reprendre les règles du planning de saison — ' . $this->client->getResponse()->getContent());
        self::assertNotSame('', $this->copyIn($this->february, 'constraint', $ids['U17 F']), 'la règle sur U17 F, créée depuis la validation, arrive avec elle dans février');
        self::assertSame('', $this->copyIn($this->february, 'constraint', $ids['SM2']), 'la règle neuve sur SM2, équipe validée, attend la validation');
        self::assertSame('', $this->copyIn($this->february, 'constraint', $ids['Lou']), 'l\'indisponibilité neuve de Lou, coach validé, attend la validation');
        self::assertSame(2, $this->responseJson()['rules'] ?? null, 'la reprise compte la règle validée et celle d\'U17 F');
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
        $this->send('POST', '/api/team_links', ['teamAId' => $this->sm1->getId(), 'teamBId' => $this->sm2->getId(), 'linkType' => 'NOT_SIMULTANEOUS']);
        self::assertSame(201, $this->httpStatus(), 'décor : la passerelle se saisit dans la structure — ' . $this->client->getResponse()->getContent());
        $this->linkId = $this->createdId();

        $year = (int) $this->season->getStartDate()->format('Y') + 1;
        $this->february = $this->holidayPlan('Vacances de février', $year . '-02-16');
        $this->easter = $this->holidayPlan('Vacances de Pâques', $year . '-04-13');
        $this->ruleCopy = $this->copyIn($this->february, 'constraint', $this->ruleId);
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
     * Les règles et les cases de passerelle des plans nommés, et les passerelles de la structure de leur saison, telles
     * qu'en base, sous le club du décor.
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
                'cases' => $connection->fetchAllAssociative('SELECT id, team_link_id, participates, training_intensity FROM plan_team_link WHERE schedule_plan_id = ? ORDER BY id', [$planId]),
                'links' => $connection->fetchAllAssociative('SELECT id, team_a_id, team_b_id, link_type, training_intensity FROM team_link WHERE season_id = (SELECT season_id FROM schedule_plan WHERE id = ?) ORDER BY id', [$planId]),
            ];
        }

        return $state;
    }

    /** L'identifiant de la case de la passerelle SM1 ↔ SM2 dans un planning. */
    private function caseIn(string $planId): string
    {
        return PlanTeamLink::lineId($planId, $this->linkId);
    }

    /**
     * Coche et intensité d'une case, telles qu'en base (SQL de pointage).
     *
     * @return array{0: bool, 1: string}
     */
    private function caseState(string $caseId): array
    {
        $this->scopeGucToClub($this->club->getId());
        $row = $this->em()->getConnection()->fetchAssociative('SELECT participates, training_intensity FROM plan_team_link WHERE id = ?', [$caseId]);
        self::assertIsArray($row, 'la case ' . $caseId . ' existe');

        return [(bool) $row['participates'], (string) $row['training_intensity']];
    }

    /** Pose une case en base, sans passer par l'application (décor ; une telle écriture n'invalide pas le cache). */
    private function setCase(string $caseId, bool $participates, string $intensity): void
    {
        $this->scopeGucToClub($this->club->getId());
        $written = $this->em()->getConnection()->executeStatement(
            'UPDATE plan_team_link SET participates = ?, training_intensity = ? WHERE id = ?',
            [$participates ? 'true' : 'false', $intensity, $caseId],
        );
        self::assertSame(1, $written, 'décor : la case ' . $caseId . ' est posée');
    }

    /**
     * Les passerelles de la demande d'entraînement d'un planning, telle que le serveur la compose (cache compris).
     *
     * @return list<array<string, mixed>>
     */
    private function demandOf(string $planId): array
    {
        $this->scopeGucToClub($this->club->getId());

        return self::getContainer()->get(ScheduleConstraintBuilder::class)->buildForPlan($planId)['teamLinks'];
    }

    /**
     * Le couple d'équipes de la passerelle SM1 ↔ SM2, tel que la structure le range.
     *
     * @return array{0: string, 1: string}
     */
    private function linkTeams(): array
    {
        $this->scopeGucToClub($this->club->getId());
        $row = $this->em()->getConnection()->fetchAssociative('SELECT team_a_id, team_b_id FROM team_link WHERE id = ?', [$this->linkId]);
        self::assertIsArray($row);

        return [(string) $row['team_a_id'], (string) $row['team_b_id']];
    }

    /** Les passerelles de la structure d'une saison, sous le club courant du test (SQL de pointage). */
    private function linkCountOfSeason(string $seasonId): int
    {
        $this->scopeGucToClub($this->club->getId());

        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM team_link WHERE season_id = ?', [$seasonId]);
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
     * Statut et corps de la dernière réponse, sans la pile d'appels que l'environnement de test ajoute aux erreurs, ni
     * l'adresse d'une violation 422 (`@id` et `type` en `/validation_errors/<empreinte de l'objet>` : elle change à
     * chaque réponse et ne dit rien de la cible ; statut, message et violations, eux, restent comparés).
     *
     * @return array{0: int, 1: mixed}
     */
    private function answerWithoutTrace(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        if (\is_array($body)) {
            unset($body['trace']);
            foreach (['@id', 'type'] as $key) {
                if (\is_string($body[$key] ?? null) && str_contains($body[$key], '/validation_errors/')) {
                    unset($body[$key]);
                }
            }
        }

        return [$this->httpStatus(), $body];
    }
}
