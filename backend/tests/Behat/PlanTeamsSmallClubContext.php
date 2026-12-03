<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * Les équipes d'un plan de vacances (lot 4, PR 3a), sur le PETIT CLUB réaliste ({@see SmallClubFixtureTrait}, palier
 * 60 s), par les gestes réels de l'API : le planning de saison est en vigueur, des vacances à venir ont leur plan ; le
 * gestionnaire écarte une équipe des vacances, lui donne une séance, puis lui rend ses réglages de saison, et chaque
 * génération des vacances le reflète (ligne 14 du plan) ; quand les séances d'une équipe changent dans la saison, le
 * plan de vacances garde celles qu'il avait à sa création et l'équipe y figure au réglage propre (ligne 16, décision
 * du fondateur du 2026-11-22).
 *
 * Les équipes visées sont des deux premiers rangs (SM1, SF1, U17M1) : elles jouent les vacances avant comme
 * après la pré-sélection posée à la naissance du plan.
 *
 * Les gymnases d'un plan de vacances (lot 4, PR 3b, ligne 25 du plan) : le gestionnaire met un gymnase hors service pour
 * les vacances, la génération ne l'utilise pas ; il le remet en service, le gymnase retrouve sa grille telle quelle et
 * ne figure plus parmi les réglages des vacances.
 *
 * « Charger » une version des vacances (lot conception 5, PR 3, ligne 14 du plan) : la version 1 a été générée avec une
 * équipe écartée, une équipe à une séance, un gymnase hors service, puis deux de ses séances verrouillées ; la version 2,
 * après avoir tout rendu et retiré un créneau de la grille. Charger la version 1 remet équipes, grille et gymnases des
 * vacances, et fait de ses verrous ceux d'où repartira la régénération. Jumeau PHPUnit cité :
 * `Integration/Plans/LoadVersionTest` (charger une période laisse le socle, une version ne touche que son plan).
 *
 * Structure lue en direct (lot 12, lignes 2 et 32 du plan) : le coach principal des U17M1 changé sans valider le
 * planning de saison part au moteur pour les vacances, et la version des vacances générée avant se signale périmée. Même
 * scénario (ligne 6) : « Charger » n'annonce des réglages perdus (`unsavedSettings`) que si un réglage du planning a changé
 * depuis sa version chargée — coach changé ou équipe créée décochée : non ; règle modifiée, équipe cochée : oui ; au
 * planning de saison comme aux vacances, chacun dans sa bulle.
 *
 * Jumeaux PHPUnit cités : la publication d'un réglage (`Api/PeriodSettingUpsertTest`), la pré-sélection à la naissance
 * (`Integration/Plans/PlanBirthTeamDefaultTest`), la transcription (`Integration/Service/PeriodPlanTranscriberTest`) ;
 * le gymnase hors de la demande au moteur (`Integration/ScheduleConstraintBuilderOverlayTest::testDisabledVenueLeavesThePayloadEntirely`), la grille gardée hors service
 * (`Integration/Api/VenuePeriodOverrideApiTest::testDisabledKeepsTheVenuesGridInsteadOfEmptyingIt`).
 */
final class PlanTeamsSmallClubContext extends BaseContext
{
    use PlanCheckboxTrait;
    use SmallClubFixtureTrait;

    private string $holidayPlanId = '';

    /** L'identifiant du réglage de l'équipe visée dans les vacances, rendu par sa première publication. */
    private string $settingId = '';

    /** L'identifiant du réglage du gymnase mis hors service, rendu par sa publication. */
    private string $venueSettingId = '';

    /** Le nombre de créneaux du gymnase dans la grille des vacances, avant de le mettre hors service. */
    private int $venueGridBefore = -1;

    private string $sf1SettingId = '';

    private string $u17SettingId = '';

    private string $holidayVersionOneId = '';

    private string $holidayVersionTwoId = '';

    /** La règle « SM1 pas avant 20:30 », éteinte dans le planning de saison (A1), la fermeture née ensuite et sa copie. */
    private string $offRuleId = '';

    private string $closurePlanId = '';

    private string $offRuleCopyId = '';

    /** @var array<string, string> famille des réglages des vacances → son état à la génération de la version 1 */
    private array $holidayStateOfVersionOne = [];

    /** La version des vacances générée avant le changement de coach principal (lot 12, structure lue en direct). */
    private string $holidayVersionBeforeCoachChangeId = '';

    /** La règle « SM1 pas avant 19h00 » du planning de saison, copiée aux vacances à leur naissance (lot 12, ligne 6). */
    private string $seasonRuleId = '';

    /** L'équipe « U9M1 », créée après la naissance des vacances (lot 12, ligne 6). */
    private string $u9Id = '';

    #[Given('un petit club réaliste dont le planning de saison est en vigueur, et des vacances à venir')]
    public function unPetitClubAvecDesVacancesAVenir(): void
    {
        $this->buildSmallClub();
        $this->generateAndValidateSmallClubSocle();
        $this->holidaysAhead();
    }

    /**
     * Lot 12, PR 1 (ligne 6 du plan, étapes du scénario de la ligne 2) : une règle d'équipe souhaitée au planning de saison,
     * généré et validé (sa version chargée), puis les vacances nées du socle, qui en copient la règle. Témoin : la copie.
     */
    #[Given('/^un petit club réaliste dont la règle « SM1 pas avant 19h00 » est au planning de saison en vigueur, et des vacances à venir$/u')]
    public function unPetitClubAvecUneRegleEtDesVacancesAVenir(): void
    {
        $this->buildSmallClub();
        $rule = $this->apiPost('constraints', [
            'name' => 'SM1 pas avant 19h00', 'scope' => 'TEAM', 'scopeTargetId' => $this->teamId('SM1'),
            'family' => 'TIME', 'ruleType' => 'PREFERRED', 'config' => ['minStartTime' => '19:00'], 'isActive' => true,
        ], $this->smallClubToken);
        if (!\in_array($rule['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('la règle « SM1 pas avant 19h00 » a été refusée (HTTP %d) — %s', $rule['status'], json_encode($rule['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->seasonRuleId = $this->smallClubStringField($rule['json'], 'id');
        $this->generateAndValidateSmallClubSocle();
        $this->holidaysAhead();
        $this->holidayRuleCopy();
    }

    /**
     * Ce que lit la fenêtre de « Charger » : `unsavedSettings` de `GET /api/schedule_plans/{id}/structure-hash`, vrai si un
     * réglage du planning diffère de la copie de sa version chargée (lot 12, ligne 6 du plan).
     */
    #[Then('/^« Charger » (?P<verdict>annonce des réglages perdus|n\'annonce aucun réglage perdu) (?P<where>au planning de saison|aux vacances)$/u')]
    public function chargerAnnonceOuNonDesReglagesPerdus(string $verdict, string $where): void
    {
        $planId = 'au planning de saison' === $where ? $this->seasonPlanIdFor($this->smallClubToken) : $this->holidayPlanId;
        $read = $this->apiGet(\sprintf('schedule_plans/%s/structure-hash', $planId), $this->smallClubToken);
        if (200 !== $read['status']) {
            throw new RuntimeException(\sprintf('la lecture de l\'empreinte %s a répondu %d', $where, $read['status']));
        }
        $unsaved = $read['json']['unsavedSettings'] ?? null;
        if (!\is_bool($unsaved)) {
            throw new RuntimeException(\sprintf('l\'empreinte %s devrait dire `unsavedSettings` (vrai ou faux) ; lu : %s', $where, $this->refusalOf($read['json'])));
        }
        $expected = 'annonce des réglages perdus' === $verdict;
        if ($expected !== $unsaved) {
            throw new RuntimeException(\sprintf('« Charger » %s devrait %s ; `unsavedSettings` vaut %s', $where, $expected ? 'annoncer des réglages perdus' : 'n\'annoncer aucun réglage perdu', json_encode($unsaved)));
        }
    }

    /** Le geste de l'écran des règles d'un planning : la règle de SM1 (au planning de saison, ou sa copie aux vacances) passe à 19h30. */
    #[When('/^je passe la règle de « SM1 » à 19h30 (?P<where>au planning de saison|aux vacances)$/u')]
    public function jePasseLaRegleDeSm1A1930(string $where): void
    {
        $ruleId = 'au planning de saison' === $where ? $this->seasonRuleId : $this->holidayRuleCopy();
        $current = $this->apiGet(\sprintf('constraints/%s', $ruleId), $this->smallClubToken);
        $updated = $this->apiPut(\sprintf('constraints/%s', $ruleId), [...$current['json'], 'config' => ['minStartTime' => '19:30']], $this->smallClubToken);
        if (200 !== $current['status'] || 200 !== $updated['status']) {
            throw new RuntimeException(\sprintf('passer la règle de SM1 à 19h30 %s : lecture HTTP %d, écriture HTTP %d — %s', $where, $current['status'], $updated['status'], json_encode($updated['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Le geste de l'étape Équipes ; témoin : l'équipe a sa ligne aux vacances, décochée. */
    #[When('/^je crée l\'équipe « U9M1 », qui naît décochée aux vacances$/u')]
    public function jeCreeLEquipeU9m1(): void
    {
        $category = $this->dbalScalar(\sprintf('SELECT sport_category_id AS behatval FROM team WHERE id = \'%s\'', $this->teamId('Loisir')), admin: true);
        $created = $this->apiPost('teams', ['name' => 'U9M1', 'sportCategoryId' => $category, 'priorityTierId' => 5, 'sessionsPerWeek' => 1], $this->smallClubToken);
        if (!\in_array($created['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('la création de U9M1 a été refusée (HTTP %d) — %s', $created['status'], json_encode($created['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->u9Id = $this->smallClubStringField($created['json'], 'id');
        $case = $this->caseIn($this->holidayPlanId, 'team', $this->u9Id);
        if ('false' !== $case) {
            throw new RuntimeException(\sprintf('décor : U9M1, créée après les vacances, devrait y naître décochée (case lue : « %s »)', $case));
        }
    }

    /** La case de l'équipe aux vacances, par le geste de l'écran ({@see PlanCheckboxTrait::checkInPlan}). */
    #[When('/^je (?P<gesture>coche|décoche) « U9M1 » aux vacances$/u')]
    public function jeCocheOuDecocheU9m1(string $gesture): void
    {
        $this->checkInPlan($this->holidayPlanId, 'team', $this->u9Id, 'coche' === $gesture, $this->smallClubToken);
    }

    #[Given('/^les (?P<team>\S+) n\'ont rien de particulier dans les vacances$/u')]
    public function rienDeParticulier(string $team): void
    {
        $this->teamId($team);
    }

    /** Un groupe mutualisé du plan de vacances : les deux équipes partagent une séance commune. */
    #[Given('/^les (?P<team>\S+) s\'entraînent en groupe mutualisé avec les (?P<partner>\S+) dans les vacances$/u')]
    public function unGroupeMutualise(string $team, string $partner): void
    {
        $block = $this->apiPost('shared_training_blocks', [
            'teamIds' => [$this->teamId($team), $this->teamId($partner)],
            'commonSessions' => 1,
            'schedulePlanId' => $this->holidayPlanId,
        ], $this->smallClubToken);
        if (!\in_array($block['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('groupe mutualisé des vacances refusé (HTTP %d) — %s', $block['status'], json_encode($block['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Le geste de l'étape Équipes des vacances : décocher l'équipe, en lisant l'annonce puis en écrivant avec son jeton (PR 8d). */
    #[When('/^j\'écarte les (?P<team>\S+) des vacances$/u')]
    public function jEcarte(string $team): void
    {
        $line = $this->planLine('plan_teams', $this->holidayPlanId, $this->teamId($team), $this->smallClubToken);
        $this->checkInPlan($this->holidayPlanId, 'team', $this->teamId($team), false, $this->smallClubToken);
        $this->settingId = (string) $line['id'];
    }

    /** Le geste de l'étape Équipes : recocher l'équipe et lui donner une séance pour les vacances (le réglage existe). */
    #[When('/^je donne (?P<count>\d+) séance aux (?P<team>\S+) pour les vacances$/u')]
    public function jeDonneDesSeances(string $count, string $team): void
    {
        $this->settingIdOrFail();
        $this->teamId($team);
        $updated = $this->apiPut(\sprintf('plan_teams/%s', $this->settingId), [
            'participates' => true,
            'sessionsPerWeek' => (int) $count,
        ], $this->smallClubToken);
        if (200 !== $updated['status']) {
            throw new RuntimeException(\sprintf('régler les séances des vacances a été refusé (HTTP %d) — %s', $updated['status'], json_encode($updated['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Le geste « rendre les réglages de saison » : le réglage de la période est retiré. */
    #[When('/^je rends aux (?P<team>\S+) leurs réglages de saison$/u')]
    public function jeRendsLesReglagesDeSaison(string $team): void
    {
        $deleted = $this->restoreSeasonSettings($this->settingIdOrFail(), $this->teamId($team));
        if (200 !== $deleted['status']) {
            throw new RuntimeException(\sprintf('rendre les réglages de saison a été refusé (HTTP %d)', $deleted['status']));
        }
    }

    /** Le compte des séances de l'équipe dans une version des vacances générée maintenant, sur les réglages du moment. */
    #[Then('/^les (?P<team>\S+) ont (?:toujours |leurs )?(?P<count>\d+) séances? dans le planning des vacances$/u')]
    public function lesSeancesDansLesVacances(string $team, string $count): void
    {
        $expected = (int) $count;
        $version = $this->generateSmallClubPeriodVersion($this->holidayPlanId);
        fwrite(\STDERR, \sprintf("\n[PlanTeams] génération des vacances %s en %.1fs\n", $version['status'], $this->smallClubLastSolveSeconds));
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la génération des vacances n\'a pas abouti (statut « %s »)', $version['status']));
        }
        $sessions = (int) $this->dbalScalar(\sprintf(
            'SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'',
            $version['id'],
            $this->teamId($team),
        ), admin: true);
        $total = (int) $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\'', $version['id']), admin: true);
        if (0 === $total) {
            throw new RuntimeException('la version des vacances est vide : le compte de l\'équipe ne prouverait rien');
        }
        if ($expected !== $sessions) {
            throw new RuntimeException(\sprintf('les %s ont %d séance(s) dans les vacances, %d attendue(s)', $team, $sessions, $expected));
        }
    }

    /** Le geste de l'étape Équipes de la saison, sous planning en vigueur : le serveur ne refuse pas les séances. */
    #[When('/^les (?P<team>\S+) passent à (?P<count>\d+) séances dans le planning de saison$/u')]
    public function lesSeancesDeSaisonChangent(string $team, string $count): void
    {
        $teamId = $this->teamId($team);
        $current = $this->apiGet(\sprintf('teams/%s', $teamId), $this->smallClubToken);
        if (200 !== $current['status'] || (int) ($current['json']['sessionsPerWeek'] ?? 0) === (int) $count) {
            throw new RuntimeException(\sprintf('témoin : les %s doivent avoir un autre nombre de séances que %s dans la saison (HTTP %d)', $team, $count, $current['status']));
        }
        $updated = $this->apiPut(\sprintf('teams/%s', $teamId), [
            'name' => $team,
            'sportCategoryId' => $current['json']['sportCategoryId'] ?? null,
            'priorityTierId' => $current['json']['priorityTierId'] ?? null,
            'sessionsPerWeek' => (int) $count,
        ], $this->smallClubToken);
        if (200 !== $updated['status']) {
            throw new RuntimeException(\sprintf('changer les séances de saison a été refusé (HTTP %d) — %s', $updated['status'], json_encode($updated['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** L'étape Équipes des vacances liste l'équipe parmi les réglages propres, avec les séances de la création du plan. */
    #[Then('/^les (?P<team>\S+) y figurent parmi les équipes au réglage propre, avec (?P<count>\d+) séances$/u')]
    public function auReglagePropre(string $team, string $count): void
    {
        $listed = $this->apiGet(\sprintf('plan_teams?schedulePlanId=%s', $this->holidayPlanId), $this->smallClubToken);
        $members = \is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [];
        $teamId = $this->teamId($team);
        foreach ($members as $member) {
            if (\is_array($member) && $teamId === ($member['teamId'] ?? null)) {
                if ((int) $count !== (int) ($member['sessionsPerWeek'] ?? -1) || true !== ($member['participates'] ?? null)) {
                    throw new RuntimeException(\sprintf('le réglage propre des %s dit %s', $team, json_encode($member, \JSON_UNESCAPED_UNICODE)));
                }

                return;
            }
        }

        throw new RuntimeException(\sprintf('les %s ne figurent pas parmi les réglages propres des vacances (%d listé(s))', $team, \count($members)));
    }

    /** Le geste de l'étape Gymnases des vacances : mettre le gymnase hors service pour la période. */
    #[When('/^je mets le (?P<venue>Gymnase \S+) hors service pour les vacances$/u')]
    public function jeMetsHorsService(string $venue): void
    {
        $this->venueGridBefore = $this->holidayGridCountOf($venue);
        if ($this->venueGridBefore <= 0) {
            throw new RuntimeException(\sprintf('témoin : le %s doit avoir des créneaux dans la grille des vacances', $venue));
        }
        $line = $this->planLine('plan_venues', $this->holidayPlanId, $this->venueId($venue), $this->smallClubToken);
        $published = $this->apiPut(\sprintf('plan_venues/%s', (string) $line['id']), ['participates' => false], $this->smallClubToken);
        if (!\in_array($published['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('mettre le gymnase hors service a été refusé (HTTP %d) — %s', $published['status'], json_encode($published['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->venueSettingId = $this->smallClubStringField($published['json'], 'id');
    }

    /** Une version des vacances générée maintenant : aucune séance au gymnase hors service, d'autres ailleurs. */
    #[Then('/^aucune séance des vacances ne se tient au (?P<venue>Gymnase \S+)$/u')]
    public function aucuneSeanceAuGymnase(string $venue): void
    {
        $version = $this->generateSmallClubPeriodVersion($this->holidayPlanId);
        fwrite(\STDERR, \sprintf("\n[PlanVenues] génération des vacances %s en %.1fs\n", $version['status'], $this->smallClubLastSolveSeconds));
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la génération des vacances n\'a pas abouti (statut « %s »)', $version['status']));
        }
        $total = (int) $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\'', $version['id']), admin: true);
        if (0 === $total) {
            throw new RuntimeException('la version des vacances est vide : « aucune séance au gymnase » ne prouverait rien');
        }
        $atVenue = (int) $this->dbalScalar(\sprintf(
            'SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND venue_id=\'%s\'',
            $version['id'],
            $this->venueId($venue),
        ), admin: true);
        if (0 !== $atVenue) {
            throw new RuntimeException(\sprintf('%d séance(s) des vacances au %s, hors service', $atVenue, $venue));
        }
    }

    /** Le geste « remettre en service » : le réglage du gymnase est retiré, sa ligne reprend le défaut. */
    #[When('/^je remets le (?P<venue>Gymnase \S+) en service pour les vacances$/u')]
    public function jeRemetsEnService(string $venue): void
    {
        $this->venueId($venue);
        if ('' === $this->venueSettingId) {
            throw new RuntimeException('aucun réglage du gymnase dans les vacances : le scénario le met d\'abord hors service');
        }
        $deleted = $this->apiPut(\sprintf('plan_venues/%s', $this->venueSettingId), ['participates' => true, 'closureLifted' => false, 'dayOverrides' => null], $this->smallClubToken);
        if (200 !== $deleted['status']) {
            throw new RuntimeException(\sprintf('remettre le gymnase en service a été refusé (HTTP %d)', $deleted['status']));
        }
    }

    /** La grille du gymnase dans les vacances est celle d'avant, et l'étape Gymnases ne le liste plus parmi les réglages. */
    #[Then('/^le (?P<venue>Gymnase \S+) a retrouvé sa grille des vacances et ne figure plus parmi les réglages des vacances$/u')]
    public function aRetrouveSaGrille(string $venue): void
    {
        $grid = $this->holidayGridCountOf($venue);
        if ($this->venueGridBefore !== $grid) {
            throw new RuntimeException(\sprintf('le %s a %d créneau(x) dans la grille des vacances, %d avant de le mettre hors service', $venue, $grid, $this->venueGridBefore));
        }
        $listed = $this->apiGet(\sprintf('plan_venues?schedulePlanId=%s', $this->holidayPlanId), $this->smallClubToken);
        if (200 !== $listed['status']) {
            throw new RuntimeException(\sprintf('la liste des réglages de gymnase des vacances a été refusée (HTTP %d)', $listed['status']));
        }
        foreach (\is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [] as $member) {
            if (\is_array($member) && $this->venueId($venue) === ($member['venueId'] ?? null)
                && [true, false, null] !== [$member['participates'] ?? null, $member['closureLifted'] ?? null, $member['dayOverrides'] ?? null]) {
                throw new RuntimeException(\sprintf('le %s figure encore parmi les réglages des vacances : %s', $venue, json_encode($member, \JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    /**
     * La version 1 des vacances, générée après que le gestionnaire a écarté les SF1, donné une séance aux U17M1 et mis
     * le Gymnase Sud hors service pour les vacances ; deux de ses séances libres sont ensuite verrouillées.
     */
    #[Given('une version 1 des vacances où les SF1 sont écartées, les U17M1 ont 1 séance, le Gymnase Sud est hors service et deux séances sont verrouillées')]
    public function uneVersion1DesVacances(): void
    {
        $this->jEcarte('SF1');
        $this->sf1SettingId = $this->settingId;
        $this->publishTeamSetting('U17M1', true, 1);
        $this->u17SettingId = $this->settingId;
        $this->jeMetsHorsService('Gymnase Sud');
        $version = $this->generateSmallClubPeriodVersion($this->holidayPlanId);
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la version 1 des vacances n\'a pas abouti (statut « %s »)', $version['status']));
        }
        $this->holidayVersionOneId = $version['id'];
        $this->lockFreeSmallClubSessions($this->holidayVersionOneId, 2);
        $this->holidayStateOfVersionOne = $this->holidayState();
    }

    #[Given('une version 2 des vacances générée après avoir rendu aux SF1 et aux U17M1 leurs réglages de saison, remis le Gymnase Sud en service et retiré un créneau du Gymnase Nord')]
    public function uneVersion2DesVacances(): void
    {
        foreach (['SF1' => $this->sf1SettingId, 'U17M1' => $this->u17SettingId] as $team => $setting) {
            $deleted = $this->restoreSeasonSettings($setting, $this->teamId($team));
            if (200 !== $deleted['status']) {
                throw new RuntimeException(\sprintf('rendre les réglages de saison a été refusé (HTTP %d)', $deleted['status']));
            }
        }
        $this->jeRemetsEnService('Gymnase Sud');
        $slot = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM venue_training_slot WHERE schedule_plan_id = \'%s\' AND venue_id = \'%s\' ORDER BY day_of_week, start_time LIMIT 1', $this->holidayPlanId, $this->venueId('Gymnase Nord')), admin: true);
        $removed = $this->apiDelete(\sprintf('venue_training_slots/%s', $slot), $this->smallClubToken);
        if (!\in_array($removed['status'], [200, 204], true)) {
            throw new RuntimeException(\sprintf('retirer un créneau du Gymnase Nord pour les vacances a été refusé (HTTP %d) — %s', $removed['status'], json_encode($removed['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $version = $this->generateSmallClubPeriodVersion($this->holidayPlanId);
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la version 2 des vacances n\'a pas abouti (statut « %s »)', $version['status']));
        }
        $this->holidayVersionTwoId = $version['id'];
        $now = $this->holidayState();
        foreach ($this->holidayStateOfVersionOne as $family => $state) {
            if ('verrous' !== $family && $now[$family] === $state) {
                throw new RuntimeException(\sprintf('témoin : %s de la version 2 des vacances devrait différer de la version 1 (« %s »)', $family, $state));
            }
        }
        if ($this->holidayVersionTwoId !== $this->holidayLockSource()) {
            throw new RuntimeException('témoin : la version 2 des vacances devrait être celle d\'où repart la régénération');
        }
    }

    #[When('je charge la version 1 des vacances')]
    public function jeChargeLaVersion1DesVacances(): void
    {
        $loaded = $this->apiPost(\sprintf('schedules/%s/load', $this->holidayVersionOneId), [], $this->smallClubToken);
        if (200 !== $loaded['status']) {
            throw new RuntimeException(\sprintf('« Charger » la version 1 des vacances a répondu %d — %s', $loaded['status'], json_encode($loaded['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('les équipes, la grille et les gymnases des vacances sont ceux de la version 1')]
    public function lesReglagesDesVacancesSontCeuxDeLaVersion1(): void
    {
        $now = $this->holidayState();
        foreach ($this->holidayStateOfVersionOne as $family => $state) {
            if ($now[$family] !== $state) {
                throw new RuntimeException(\sprintf("%s des vacances après chargement ≠ version 1\n  attendu : %s\n  obtenu  : %s", $family, $state, $now[$family]));
            }
        }
    }

    #[Then('les verrous de la version 1 sont ceux d\'où repartira la prochaine régénération')]
    public function lesVerrousDeLaVersion1SontLaSource(): void
    {
        if ($this->holidayVersionOneId !== $this->holidayLockSource()) {
            throw new RuntimeException(\sprintf('la régénération des vacances repartirait de « %s », pas de la version 1 chargée', $this->holidayLockSource()));
        }
        $locks = (int) $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id = \'%s\' AND lock_level = \'HARD\'', $this->holidayVersionOneId), admin: true);
        if ($locks < 2) {
            throw new RuntimeException(\sprintf('la version 1 des vacances ne porte plus que %d verrou(s), 2 attendus', $locks));
        }
    }

    /**
     * Bulle, PR 3b (ligne 23 du plan, scénario A1 du lot 9) : une règle d'équipe dure « SM1 pas avant 20:30 », saisie
     * éteinte dans le planning de saison et rendue en vigueur par « Valider ces modifications » (le jeton de la liste vue).
     */
    #[Given('/^la règle « SM1 pas avant 20:30 » éteinte dans le planning de saison$/u')]
    public function laRegleSm1EteinteDansLaSaison(): void
    {
        $rule = $this->apiPost('constraints', [
            'name' => 'SM1 pas avant 20:30 (éteinte en saison)', 'scope' => 'TEAM', 'scopeTargetId' => $this->teamId('SM1'),
            'family' => 'TIME', 'ruleType' => 'HARD', 'config' => ['minStartTime' => '20:30'], 'isActive' => false,
        ], $this->smallClubToken);
        if (!\in_array($rule['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('la règle « SM1 pas avant 20:30 » a été refusée (HTTP %d) — %s', $rule['status'], json_encode($rule['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->offRuleId = $this->smallClubStringField($rule['json'], 'id');
        $seasonPlanId = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->smallClubId), admin: true);
        $impact = $this->apiGet(\sprintf('schedule_plans/%s/pending-impact', $seasonPlanId), $this->smallClubToken);
        $applied = $this->apiPost(\sprintf('schedule_plans/%s/apply-pending-changes', $seasonPlanId), ['confirmChanges' => $impact['json']['changesToken'] ?? null], $this->smallClubToken);
        if (200 !== $applied['status']) {
            throw new RuntimeException(\sprintf('valider ces modifications a répondu %d (200 attendu) — %s', $applied['status'], json_encode($applied['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Le geste « Adapter » d'une fermeture du Gymnase Nord : l'entrée, la règle datée qui ferme le gymnase, le plan. */
    #[When('je crée une fermeture du Gymnase Nord')]
    public function jeCreeUneFermetureDuGymnaseNord(): void
    {
        $start = $this->smallClubFutureMonday(70);
        $end = date('Y-m-d', (int) strtotime($start . ' +4 days'));
        $entryId = $this->createSmallClubClosureEntry($start, $end, 'Fermeture du Gymnase Nord (règle éteinte en saison)');
        $closed = $this->apiPost('constraints', [
            'name' => 'Gymnase Nord fermé', 'scope' => 'FACILITY', 'scopeTargetId' => $this->smallClubVenueIds['Gymnase Nord'],
            'family' => 'FACILITY', 'ruleType' => 'HARD', 'config' => ['type' => 'venue_closed', 'startDate' => $start, 'endDate' => $end],
            'calendarEntryId' => $entryId,
        ], $this->smallClubToken);
        if (!\in_array($closed['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('la fermeture du Gymnase Nord a été refusée (HTTP %d) — %s', $closed['status'], json_encode($closed['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->closurePlanId = $this->openSmallClubPeriodPlan($entryId);
    }

    /** La liste des règles de la fermeture (une ligne par copie, `constraintId` = l'identifiant de la règle de saison) porte la copie, décochée. */
    #[Then('cette règle y est décochée')]
    public function cetteRegleYEstDecochee(): void
    {
        $copy = $this->offRuleCopyInTheClosure();
        if (false !== ($copy['isActive'] ?? null)) {
            throw new RuntimeException(\sprintf('née après que la règle est éteinte en saison, la fermeture devrait la porter décochée ; lu : %s', json_encode($copy, \JSON_UNESCAPED_UNICODE)));
        }
        $this->offRuleCopyId = (string) ($copy['id'] ?? '');
    }

    /** Le geste de l'étape Règles de la fermeture : cocher sa copie (`PUT /api/constraints/{id}`). */
    #[When('je la coche pour cette fermeture')]
    public function jeLaCochePourCetteFermeture(): void
    {
        $ticked = $this->apiPut(\sprintf('constraints/%s', $this->offRuleCopyId), [...$this->offRuleCopyInTheClosure(), 'isActive' => true], $this->smallClubToken);
        if (200 !== $ticked['status']) {
            throw new RuntimeException(\sprintf('cocher la règle pour la fermeture a répondu %d (200 attendu) — %s', $ticked['status'], json_encode($ticked['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /**
     * Une version de la fermeture, générée maintenant : la règle part active avec sa demande, pour SM1, à 20:30 ; SM1 a
     * des séances, aucune avant 20:30 (la règle est dure), aucune au Gymnase Nord fermé.
     */
    #[Then('/^la génération de la fermeture respecte « SM1 pas avant 20:30 »$/u')]
    public function laGenerationDeLaFermetureRespecteSm1(): void
    {
        $version = $this->generateSmallClubPeriodVersion($this->closurePlanId);
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la génération de la fermeture n\'a pas abouti (statut « %s »)', $version['status']));
        }
        $sent = $this->dbalScalar(
            \sprintf(
                'SELECT COALESCE(string_agg((c->>\'scopeTargetId\') || \'=\' || COALESCE(c->\'config\'->>\'minStartTime\', \'\') || \'=\' || (c->>\'isActive\'), \',\'), \'\') AS behatval'
                . ' FROM schedule s, jsonb_array_elements(s.snapshot_data::jsonb->\'constraints\') c WHERE s.id=\'%s\' AND c->>\'id\' = \'%s\'',
                $version['id'],
                $this->offRuleId,
            ),
            admin: true,
        );
        if ($this->teamId('SM1') . '=20:30=true' !== $sent) {
            throw new RuntimeException(\sprintf('cochée pour la fermeture, la règle devrait partir active avec sa demande, pour SM1, à 20:30 ; lu : « %s »', $sent));
        }
        $sessions = $this->dbalScalar(
            \sprintf(
                'SELECT COUNT(*) || \'|\' || COUNT(*) FILTER (WHERE start_time < \'20:30:00\') || \'|\' || COUNT(*) FILTER (WHERE venue_id = \'%s\') AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'',
                $this->smallClubVenueIds['Gymnase Nord'],
                $version['id'],
                $this->teamId('SM1'),
            ),
            admin: true,
        );
        [$total, $early, $north] = explode('|', $sessions) + [1 => '', 2 => ''];
        if ('0' === $total || '0' !== $early || '0' !== $north) {
            throw new RuntimeException(\sprintf('SM1 dans la fermeture : %s séance(s), %s avant 20:30, %s au Gymnase Nord fermé (au moins une, zéro, zéro attendus)', $total, $early, $north));
        }
    }

    #[Then('la règle reste éteinte dans le planning de saison')]
    public function laRegleResteEteinteEnSaison(): void
    {
        $rule = $this->apiGet(\sprintf('constraints/%s', $this->offRuleId), $this->smallClubToken);
        if (200 !== $rule['status'] || false !== ($rule['json']['isActive'] ?? null)) {
            throw new RuntimeException(\sprintf('cocher la règle pour la fermeture ne la rallume pas dans le planning de saison (HTTP %d, isActive = %s)', $rule['status'], json_encode($rule['json']['isActive'] ?? null)));
        }
    }

    /**
     * Lot 12 (ligne 32 du plan, part PR 1) : une version des vacances générée, en préparation ; témoin : son empreinte
     * égale celle du plan (rien n'a changé depuis).
     */
    #[Given('une version des vacances déjà générée, à jour')]
    public function uneVersionDesVacancesDejaGeneree(): void
    {
        $version = $this->generateSmallClubPeriodVersion($this->holidayPlanId);
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la première génération des vacances n\'a pas abouti (statut « %s »)', $version['status']));
        }
        $this->holidayVersionBeforeCoachChangeId = $version['id'];
        [$snapshotHash, $currentHash] = $this->holidayHashes();
        if ($snapshotHash !== $currentHash) {
            throw new RuntimeException(\sprintf('témoin : juste générée, la version des vacances devrait être à jour (empreinte %s, plan %s)', $snapshotHash, $currentHash));
        }
    }

    /** Le geste du Wizard sur le planning de saison en vigueur : retirer le lien du coach principal, poser le nouveau. */
    #[When('/^le coach principal des (?P<team>\S+) est confié à (?P<coach>\S+), sans valider$/u')]
    public function leCoachPrincipalEstConfie(string $team, string $coach): void
    {
        $coachId = $this->smallClubCoachIds[$coach] ?? throw new RuntimeException(\sprintf('aucun coach « %s » dans le petit club', $coach));
        $links = $this->dbalScalar(\sprintf('SELECT COALESCE(string_agg(id::text || \'=\' || coach_id::text, \',\'), \'\') AS behatval FROM team_coach WHERE team_id=\'%s\' AND role=\'MAIN\'', $this->teamId($team)), admin: true);
        $parts = explode('=', $links);
        if (str_contains($links, ',') || 2 !== \count($parts) || $coachId === $parts[1]) {
            throw new RuntimeException(\sprintf('témoin : les %s doivent avoir un seul coach principal, autre que %s ; lu : « %s »', $team, $coach, $links));
        }
        $removed = $this->apiDelete(\sprintf('team_coaches/%s', $parts[0]), $this->smallClubToken);
        if (204 !== $removed['status']) {
            throw new RuntimeException(\sprintf('retirer le coach principal des %s a répondu %d (204 attendu)', $team, $removed['status']));
        }
        $added = $this->apiPost('team_coaches', ['teamId' => $this->teamId($team), 'coachId' => $coachId, 'role' => 'MAIN'], $this->smallClubToken);
        if (!\in_array($added['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('confier les %s à %s a été refusé (HTTP %d) — %s', $team, $coach, $added['status'], json_encode($added['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Le signal de l'écran Planning : l'empreinte courante du plan des vacances diffère de celle de la version. */
    #[Then('cette version des vacances est signalée périmée')]
    public function cetteVersionDesVacancesEstPerimee(): void
    {
        [$snapshotHash, $currentHash] = $this->holidayHashes();
        if ($snapshotHash === $currentHash) {
            throw new RuntimeException('le coach principal a changé dans la structure : la version des vacances générée avant devrait être signalée périmée (empreinte du plan ≠ empreinte de la version)');
        }
    }

    /**
     * Non-régression « constraint semantics » (lot 12, ligne 2 du plan) : la demande au moteur des vacances porte le
     * coach principal du jour, pas celui de la copie figée du planning de saison en vigueur — chaque séance importée
     * nomme le coach que le moteur a reçu.
     */
    #[Then('/^la génération des vacances confie toutes les séances des (?P<team>\S+) à (?P<coach>\S+)$/u')]
    public function laGenerationConfieLesSeances(string $team, string $coach): void
    {
        $coachId = $this->smallClubCoachIds[$coach] ?? throw new RuntimeException(\sprintf('aucun coach « %s » dans le petit club', $coach));
        $version = $this->generateSmallClubPeriodVersion($this->holidayPlanId);
        fwrite(\STDERR, \sprintf("\n[LiveStructure] génération des vacances %s en %.1fs\n", $version['status'], $this->smallClubLastSolveSeconds));
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la génération des vacances n\'a pas abouti (statut « %s »)', $version['status']));
        }
        $coaches = $this->dbalScalar(\sprintf(
            'SELECT COUNT(*) || \'|\' || COALESCE(string_agg(DISTINCT COALESCE(coach_id::text, \'aucun\'), \',\'), \'\') AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'',
            $version['id'],
            $this->teamId($team),
        ), admin: true);
        [$count, $named] = explode('|', $coaches) + [1 => ''];
        if ('0' === $count) {
            throw new RuntimeException(\sprintf('témoin : les %s doivent avoir des séances dans les vacances', $team));
        }
        if ($coachId !== $named) {
            $names = array_flip($this->smallClubCoachIds);
            throw new RuntimeException(\sprintf('les séances des %s dans les vacances nomment « %s », %s attendu : la génération lit encore la structure figée du planning de saison', $team, implode(',', array_map(static fn (string $id): string => $names[$id] ?? $id, explode(',', $named))), $coach));
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        $this->teardownSmallClub();
    }

    /** Les vacances à venir (entrée de calendrier) et leur plan, né du socle en vigueur ; `$this->holidayPlanId` est posé. */
    private function holidaysAhead(): void
    {
        $start = $this->smallClubFutureMonday(35, 5);
        $end = date('Y-m-d', (int) strtotime($start . ' +4 days'));
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period',
            'periodType' => 'holiday',
            'title' => 'Vacances (équipes d\'un plan)',
            'startDate' => $start,
            'endDate' => $end,
        ], $this->smallClubToken);
        if (!\in_array($entry['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('déclaration des vacances refusée (HTTP %d) — %s', $entry['status'], json_encode($entry['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->holidayPlanId = $this->openSmallClubPeriodPlan($this->smallClubStringField($entry['json'], 'id'));
    }

    /**
     * « Rendre les réglages de saison » sur la ligne de l'équipe dans les vacances : elle reprend la coche et les séances de
     * sa ligne du planning de saison (lot 6, PR 8c : la route d'exception qui le faisait par un DELETE est retirée).
     *
     * @return array{status: int, json: array<mixed>}
     */
    private function restoreSeasonSettings(string $lineId, string $teamId): array
    {
        $season = $this->planLine('plan_teams', $this->seasonPlanIdFor($this->smallClubToken), $teamId, $this->smallClubToken);

        return $this->apiPut(\sprintf('plan_teams/%s', $lineId), [
            'participates' => true,
            'sessionsPerWeek' => $season['sessionsPerWeek'] ?? null,
            'maxSessionsPerDay' => $season['maxSessionsPerDay'] ?? null,
        ], $this->smallClubToken);
    }

    /** Publie le réglage d'une équipe pour les vacances (le geste de l'étape Équipes) ; garde son id. */
    private function publishTeamSetting(string $team, bool $active, int $sessions): void
    {
        $line = $this->planLine('plan_teams', $this->holidayPlanId, $this->teamId($team), $this->smallClubToken);
        $published = $this->apiPut(\sprintf('plan_teams/%s', (string) $line['id']), ['participates' => $active, 'sessionsPerWeek' => $sessions], $this->smallClubToken);
        if (!\in_array($published['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('régler les %s pour les vacances a été refusé (HTTP %d) — %s', $team, $published['status'], json_encode($published['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->settingId = $this->smallClubStringField($published['json'], 'id');
    }

    /**
     * Les réglages du plan des vacances, famille par famille, en texte trié : équipes (participation, séances),
     * grille (créneaux), gymnases (en service ou non).
     *
     * @return array<string, string>
     */
    private function holidayState(): array
    {
        $plan = $this->holidayPlanId;

        return [
            'équipes' => $this->dbalScalar(\sprintf('SELECT string_agg(team_id || \' \' || participates || \' \' || sessions_per_week || \' \' || max_sessions_per_day, \' ; \' ORDER BY team_id) AS behatval FROM plan_team WHERE schedule_plan_id = \'%s\'', $plan), admin: true),
            'grille' => $this->dbalScalar(\sprintf('SELECT string_agg(venue_id || \' \' || day_of_week || \' \' || to_char(start_time, \'HH24:MI\') || \' \' || duration_minutes || \' \' || capacity, \' ; \' ORDER BY venue_id, day_of_week, start_time) AS behatval FROM venue_training_slot WHERE schedule_plan_id = \'%s\'', $plan), admin: true),
            'gymnases' => $this->dbalScalar(\sprintf('SELECT string_agg(venue_id || \' \' || participates, \' ; \' ORDER BY venue_id) AS behatval FROM plan_venue WHERE schedule_plan_id = \'%s\'', $plan), admin: true),
        ];
    }

    /**
     * L'empreinte de la version des vacances générée avant le changement, et l'empreinte courante du plan.
     *
     * @return array{0: string, 1: string}
     */
    private function holidayHashes(): array
    {
        $version = $this->apiGet(\sprintf('schedules/%s', $this->holidayVersionBeforeCoachChangeId), $this->smallClubToken);
        $current = $this->apiGet(\sprintf('schedule_plans/%s/structure-hash', $this->holidayPlanId), $this->smallClubToken);
        $snapshotHash = $version['json']['snapshotHash'] ?? null;
        $currentHash = $current['json']['currentStructureHash'] ?? null;
        if (!\is_string($snapshotHash) || !\is_string($currentHash)) {
            throw new RuntimeException(\sprintf('empreintes illisibles : version des vacances (HTTP %d), plan (HTTP %d)', $version['status'], $current['status']));
        }

        return [$snapshotHash, $currentHash];
    }

    /** La copie, aux vacances, de la règle de SM1 du planning de saison ; lève si elle manque. */
    private function holidayRuleCopy(): string
    {
        $copy = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM "constraint" WHERE schedule_plan_id = \'%s\' AND copied_from_id = \'%s\'', $this->holidayPlanId, $this->seasonRuleId), admin: true);
        if ('' === $copy) {
            throw new RuntimeException('décor : les vacances devraient porter leur copie de la règle de SM1');
        }

        return $copy;
    }

    private function holidayLockSource(): string
    {
        return $this->dbalScalar(\sprintf('SELECT COALESCE(lock_source_schedule_id::text, \'\') AS behatval FROM schedule_plan WHERE id = \'%s\'', $this->holidayPlanId), admin: true);
    }

    /**
     * La copie de la règle éteinte dans la fermeture, telle que l'étape Règles la lit (`GET /api/constraints?schedulePlanId=`).
     *
     * @return array<string, mixed>
     */
    private function offRuleCopyInTheClosure(): array
    {
        $listed = $this->apiGet(\sprintf('constraints?schedulePlanId=%s&itemsPerPage=1000', $this->closurePlanId), $this->smallClubToken);
        if (200 !== $listed['status']) {
            throw new RuntimeException(\sprintf('la liste des règles de la fermeture a été refusée (HTTP %d)', $listed['status']));
        }
        foreach (\is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [] as $member) {
            if (\is_array($member) && $this->offRuleId === ($member['copiedFromId'] ?? null)) {
                return $member;
            }
        }

        throw new RuntimeException(\sprintf('la fermeture née après que la règle est éteinte en saison ne porte pas sa copie ; liste lue : %s', json_encode($listed['json'], \JSON_UNESCAPED_UNICODE)));
    }

    private function teamId(string $team): string
    {
        return $this->smallClubTeamIds[$team] ?? throw new RuntimeException(\sprintf('aucune équipe « %s » dans le petit club', $team));
    }

    private function venueId(string $venue): string
    {
        return $this->smallClubVenueIds[$venue] ?? throw new RuntimeException(\sprintf('aucun gymnase « %s » dans le petit club', $venue));
    }

    /** Les créneaux du gymnase dans la grille propre des vacances (copiée de la saison à la naissance du plan). */
    private function holidayGridCountOf(string $venue): int
    {
        return (int) $this->dbalScalar(\sprintf(
            'SELECT COUNT(*) AS behatval FROM venue_training_slot WHERE schedule_plan_id=\'%s\' AND venue_id=\'%s\'',
            $this->holidayPlanId,
            $this->venueId($venue),
        ), admin: true);
    }

    private function settingIdOrFail(): string
    {
        if ('' === $this->settingId) {
            throw new RuntimeException('aucun réglage de l\'équipe dans les vacances : le scénario l\'écarte d\'abord');
        }

        return $this->settingId;
    }
}
