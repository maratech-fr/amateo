<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use App\Tests\PersonTraceSweep;
use Behat\Gherkin\Node\TableNode;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * Promesse : « Charger » une version de saison remet la grille, les réservations, les règles et les
 * séances de chaque équipe telles qu'elles étaient à sa génération (lot conception 5, PR 1 : le filet de
 * ce qui revient DÉJÀ, avant que la PR 3 ne donne à « Charger » une seule définition).
 *
 * Décor : le petit club de {@see SmallClubFixtureTrait}, inscrit et saisi par l'API. Avant la version 1,
 * SF1 se réserve une case et une règle interdit à SM1 de s'entraîner avant 19h00. Entre les deux
 * versions, par les gestes de l'API : un créneau du vendredi est ouvert au Gymnase Centre et réservé à
 * SM1, la règle de SM1 passe à 19h30, une règle interdit le lundi aux U15M1, Loisir prend une séance de
 * plus. Après la version 2, la réservation de SF1 est retirée : retouche de la version chargée (la 2), elle
 * ne sort que de la copie de la 2 ; « Charger » la 1 la ramène. Deux solves réels (palier 60 s).
 *
 * Lecture : un pointage SQL du plan de saison du club, sur le CONTENU (noms, jours, heures) et jamais sur
 * les identifiants — un chargement qui met à jour les lignes présentes au lieu de les réinsérer tient la
 * même promesse. Témoin positif : avant le chargement, chacune des quatre familles diffère de la
 * version 1 ; sans lui, « égal à la version 1 » serait vrai d'un décor où rien n'a bougé.
 *
 * Route : `POST /api/schedules/{id}/load`, la seule porte de « Charger » depuis la PR 3 du lot 5.
 *
 * Second scénario : les réglages du planning de saison reviennent — règle, groupe mutualisé, bien-être, règle de
 * trajet — mais jamais la structure : passerelles (lot 11 : supprimée après la version 1, elle ne renaît pas), coachs
 * principaux et coachs-joueurs restent ceux d'aujourd'hui (la
 * structure décide, le planning suit) ; rien de ce qui est libre ou vit hors du planning ne bouge : durée de match, catégories, noms, adjoints, libellés ; aucune
 * équipe, aucun gymnase, aucun coach, aucune catégorie ne naît ni ne part. Les séances de la version 1 — réservée,
 * libre, de groupe — retrouvent ce qui les tient. Même témoin : avant le chargement, chaque famille diffère. Les cas
 * nombreux (références disparues, autres plans) sont prouvés par `Integration/Plans/LoadVersionTest`, la structure qui
 * ne revient pas (coach, équipe, gymnase, équipe engagée) par `Security/StructureDecidesPlanningFollowsTest`.
 *
 * Lot 6, PR 7a (ligne 43 du plan) : un coach supprimé n'est pas ramené par « Charger » une version d'avant, ni sa ligne,
 * ni son nom, son e-mail ou son téléphone, ni ses liens de coach principal ; dans le planning de saison (un solve) comme
 * dans des vacances (socle validé, vacances transcrites, sans second solve).
 */
final class LoadVersionContext extends BaseContext
{
    use PlanCheckboxTrait;
    use SmallClubFixtureTrait;

    /** Les quatre familles comparées, dans l'ordre des messages. */
    private const array FAMILIES = ['grille', 'réservations', 'règles', 'séances par équipe'];

    /** Les familles de la structure que « Charger » ne remet jamais (la structure décide, le planning suit ; passerelles : lot 11). */
    private const array STRUCTURE_FAMILIES = ['passerelles', 'coachs principaux', 'coachs-joueurs'];

    private string $versionOneId = '';

    /** @var array<string, string> famille → état du plan de saison à la génération de la version 1 */
    private array $versionOneState = [];

    private string $rulePreferenceId = '';

    private string $linkId = '';

    private string $blockId = '';

    private string $playerId = '';

    /** @var array<string, string> famille du froid du socle → son état à la génération de la version 1 */
    private array $colderOfVersionOne = [];

    /** @var array<string, string> le froid du socle juste avant le chargement */
    private array $coldBeforeLoad = [];

    /** @var array<string, string> ce qui est libre ou vit hors du planning, juste avant le chargement */
    private array $freeBeforeLoad = [];

    /** @var array<string, string> séances de la version 1 par sorte (réservée, libre, de groupe), juste avant le chargement */
    private array $versionOneSessions = [];

    /** @var array{firstName: string, lastName: string, email: string, phone: string} l'identité de Camille, propre au scénario (lot 6, PR 7a) */
    private array $camilleIdentity = ['firstName' => '', 'lastName' => '', 'email' => '', 'phone' => ''];

    /** La version d'avant la suppression de Camille, que le scénario « charge ». */
    private string $versionBeforeId = '';

    /** Le planning des vacances de février, né du socle validé et transcrit (lot 12). */
    private string $februaryPlanId = '';

    /** La règle « SM1 pas avant 19h00 » du planning de saison (lot 12). */
    private string $seasonRuleId = '';

    /** L'équipe « U9M1 », créée après les versions (lot 12). */
    private string $u9Id = '';

    /**
     * Lot 12, PR 1 (ligne 6 du plan) : « Charger » n'annonce des réglages perdus que s'il y en a. Une règle d'équipe au
     * planning de saison, le socle généré et validé (la version chargée de la saison), puis les vacances de février nées
     * du socle, qui en copient la règle, et transcrites (leur version chargée). Témoin : la copie de la règle aux vacances.
     */
    #[Given('/^un petit club dont la règle « SM1 pas avant 19h00 » est au planning de saison validé et aux vacances de février transcrites$/u')]
    public function unPetitClubAvecUneRegleAuSocleEtAuxVacances(): void
    {
        $this->buildSmallClub();
        $this->seasonRuleId = $this->addRule('SM1 pas avant 19h00', 'SM1', 'TIME', ['minStartTime' => '19:00']);
        $this->generateAndValidateSmallClubSocle();
        $this->transcribeFebruaryHolidays();
        $this->februaryRuleCopy();
    }

    /** Le geste de l'étape Coachs : le lien de coach principal de Camille aux SM1 retiré, un autre coach nommé. */
    #[When('/^je confie les « SM1 » à « Alex » comme coach principal$/u')]
    public function jeConfieLesSm1AAlex(): void
    {
        $link = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM team_coach WHERE team_id = \'%s\' AND coach_id = \'%s\' AND role = \'MAIN\'', $this->smallClubTeamIds['SM1'], $this->smallClubCoachIds['Camille']), admin: true);
        if ('' === $link) {
            throw new RuntimeException('décor : Camille devrait être la coach principale des SM1');
        }
        $this->expectStatus($this->apiDelete(\sprintf('team_coaches/%s', $link), $this->smallClubToken), [204], 'Camille quitte les SM1');
        $this->createdId($this->apiPost('team_coaches', ['teamId' => $this->smallClubTeamIds['SM1'], 'coachId' => $this->smallClubCoachIds['Alex'], 'role' => 'MAIN'], $this->smallClubToken), 'Alex coach principal des SM1');
    }

    /** Le geste de l'écran des règles d'un planning : la règle de SM1 (au planning de saison, ou sa copie aux vacances) passe à 19h30. */
    #[When('/^je passe la règle de « SM1 » à 19h30 (?P<where>au planning de saison|aux vacances de février)$/u')]
    public function jePasseLaRegleDeSm1A1930(string $where): void
    {
        $ruleId = 'au planning de saison' === $where ? $this->seasonRuleId : $this->februaryRuleCopy();
        $this->putBack('constraints', $ruleId, ['config' => ['minStartTime' => '19:30']]);
    }

    /** Le geste de l'étape Équipes ; témoin : l'équipe a sa ligne aux vacances, décochée. */
    #[When('/^je crée l\'équipe « U9M1 », qui naît décochée aux vacances de février$/u')]
    public function jeCreeLEquipeU9m1(): void
    {
        $category = $this->dbalScalar(\sprintf('SELECT sport_category_id AS behatval FROM team WHERE id = \'%s\'', $this->smallClubTeamIds['Loisir']), admin: true);
        $this->u9Id = $this->createdId($this->apiPost('teams', ['name' => 'U9M1', 'sportCategoryId' => $category, 'priorityTierId' => 5, 'sessionsPerWeek' => 1], $this->smallClubToken), 'la création de U9M1');
        $case = $this->caseIn($this->februaryPlanId, 'team', $this->u9Id);
        if ('false' !== $case) {
            throw new RuntimeException(\sprintf('décor : U9M1, créée après les vacances, devrait y naître décochée (case lue : « %s »)', $case));
        }
    }

    /** La case de l'équipe aux vacances, par le geste de l'écran ({@see PlanCheckboxTrait::checkInPlan}). */
    #[When('/^je (?P<gesture>coche|décoche) « U9M1 » aux vacances de février$/u')]
    public function jeCocheOuDecocheU9m1(string $gesture): void
    {
        $this->checkInPlan($this->februaryPlanId, 'team', $this->u9Id, 'coche' === $gesture, $this->smallClubToken);
    }

    /**
     * Ce que lit la fenêtre de « Charger » : `unsavedSettings` de `GET /api/schedule_plans/{id}/structure-hash`, vrai si un
     * réglage du planning diffère de la copie de sa version chargée.
     */
    #[Then('/^« Charger » (?P<verdict>annonce des réglages perdus|n\'annonce aucun réglage perdu) (?P<where>au planning de saison|aux vacances de février)$/u')]
    public function chargerAnnonceOuNonDesReglagesPerdus(string $verdict, string $where): void
    {
        $planId = 'au planning de saison' === $where ? $this->seasonPlanOf($this->smallClubSeason()) : $this->februaryPlanId;
        $read = $this->apiGet(\sprintf('schedule_plans/%s/structure-hash', $planId), $this->smallClubToken);
        $this->expectStatus($read, [200], \sprintf('la lecture de l\'empreinte %s', $where));
        $unsaved = $read['json']['unsavedSettings'] ?? null;
        if (!\is_bool($unsaved)) {
            throw new RuntimeException(\sprintf('l\'empreinte %s devrait dire `unsavedSettings` (vrai ou faux) ; lu : %s', $where, $this->refusalOf($read['json'])));
        }
        $expected = 'annonce des réglages perdus' === $verdict;
        if ($expected !== $unsaved) {
            throw new RuntimeException(\sprintf('« Charger » %s devrait %s ; `unsavedSettings` vaut %s', $where, $expected ? 'annoncer des réglages perdus' : 'n\'annoncer aucun réglage perdu', json_encode($unsaved)));
        }
    }

    #[Given('un planning de saison en version 2')]
    public function unPlanningDeSaisonEnVersion2(): void
    {
        $this->buildSmallClub();
        $sf1Reservation = $this->reserve('SF1', 'Gymnase Centre', 1, '18:00');
        // Lot 6, PR 8d (ligne 54 du plan) : le créneau réservé de U17F1, que la décocher retire et que « Charger » ramène.
        $this->reserve('U17F1', 'Gymnase Nord', 2, '21:00');
        $this->rulePreferenceId = $this->addRule('SM1 pas avant 19h00', 'SM1', 'TIME', ['minStartTime' => '19:00']);
        $this->versionOneId = $this->generateSmallClubSeason();
        $this->versionOneState = $this->planState();

        // Entre les deux versions : les gestes de l'API, une famille après l'autre.
        $slot = $this->apiPost('venue_training_slots', [
            'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken), 'venueId' => $this->smallClubVenueIds['Gymnase Centre'],
            'dayOfWeek' => 5,
            'startTime' => '18:00',
            'durationMinutes' => 90,
            'capacity' => 1,
        ], $this->smallClubToken);
        $this->expectStatus($slot, [200, 201], 'l\'ouverture du créneau du vendredi');
        $this->reserve('SM1', 'Gymnase Centre', 5, '18:00');
        $this->putBack('constraints', $this->rulePreferenceId, ['config' => ['minStartTime' => '19:30']]);
        $this->addRule('U15M1 pas le lundi', 'U15M1', 'DAY', ['forbiddenDays' => [1]]);
        $this->putBack('teams', $this->smallClubTeamIds['Loisir'], ['sessionsPerWeek' => $this->smallClubTeamPlan()['Loisir']['sessionsPerWeek'] + 1]);
        $this->generateSmallClubSeason();
        // Retirée APRÈS la version 2 : une retouche de la version chargée (la 2) met à jour SA copie, jamais celle
        // de la version 1 (plan, ligne 21). Retirée avant, elle sortirait aussi de la copie de la version 1.
        $removed = $this->apiDelete(\sprintf('reservations/%s', $sf1Reservation), $this->smallClubToken);
        $this->expectStatus($removed, [200, 204], 'le retrait de la réservation de SF1');

        $now = $this->planState();
        foreach (self::FAMILIES as $family) {
            if ($now[$family] === $this->versionOneState[$family]) {
                throw new RuntimeException(\sprintf('témoin : %s de la version 2 devrait différer de la version 1 (« %s »)', $family, $now[$family]));
            }
        }
    }

    /**
     * Lot 6, PR 4 (ligne 20 du plan) : après la version 2, le gestionnaire décoche une équipe et un gymnase du planning
     * de saison (`PUT /api/plan_teams|plan_venues/{id}`). Témoin : les deux cases sont décochées en base.
     */
    #[Given('/^« (?P<team>[^»]+) » et le « (?P<venue>[^»]+) » décochés du planning de saison après la version 2$/u')]
    public function uneEquipeEtUnGymnaseDecochesApresLaVersion2(string $team, string $venue): void
    {
        $plan = $this->seasonPlanOf($this->smallClubSeason());
        $this->uncheckTeamOnTheAlertSeen($plan, $this->smallClubTeamIds[$team]);
        $this->checkInPlan($plan, 'venue', $this->smallClubVenueIds[$venue], false, $this->smallClubToken);
        if (['false', 'false'] !== [$this->caseIn($plan, 'team', $this->smallClubTeamIds[$team]), $this->caseIn($plan, 'venue', $this->smallClubVenueIds[$venue])]) {
            throw new RuntimeException('témoin : les deux cases devraient être décochées avant le chargement');
        }
    }

    /** Lot 6, PR 8d (ligne 54 du plan) : décocher l'équipe a retiré son créneau réservé du planning de saison. */
    #[Given('/^le créneau réservé de « U17F1 » est parti du planning de saison$/u')]
    public function leCreneauReserveDeU17f1EstParti(): void
    {
        $left = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM reservation WHERE schedule_plan_id=\'%s\' AND team_id=\'%s\'', $this->seasonPlanOf($this->smallClubSeason()), $this->smallClubTeamIds['U17F1']),
            admin: true,
        );
        if ('0' !== $left) {
            throw new RuntimeException(\sprintf('décochée, « U17F1 » garde %s créneau(x) réservé(s) au planning de saison', $left));
        }
    }

    /** « Charger » la version 1 ramène ses coches : l'équipe et le gymnase cochés à sa génération le sont de nouveau. */
    #[Then('/^« (?P<team>[^»]+) » et le « (?P<venue>[^»]+) » sont de nouveau cochés dans le planning de saison$/u')]
    public function lEquipeEtLeGymnaseSontDeNouveauCoches(string $team, string $venue): void
    {
        $plan = $this->seasonPlanOf($this->smallClubSeason());
        $cases = [$this->caseIn($plan, 'team', $this->smallClubTeamIds[$team]), $this->caseIn($plan, 'venue', $this->smallClubVenueIds[$venue])];
        if (['true', 'true'] !== $cases) {
            throw new RuntimeException(\sprintf('« Charger » la version 1 devrait ramener les deux cases cochées ; équipe, gymnase : %s', json_encode($cases)));
        }
    }

    #[When('je charge la version 1')]
    public function jeChargeLaVersion1(): void
    {
        $this->freeBeforeLoad = $this->freeState();
        $this->coldBeforeLoad = '' === $this->blockId ? [] : $this->socleColdState();
        $this->versionOneSessions = $this->versionOneSessionsByKind();
        foreach ('' === $this->blockId ? [] : $this->versionOneSessions as $kind => $sessions) {
            if ('' === $sessions) {
                throw new RuntimeException(\sprintf('témoin : la version 1 n\'a aucune séance %s', $kind));
            }
        }
        $loaded = $this->apiPost(\sprintf('schedules/%s/load', $this->versionOneId), [], $this->smallClubToken);
        $this->expectStatus($loaded, [200], '« Charger » la version 1');
    }

    #[Given('un planning de saison généré avec une passerelle cochée, une règle, un groupe mutualisé, une règle de bien-être, une règle de trajet, un coach principal et un coach-joueur')]
    public function unPlanningDeSaisonGenereAvecToutLeFroid(): void
    {
        $this->buildSmallClub();
        $this->reserve('SF1', 'Gymnase Centre', 1, '18:00');
        $this->linkId = $this->createdId($this->apiPost('team_links', [
            'teamAId' => $this->smallClubTeamIds['SM1'], 'teamBId' => $this->smallClubTeamIds['U20M1'], 'linkType' => 'NOT_SIMULTANEOUS', 'trainingIntensity' => 'PREFERRED',
        ], $this->smallClubToken), 'la passerelle SM1 – U20M1');
        $this->rulePreferenceId = $this->addRule('U15F1 pas le mardi', 'U15F1', 'DAY', ['forbiddenDays' => [2]]);
        $this->blockId = $this->createdId($this->apiPost('shared_training_blocks', [
            'teamIds' => [$this->smallClubTeamIds['U17F1'], $this->smallClubTeamIds['U15F1']], 'commonSessions' => 1, 'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
        ], $this->smallClubToken), 'le groupe U17F1 + U15F1');
        $this->expectStatus($this->apiPut('implicit_rule_settings/ageAscending', ['schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken), 'intensity' => 'OFF'], $this->smallClubToken), [200], 'la règle de bien-être');
        $this->expectStatus($this->apiPut('venue_travel_rule_settings/travelTime', ['schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken), 'intensity' => 'HARD', 'toleranceMinutes' => 15, 'defaultMinutes' => 25], $this->smallClubToken), [200], 'la règle de trajet');
        $this->playerId = $this->createdId($this->apiPost('coach_player_memberships', [
            'coachId' => $this->smallClubCoachIds['Dominique'], 'teamId' => $this->smallClubTeamIds['U20M1'], 'isActive' => true,
        ], $this->smallClubToken), 'Dominique joue en U20M1');
        $this->versionOneId = $this->generateSmallClubSeason();
        if ('1' !== $this->linkCaseCount('true')) {
            throw new RuntimeException('témoin : la passerelle SM1 – U20M1, créée avant toute validation, devrait être cochée au planning de saison de la version 1');
        }
        $this->colderOfVersionOne = $this->socleColdState();
    }

    #[Given('une version 2 générée après avoir changé chacun d\'eux')]
    public function uneVersion2GenereeApresAvoirChangeChacunDEux(): void
    {
        $this->expectStatus($this->apiDelete(\sprintf('team_links/%s', $this->linkId), $this->smallClubToken), [200, 204], 'le retrait de la passerelle');
        $this->putBack('constraints', $this->rulePreferenceId, ['config' => ['forbiddenDays' => [2, 4]], 'ruleType' => 'HARD']);
        $this->putBack('shared_training_blocks', $this->blockId, ['commonSessions' => 2]);
        $this->expectStatus($this->apiPut('implicit_rule_settings/ageAscending', ['schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken), 'intensity' => 'PREFERRED'], $this->smallClubToken), [200], 'la règle de bien-être changée');
        $this->expectStatus($this->apiPut('venue_travel_rule_settings/travelTime', ['schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken), 'intensity' => 'PREFERRED', 'toleranceMinutes' => 20, 'defaultMinutes' => 20], $this->smallClubToken), [200], 'la règle de trajet changée');
        $sacha = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM team_coach WHERE team_id = \'%s\' AND coach_id = \'%s\'', $this->smallClubTeamIds['U17M1'], $this->smallClubCoachIds['Sacha']), admin: true);
        $this->expectStatus($this->apiDelete(\sprintf('team_coaches/%s', $sacha), $this->smallClubToken), [200, 204], 'Sacha quitte les U17M1');
        $this->assignSmallClubCoach('Alex', 'U17M1');
        $this->expectStatus($this->apiDelete(\sprintf('coach_player_memberships/%s', $this->playerId), $this->smallClubToken), [200, 204], 'Dominique ne joue plus');
        $this->generateSmallClubSeason();

        $now = $this->socleColdState();
        foreach ($this->colderOfVersionOne as $family => $state) {
            if ($now[$family] === $state) {
                throw new RuntimeException(\sprintf('témoin : %s de la version 2 devrait différer de la version 1 (« %s »)', $family, $state));
            }
        }
    }

    #[Given('une durée de match modifiée, une catégorie créée, une équipe renommée, un adjoint ajouté et un groupe renommé après la version 1')]
    public function desChangementsLibresApresLaVersion1(): void
    {
        $category = $this->dbalScalar(\sprintf('SELECT sport_category_id AS behatval FROM team WHERE id = \'%s\'', $this->smallClubTeamIds['SM1']), admin: true);
        $this->putBack('sport_categories', $category, ['matchMinutes' => 75]);
        $sport = $this->dbalScalar(\sprintf('SELECT sport_id AS behatval FROM sport_category WHERE id = \'%s\'', $category), admin: true);
        $this->createdId($this->apiPost('sport_categories', ['sportId' => $sport, 'name' => 'Vétérans', 'isCustom' => true], $this->smallClubToken), 'la catégorie Vétérans');
        $this->putBack('teams', $this->smallClubTeamIds['U13M1'], ['name' => 'U13M1 Les Lions']);
        $this->createdId($this->apiPost('team_coaches', ['teamId' => $this->smallClubTeamIds['SM1'], 'coachId' => $this->smallClubCoachIds['Sacha'], 'role' => 'ASSISTANT'], $this->smallClubToken), 'Sacha adjoint des SM1');
        $this->putBack('shared_training_blocks', $this->blockId, ['label' => 'Groupe des filles']);
    }

    #[Then('les règles, les groupes mutualisés, le bien-être et la règle de trajet sont ceux de la version 1')]
    public function lesReglagesDuPlanningSontCeuxDeLaVersion1(): void
    {
        $now = $this->socleColdState();
        foreach (array_diff_key($this->colderOfVersionOne, array_flip(self::STRUCTURE_FAMILIES)) as $family => $state) {
            if ($now[$family] !== $state) {
                throw new RuntimeException(\sprintf("%s après chargement ≠ version 1\n  attendu : %s\n  obtenu  : %s", $family, $state, $now[$family]));
            }
        }
    }

    /**
     * Lot 11 (C7) : la passerelle vit dans la structure ; supprimée après la version 1, où sa case était cochée, elle
     * ne renaît pas au chargement — ni sa ligne, ni sa case dans le planning de saison.
     */
    #[Then('la passerelle supprimée depuis n\'est pas revenue')]
    public function laPasserelleSupprimeeNEstPasRevenue(): void
    {
        $line = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM team_link WHERE id = \'%s\'', $this->linkId), admin: true);
        $case = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM plan_team_link WHERE team_link_id = \'%s\'', $this->linkId), admin: true);
        if ('0' !== $line || '0' !== $case) {
            throw new RuntimeException(\sprintf('« Charger » la version 1 a ramené la passerelle SM1 – U20M1 supprimée depuis (ligne : %s, case : %s)', $line, $case));
        }
    }

    /** La structure décide, le planning suit : Alex tient toujours les U17M1 et Dominique ne joue plus, comme avant « Charger ». */
    #[Then('les coachs principaux et les coachs-joueurs sont ceux d\'aujourd\'hui')]
    public function lesCoachsSontCeuxDAujourdhui(): void
    {
        $now = $this->socleColdState();
        foreach (self::STRUCTURE_FAMILIES as $family) {
            if ($now[$family] !== $this->coldBeforeLoad[$family]) {
                throw new RuntimeException(\sprintf("%s : « Charger » la version 1 a remis la structure\n  avant : %s\n  après : %s", $family, $this->coldBeforeLoad[$family], $now[$family]));
            }
        }
    }

    #[Then('la durée de match, les catégories, les noms, les adjoints et les libellés sont inchangés')]
    public function leLibreEstInchange(): void
    {
        $now = $this->freeState();
        if ($now !== $this->freeBeforeLoad) {
            throw new RuntimeException(\sprintf("le chargement a touché ce qui est libre\n  avant : %s\n  après : %s", json_encode($this->freeBeforeLoad, \JSON_UNESCAPED_UNICODE), json_encode($now, \JSON_UNESCAPED_UNICODE)));
        }
        if (!str_contains($now['noms'], 'U13M1 Les Lions') || !str_contains($now['adjoints'], 'Sacha') || !str_contains($now['catégories'], 'Vétérans 0') || !str_contains($now['libellés'], 'Groupe des filles')) {
            throw new RuntimeException('témoin : les changements libres du décor ne sont pas en base ' . json_encode($now, \JSON_UNESCAPED_UNICODE));
        }
    }

    #[Then('aucune équipe, aucun gymnase, aucun coach ni aucune catégorie n\'est créé ni supprimé')]
    public function rienNeNaitNiNePart(): void
    {
        $counts = $this->identityCounts();
        if ($counts !== $this->freeBeforeLoad['identités']) {
            throw new RuntimeException(\sprintf('le chargement a créé ou supprimé une équipe, un gymnase, un coach ou une catégorie : avant %s, après %s', $this->freeBeforeLoad['identités'], $counts));
        }
    }

    /** @param TableNode<array<string, string>> $kinds */
    #[Then('les séances de la version 1 retrouvent ce qui les tient :')]
    public function lesSeancesDeLaVersion1RetrouventCeQuiLesTient(TableNode $kinds): void
    {
        $now = $this->versionOneSessionsByKind();
        foreach ($kinds->getColumnsHash() as $row) {
            $kind = $row['séance'];
            if ('' === ($this->versionOneSessions[$kind] ?? '')) {
                throw new RuntimeException(\sprintf('témoin : la version 1 n\'a aucune séance %s', $kind));
            }
            if (($now[$kind] ?? '') !== $this->versionOneSessions[$kind]) {
                throw new RuntimeException(\sprintf("séance %s : la version 1 ne la retrouve pas\n  avant : %s\n  après : %s", $kind, $this->versionOneSessions[$kind], $now[$kind] ?? ''));
            }
        }
        $held = $this->heldSessions();
        foreach (['réservée' => 'reservation', 'd\'un groupe mutualisé' => 'block'] as $kind => $hold) {
            if (\in_array($kind, array_column($kinds->getColumnsHash(), 'séance'), true) && '0' !== $held[$hold]) {
                throw new RuntimeException(\sprintf('%s séance(s) %s de la version 1 sans ce qui la tient après le chargement', $held[$hold], $kind));
            }
        }
    }

    #[Then('la grille, les réservations et les règles sont celles de la version 1')]
    public function laGrilleLesReservationsEtLesReglesSontCellesDeLaVersion1(): void
    {
        $this->assertFamiliesAreThoseOfVersionOne(['grille', 'réservations', 'règles']);
    }

    #[Then('chaque équipe a les séances de la version 1')]
    public function chaqueEquipeALesSeancesDeLaVersion1(): void
    {
        $this->assertFamiliesAreThoseOfVersionOne(['séances par équipe']);
    }

    /**
     * Lot 6, PR 7a (ligne 43 du plan) : Camille, du petit club, reçoit un nom de famille, un e-mail et un téléphone propres
     * au scénario (le geste de l'étape Coachs, `PUT /api/coaches/{id}`), cherchés dans toute la base après « Charger ».
     */
    #[Given('/^un petit club dont « Camille », joignable par mail et par téléphone, entraîne « SM1 » et « U13M1 »$/u')]
    public function unPetitClubDontCamilleJoignable(): void
    {
        $this->buildSmallClub();
        $this->camilleIdentity = [
            'firstName' => 'Camille',
            'lastName' => 'Durand-' . ucfirst(strtr(strtolower(substr($this->smallClubAra, -8)), '0123456789', 'ghijklmnop')),
            'email' => 'camille.' . strtolower($this->smallClubAra) . '@smoke.fr',
            'phone' => '06' . substr(str_pad((string) crc32($this->smallClubAra), 8, '0', \STR_PAD_LEFT), 0, 8),
        ];
        $this->expectStatus($this->apiPut(\sprintf('coaches/%s', $this->smallClubCoachIds['Camille']), $this->camilleIdentity, $this->smallClubToken), [200], 'la saisie du nom, de l\'e-mail et du téléphone de Camille');
        if ('2' !== $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM team_coach WHERE coach_id = \'%s\' AND role = \'MAIN\' AND team_id IN (\'%s\', \'%s\')', $this->smallClubCoachIds['Camille'], $this->smallClubTeamIds['SM1'], $this->smallClubTeamIds['U13M1']), admin: true)) {
            throw new RuntimeException('décor : Camille devrait être la coach principale de SM1 et de U13M1');
        }
    }

    /**
     * La version d'avant : pour le planning de saison, une génération (un solve) ; pour les vacances de février, le socle
     * généré et validé, puis les vacances nées et transcrites du socle (une version, sans solve).
     */
    #[Given('/^(?P<plan>le planning de saison|les vacances de février) a une version où « Camille » entraîne$/u')]
    public function unPlanningAUneVersionOuCamilleEntraine(string $plan): void
    {
        if ('le planning de saison' === $plan) {
            $this->versionBeforeId = $this->generateSmallClubSeason();
        } else {
            $this->generateAndValidateSmallClubSocle();
            $this->versionBeforeId = $this->transcribeFebruaryHolidays();
        }
        $named = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id = \'%s\' AND coach_id = \'%s\'', $this->versionBeforeId, $this->smallClubCoachIds['Camille']), admin: true);
        if ('0' === $named) {
            throw new RuntimeException(\sprintf('décor : la version de %s ne nomme Camille sur aucune séance', $plan));
        }
    }

    /** Le geste de la fenêtre de suppression (annonce lue, confirmation par son jeton), puis « Charger » (`POST /api/schedules/{id}/load`). */
    #[When('/^je supprime le coach « Camille » puis charge la version d\'avant de (?P<plan>le planning de saison|les vacances de février)$/u')]
    public function jeSupprimeCamillePuisChargeLaVersionDAvant(string $plan): void
    {
        foreach ($this->camilleIdentity as $field => $value) {
            if ('firstName' !== $field && '' === $this->dbalScalar(PersonTraceSweep::sql([$value]), admin: true)) {
                throw new RuntimeException(\sprintf('témoin : avant la suppression, le balayage ne trouve pas le %s de Camille', $field));
            }
        }
        $deleted = $this->apiDeleteConfirmed('coaches', $this->smallClubCoachIds['Camille'], $this->smallClubToken);
        $this->expectStatus($deleted, [204], 'la suppression de Camille');
        $loaded = $this->apiPost(\sprintf('schedules/%s/load', $this->versionBeforeId), [], $this->smallClubToken);
        $this->expectStatus($loaded, [200], \sprintf('« Charger » la version d\'avant de %s', $plan));
    }

    /**
     * « Charger » ne recrée jamais un coach : ni sa ligne (identifiant, prénom), ni son nom, son e-mail ou son téléphone
     * ailleurs dans la base (balayage de toutes les colonnes par la connexion d'administration, {@see PersonTraceSweep} ;
     * le nom reste seulement dans les demandes figées des versions, que seul l'effacement réécrit) ; ses liens de coach
     * principal ne reviennent pas.
     */
    #[Then('/^« Camille » n\'existe pas et « SM1 » et « U13M1 » n\'ont pas de coach principal$/u')]
    public function camilleNExistePasEtSesEquipesNOntPasDeCoachPrincipal(): void
    {
        $club = $this->smallClubId;
        if ('0' !== $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM coach WHERE club_id = \'%s\' AND id = \'%s\'', $club, $this->smallClubCoachIds['Camille']), admin: true)) {
            throw new RuntimeException('« Charger » a ramené la ligne de Camille');
        }
        $listed = $this->apiGet('coaches', $this->smallClubToken);
        foreach (\is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [] as $coach) {
            if (\is_array($coach) && 'Camille' === ($coach['firstName'] ?? null)) {
                throw new RuntimeException(\sprintf('après « Charger », l\'écran liste encore un coach Camille : %s', json_encode($coach, \JSON_UNESCAPED_UNICODE)));
            }
        }
        $contacts = $this->dbalScalar(PersonTraceSweep::sql([$this->camilleIdentity['email'], $this->camilleIdentity['phone']]), admin: true);
        if ('' !== $contacts) {
            throw new RuntimeException(\sprintf('après la suppression de Camille et « Charger », son e-mail ou son téléphone reste dans : %s', $contacts));
        }
        $found = $this->dbalScalar(PersonTraceSweep::sql([$this->camilleIdentity['lastName']]), admin: true);
        $left = array_diff('' === $found ? [] : explode(', ', $found), ['schedule.snapshot_data', 'schedule.payload_graft']);
        if ([] !== $left) {
            throw new RuntimeException(\sprintf('après la suppression de Camille et « Charger », son nom reste hors des demandes figées, dans : %s', implode(', ', $left)));
        }
        $main = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM team_coach WHERE club_id = \'%s\' AND role = \'MAIN\' AND team_id IN (\'%s\', \'%s\')', $club, $this->smallClubTeamIds['SM1'], $this->smallClubTeamIds['U13M1']), admin: true);
        if ('0' !== $main) {
            throw new RuntimeException(\sprintf('après « Charger », SM1 et U13M1 ont %s lien(s) de coach principal (attendu 0)', $main));
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        $this->teardownSmallClub();
    }

    /**
     * Le geste de l'écran : l'annonce « décocher » lue, puis la case écrite sur l'alerte vue — son jeton part avec le geste,
     * exigé puisque la réservation de l'équipe est retirée (E4, annexe 2).
     */
    private function uncheckTeamOnTheAlertSeen(string $planId, string $teamId): void
    {
        $lineId = $this->dbalScalar(\sprintf('SELECT COALESCE(MIN(id::text), \'\') AS behatval FROM plan_team WHERE schedule_plan_id=\'%s\' AND team_id=\'%s\'', $planId, $teamId), admin: true);
        $impact = $this->apiGet(\sprintf('plan_teams/%s/uncheck-impact', $lineId), $this->smallClubToken);
        $this->expectStatus($impact, [200], 'l\'annonce « décocher »');
        $token = $impact['json']['confirmToken'] ?? null;
        if (!\is_string($token) || '' === $token) {
            throw new RuntimeException('l\'annonce « décocher » doit servir un jeton (E4)');
        }
        $this->expectStatus($this->apiPut(\sprintf('plan_teams/%s?confirm=%s', $lineId, rawurlencode($token)), ['participates' => false], $this->smallClubToken), [200], 'décocher l\'équipe');
    }

    /**
     * Les vacances de février : l'entrée de calendrier, son planning né du socle en vigueur, transcrit (une version, sans
     * solve). Rend la version ; `$this->februaryPlanId` est posé.
     */
    private function transcribeFebruaryHolidays(): string
    {
        $start = $this->smallClubFutureMonday(28, 5);
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period', 'periodType' => 'holiday', 'title' => 'Vacances de février',
            'startDate' => $start, 'endDate' => date('Y-m-d', (int) strtotime($start . ' +4 days')),
        ], $this->smallClubToken);
        $this->februaryPlanId = $this->openSmallClubPeriodPlan($this->createdId($entry, 'les vacances de février'));

        return $this->transcribeSmallClubSocleToPlan($this->februaryPlanId);
    }

    /** La copie, aux vacances de février, de la règle de SM1 du planning de saison ; lève si elle manque. */
    private function februaryRuleCopy(): string
    {
        $copy = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM "constraint" WHERE schedule_plan_id = \'%s\' AND copied_from_id = \'%s\'', $this->februaryPlanId, $this->seasonRuleId), admin: true);
        if ('' === $copy) {
            throw new RuntimeException('décor : les vacances de février devraient porter leur copie de la règle de SM1');
        }

        return $copy;
    }

    private function smallClubSeason(): string
    {
        return $this->dbalScalar(\sprintf('SELECT id AS behatval FROM season WHERE club_id=\'%s\'', $this->smallClubId), admin: true);
    }

    /** @param list<string> $families */
    private function assertFamiliesAreThoseOfVersionOne(array $families): void
    {
        $now = $this->planState();
        foreach ($families as $family) {
            if ($now[$family] !== $this->versionOneState[$family]) {
                throw new RuntimeException(\sprintf("%s après chargement ≠ version 1\n  attendu : %s\n  obtenu  : %s", $family, $this->versionOneState[$family], $now[$family]));
            }
        }
    }

    /**
     * L'état du plan de saison du club, famille par famille, en texte trié (pointage SQL).
     *
     * @return array<string, string>
     */
    private function planState(): array
    {
        $plan = \sprintf('(SELECT id FROM schedule_plan WHERE club_id = \'%s\' AND type = \'SEASON\')', $this->smallClubId);

        return [
            'grille' => $this->dbalScalar(\sprintf(
                'SELECT COALESCE(string_agg(v.name || \' \' || s.day_of_week || \' \' || to_char(s.start_time, \'HH24:MI\') || \' \' || s.duration_minutes || \' \' || s.capacity, \' ; \' ORDER BY v.name, s.day_of_week, s.start_time), \'aucun\') AS behatval'
                . ' FROM venue_training_slot s JOIN venue v ON v.id = s.venue_id WHERE s.schedule_plan_id = %s',
                $plan,
            ), admin: true),
            'réservations' => $this->dbalScalar(\sprintf(
                'SELECT COALESCE(string_agg(COALESCE(t.name, \'libre\') || \' \' || v.name || \' \' || r.day_of_week || \' \' || to_char(r.start_time, \'HH24:MI\') || \' \' || r.duration_minutes, \' ; \' ORDER BY v.name, r.day_of_week, r.start_time), \'aucune\') AS behatval'
                . ' FROM reservation r JOIN venue v ON v.id = r.venue_id LEFT JOIN team t ON t.id = r.team_id WHERE r.schedule_plan_id = %s',
                $plan,
            ), admin: true),
            'règles' => $this->dbalScalar(\sprintf(
                'SELECT COALESCE(string_agg(c.name || \' \' || c.scope || \' \' || c.family || \' \' || c.rule_type || \' \' || c.config::text || \' \' || c.is_active, \' ; \' ORDER BY c.name), \'aucune\') AS behatval'
                . ' FROM "constraint" c WHERE c.club_id = \'%s\' AND c.calendar_entry_id IS NULL',
                $this->smallClubId,
            ), admin: true),
            'séances par équipe' => $this->dbalScalar(\sprintf(
                'SELECT COALESCE(string_agg(t.name || \' \' || l.sessions_per_week || \' \' || l.max_sessions_per_day, \' ; \' ORDER BY t.name), \'aucune\') AS behatval'
                . ' FROM plan_team l JOIN team t ON t.id = l.team_id WHERE l.schedule_plan_id = %s',
                $plan,
            ), admin: true),
        ];
    }

    /** Le nombre de cases de la passerelle SM1 – U20M1 au planning de saison dont `participates` vaut `$participates`. */
    private function linkCaseCount(string $participates): string
    {
        return $this->dbalScalar(\sprintf(
            'SELECT COUNT(*) AS behatval FROM plan_team_link WHERE team_link_id = \'%s\' AND participates = %s AND schedule_plan_id = (SELECT id FROM schedule_plan WHERE club_id = \'%s\' AND type = \'SEASON\')',
            $this->linkId,
            $participates,
            $this->smallClubId,
        ), admin: true);
    }

    /**
     * Le froid du socle, famille par famille, en texte trié par identifiants (un nom est libre : il ne doit pas
     * faire différer deux états froids).
     *
     * @return array<string, string>
     */
    private function socleColdState(): array
    {
        $club = $this->smallClubId;
        $plan = \sprintf('(SELECT id FROM schedule_plan WHERE club_id = \'%s\' AND type = \'SEASON\')', $club);
        $queries = [
            'passerelles' => \sprintf('SELECT COALESCE(string_agg(team_a_id || \'-\' || team_b_id || \' \' || link_type || \' \' || training_intensity, \' ; \' ORDER BY team_a_id, team_b_id), \'aucune\') AS behatval FROM team_link WHERE club_id = \'%s\'', $club),
            'règles' => \sprintf('SELECT COALESCE(string_agg(scope || \' \' || COALESCE(scope_target_id::text, \'\') || \' \' || family || \' \' || rule_type || \' \' || config::text || \' \' || is_active, \' ; \' ORDER BY id), \'aucune\') AS behatval FROM "constraint" WHERE club_id = \'%s\' AND calendar_entry_id IS NULL', $club),
            'groupes mutualisés' => \sprintf('SELECT COALESCE(string_agg(b.common_sessions || \' \' || (SELECT string_agg(m.team_id::text, \'+\' ORDER BY m.team_id) FROM shared_training_block_team m WHERE m.block_id = b.id), \' ; \' ORDER BY b.id), \'aucun\') AS behatval FROM shared_training_block b WHERE b.schedule_plan_id = %s', $plan),
            'bien-être' => \sprintf('SELECT COALESCE(string_agg(rule_key || \' \' || intensity || \' \' || COALESCE(params::text, \'\'), \' ; \' ORDER BY rule_key), \'aucune\') AS behatval FROM implicit_rule_setting WHERE schedule_plan_id = %s AND rule_key <> \'travelTime\'', $plan),
            // Lot 9, PR 3 : la règle de trajet est la ligne `travelTime` du plan de saison (clé absente = 20 minutes).
            'règle de trajet' => \sprintf('SELECT COALESCE(string_agg(intensity || \' \' || COALESCE(params->>\'toleranceMinutes\', \'20\') || \' \' || COALESCE(params->>\'defaultMinutes\', \'20\'), \' ; \'), \'défauts\') AS behatval FROM implicit_rule_setting WHERE schedule_plan_id = %s AND rule_key = \'travelTime\'', $plan),
            'coachs principaux' => \sprintf('SELECT COALESCE(string_agg(team_id || \' \' || coach_id, \' ; \' ORDER BY team_id, coach_id), \'aucun\') AS behatval FROM team_coach WHERE club_id = \'%s\' AND role = \'MAIN\'', $club),
            'coachs-joueurs' => \sprintf('SELECT COALESCE(string_agg(coach_id || \' \' || team_id || \' \' || is_active || \' \' || COALESCE(position, \'\'), \' ; \' ORDER BY coach_id, team_id), \'aucun\') AS behatval FROM coach_player_membership WHERE club_id = \'%s\'', $club),
        ];

        return array_map(fn (string $sql): string => $this->dbalScalar($sql, admin: true), $queries);
    }

    /**
     * Ce qui est libre ou vit hors du planning : durée de match et catégories, noms d'équipe, adjoints, libellés
     * (réservation, groupe, nom de règle), et le compte des identités du club.
     *
     * @return array<string, string>
     */
    private function freeState(): array
    {
        $club = $this->smallClubId;

        return [
            'durée de match' => $this->dbalScalar(\sprintf('SELECT string_agg(name || \' \' || COALESCE(match_minutes::text, \'défaut\'), \' ; \' ORDER BY name) AS behatval FROM sport_category WHERE club_id = \'%s\'', $club), admin: true),
            'catégories' => $this->dbalScalar(\sprintf('SELECT string_agg(c.name || \' \' || (SELECT COUNT(*) FROM team t WHERE t.sport_category_id = c.id), \' ; \' ORDER BY c.name) AS behatval FROM sport_category c WHERE c.club_id = \'%s\'', $club), admin: true),
            'noms' => $this->dbalScalar(\sprintf('SELECT string_agg(name, \' ; \' ORDER BY id) AS behatval FROM team WHERE club_id = \'%s\'', $club), admin: true),
            'adjoints' => $this->dbalScalar(\sprintf('SELECT COALESCE(string_agg(tc.team_id || \' \' || c.first_name, \' ; \' ORDER BY tc.team_id), \'aucun\') AS behatval FROM team_coach tc JOIN coach c ON c.id = tc.coach_id WHERE tc.club_id = \'%s\' AND tc.role = \'ASSISTANT\'', $club), admin: true),
            'libellés' => $this->dbalScalar(\sprintf(
                'SELECT COALESCE((SELECT string_agg(COALESCE(label, \'-\'), \' ; \' ORDER BY id) FROM reservation WHERE club_id = \'%1$s\'), \'\') || \' | \' || COALESCE((SELECT string_agg(COALESCE(label, \'-\'), \' ; \' ORDER BY id) FROM shared_training_block WHERE club_id = \'%1$s\'), \'\') || \' | \' || COALESCE((SELECT string_agg(name, \' ; \' ORDER BY id) FROM "constraint" WHERE club_id = \'%1$s\'), \'\') AS behatval',
                $club,
            ), admin: true),
            'identités' => $this->identityCounts(),
        ];
    }

    /** Équipes, gymnases, coachs, catégories du club : leurs nombres. */
    private function identityCounts(): string
    {
        $club = $this->smallClubId;

        return $this->dbalScalar(\sprintf(
            'SELECT (SELECT COUNT(*) FROM team WHERE club_id = \'%1$s\') || \' équipes, \' || (SELECT COUNT(*) FROM venue WHERE club_id = \'%1$s\') || \' gymnases, \' || (SELECT COUNT(*) FROM coach WHERE club_id = \'%1$s\') || \' coachs, \' || (SELECT COUNT(*) FROM sport_category WHERE club_id = \'%1$s\') || \' catégories\' AS behatval',
            $club,
        ), admin: true);
    }

    /**
     * Les séances de la version 1, par sorte : réservée (épinglée par une réservation), libre (sans verrou), de
     * groupe (liée à un groupe mutualisé). Équipe, gymnase, jour, heure, verrou et groupe, en texte trié.
     *
     * @return array<string, string>
     */
    private function versionOneSessionsByKind(): array
    {
        // Une séance de groupe : celle d'une équipe du groupe, à la même case qu'une autre équipe du groupe
        // (le solveur pose la séance commune sans la lier au bloc).
        $group = \sprintf(
            'team_id IN (\'%1$s\', \'%2$s\') AND EXISTS (SELECT 1 FROM schedule_slot_template o WHERE o.schedule_id = schedule_slot_template.schedule_id AND o.team_id IN (\'%1$s\', \'%2$s\') AND o.team_id <> schedule_slot_template.team_id AND o.venue_id = schedule_slot_template.venue_id AND o.day_of_week = schedule_slot_template.day_of_week AND o.start_time = schedule_slot_template.start_time)',
            $this->smallClubTeamIds['U17F1'] ?? '',
            $this->smallClubTeamIds['U15F1'] ?? '',
        );
        $kinds = ['réservée' => 'lock_origin = \'RESERVATION\'', 'libre' => 'lock_level = \'NONE\'', 'd\'un groupe mutualisé' => $group];
        $sessions = [];
        foreach ($kinds as $kind => $where) {
            $sessions[$kind] = $this->dbalScalar(\sprintf(
                'SELECT COALESCE(string_agg(team_id || \' \' || venue_id || \' \' || day_of_week || \' \' || to_char(start_time, \'HH24:MI\') || \' \' || lock_level || \' \' || COALESCE(shared_training_block_id::text, \'-\'), \' ; \' ORDER BY team_id, day_of_week, start_time), \'\') AS behatval FROM schedule_slot_template WHERE schedule_id = \'%s\' AND %s',
                $this->versionOneId,
                $where,
            ), admin: true);
        }

        return $sessions;
    }

    /**
     * Les séances de la version 1 qui ont perdu ce qui les tient : une séance réservée sans réservation de son équipe
     * à sa case, une séance de groupe dont l'équipe n'est plus membre de son groupe.
     *
     * @return array{reservation: string, block: string}
     */
    private function heldSessions(): array
    {
        $plan = \sprintf('(SELECT id FROM schedule_plan WHERE club_id = \'%s\' AND type = \'SEASON\')', $this->smallClubId);

        return [
            'reservation' => $this->dbalScalar(\sprintf(
                'SELECT COUNT(*) AS behatval FROM schedule_slot_template s WHERE s.schedule_id = \'%s\' AND s.lock_origin = \'RESERVATION\' AND NOT EXISTS (SELECT 1 FROM reservation r WHERE r.schedule_plan_id = %s AND r.team_id = s.team_id AND r.venue_id = s.venue_id AND r.day_of_week = s.day_of_week AND r.start_time = s.start_time)',
                $this->versionOneId,
                $plan,
            ), admin: true),
            'block' => $this->dbalScalar(\sprintf(
                'SELECT 2 - COUNT(*) AS behatval FROM shared_training_block_team m JOIN shared_training_block b ON b.id = m.block_id WHERE b.id = \'%s\' AND b.common_sessions = 1 AND m.team_id IN (\'%s\', \'%s\')',
                $this->blockId,
                $this->smallClubTeamIds['U17F1'] ?? '',
                $this->smallClubTeamIds['U15F1'] ?? '',
            ), admin: true),
        ];
    }

    /** @param array{status: int, json: array<mixed>} $response */
    private function createdId(array $response, string $what): string
    {
        $this->expectStatus($response, [200, 201], $what);

        return $this->smallClubStringField($response['json'], 'id');
    }

    /** Réserve à une équipe une case du plan de saison ; rend l'id de la réservation. */
    private function reserve(string $team, string $venue, int $day, string $start): string
    {
        $created = $this->apiPost('reservations', [
            'teamId' => $this->smallClubTeamIds[$team],
            'venueId' => $this->smallClubVenueIds[$venue],
            'dayOfWeek' => $day,
            'startTime' => $start,
            'durationMinutes' => 90,
            'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
        ], $this->smallClubToken);
        $this->expectStatus($created, [200, 201], \sprintf('la réservation de %s', $team));

        return $this->smallClubStringField($created['json'], 'id');
    }

    /**
     * Une règle d'équipe souhaitée ; rend son id.
     *
     * @param array<string, mixed> $config
     */
    private function addRule(string $name, string $team, string $family, array $config): string
    {
        $created = $this->apiPost('constraints', [
            'name' => $name,
            'scope' => 'TEAM',
            'scopeTargetId' => $this->smallClubTeamIds[$team],
            'family' => $family,
            'ruleType' => 'PREFERRED',
            'config' => $config,
            'isActive' => true,
        ], $this->smallClubToken);
        $this->expectStatus($created, [200, 201], \sprintf('la règle « %s »', $name));

        return $this->smallClubStringField($created['json'], 'id');
    }

    /**
     * Le geste de l'écran d'édition : relire la ressource, changer un champ, tout renvoyer (PUT).
     *
     * @param array<string, mixed> $changes
     */
    private function putBack(string $resource, string $id, array $changes): void
    {
        $current = $this->apiGet(\sprintf('%s/%s', $resource, $id), $this->smallClubToken);
        $this->expectStatus($current, [200], \sprintf('la lecture de %s/%s', $resource, $id));
        $this->expectStatus($this->apiPut(\sprintf('%s/%s', $resource, $id), [...$current['json'], ...$changes], $this->smallClubToken), [200], \sprintf('la modification de %s/%s', $resource, $id));
    }

    /**
     * @param array{status: int, json: array<mixed>} $response
     * @param list<int>                              $expected
     */
    private function expectStatus(array $response, array $expected, string $gesture): void
    {
        if (!\in_array($response['status'], $expected, true)) {
            throw new RuntimeException(\sprintf('%s a répondu %d — corps : %s', $gesture, $response['status'], json_encode($response['json'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)));
        }
    }
}
