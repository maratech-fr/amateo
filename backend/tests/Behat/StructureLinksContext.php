<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Gherkin\Node\TableNode;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Promesse (lot 11, C1, C2, C3, C4) : une passerelle vit dans la structure de la saison ; chaque planning en
 * porte une case — décochée dans un planning validé, cochée dans un planning en préparation, prise du planning de saison
 * par un planning créé ensuite ; une période qui reçoit la case d'une passerelle créée après elle est « à revoir ». Une
 * passerelle ne se crée jamais en nommant un planning (422). La case et son intensité s'écrivent planning par planning et
 * ne changent que la demande de ce planning (C2) ; supprimer une passerelle met « à revoir » les périodes où elle était
 * cochée, et elles seules (T7). La demande de placement des matchs lit toutes les
 * passerelles de la structure, en direct : ni la case, ni la version validée ne la filtrent. Le bandeau du planning de
 * saison validé ne compte qu'une passerelle supprimée que la version validée respectait (les cas, un à un :
 * `Integration/Plans/PendingLinkChangesTest`).
 *
 * La demande de placement s'observe par `app:engine-requests:record` (empreintes : les identifiants d'équipe et le
 * type de passerelle y sont en clair). Plus bas : la copie sœur des cases, `Integration/Api/PeriodPlanSiblingCopyTest::
 * testTheSiblingCopyKeepsTheOriginalSourceOfEachCopiedRuleAndLink` ; le refus du plan nommé et le couple figé,
 * `Api/PlanRulesApiTest`.
 */
final class StructureLinksContext extends BaseContext
{
    use SmallClubFixtureTrait;

    private const array LINK_TYPES = ['pas en même temps' => 'NOT_SIMULTANEOUS', 'à la suite' => 'BACK_TO_BACK'];

    private string $seasonId = '';

    private string $seasonVersionId = '';

    /** @var array<string, string> nom du planning (« la Toussaint », « février », « Pâques ») → id du plan */
    private array $periodPlanIds = [];

    /** @var array<string, string> « A ↔ B » → id de la passerelle */
    private array $linkIds = [];

    /** La passerelle de la dernière étape « je crée la passerelle ». */
    private string $lastLinkId = '';

    private string $outDir = '';

    #[Given('un petit club dont le planning de saison est généré sans être validé')]
    public function unPetitClubGenereSansEtreValide(): void
    {
        $this->buildSmallClub();
        $this->seasonVersionId = $this->generateSmallClubSeason();
        $this->seasonId = $this->dbalScalar(\sprintf('SELECT season_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->smallClubId), admin: true);
    }

    #[Given('/^un petit club dont le planning de saison est validé avec les passerelles « (?P<first>[^»]+) » et « (?P<second>[^»]+) » cochées$/u')]
    public function unPetitClubValideAvecDeuxPasserelles(string $first, string $second): void
    {
        $this->unPetitClubGenereSansEtreValide();
        foreach ([$first, $second] as $link) {
            $this->createLink($link, 'NOT_SIMULTANEOUS');
            if ('true' !== $this->caseIn($this->seasonPlanId(), $this->linkIds[$link])) {
                throw new RuntimeException(\sprintf('témoin : « %s », créée avant toute validation, devrait être cochée au planning de saison', $link));
            }
        }
        // La version validée doit RESPECTER les deux passerelles : sa copie naît à la génération (la validation ne la
        // recopie pas). Validée telle quelle, la version d'avant les passerelles laisserait deux cases « ajoutées » au bandeau.
        $this->seasonVersionId = $this->generateSmallClubSeason();
        $this->jeValideLePlanningDeSaison();
    }

    #[Given('un match à domicile des SM1 à placer samedi')]
    public function unMatchADomicileAPlacer(): void
    {
        $saturday = new DateTimeImmutable('now', new DateTimeZone('Europe/Paris'))->modify('next saturday')->format('Y-m-d');
        $competition = $this->smallClubStringField($this->apiPost('competitions', [
            'teamId' => $this->smallClubTeamIds['SM1'], 'name' => 'Championnat', 'competitionType' => 'CHAMPIONSHIP',
        ], $this->smallClubToken)['json'], 'id');
        $this->smallClubStringField($this->apiPost('fixtures', [
            'teamId' => $this->smallClubTeamIds['SM1'], 'matchDate' => $saturday, 'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire du samedi', 'competitionId' => $competition,
        ], $this->smallClubToken)['json'], 'id');
    }

    #[When('/^je crée la passerelle « (?P<link>[^»]+) » dans la structure$/u')]
    public function jeCreeLaPasserelle(string $link): void
    {
        $this->createLink($link, 'NOT_SIMULTANEOUS');
        $this->lastLinkId = $this->linkIds[$link];
    }

    #[When('je valide le planning de saison')]
    public function jeValideLePlanningDeSaison(): void
    {
        $this->validateSmallClubSchedule($this->seasonVersionId);
        if (!$this->smallClubSocleIsChosen($this->seasonVersionId)) {
            throw new RuntimeException('témoin : le planning de saison devrait être en vigueur après la validation');
        }
    }

    #[When('je prépare les vacances de la Toussaint et les valide')]
    public function jePrepareLaToussaintEtLaValide(): void
    {
        $planId = $this->prepareHolidays('la Toussaint', 21);
        $this->validateSmallClubSchedule($this->transcribeSmallClubSocleToPlan($planId));
        $chosen = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_plan WHERE id=\'%s\' AND chosen_schedule_id IS NOT NULL', $planId), admin: true);
        if ('1' !== $chosen) {
            throw new RuntimeException('témoin : les vacances de la Toussaint devraient être validées');
        }
    }

    #[When('je prépare les vacances de février')]
    public function jePrepareFevrier(): void
    {
        $this->prepareHolidays('février', 35);
    }

    #[When('je prépare les vacances de Pâques')]
    public function jePreparePaques(): void
    {
        $this->prepareHolidays('Pâques', 63);
    }

    #[Then('/^sa case est (?P<etat>cochée|décochée) dans (?P<plan>le planning de saison|les vacances de la Toussaint|les vacances de février|les vacances de Pâques)$/u')]
    public function saCaseEst(string $etat, string $plan): void
    {
        $planId = 'le planning de saison' === $plan ? $this->seasonPlanId() : $this->periodPlanIds[substr($plan, \strlen('les vacances de '))];
        $expected = 'cochée' === $etat ? 'true' : 'false';
        $case = $this->caseIn($planId, $this->lastLinkId);
        if ($expected !== $case) {
            throw new RuntimeException(\sprintf('la case de la passerelle dans %s devrait être %s ; lue : « %s »', $plan, $etat, $case));
        }
    }

    #[Then('les vacances de la Toussaint et les vacances de février sont à revoir')]
    public function lesDeuxPeriodesSontARevoir(): void
    {
        foreach (['la Toussaint', 'février'] as $name) {
            $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->periodPlanIds[$name]), $this->smallClubToken);
            if (true !== ($plan['json']['structureChanged'] ?? null)) {
                throw new RuntimeException(\sprintf('les vacances de %s, qui reçoivent la case d\'une passerelle créée après elles, devraient être « à revoir » (HTTP %d, structureChanged = %s)', $name, $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
            }
        }
    }

    // Motif en regex : en motif simple (turnip), « (422) » serait un texte optionnel et l'étape ne se lierait jamais.
    #[Then('/^créer une passerelle en nommant les vacances de février m\'est refusé \(422\), et rien n\'est créé$/u')]
    public function creerEnNommantFevrierEstRefuse(): void
    {
        $before = $this->linkCount();
        $refused = $this->apiPost('team_links', [
            'schedulePlanId' => $this->periodPlanIds['février'], 'teamAId' => $this->smallClubTeamIds['U15M1'], 'teamBId' => $this->smallClubTeamIds['U13M1'], 'linkType' => 'NOT_SIMULTANEOUS',
        ], $this->smallClubToken);
        if (422 !== $refused['status'] || $before !== $this->linkCount()) {
            throw new RuntimeException(\sprintf('créer une passerelle en nommant un planning a répondu %d (422 attendu), passerelles %s → %s — corps : %s', $refused['status'], $before, $this->linkCount(), json_encode($refused['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Lot 11, T7 : le drapeau « à revoir » d'une période, tel que l'écran le lit (`structureChanged`). */
    #[Then('/^les vacances de (?P<name>Pâques|février) (?P<verdict>sont|ne sont pas) à revoir$/u')]
    public function lesVacancesSontARevoir(string $name, string $verdict): void
    {
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->periodPlanIds[$name]), $this->smallClubToken);
        $expected = 'sont' === $verdict;
        if (200 !== $plan['status'] || $expected !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('les vacances de %s %s à revoir (HTTP %d, structureChanged = %s)', $name, $expected ? 'devraient être' : 'ne devraient pas être', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    /** Lot 12, PR 2 (ligne 23 du plan) : le planning de saison validé, où la passerelle créée arrive, est marqué. */
    #[Then('le planning de saison est à revoir')]
    public function lePlanningDeSaisonEstARevoir(): void
    {
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->seasonPlanId()), $this->smallClubToken);
        if (true !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('le planning de saison validé devrait être « à revoir » après la création d\'une passerelle (HTTP %d, structureChanged = %s)', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    /** Lot 12, PR 2 (ligne 23 du plan) : des vacances jamais générées ne sont jamais marquées, même quand une passerelle cochée y part. */
    #[Then('les vacances de Pâques, jamais générées, ne sont pas à revoir')]
    public function lesVacancesDePaquesJamaisGenereesNeSontPasARevoir(): void
    {
        $versions = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule WHERE schedule_plan_id=\'%s\'', $this->periodPlanIds['Pâques']), admin: true);
        if ('0' !== $versions) {
            throw new RuntimeException(\sprintf('témoin : les vacances de Pâques ne devraient avoir aucune version ; lu : %s', $versions));
        }
        $this->lesVacancesSontARevoir('Pâques', 'ne sont pas');
    }

    /** Lot 11, T7 : la suppression dans la structure, après un témoin de la case de la passerelle dans les vacances de Pâques. */
    #[When('/^je supprime la passerelle « (?P<link>[^»]+) », (?P<etat>cochée|décochée) dans les vacances de Pâques$/u')]
    public function jeSupprimeLaPasserelle(string $link, string $etat): void
    {
        $case = $this->caseIn($this->periodPlanIds['Pâques'], $this->linkIds[$link]);
        if (('cochée' === $etat ? 'true' : 'false') !== $case) {
            throw new RuntimeException(\sprintf('témoin : « %s » devrait être %s dans les vacances de Pâques ; lue : « %s »', $link, $etat, $case));
        }
        $deleted = $this->apiDelete(\sprintf('team_links/%s', $this->linkIds[$link]), $this->smallClubToken);
        if (204 !== $deleted['status']) {
            throw new RuntimeException(\sprintf('supprimer « %s » a répondu %d (204 attendu)', $link, $deleted['status']));
        }
    }

    /** Des vacances de février nées du planning de saison validé, avec une version chargée : leur demande est « Combler ». */
    #[Given('les vacances de février préparées avec une version')]
    public function lesVacancesDeFevrierPrepareesAvecUneVersion(): void
    {
        $this->transcribeSmallClubSocleToPlan($this->prepareHolidays('février', 35));
    }

    /**
     * Lot 11, C2 : chaque geste porte sur la case d'un seul planning (`PUT /api/plan_team_links/{id}`) ; la demande de
     * chaque planning se relit après chaque geste, sans solve — « Régénérer » pour le planning de saison, « Combler »
     * pour février. La seconde passerelle, jamais touchée, est portée partout, préférée : un geste ne vide pas la
     * demande. L'invalidation du cache de la demande, un à un : `Api/PlanRulesApiTest::
     * testACaseIsWrittenInItsOwnPlanAndItsDemandFollowsAtOnce`.
     *
     * Témoin d'entrée : les quatre équipes reprennent en février. Une équipe écartée de la période (par défaut, seuls les
     * rangs S et A reprennent aux vacances, `PlanTeamSelectionSeeder::keptTeamIds`) sort de la demande avec ses
     * passerelles, quelle que soit la case.
     */
    #[Then('/^après chacun de ces gestes, dans l\'ordre, la demande de chaque planning porte « (?P<link>[^»]+) » ainsi, et « (?P<witness>[^»]+) » toujours$/u')]
    public function laDemandeDeChaquePlanningSuitSaCase(string $link, string $witness, TableNode $table): void
    {
        $plans = ['planning de saison' => $this->seasonPlanId(), 'vacances de février' => $this->periodPlanIds['février']];
        foreach ([...$this->teamsOf($link), ...$this->teamsOf($witness)] as $teamId) {
            $kept = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM plan_team WHERE schedule_plan_id=\'%s\' AND team_id=\'%s\' AND participates', $plans['vacances de février'], $teamId), admin: true);
            if ('1' !== $kept) {
                throw new RuntimeException(\sprintf('témoin : l\'équipe %s devrait reprendre aux vacances de février (rang S ou A), sinon ses passerelles sortent de la demande', array_search($teamId, $this->smallClubTeamIds, true)));
            }
        }
        foreach ($table->getColumnsHash() as $row) {
            if (1 === preg_match('/^je la (?P<geste>décoche|recoche|passe en obligatoire|passe en préférée) dans (?:le |les )(?P<plan>planning de saison|vacances de février)$/u', $row['geste'], $m)) {
                $this->writeSmallClubLinkCase($plans[$m['plan']], $this->linkIds[$link], match ($m['geste']) {
                    'décoche' => ['participates' => false],
                    'recoche' => ['participates' => true],
                    'passe en obligatoire' => ['trainingIntensity' => 'HARD'],
                    default => ['trainingIntensity' => 'PREFERRED'],
                });
            } elseif ('aucun' !== $row['geste']) {
                throw new RuntimeException(\sprintf('geste inconnu : « %s »', $row['geste']));
            }
            $demands = $this->trainingDemandLinks();
            foreach (array_keys($plans) as $plan) {
                $carried = $demands[$plan];
                // « MANDATORY », mot du moteur hors des énumérations PHP, est écrit en empreinte (EngineRequestFingerprint).
                $expected = match ($row[$plan]) {
                    'absente' => null,
                    'préférée' => 'PREFERRED',
                    'obligatoire' => 'sha256:' . hash('sha256', 'MANDATORY'),
                    default => throw new RuntimeException(\sprintf('valeur inconnue : « %s »', $row[$plan])),
                };
                if ($expected !== ($carried[$this->pairOf($link)] ?? null) || 'PREFERRED' !== ($carried[$this->pairOf($witness)] ?? null)) {
                    throw new RuntimeException(\sprintf('après « %s », la demande du %s devrait porter « %s » %s et « %s » préférée ; portées : %s', $row['geste'], $plan, $link, $row[$plan], $witness, json_encode($carried)));
                }
            }
        }
    }

    #[Then('après chacun de ces gestes, dans l\'ordre, la demande de placement des matchs suit la structure, et le bandeau du planning de saison aussi')]
    public function laDemandeSuitLaStructure(TableNode $table): void
    {
        foreach ($table->getColumnsHash() as $row) {
            $link = $this->gesture($row['geste']);
            $banner = $this->bannerLinkCount();
            $expectedBanner = match ($row['bandeau']) {
                'ne compte aucune passerelle' => 0,
                'compte 1 passerelle' => 1,
                default => throw new RuntimeException(\sprintf('bandeau inconnu : « %s »', $row['bandeau'])),
            };
            if ($expectedBanner !== $banner) {
                throw new RuntimeException(\sprintf('après « %s », le bandeau du planning de saison devrait compter %d passerelle(s) ; il en compte %d', $row['geste'], $expectedBanner, $banner));
            }
            $carried = $this->placementLinks();
            $demand = $row['demande'];
            if (1 === preg_match('/^ne porte plus « (?P<link>[^»]+) »$/u', $demand, $named)) {
                $link = $named['link'];
                $demand = 'ne la porte plus';
            }
            $pair = $this->pairOf($link);
            $type = $carried[$pair] ?? null;
            if ('ne la porte plus' === $demand) {
                if (null !== $type) {
                    throw new RuntimeException(\sprintf('après « %s », la demande de placement porte encore « %s » (%s)', $row['geste'], $link, $type));
                }

                continue;
            }
            if (1 !== preg_match('/^la porte, de type « (?P<type>[^»]+) »$/u', $demand, $m)) {
                throw new RuntimeException(\sprintf('demande inconnue : « %s »', $demand));
            }
            if (self::LINK_TYPES[$m['type']] !== $type) {
                throw new RuntimeException(\sprintf('après « %s », la demande de placement devrait porter « %s » de type %s ; portées : %s', $row['geste'], $link, self::LINK_TYPES[$m['type']], json_encode($carried)));
            }
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        if ('' !== $this->outDir) {
            new Filesystem()->remove($this->outDir);
        }
        $this->teardownSmallClub();
    }

    /** Joue un geste de la table ; rend la passerelle qu'il vise (« A ↔ B »). */
    private function gesture(string $gesture): string
    {
        if (1 === preg_match('/^je crée « (?P<link>[^»]+) »$/u', $gesture, $m)) {
            $this->createLink($m['link'], 'NOT_SIMULTANEOUS');

            return $m['link'];
        }
        if (1 === preg_match('/^je change le type de « (?P<link>[^»]+) » en « (?P<type>[^»]+) »$/u', $gesture, $m)) {
            [$a, $b] = $this->teamsOf($m['link']);
            $put = $this->apiPut(\sprintf('team_links/%s', $this->linkIds[$m['link']]), ['teamAId' => $a, 'teamBId' => $b, 'linkType' => self::LINK_TYPES[$m['type']]], $this->smallClubToken);
            if (200 !== $put['status']) {
                throw new RuntimeException(\sprintf('changer le type de « %s » a répondu %d (200 attendu) — corps : %s', $m['link'], $put['status'], json_encode($put['json'], \JSON_UNESCAPED_UNICODE)));
            }

            return $m['link'];
        }
        if (1 === preg_match('/^je supprime « (?P<link>[^»]+) »/u', $gesture, $m)) {
            $deleted = $this->apiDelete(\sprintf('team_links/%s', $this->linkIds[$m['link']]), $this->smallClubToken);
            if (204 !== $deleted['status']) {
                throw new RuntimeException(\sprintf('supprimer « %s » a répondu %d (204 attendu)', $m['link'], $deleted['status']));
            }

            return $m['link'];
        }
        if (1 === preg_match('/^je supprime l\'équipe « (?P<team>[^»]+) »/u', $gesture, $m)) {
            $deleted = $this->apiDeleteConfirmed('teams', $this->smallClubTeamIds[$m['team']], $this->smallClubToken);
            if (204 !== $deleted['status']) {
                throw new RuntimeException(\sprintf('supprimer l\'équipe « %s » a répondu %d (204 attendu) — corps : %s', $m['team'], $deleted['status'], json_encode($deleted['json'], \JSON_UNESCAPED_UNICODE)));
            }

            return '';
        }

        throw new RuntimeException(\sprintf('geste inconnu : « %s »', $gesture));
    }

    /**
     * Les passerelles de la demande de placement des matchs telle qu'elle partirait au moteur, enregistrée par
     * `app:engine-requests:record` : « idA|idB » → type.
     *
     * @return array<string, string>
     */
    private function placementLinks(): array
    {
        $this->recordEngineRequests();

        return $this->recordedLinks('placement/all', 'type', 'un match devrait être à placer');
    }

    /**
     * Les passerelles des demandes d'entraînement telles qu'elles partiraient au moteur : « Régénérer » du planning de
     * saison, « Combler » des vacances de février ; par planning, « idA|idB » → intensité.
     *
     * @return array{'planning de saison': array<string, string>, 'vacances de février': array<string, string>}
     */
    private function trainingDemandLinks(): array
    {
        $this->recordEngineRequests();

        return [
            'planning de saison' => $this->recordedLinks(\sprintf('plan-%s/regenerate', $this->seasonPlanId()), 'intensity', 'le planning de saison a une version'),
            'vacances de février' => $this->recordedLinks(\sprintf('plan-%s/fill', $this->periodPlanIds['février']), 'intensity', 'les vacances de février ont une version chargée'),
        ];
    }

    private function recordEngineRequests(): void
    {
        if ('' !== $this->outDir) {
            new Filesystem()->remove($this->outDir);
        }
        $this->outDir = \sprintf('%s/behat-passerelles-%s', sys_get_temp_dir(), bin2hex(random_bytes(6)));
        $this->runConsole(['php', 'bin/console', 'app:engine-requests:record', '--club=' . $this->smallClubId, '--out=' . $this->outDir]);
    }

    /**
     * Les passerelles d'une demande enregistrée (chemin sous la saison) : « idA|idB » → valeur du champ demandé.
     *
     * @return array<string, string>
     */
    private function recordedLinks(string $request, string $field, string $why): array
    {
        $file = \sprintf('%s/requests/club-%s/season-%s/%s', $this->outDir, $this->smallClubId, $this->seasonId, $request);
        $content = is_file($file) ? file_get_contents($file) : false;
        if (false === $content) {
            throw new RuntimeException(\sprintf('aucune demande enregistrée (%s) : %s', $file, $why));
        }
        $fields = [];
        foreach (explode("\n", $content) as $line) {
            if (1 === preg_match('/^teamLinks\[(?P<i>[^\]]+)\]\.(?P<field>teamAId|teamBId|type|intensity)\t(?P<value>.*)$/', $line, $m)) {
                $fields[$m['i']][$m['field']] = $m['value'];
            }
        }
        $links = [];
        foreach ($fields as $link) {
            $pair = [$link['teamAId'] ?? '', $link['teamBId'] ?? ''];
            sort($pair);
            $links[implode('|', $pair)] = $link[$field] ?? '';
        }

        return $links;
    }

    /**
     * Le bandeau du planning de saison (`GET …/pending-changes`), tel que l'écran le lit : le compte de la ligne des
     * cases de passerelle (0 sans ligne). Une ligne de l'ancienne famille `TeamLink` est un rouge : seule la case parle
     * des passerelles au bandeau.
     */
    private function bannerLinkCount(): int
    {
        $pending = $this->apiGet(\sprintf('schedule_plans/%s/pending-changes', $this->seasonPlanId()), $this->smallClubToken);
        if (200 !== $pending['status'] || !\is_array($pending['json']['changes'] ?? null)) {
            throw new RuntimeException(\sprintf('le bandeau du planning de saison a répondu %d (200 attendu) — corps : %s', $pending['status'], json_encode($pending['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $count = 0;
        foreach ($pending['json']['changes'] as $line) {
            if ('TeamLink' === ($line['family'] ?? null)) {
                throw new RuntimeException(\sprintf('le bandeau porte encore une ligne de passerelle de structure : %s', json_encode($line, \JSON_UNESCAPED_UNICODE)));
            }
            if ('PlanTeamLink' === ($line['family'] ?? null)) {
                $count = (int) ($line['count'] ?? 0);
            }
        }

        return $count;
    }

    private function createLink(string $link, string $type): void
    {
        [$a, $b] = $this->teamsOf($link);
        $created = $this->apiPost('team_links', ['teamAId' => $a, 'teamBId' => $b, 'linkType' => $type], $this->smallClubToken);
        if (201 !== $created['status'] || !\is_string($created['json']['id'] ?? null)) {
            throw new RuntimeException(\sprintf('créer la passerelle « %s » dans la structure a répondu %d (201 attendu) — corps : %s', $link, $created['status'], json_encode($created['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->linkIds[$link] = $created['json']['id'];
    }

    /** @return array{0: string, 1: string} les identifiants des deux équipes de « A ↔ B » */
    private function teamsOf(string $link): array
    {
        $names = explode(' ↔ ', $link);
        if (2 !== \count($names) || !isset($this->smallClubTeamIds[$names[0]], $this->smallClubTeamIds[$names[1]])) {
            throw new RuntimeException(\sprintf('passerelle inconnue du petit club : « %s »', $link));
        }

        return [$this->smallClubTeamIds[$names[0]], $this->smallClubTeamIds[$names[1]]];
    }

    private function pairOf(string $link): string
    {
        $pair = $this->teamsOf($link);
        sort($pair);

        return implode('|', $pair);
    }

    /** Des vacances à venir, nées du planning de saison en vigueur ; rend l'id de leur plan. */
    private function prepareHolidays(string $name, int $offsetDays): string
    {
        $start = $this->smallClubFutureMonday($offsetDays, 5);
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period', 'periodType' => 'holiday', 'title' => \sprintf('Vacances de %s (passerelles)', $name),
            'startDate' => $start, 'endDate' => date('Y-m-d', (int) strtotime($start . ' +4 days')),
        ], $this->smallClubToken);
        $this->periodPlanIds[$name] = $this->openSmallClubPeriodPlan($this->smallClubStringField($entry['json'], 'id'));

        return $this->periodPlanIds[$name];
    }

    private function seasonPlanId(): string
    {
        return $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' AND season_id=\'%s\'', $this->smallClubId, $this->seasonId), admin: true);
    }

    /** La case de la passerelle dans le planning : « true », « false », ou « absente ». */
    private function caseIn(string $planId, string $linkId): string
    {
        return $this->dbalScalar(\sprintf(
            'SELECT COALESCE((SELECT participates::text FROM plan_team_link WHERE schedule_plan_id=\'%s\' AND team_link_id=\'%s\'), \'absente\') AS behatval',
            $planId,
            $linkId,
        ), admin: true);
    }

    private function linkCount(): string
    {
        return $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM team_link WHERE club_id=\'%s\'', $this->smallClubId), admin: true);
    }
}
