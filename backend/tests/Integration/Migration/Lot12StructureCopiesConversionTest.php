<?php

declare(strict_types=1);

namespace App\Tests\Integration\Migration;

use App\Entity\Club;
use App\Entity\Season;
use App\Entity\TeamCoach;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Tests\ComposesPlanTeamsTrait;
use App\Tests\LoadsVersionDecorTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Promesse (lot 12, PR 2, ligne 17 du plan) : le jour de la conversion, `app:plans:convert-structure-copies` retire des
 * copies de version la structure (`Team`, `Venue`, `TeamCoach`, `CoachPlayerMembership`) ; avant de la retirer, une
 * copie qui différait de la structure du jour sur un champ déclaré (le coach principal seul pour `TeamCoach`) marque
 * « à revoir » les plans de la règle de la marque — planning de saison et périodes où l'objet est coché, avec une version
 * réussie — jamais une période où il est écarté ni un plan sans version ; une différence sur un adjoint seul ne marque
 * rien. Rejouée, elle n'écrit rien ; `--check` rend 1 tant qu'une copie d'une saison non archivée porte une des quatre
 * clés ; `--preview` n'écrit rien. Une saison archivée au jour du club (jour simulé d'un club de démonstration compris)
 * reste intacte octet pour octet ; la même saison, au jour simulé d'avant le 15 juillet suivant, est convertie. Un autre
 * club n'est jamais marqué par l'écart d'un club ; le contexte `app.club_id` d'avant la commande est rendu.
 *
 * Décor : `LoadsVersionDecorTrait` — un club de démonstration au 20/02/2027, saison 2026-2027, SM1 (rang 1, Seniors,
 * départemental) tenue par Alix (principal) et Dany (adjoint), le gymnase Nord ; le planning de saison, février (13/02 →
 * 28/02, SM1 cochée) et Pâques (10/04 → 25/04, SM1 écartée) ont chacun une version réussie ; l'Ascension (06/05 → 09/05,
 * SM1 cochée) n'a jamais été générée. Les copies sont écrites telles que le code d'avant le lot 12 les écrivait : la
 * structure y est posée en SQL, à l'identique du jour ou avec l'écart du cas.
 *
 * La règle de la marque, cas par cas : `Integration/Plans/StructureChangeMarkTest`. NR de migration de données, axe
 * *planning lifecycle* : bloquant jusqu'à l'application en production (charte des tests, §2 PHPUnit).
 */
#[Group('phase1')]
#[Group('integration')]
final class Lot12StructureCopiesConversionTest extends WebTestCase
{
    use ComposesPlanTeamsTrait;
    use LoadsVersionDecorTrait;

    private const string COMMAND = 'app:plans:convert-structure-copies';

    private const string TODAY = '2027-02-20';

    /** Les quatre familles de structure qu'une copie ne porte plus. */
    private const array STRUCTURE_KEYS = ['Team', 'Venue', 'TeamCoach', 'CoachPlayerMembership'];

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private string $teamId = '';

    private string $venueId = '';

    private string $mainLinkId = '';

    private string $mainCoachId = '';

    /** @var array{february: string, easter: string, never: string} */
    private array $plans;

    /** @var list<string> les versions réussies du décor : planning de saison, février, Pâques */
    private array $versions = [];

    /** `--preview` n'écrit rien, rend 0, et nomme les plannings qui seront marqués sans un identifiant. */
    public function testThePreviewWritesNothing(): void
    {
        $this->writeStructureInEveryCopy($this->stale());
        $before = $this->footprint();

        [$code, $output] = $this->console(['command' => self::COMMAND, '--preview' => true]);

        self::assertSame(0, $code, 'l\'aperçu se joue : ' . $output);
        self::assertSame($before, $this->footprint(), 'l\'aperçu n\'écrit rien');
        self::assertStringContainsString('Vacances de février', $output, 'le planning qui sera marqué est nommé');
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $output, 'aucun identifiant');
    }

    /**
     * Un écart sur un champ déclaré (le rang de SM1) marque le planning de saison et février (cochée, générée), jamais
     * Pâques (écartée) ni l'Ascension (jamais générée) ; les quatre clés partent de toute copie, le reste de la copie
     * demeure ; le contexte `app.club_id` d'avant est rendu.
     */
    public function testADifferenceMarksTheGeneratedPlansWhereTheObjectIsCheckedThenTheKeysLeave(): void
    {
        $this->writeStructureInEveryCopy($this->stale());
        $rest = $this->copiesWithoutStructure();
        $this->scopeGucToClub($this->clubId);

        [$code, $output] = $this->console(['command' => self::COMMAND]);

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        self::assertSame($this->clubId, (string) $this->em->getConnection()->fetchOne('SELECT current_setting(\'app.club_id\', true)'), 'le contexte app.club_id d\'avant la commande est rendu');
        self::assertSame(['season' => true, 'february' => true, 'easter' => false, 'never' => false], $this->marks(), 'écart sur un objet coché : saison et février marqués ; Pâques (écartée) et l\'Ascension (sans version) non');
        self::assertSame(0, $this->copiesCarryingStructure(), 'aucune copie ne garde une clé de structure');
        self::assertSame($rest, $this->copiesWithoutStructure(), 'le reste de chaque copie demeure');
    }

    /** Une copie égale au jour sur ses lignes de coach principal, qui ne diffère que par une ligne d'adjoint, ne marque rien. */
    public function testADifferenceOnAnAssistantLineOnlyMarksNothing(): void
    {
        $structure = $this->ofToday();
        $structure['TeamCoach']['7c0a0000-0000-4000-8000-0000000000ad'] = ['teamId' => $this->teamId, 'coachId' => 'c0ac0000-0000-4000-8000-0000000000ad', 'role' => 'ASSISTANT'];
        $this->writeStructureInEveryCopy($structure);

        [$code, $output] = $this->console(['command' => self::COMMAND]);

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        self::assertSame(['season' => false, 'february' => false, 'easter' => false, 'never' => false], $this->marks(), 'un adjoint n\'est pas une structure');
        self::assertSame(0, $this->copiesCarryingStructure(), 'les clés partent quand même');
    }

    /** Rejouée, la commande n'écrit rien ; `--check` rend 1 avant la conversion et 0 après. */
    public function testReplayedItWritesNothingAndCheckFollowsIt(): void
    {
        $this->writeStructureInEveryCopy($this->stale());
        self::assertSame(1, $this->console(['command' => self::COMMAND, '--check' => true])[0], '--check rend 1 tant qu\'une copie porte une clé de structure');

        self::assertSame(0, $this->console(['command' => self::COMMAND])[0], 'la conversion réussit');
        $after = $this->footprint();
        [$code, $output] = $this->console(['command' => self::COMMAND]);

        self::assertSame(0, $code, 'rejouée, la commande réussit : ' . $output);
        self::assertSame($after, $this->footprint(), 'rejouée, la commande n\'écrit rien');
        self::assertSame(0, $this->console(['command' => self::COMMAND, '--check' => true])[0], '--check rend 0 sur une base convertie');
    }

    /**
     * Saison archivée au jour simulé du club de démonstration (une saison 2027-2028 commencée le 01/08/2027, jour au
     * 01/09/2027) : ses copies et ses marques restent intactes octet pour octet, et `--check` ne la réclame pas. Au jour
     * simulé du 20/02/2027, la même saison est la saison en cours : elle est convertie.
     */
    public function testAnArchivedSeasonStaysIntactAndTheSameSeasonBeforeTheSwitchIsConverted(): void
    {
        $this->writeStructureInEveryCopy($this->stale());
        $this->scopeGucToClub($this->clubId);
        $next = (new Season)->setClubId($this->clubId)->setName('2027-2028')
            ->setStartDate(new DateTimeImmutable('2027-08-01'))->setEndDate(new DateTimeImmutable('2028-07-15'))->setStatus(SeasonStatus::ACTIVE);
        $next->setTransitionData([]);
        $this->em->persist($next);
        $this->em->flush();
        $this->simulateTheClubDay('2027-09-01');
        $before = $this->footprint();

        [$code, $output] = $this->console(['command' => self::COMMAND]);

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        self::assertSame($before, $this->footprint(), 'la saison archivée au jour du club reste intacte octet pour octet');
        self::assertSame(0, $this->console(['command' => self::COMMAND, '--check' => true])[0], '--check ne réclame pas une saison archivée');

        $this->simulateTheClubDay(self::TODAY);
        [$code, $output] = $this->console(['command' => self::COMMAND]);

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        self::assertSame(0, $this->copiesCarryingStructure(), 'au jour d\'avant le 15 juillet, la même saison est convertie');
        self::assertSame(['season' => true, 'february' => true, 'easter' => false, 'never' => false], $this->marks(), 'et ses plans marqués selon la règle');
    }

    /** L'écart d'un club ne marque jamais le plan d'un autre ; l'autre club, sans écart, est converti sans être marqué. */
    public function testAnotherClubIsNeverMarkedByTheDifferenceOfAClub(): void
    {
        $this->writeStructureInEveryCopy($this->stale());
        $main = $this->decorState();
        $this->seedDecor('autre-club');
        $this->writeStructureInEveryCopy($this->ofToday());
        $other = $this->decorState();
        $this->restoreDecor($main);

        [$code, $output] = $this->console(['command' => self::COMMAND]);

        self::assertSame(0, $code, 'la conversion réussit : ' . $output);
        self::assertSame(['season' => true, 'february' => true, 'easter' => false, 'never' => false], $this->marks(), 'témoin : le club de l\'écart est marqué selon la règle');
        $this->restoreDecor($other);
        self::assertSame(['season' => false, 'february' => false, 'easter' => false, 'never' => false], $this->marks(), 'aucun plan de l\'autre club n\'est marqué');
        self::assertSame(0, $this->copiesCarryingStructure(), 'l\'autre club est converti sous sa propre identité');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seedDecor('convertir');
    }

    /** Le décor de la classe (docblock), pour un club neuf ; les identifiants du club deviennent ceux du test. */
    private function seedDecor(string $tag): void
    {
        $this->versions = [];
        $this->seedLoadClub($tag);
        $this->simulateTheClubDay(self::TODAY);
        $this->teamId = $this->loadTeam('SM1')->getId();
        $this->venueId = $this->loadVenue('Gymnase Nord')->getId();
        $this->scopeGucToClub($this->clubId);
        $main = $this->newCoach($this->clubId, $this->seasonId, 'Alix', 'Principal');
        $assistant = $this->newCoach($this->clubId, $this->seasonId, 'Dany', 'Adjoint');
        $this->em->persist($main);
        $this->em->persist($assistant);
        $this->em->flush();
        $link = (new TeamCoach)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setTeamId($this->teamId)->setCoachId($main->getId())->setRole(TeamCoachRole::MAIN);
        $this->em->persist($link);
        $this->em->persist((new TeamCoach)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setTeamId($this->teamId)->setCoachId($assistant->getId())->setRole(TeamCoachRole::ASSISTANT));
        $this->em->flush();
        $this->mainLinkId = $link->getId();
        $this->mainCoachId = $main->getId();

        $this->plans = [
            'february' => $this->loadPeriodPlan('Vacances de février', '2027-02-13', '2027-02-28'),
            'easter' => $this->loadPeriodPlan('Vacances de Pâques', '2027-04-10', '2027-04-25'),
            'never' => $this->loadPeriodPlan('Pont de l\'Ascension', '2027-05-06', '2027-05-09'),
        ];
        $this->scopeGucToClub($this->clubId);
        // Lot 12 : la ligne d'équipe d'un plan de période composé ici (`ensureLines`, hors du geste de naissance) n'est
        // pas cochée d'office ; février coche l'équipe (elle y joue), Pâques l'écarte.
        $this->teamLine($this->plans['february'], $this->teamId)->setParticipating(true);
        $this->teamLine($this->plans['easter'], $this->teamId)->setParticipating(false);
        $this->em->flush();
        foreach ([$this->soclePlanId, $this->plans['february'], $this->plans['easter']] as $planId) {
            $this->versions[] = $this->loadVersionOf($planId)->getId();
        }
        $this->scopeGucToClub($this->clubId);
        $this->em->getConnection()->executeStatement('UPDATE schedule_plan SET structure_changed_at = NULL WHERE club_id = ?', [$this->clubId]);
        self::assertSame(['season' => false, 'february' => false, 'easter' => false, 'never' => false], $this->marks(), 'témoin : aucun plan n\'est marqué avant la conversion');
    }

    /** @return array<string, mixed> les identifiants du décor du club courant */
    private function decorState(): array
    {
        return [
            'clubId' => $this->clubId, 'seasonId' => $this->seasonId, 'soclePlanId' => $this->soclePlanId, 'teamId' => $this->teamId,
            'venueId' => $this->venueId, 'mainLinkId' => $this->mainLinkId, 'mainCoachId' => $this->mainCoachId,
            'plans' => $this->plans, 'versions' => $this->versions, 'categoryIds' => $this->categoryIds,
        ];
    }

    /** @param array<string, mixed> $state */
    private function restoreDecor(array $state): void
    {
        foreach ($state as $property => $value) {
            $this->{$property} = $value;
        }
    }

    private function simulateTheClubDay(string $day): void
    {
        $this->scopeGucToClub($this->clubId);
        $club = $this->em->find(Club::class, $this->clubId);
        self::assertInstanceOf(Club::class, $club);
        $club->setIsDemo(true)->setSimulatedToday(new DateTimeImmutable($day));
        $this->em->flush();
    }

    /**
     * La structure du jour telle que la copie d'avant le lot 12 l'écrivait (champs déclarés, valeurs normalisées, lignes
     * de coach principal seules).
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function ofToday(): array
    {
        return [
            'Team' => [$this->teamId => ['sportCategoryId' => $this->categoryIds['Seniors'], 'priorityTierId' => 1, 'level' => 'DEPARTEMENTAL', 'gender' => null]],
            'Venue' => [$this->venueId => ['canSplit' => false]],
            'TeamCoach' => [$this->mainLinkId => ['teamId' => $this->teamId, 'coachId' => $this->mainCoachId, 'role' => 'MAIN']],
            'CoachPlayerMembership' => [],
        ];
    }

    /**
     * La structure du jour, sauf le rang de SM1 (2 dans la copie, 1 aujourd'hui).
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function stale(): array
    {
        $structure = $this->ofToday();
        $structure['Team'][$this->teamId]['priorityTierId'] = 2;

        return $structure;
    }

    /** @param array<string, array<string, array<string, mixed>>> $structure */
    private function writeStructureInEveryCopy(array $structure): void
    {
        $this->scopeGucToClub($this->clubId);
        foreach ($this->versions as $versionId) {
            $written = $this->em->getConnection()->executeStatement(
                'UPDATE schedule_state SET data = (data::jsonb || ?::jsonb)::json WHERE schedule_id = ?',
                [json_encode($structure, \JSON_THROW_ON_ERROR), $versionId],
            );
            self::assertSame(1, $written, 'décor : la version a sa copie');
        }
        self::assertSame(\count($this->versions), $this->copiesCarryingStructure(), 'témoin : chaque copie porte la structure');
    }

    private function copiesCarryingStructure(): int
    {
        return (int) $this->loadScalar(
            'SELECT COUNT(*) FROM schedule_state WHERE club_id = ? AND jsonb_exists_any(data::jsonb, array[\'' . implode('\', \'', self::STRUCTURE_KEYS) . '\'])',
            [$this->clubId],
        );
    }

    /** @return array<string, string> version → sa copie sans les quatre clés, en `jsonb` texte */
    private function copiesWithoutStructure(): array
    {
        $copies = [];
        foreach ($this->versions as $versionId) {
            $copies[$versionId] = (string) $this->loadScalar(
                'SELECT (data::jsonb - array[\'' . implode('\', \'', self::STRUCTURE_KEYS) . '\'])::text FROM schedule_state WHERE schedule_id = ?',
                [$versionId],
            );
        }

        return $copies;
    }

    /** @return array{season: bool, february: bool, easter: bool, never: bool} */
    private function marks(): array
    {
        $marks = [];
        foreach (['season' => $this->soclePlanId] + $this->plans as $key => $planId) {
            $marks[$key] = (bool) $this->loadScalar('SELECT structure_changed_at IS NOT NULL FROM schedule_plan WHERE id = ?', [$planId]);
        }

        return $marks;
    }

    /** L'empreinte de ce que la commande peut écrire dans le club : rien écrit = empreinte égale. */
    private function footprint(): string
    {
        $parts = [];
        foreach (['schedule_state', 'schedule_plan'] as $table) {
            $parts[] = (string) $this->loadScalar(\sprintf('SELECT COALESCE(md5(string_agg(t::text, \'|\' ORDER BY t.id)), \'\') FROM %s t WHERE t.club_id = ?', $table), [$this->clubId]);
        }

        return implode(',', $parts);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: int, 1: string}
     */
    private function console(array $input): array
    {
        $console = new Application(self::$kernel ?? throw new LogicException('noyau non démarré'));
        $console->setAutoExit(false);
        $output = new BufferedOutput;
        $code = $console->run(new ArrayInput([...$input, '--no-interaction' => true]), $output);
        $this->em->clear();

        return [$code, $output->fetch()];
    }
}
