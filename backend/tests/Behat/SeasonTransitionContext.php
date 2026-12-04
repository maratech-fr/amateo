<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Gherkin\Node\TableNode;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * Promesse : préparer la saison suivante reprend la structure du club (équipes, coachs et
 * affectations, gymnases et créneaux, règles), une règle qui nomme un gymnase nomme celui de la
 * nouvelle saison, le geste ne se rejoue pas, et la saison en cours reste intacte. Lot 6, PR 7a : le coach de
 * chaque saison est sa propre ligne, qui porte nom, e-mail et téléphone ; la saison suivante les recopie, puis une
 * correction (prénom, e-mail) ne vaut que dans la saison où on la fait, dans les deux sens, et un retrait de la
 * saison suivante ne touche pas la saison en cours. Le genre, que l'API ne sert pas, est prouvé recopié par
 * `Integration/Service/SeasonTransitionServiceTest`. Lot 6, PR 7b : le gymnase de chaque saison porte son adresse et
 * sa position, et le temps de trajet entre deux gymnases est celui de leur saison ; la saison suivante les recopie,
 * puis une correction (adresse, minutes) ne vaut que dans la saison où on la fait ; dissocier un gymnase de sa salle
 * fédérale dans la saison suivante vide sa ligne de cette saison et ses temps de trajet, la saison en cours intacte.
 * Lot 5, PR 7 : la saison suivante reprend aussi réservations (d'équipe et libres), passerelles, règles de bien-être et
 * séances par équipe, jamais les groupes mutualisés ni l'entente ; ses réglages partent de la copie du planning de
 * saison en vigueur (un réglage en attente ne suit pas), ou de l'état de travail si rien n'a jamais été validé. Lot 12 :
 * sa structure (équipes, gymnases, coachs principaux, coachs-joueurs) est celle du jour — un coach principal changé
 * sans valider la suit, que le planning soit validé ou non. Le reste de
 * la promesse au niveau de la demande au moteur : `EngineRequestReferenceTest`, cas 20 ; la liste des familles reprises
 * et de leurs routines : `FamilyDeclarationSweepTest`.
 *
 * Décor DÉDIÉ ({@see SmallClubFixtureTrait}, sans génération) passé hors Découverte par le geste
 * support réel `app:clubs:set-plan --plan=complete --tier=palier-1 --paid-season=next` : la bascule exige que la
 * saison suivante soit réglée (`SeasonTransitionService::transition`). Le club de démonstration
 * partagé n'est jamais touché. Le compte de chaque table est un POINTAGE SQL par saison (admin).
 * La bascule n'ouvre qu'au 1er mai : l'horloge de dev se fige dans la fenêtre
 * ({@see SeasonCalendarDayTrait}) — la date elle-même est la promesse de `SeasonPreparationDateContext`.
 * Plus bas : `Integration/Service/SeasonTransitionServiceTest` (remappage des clés de gymnase).
 */
final class SeasonTransitionContext extends BaseContext
{
    use PlanCheckboxTrait;
    use SeasonCalendarDayTrait;
    use SmallClubFixtureTrait;

    /** Libellé lu par un humain → table et filtre du pointage. */
    private const array STRUCTURE = [
        'équipes' => 'team',
        'coachs' => 'coach',
        'affectations de coach' => 'team_coach',
        'gymnases' => 'venue',
        'créneaux de gymnase' => 'venue_training_slot',
        'règles' => 'constraint',
        'réservations' => 'reservation',
        'passerelles' => 'team_link',
    ];

    private const array DAYS = ['lundi' => 1, 'mardi' => 2, 'mercredi' => 3, 'jeudi' => 4];

    private const string LINKED_ADDRESS = '12 rue du Nord, 69100 Villeurbanne';

    private const string CORRECTED_ADDRESS = '14 rue du Nord, 69100 Villeurbanne';

    /** @var array<string, array{email: string, phone: string}> prénom de coach → contacts saisis dans la saison en cours, au décor */
    private array $contacts = [];

    /** L'équipe mise en entente au décor. */
    private string $ctcTeam = '';

    /** Les minutes en voiture du trajet Nord–Sud saisies au décor, dans la saison en cours (lot 6, PR 7b : elles n'en bougent plus). */
    private int $drivingMinutes = 0;

    /** Les minutes en voiture du trajet Nord–Sud corrigées dans la saison suivante. */
    private int $nextSeasonDrivingMinutes = 0;

    /** @var array<string, mixed> le « Gymnase Nord » de la saison en cours tel que l'écran le lit, juste avant la dissociation */
    private array $currentNordBeforeDissociation = [];

    private string $currentSeasonId = '';

    private string $nextSeasonId = '';

    private string $ruleTeam = '';

    private string $ruleVenue = '';

    /** @var array<string, int> */
    private array $currentBefore = [];

    /** @var array{status: int, json: array<mixed>} */
    private array $secondAttempt = ['status' => 0, 'json' => []];

    #[Given('un petit club dont l\'offre complète règle aussi la saison suivante')]
    public function unPetitClubDontLOffreCompleteRegleLaSaisonSuivante(): void
    {
        $this->buildSmallClub();
        $this->runConsole(['php', 'bin/console', 'app:clubs:set-plan', '--club=' . $this->smallClubId, '--plan=complete', '--tier=palier-1', '--paid-season=next']);
        $this->currentSeasonId = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM season WHERE club_id=\'%s\'', $this->smallClubId), admin: true);
        if ('' === $this->currentSeasonId) {
            throw new RuntimeException('le petit club n\'a pas de saison en cours');
        }
    }

    /** La saison suivante ne se prépare qu'à partir du 1er mai : le scénario se place dans la fenêtre. */
    #[Given('/^nous sommes le (?P<day>.+)$/u')]
    public function nousSommesLe(string $day): void
    {
        $this->pinDevClock($this->seasonDay($day), $this->smallClubToken);
    }

    #[Given('/^une règle qui impose le « (?P<venue>[^»]+) » à l\'équipe « (?P<team>[^»]+) »$/u')]
    public function uneRegleQuiImposeLeGymnase(string $venue, string $team): void
    {
        $this->ruleTeam = $team;
        $this->ruleVenue = $venue;
        $created = $this->apiPost('constraints', [
            'name' => 'Toujours au ' . $venue,
            'scope' => 'TEAM',
            'scopeTargetId' => $this->smallClubTeamIds[$team],
            'family' => 'FACILITY',
            'ruleType' => 'HARD',
            'config' => ['forcedVenueId' => $this->smallClubVenueIds[$venue]],
            'isActive' => true,
        ], $this->smallClubToken);
        if (201 !== $created['status']) {
            throw new RuntimeException(\sprintf('la règle « toujours au %s » a répondu %d (201 attendu) : %s', $venue, $created['status'], json_encode($created['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Le geste « Réserver » de l'étape Créneaux, dans le planning de saison : une équipe, ou un créneau libre nommé. */
    #[Given('/^une réservation (?:des « (?P<team>[^»]+) »|libre « (?P<label>[^»]+) ») le (?P<day>lundi|mardi|mercredi|jeudi) à (?P<start>\d\d:\d\d) au « (?P<venue>[^»]+) »$/u')]
    public function uneReservation(string $team, string $label, string $day, string $start, string $venue): void
    {
        $reserved = $this->apiPost('reservations', [
            'teamId' => '' === $team ? null : $this->smallClubTeamIds[$team],
            'label' => '' === $label ? null : $label,
            'venueId' => $this->smallClubVenueIds[$venue],
            'dayOfWeek' => self::DAYS[$day],
            'startTime' => $start,
            'durationMinutes' => 90,
            'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
        ], $this->smallClubToken);
        $this->expectStatus($reserved, [200, 201], \sprintf('la réservation %s du %s', '' === $team ? 'libre ' . $label : 'des ' . $team, $day));
    }

    #[Given('/^une passerelle entre les « (?P<a>[^»]+) » et les « (?P<b>[^»]+) »$/u')]
    public function unePasserelle(string $a, string $b): void
    {
        $this->expectStatus($this->apiPost('team_links', [
            'teamAId' => $this->smallClubTeamIds[$a], 'teamBId' => $this->smallClubTeamIds[$b],
            'linkType' => 'NOT_SIMULTANEOUS', 'trainingIntensity' => 'PREFERRED',
        ], $this->smallClubToken), [200, 201], \sprintf('la passerelle %s – %s', $a, $b));
    }

    #[Given('la règle de bien-être « Les jeunes avant les grands » éteinte')]
    public function laRegleDeBienEtreEteinte(): void
    {
        $this->expectStatus($this->apiPut('implicit_rule_settings/ageAscending', ['schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken, ['X-Season-Id' => $this->currentSeasonId]), 'intensity' => 'OFF'], $this->smallClubToken, ['X-Season-Id' => $this->currentSeasonId]), [200], 'éteindre « Les jeunes avant les grands »');
    }

    /** La composition du planning de saison : les séances par semaine d'une équipe (`PUT /api/teams/{id}`, comme l'étape Équipes). */
    #[Given('/^les « (?P<team>[^»]+) » passés à (?P<sessions>\d+) séances par semaine$/u')]
    public function lEquipePasseeASeances(string $team, string $sessions): void
    {
        $this->putTeam($team, ['sessionsPerWeek' => (int) $sessions]);
    }

    #[Given('/^les « (?P<a>[^»]+) » et les « (?P<b>[^»]+) » mutualisés$/u')]
    public function lesEquipesMutualisees(string $a, string $b): void
    {
        $this->expectStatus($this->apiPost('shared_training_blocks', [
            'teamIds' => [$this->smallClubTeamIds[$a], $this->smallClubTeamIds[$b]], 'commonSessions' => 1, 'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
        ], $this->smallClubToken), [200, 201], \sprintf('le groupe %s + %s', $a, $b));
    }

    #[Given('/^les « (?P<team>[^»]+) » en entente avec « (?P<partner>[^»]+) »$/u')]
    public function lEquipeEnEntente(string $team, string $partner): void
    {
        $this->putTeam($team, ['isCtc' => true, 'ctcPartner' => $partner]);
        $this->ctcTeam = $team;
    }

    /** Le planning de saison généré par le moteur réel ; validé (en vigueur) ou laissé en version de travail. */
    #[Given('/^le planning de saison (?P<state>généré sans être validé|généré puis validé)$/u')]
    public function lePlanningDeSaison(string $state): void
    {
        $scheduleId = $this->generateSmallClubSeason();
        if ('généré puis validé' === $state) {
            $this->validateSmallClubSchedule($scheduleId);
        }
        $chosen = $this->smallClubSocleIsChosen($scheduleId);
        if ($chosen !== ('généré puis validé' === $state)) {
            throw new RuntimeException(\sprintf('témoin : le planning de saison devrait être %s', 'généré puis validé' === $state ? 'en vigueur' : 'sans version en vigueur'));
        }
    }

    #[Then('/^la saison suivante porte (?P<count>\d+) réservations?$/u')]
    public function laSaisonSuivantePorteReservations(string $count): void
    {
        $next = (int) $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM reservation WHERE season_id=\'%s\'', $this->nextSeasonId), admin: true);
        if ((int) $count !== $next) {
            throw new RuntimeException(\sprintf('la saison suivante porte %d réservation(s), %s attendue(s)', $next, $count));
        }
    }

    /** Lu comme l'étape Équipes le lit : `GET /api/teams` dans la saison suivante (`X-Season-Id`). */
    #[Then('/^les « (?P<team>[^»]+) » ont (?P<sessions>\d+) séances? par semaine dans la saison suivante$/u')]
    public function lEquipeASeancesDansLaSaisonSuivante(string $team, string $sessions): void
    {
        $read = $this->teamOfSeason($team, $this->nextSeasonId);
        if ((int) $sessions !== ($read['sessionsPerWeek'] ?? null)) {
            throw new RuntimeException(\sprintf('dans la saison suivante, les %s ont %s séance(s) par semaine, %s attendue(s)', $team, json_encode($read['sessionsPerWeek'] ?? null), $sessions));
        }
    }

    /** Le geste du Wizard, sous le planning de saison : retirer le lien du coach principal de l'équipe, poser le nouveau. */
    #[Given('/^le coach principal des « (?P<team>[^»]+) » confié à « (?P<coach>[^»]+) », sans valider$/u')]
    public function leCoachPrincipalConfie(string $team, string $coach): void
    {
        $coachId = $this->smallClubCoachIds[$coach] ?? throw new RuntimeException(\sprintf('aucun coach « %s » dans le petit club', $coach));
        $teamId = $this->smallClubTeamIds[$team] ?? throw new RuntimeException(\sprintf('aucune équipe « %s » dans le petit club', $team));
        $links = $this->dbalScalar(\sprintf('SELECT COALESCE(string_agg(id::text || \'=\' || coach_id::text, \',\'), \'\') AS behatval FROM team_coach WHERE team_id=\'%s\' AND role=\'MAIN\'', $teamId), admin: true);
        $parts = explode('=', $links);
        if (str_contains($links, ',') || 2 !== \count($parts) || $coachId === $parts[1]) {
            throw new RuntimeException(\sprintf('témoin : les %s doivent avoir un seul coach principal, autre que %s ; lu : « %s »', $team, $coach, $links));
        }
        $removed = $this->apiDelete(\sprintf('team_coaches/%s', $parts[0]), $this->smallClubToken);
        if (204 !== $removed['status']) {
            throw new RuntimeException(\sprintf('retirer le coach principal des %s a répondu %d (204 attendu)', $team, $removed['status']));
        }
        $added = $this->apiPost('team_coaches', ['teamId' => $teamId, 'coachId' => $coachId, 'role' => 'MAIN'], $this->smallClubToken);
        if (!\in_array($added['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('confier les %s à %s a été refusé (HTTP %d) — %s', $team, $coach, $added['status'], json_encode($added['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Lu dans la saison suivante : les liens « coach principal » de l'équipe homonyme, par le prénom du coach recopié. */
    #[Then('/^les « (?P<team>[^»]+) » ont « (?P<coach>[^»]+) » pour seul coach principal dans la saison suivante$/u')]
    public function lEquipeAPourCoachPrincipalDansLaSaisonSuivante(string $team, string $coach): void
    {
        $teamId = $this->idOfNamed($this->nextSeasonId, 'team', $team);
        $mains = $this->dbalScalar(\sprintf(
            'SELECT COALESCE(string_agg(c.first_name, \',\' ORDER BY c.first_name), \'aucun\') AS behatval FROM team_coach tc JOIN coach c ON c.id = tc.coach_id WHERE tc.team_id=\'%s\' AND tc.role=\'MAIN\'',
            $teamId,
        ), admin: true);
        if ($coach !== $mains) {
            throw new RuntimeException(\sprintf('dans la saison suivante, les %s ont pour coach(s) principal(aux) « %s », %s seul attendu : la structure recopiée doit être celle du jour', $team, $mains, $coach));
        }
    }

    #[Then('la règle de bien-être « Les jeunes avant les grands » reste éteinte dans la saison suivante')]
    public function laRegleDeBienEtreResteEteinte(): void
    {
        $read = $this->apiGet('implicit_rule_settings/ageAscending?schedulePlanId=' . $this->seasonPlanIdFor($this->smallClubToken, ['X-Season-Id' => $this->nextSeasonId]), $this->smallClubToken, ['X-Season-Id' => $this->nextSeasonId]);
        if (200 !== $read['status'] || 'OFF' !== ($read['json']['intensity'] ?? null)) {
            throw new RuntimeException(\sprintf('dans la saison suivante, « Les jeunes avant les grands » se lit %d %s, éteinte attendue', $read['status'], json_encode($read['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('ni le groupe mutualisé ni l\'entente ne suivent la saison suivante')]
    public function niLeGroupeNiLEntenteNeSuivent(): void
    {
        $blocks = fn (string $seasonId): int => (int) $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM shared_training_block WHERE season_id=\'%s\'', $seasonId), admin: true);
        if (1 !== $blocks($this->currentSeasonId)) {
            throw new RuntimeException('témoin : la saison en cours devrait porter son groupe mutualisé');
        }
        if (0 !== $blocks($this->nextSeasonId)) {
            throw new RuntimeException('le groupe mutualisé a suivi la saison suivante');
        }
        $current = $this->teamOfSeason($this->ctcTeam, $this->currentSeasonId);
        if (true !== ($current['isCtc'] ?? null)) {
            throw new RuntimeException(\sprintf('témoin : les %s devraient être en entente dans la saison en cours', $this->ctcTeam));
        }
        $next = $this->teamOfSeason($this->ctcTeam, $this->nextSeasonId);
        if (false !== ($next['isCtc'] ?? null) || null !== ($next['ctcPartner'] ?? null)) {
            throw new RuntimeException(\sprintf('l\'entente des %s a suivi la saison suivante : %s', $this->ctcTeam, json_encode([$next['isCtc'] ?? null, $next['ctcPartner'] ?? null], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Le geste « Associer à sa salle FFBB » de l'étape Gymnases : numéro fédéral, adresse et position (`VenueIdentityEditor.tsx::confirmAssociate`). */
    #[Given('/^le « (?P<venue>[^»]+) » est relié à sa salle fédérale, avec son adresse et sa position$/u')]
    public function leGymnaseEstRelieASaSalle(string $venue): void
    {
        $linked = $this->apiPut(\sprintf('venues/%s', $this->smallClubVenueIds[$venue]), [
            'name' => $venue,
            'source' => 'manual', // l'écran envoie toujours « manual » (`wizard/api.ts::updateVenue`)
            'externalRef' => 'SALLE-TEST-NORD',
            'address' => self::LINKED_ADDRESS,
            'latitude' => '45.7700000',
            'longitude' => '4.8800000',
        ], $this->smallClubToken);
        if (200 !== $linked['status']) {
            throw new RuntimeException(\sprintf('relier le %s à sa salle fédérale a répondu %d (200 attendu) : %s', $venue, $linked['status'], json_encode($linked['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** La fenêtre des trajets : une durée saisie à la main (`POST /api/venue_travel_times`), aucun calcul automatique. */
    #[Given('/^le trajet entre le « (?P<a>[^»]+) » et le « (?P<b>[^»]+) » est saisi à (?P<minutes>\d+) minutes en voiture$/u')]
    public function leTrajetEstSaisi(string $a, string $b, string $minutes): void
    {
        $created = $this->apiPost('venue_travel_times', [
            'venueAId' => $this->smallClubVenueIds[$a],
            'venueBId' => $this->smallClubVenueIds[$b],
            'drivingMinutes' => (int) $minutes,
        ], $this->smallClubToken);
        if (201 !== $created['status']) {
            throw new RuntimeException(\sprintf('saisir le trajet %s – %s a répondu %d (201 attendu) : %s', $a, $b, $created['status'], json_encode($created['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->drivingMinutes = (int) $minutes;
    }

    /** L'encart « Trajet entre gymnases » de l'étape Contraintes, dans la saison en cours : cran, battement, temps par défaut. */
    #[Given('/^le trajet entre gymnases réglé sur « Obligatoire », battement (?P<tolerance>\d+) minutes, temps par défaut (?P<default>\d+) minutes$/u')]
    public function leTrajetEntreGymnasesRegle(string $tolerance, string $default): void
    {
        $set = $this->apiPut('venue_travel_rule_settings/travelTime', [
            'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken, ['X-Season-Id' => $this->currentSeasonId]), 'intensity' => 'HARD',
            'toleranceMinutes' => (int) $tolerance,
            'defaultMinutes' => (int) $default,
        ], $this->smallClubToken, ['X-Season-Id' => $this->currentSeasonId]);
        if (200 !== $set['status']) {
            throw new RuntimeException(\sprintf('régler le trajet a répondu %d (200 attendu) : %s', $set['status'], json_encode($set['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Lot 9 : la saison suivante reprend le cran du trajet, ce que l'encart de son planning de saison lit. */
    #[Then('la saison suivante garde le trajet « Obligatoire »')]
    public function laSaisonSuivanteGardeLeTrajet(): void
    {
        $rule = $this->travelRuleOfSeason($this->nextSeasonId);
        if ('HARD' !== ($rule['intensity'] ?? null) || false !== ($rule['isDefault'] ?? null)) {
            throw new RuntimeException(\sprintf('la saison suivante lit le trajet %s, « Obligatoire » réglé attendu', json_encode($rule, \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Lot 9, PR 3 : battement et temps par défaut suivent la saison suivante avec le cran (décision 4 du plan). */
    #[Then('/^son battement est de (?P<tolerance>\d+) minutes, son temps par défaut de (?P<default>\d+) minutes$/u')]
    public function sonBattementEtSonTempsParDefaut(string $tolerance, string $default): void
    {
        $rule = $this->travelRuleOfSeason($this->nextSeasonId);
        if ([(int) $tolerance, (int) $default] !== [$rule['toleranceMinutes'] ?? null, $rule['defaultMinutes'] ?? null]) {
            throw new RuntimeException(\sprintf('la saison suivante lit le trajet %s, battement %s et temps par défaut %s attendus', json_encode($rule, \JSON_UNESCAPED_UNICODE), $tolerance, $default));
        }
    }

    /** Lot 6, PR 4 (ligne 20 du plan) : le gestionnaire décoche une équipe et un gymnase du planning de saison en cours. */
    #[Given('/^« (?P<team>[^»]+) » et le « (?P<venue>[^»]+) » décochés du planning de saison$/u')]
    public function uneEquipeEtUnGymnaseDecoches(string $team, string $venue): void
    {
        $plan = $this->seasonPlanOf($this->currentSeasonId);
        $this->checkInPlan($plan, 'team', $this->smallClubTeamIds[$team], false, $this->smallClubToken);
        $this->checkInPlan($plan, 'venue', $this->smallClubVenueIds[$venue], false, $this->smallClubToken);
    }

    /** La saison suivante reprend les cases de son planning de saison, objet par objet (désigné par son nom). */
    #[Then('/^« (?P<team>[^»]+) » et le « (?P<venue>[^»]+) » restent décochés dans le planning de saison de la saison suivante$/u')]
    public function lesCasesSuiventLaSaisonSuivante(string $team, string $venue): void
    {
        $plan = $this->seasonPlanOf($this->nextSeasonId);
        $cases = [
            $team => $this->caseIn($plan, 'team', $this->idOfNamed($this->nextSeasonId, 'team', $team)),
            $venue => $this->caseIn($plan, 'venue', $this->idOfNamed($this->nextSeasonId, 'venue', $venue)),
        ];
        if (['false', 'false'] !== array_values($cases)) {
            throw new RuntimeException(\sprintf('la saison suivante devrait reprendre les cases décochées de son planning de saison ; lu : %s', json_encode($cases, \JSON_UNESCAPED_UNICODE)));
        }
        $checked = $this->dbalScalar(\sprintf('SELECT COUNT(*) FILTER (WHERE participates) AS behatval FROM plan_team WHERE schedule_plan_id=\'%s\'', $plan), admin: true);
        if ('10' !== $checked) {
            throw new RuntimeException(\sprintf('témoin : les dix autres équipes restent cochées dans la saison suivante ; %s cochée(s)', $checked));
        }
    }

    #[When('je prépare la saison suivante')]
    public function jePrepareLaSaisonSuivante(): void
    {
        $this->currentBefore = $this->structureOf($this->currentSeasonId);
        $prepared = $this->apiPost(\sprintf('seasons/%s/transition', $this->currentSeasonId), [], $this->smallClubToken);
        $seasonId = $prepared['json']['seasonId'] ?? null;
        if (201 !== $prepared['status'] || !\is_string($seasonId) || '' === $seasonId) {
            throw new RuntimeException(\sprintf('préparer la saison suivante a répondu %d (201 attendu) : %s', $prepared['status'], json_encode($prepared['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->nextSeasonId = $seasonId;
    }

    #[Then('la saison suivante reprend la structure de la saison en cours :')]
    public function laSaisonSuivanteReprendLaStructure(TableNode $table): void
    {
        $next = $this->structureOf($this->nextSeasonId);
        foreach ($table->getColumnsHash() as $row) {
            $label = $row['ce qui est repris'];
            $expected = (int) $row['nombre'];
            if (!\array_key_exists($label, self::STRUCTURE)) {
                throw new RuntimeException(\sprintf('« %s » n\'est pas une partie de la structure connue du scénario', $label));
            }
            if ($expected !== $next[$label]) {
                throw new RuntimeException(\sprintf('la saison suivante porte %d %s (attendu %d)', $next[$label], $label, $expected));
            }
            if ($expected !== $this->currentBefore[$label]) {
                throw new RuntimeException(\sprintf('décor : la saison en cours portait %d %s (attendu %d)', $this->currentBefore[$label], $label, $expected));
            }
        }
    }

    /** Lot 4, PR 2 : la grille reprise est rangée dans le planning de saison de la saison suivante, son seul. */
    #[Then('la grille reprise est celle du planning de saison de la saison suivante')]
    public function laGrilleRepriseEstCelleDuPlanningDeSaisonSuivante(): void
    {
        $plans = (int) $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_plan WHERE season_id=\'%s\' AND type=\'SEASON\'', $this->nextSeasonId), admin: true);
        if (1 !== $plans) {
            throw new RuntimeException(\sprintf('la saison suivante a %d planning(s) de saison (1 attendu)', $plans));
        }
        $slots = (int) $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM venue_training_slot WHERE season_id=\'%s\'', $this->nextSeasonId), admin: true);
        $onTheSeasonPlan = (int) $this->dbalScalar(\sprintf(
            'SELECT COUNT(*) AS behatval FROM venue_training_slot s JOIN schedule_plan p ON p.id = s.schedule_plan_id AND p.season_id = s.season_id AND p.type = \'SEASON\' WHERE s.season_id=\'%s\'',
            $this->nextSeasonId,
        ), admin: true);
        if (0 === $slots || $onTheSeasonPlan !== $slots) {
            throw new RuntimeException(\sprintf('%d des %d créneaux repris sont rangés dans le planning de saison de la saison suivante (tous attendus)', $onTheSeasonPlan, $slots));
        }
    }

    /**
     * Lot 7, PR 4a : la compétition d'office naît avec chaque saison — à l'inscription (`ClubProvisioner`, la saison en
     * cours du petit club) et à la préparation de la suivante (`SeasonTransitionService`), une seule par saison, nature
     * amicale. Un amical posé à la main y est rangé.
     */
    #[Then('chaque saison du club a sa compétition « Amicaux », une seule')]
    public function chaqueSaisonASaCompetitionAmicaux(): void
    {
        foreach (['en cours' => $this->currentSeasonId, 'suivante' => $this->nextSeasonId] as $which => $seasonId) {
            $count = (int) $this->dbalScalar(\sprintf(
                'SELECT COUNT(*) AS behatval FROM competition WHERE season_id=\'%s\' AND default_friendly AND name=\'Amicaux\' AND competition_type=\'FRIENDLY\'',
                $seasonId,
            ), admin: true);
            if (1 !== $count) {
                throw new RuntimeException(\sprintf('la saison %s porte %d compétition(s) d\'office « Amicaux » (1 attendue)', $which, $count));
            }
        }
    }

    #[Then('la règle de la saison suivante impose le « Gymnase Nord » de la saison suivante, pas celui de la saison en cours')]
    public function laRegleNommeLeGymnaseDeLaSaisonSuivante(): void
    {
        $forced = $this->dbalScalar(\sprintf(
            'SELECT config->>\'forcedVenueId\' AS behatval FROM "constraint" WHERE season_id=\'%s\' AND scope=\'TEAM\'',
            $this->nextSeasonId,
        ), admin: true);
        $nextVenue = $this->dbalScalar(\sprintf(
            'SELECT id AS behatval FROM venue WHERE season_id=\'%s\' AND name=\'%s\'',
            $this->nextSeasonId,
            $this->ruleVenue,
        ), admin: true);
        $nextTeam = $this->dbalScalar(\sprintf(
            'SELECT t.name AS behatval FROM "constraint" c JOIN team t ON t.id = c.scope_target_id WHERE c.season_id=\'%s\' AND t.season_id=\'%s\'',
            $this->nextSeasonId,
            $this->nextSeasonId,
        ), admin: true);
        if ('' === $nextVenue || $forced !== $nextVenue) {
            throw new RuntimeException(\sprintf('la règle de la saison suivante impose le gymnase « %s », attendu le « %s » de la saison suivante (« %s »)', $forced, $this->ruleVenue, $nextVenue));
        }
        if ($forced === $this->smallClubVenueIds[$this->ruleVenue]) {
            throw new RuntimeException('la règle de la saison suivante nomme encore le gymnase de la saison en cours');
        }
        if ($nextTeam !== $this->ruleTeam) {
            throw new RuntimeException(\sprintf('la règle de la saison suivante vise « %s », attendu l\'équipe « %s » de la saison suivante', $nextTeam, $this->ruleTeam));
        }
    }

    #[Then('la saison en cours a gardé toute sa structure')]
    public function laSaisonEnCoursAGardeSaStructure(): void
    {
        $after = $this->structureOf($this->currentSeasonId);
        if ($after !== $this->currentBefore) {
            throw new RuntimeException(\sprintf('la saison en cours a changé : avant %s, après %s', json_encode($this->currentBefore, \JSON_UNESCAPED_UNICODE), json_encode($after, \JSON_UNESCAPED_UNICODE)));
        }
        $forced = $this->dbalScalar(\sprintf(
            'SELECT config->>\'forcedVenueId\' AS behatval FROM "constraint" WHERE season_id=\'%s\' AND scope=\'TEAM\'',
            $this->currentSeasonId,
        ), admin: true);
        if ($forced !== $this->smallClubVenueIds[$this->ruleVenue]) {
            throw new RuntimeException('la règle de la saison en cours ne nomme plus son propre gymnase');
        }
    }

    #[When('je prépare la saison suivante une seconde fois')]
    public function jePrepareUneSecondeFois(): void
    {
        $this->secondAttempt = $this->apiPost(\sprintf('seasons/%s/transition', $this->currentSeasonId), [], $this->smallClubToken);
    }

    #[Then('/^c\'est refusé : « (?P<message>.+) », et la saison suivante déjà préparée est désignée$/u')]
    public function cEstRefuseEtLaSaisonSuivanteEstDesignee(string $message): void
    {
        if (409 !== $this->secondAttempt['status']) {
            throw new RuntimeException(\sprintf('préparer une seconde fois aurait dû être refusé (409), obtenu %d', $this->secondAttempt['status']));
        }
        $served = $this->secondAttempt['json']['error'] ?? '';
        if ($served !== $message) {
            throw new RuntimeException(\sprintf('le refus dit « %s » (attendu « %s »)', \is_string($served) ? $served : '', $message));
        }
        if (($this->secondAttempt['json']['existingSeasonId'] ?? null) !== $this->nextSeasonId) {
            throw new RuntimeException('le refus ne désigne pas la saison suivante déjà préparée');
        }
    }

    #[Then('le club n\'a que deux saisons')]
    public function leClubNAQueDeuxSaisons(): void
    {
        $count = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM season WHERE club_id=\'%s\'', $this->smallClubId), admin: true);
        if ('2' !== $count) {
            throw new RuntimeException(\sprintf('le club porte %s saisons (attendu 2)', $count));
        }
    }

    /** Une coach sans équipe, saisie à l'étape Coachs : `POST /api/coaches`. */
    #[Given('/^la coach « (?P<coach>[^»]+) », sans équipe$/u')]
    public function laCoachSansEquipe(string $coach): void
    {
        $created = $this->apiPost('coaches', ['firstName' => $coach], $this->smallClubToken);
        $id = $created['json']['id'] ?? null;
        if (!\in_array($created['status'], [200, 201], true) || !\is_string($id)) {
            throw new RuntimeException(\sprintf('créer la coach %s a répondu %d (201 attendu) : %s', $coach, $created['status'], json_encode($created['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->smallClubCoachIds[$coach] = $id;
    }

    /** Le geste de l'étape Coachs, pour chaque coach de la saison en cours : un e-mail et un téléphone propres au scénario. */
    #[Given('chaque coach du club joignable par mail et par téléphone')]
    public function chaqueCoachJoignable(): void
    {
        foreach ($this->coachesOfSeason($this->currentSeasonId) as $index => $coach) {
            $firstName = (string) $coach['firstName'];
            $this->contacts[$firstName] = [
                'email' => strtolower($firstName . '.' . $this->smallClubAra) . '@smoke.fr',
                'phone' => '06' . str_pad((string) ((crc32($this->smallClubAra) + $index) % 100000000), 8, '0', \STR_PAD_LEFT),
            ];
            $this->putCoach($coach, $this->currentSeasonId, $this->contacts[$firstName]);
        }
        if (\count($this->contacts) < 2) {
            throw new RuntimeException('décor : le petit club devrait porter plusieurs coachs');
        }
    }

    /**
     * Lot 6, PR 7a : chaque coach de la saison suivante est une ligne neuve qui porte le nom, l'e-mail et le
     * téléphone du coach de la saison en cours, lus comme l'écran les lit (`GET /api/coaches` dans chaque saison).
     */
    #[Then('/^les (?P<count>\d+) coachs de la saison suivante portent le nom, l\'e-mail et le téléphone de ceux de la saison en cours$/u')]
    public function lesCoachsPortentLeurIdentite(string $count): void
    {
        $identities = function (string $seasonId): array {
            $rows = [];
            foreach ($this->coachesOfSeason($seasonId) as $coach) {
                $rows[(string) $coach['id']] = [$coach['firstName'] ?? null, $coach['lastName'] ?? null, $coach['email'] ?? null, $coach['phone'] ?? null];
            }

            return $rows;
        };
        $current = $identities($this->currentSeasonId);
        $next = $identities($this->nextSeasonId);
        foreach ($current as $row) {
            if (null === $row[2] || null === $row[3]) {
                throw new RuntimeException(\sprintf('témoin : dans la saison en cours, %s n\'a pas d\'e-mail ou de téléphone', json_encode($row, \JSON_UNESCAPED_UNICODE)));
            }
        }
        if ((int) $count !== \count($next) || [] !== array_intersect_key($current, $next)) {
            throw new RuntimeException(\sprintf('la saison suivante porte %d coachs (attendu %s), lignes partagées avec la saison en cours : %s', \count($next), $count, json_encode(array_keys(array_intersect_key($current, $next)))));
        }
        $sorted = static function (array $rows): array {
            $rows = array_values($rows);
            sort($rows);

            return $rows;
        };
        if ($sorted($current) !== $sorted($next)) {
            throw new RuntimeException(\sprintf('les coachs de la saison suivante ne portent pas l\'identité de ceux de la saison en cours : %s / %s', json_encode($sorted($current), \JSON_UNESCAPED_UNICODE), json_encode($sorted($next), \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Le geste de l'étape Coachs, dans la saison nommée : `PUT /api/coaches/{id}`, la fiche renvoyée telle que l'écran l'a lue, e-mail corrigé. */
    #[When('/^je corrige l\'e-mail de « (?P<coach>[^»]+) » dans la (?P<season>saison suivante|saison en cours)$/u')]
    public function jeCorrigeLEmail(string $coach, string $season): void
    {
        $seasonId = $this->seasonNamed($season);
        $row = $this->coachOfSeason($coach, $seasonId);
        $this->putCoach($row, $seasonId, ['email' => 'corrige.' . strtolower($coach . '.' . $this->smallClubAra) . '@smoke.fr']);
    }

    #[Then('/^« (?P<coach>[^»]+) » garde son ancien e-mail dans la (?P<season>saison suivante|saison en cours)$/u')]
    public function gardeSonAncienEmail(string $coach, string $season): void
    {
        $other = 'saison suivante' === $season ? 'saison en cours' : 'saison suivante';
        $corrected = $this->coachOfSeason($coach, $this->seasonNamed($other))['email'] ?? null;
        if ($corrected === $this->contacts[$coach]['email']) {
            throw new RuntimeException(\sprintf('témoin : dans la %s, l\'e-mail de %s n\'a pas été corrigé', $other, $coach));
        }
        $email = $this->coachOfSeason($coach, $this->seasonNamed($season))['email'] ?? null;
        if ($this->contacts[$coach]['email'] !== $email) {
            throw new RuntimeException(\sprintf('dans la %s, %s a l\'e-mail « %s » (attendu son ancien e-mail « %s » : la correction faite dans la %s ne la touche pas)', $season, $coach, \is_string($email) ? $email : '', $this->contacts[$coach]['email'], $other));
        }
    }

    #[When('/^je corrige le prénom de « (?P<coach>[^»]+) » en « (?P<corrected>[^»]+) » dans la saison suivante$/u')]
    public function jeCorrigeLePrenom(string $coach, string $corrected): void
    {
        $this->putCoach($this->coachOfSeason($coach, $this->nextSeasonId), $this->nextSeasonId, ['firstName' => $corrected]);
        $this->coachOfSeason($corrected, $this->nextSeasonId);
    }

    #[Then('/^« (?P<coach>[^»]+) » garde son prénom dans la saison en cours$/u')]
    public function gardeSonPrenom(string $coach): void
    {
        $names = array_map(static fn (array $row): mixed => $row['firstName'] ?? null, $this->coachesOfSeason($this->currentSeasonId));
        if (!\in_array($coach, $names, true)) {
            throw new RuntimeException(\sprintf('dans la saison en cours, plus aucun coach ne s\'appelle « %s » : le prénom corrigé dans la saison suivante l\'a touchée (prénoms lus : %s)', $coach, json_encode($names, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[When('/^je supprime le coach « (?P<coach>[^»]+) » de la saison suivante$/u')]
    public function jeSupprimeLeCoachDeLaSaisonSuivante(string $coach): void
    {
        $nextCoach = $this->coachOfSeason($coach, $this->nextSeasonId);
        $confirm = $this->apiGet(\sprintf('coaches/%s/deletion-impact', $nextCoach['id']), $this->smallClubToken, ['X-Season-Id' => $this->nextSeasonId])['json']['confirmToken'] ?? '';
        $deleted = $this->apiDelete(\sprintf('coaches/%s?confirm=%s', $nextCoach['id'], rawurlencode(\is_string($confirm) ? $confirm : '')), $this->smallClubToken, ['X-Season-Id' => $this->nextSeasonId]);
        if (204 !== $deleted['status']) {
            throw new RuntimeException(\sprintf('supprimer %s de la saison suivante a répondu %d (204 attendu) : %s', $coach, $deleted['status'], json_encode($deleted['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('/^« (?P<coach>[^»]+) » entraîne toujours ses équipes dans la saison en cours, avec son nom et son e-mail$/u')]
    public function entraineToujoursSesEquipes(string $coach): void
    {
        $current = $this->coachOfSeason($coach, $this->currentSeasonId);
        $teams = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM team_coach WHERE coach_id=\'%s\'', $current['id']), admin: true);
        if ('2' !== $teams) {
            throw new RuntimeException(\sprintf('dans la saison en cours, %s entraîne %s équipes (attendu 2, SM1 et U13M1)', $coach, $teams));
        }
        if ($this->contacts[$coach]['email'] !== ($current['email'] ?? null)) {
            throw new RuntimeException(\sprintf('dans la saison en cours, %s a perdu son e-mail avec son retrait de la saison suivante (lu : %s)', $coach, json_encode($current['email'] ?? null)));
        }
    }

    /**
     * Lot 6, PR 7b (ligne 46 du plan) : chaque gymnase de la saison suivante est une ligne neuve qui porte l'adresse et
     * la position du gymnase du même nom de la saison en cours, lues comme l'écran les lit (`GET /api/venues` dans chaque
     * saison). Témoin : le « Gymnase Nord » de la saison en cours a bien une adresse et une position.
     */
    #[Then('/^les (?P<count>\d+) gymnases de la saison suivante portent l\'adresse et la position de ceux de la saison en cours$/u')]
    public function lesGymnasesPortentLeurAdresse(string $count): void
    {
        $places = function (string $seasonId): array {
            $listed = $this->apiGet('venues', $this->smallClubToken, ['X-Season-Id' => $seasonId]);
            $rows = [];
            foreach (\is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [] as $member) {
                if (\is_array($member) && \is_string($member['name'] ?? null)) {
                    $rows[$member['name']] = ['id' => $member['id'] ?? null, 'where' => [$member['address'] ?? null, $member['latitude'] ?? null, $member['longitude'] ?? null]];
                }
            }
            ksort($rows);

            return $rows;
        };
        $current = $places($this->currentSeasonId);
        $next = $places($this->nextSeasonId);
        if ([self::LINKED_ADDRESS, '45.7700000', '4.8800000'] !== ($current['Gymnase Nord']['where'] ?? null)) {
            throw new RuntimeException(\sprintf('témoin : dans la saison en cours, le Gymnase Nord n\'a pas l\'adresse et la position du décor : %s', json_encode($current['Gymnase Nord'] ?? null, \JSON_UNESCAPED_UNICODE)));
        }
        if ((int) $count !== \count($next) || array_keys($current) !== array_keys($next)) {
            throw new RuntimeException(\sprintf('la saison suivante porte les gymnases %s (attendu %s gymnases, ceux de la saison en cours : %s)', json_encode(array_keys($next), \JSON_UNESCAPED_UNICODE), $count, json_encode(array_keys($current), \JSON_UNESCAPED_UNICODE)));
        }
        foreach ($current as $name => $row) {
            if ($row['id'] === $next[$name]['id']) {
                throw new RuntimeException(\sprintf('le %s de la saison suivante est la ligne de la saison en cours (une ligne neuve attendue)', $name));
            }
            if ($row['where'] !== $next[$name]['where']) {
                throw new RuntimeException(\sprintf('le %s de la saison suivante porte %s (attendu l\'adresse et la position de la saison en cours : %s)', $name, json_encode($next[$name]['where'], \JSON_UNESCAPED_UNICODE), json_encode($row['where'], \JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    /** Le geste de l'étape Gymnases du wizard, dans la saison suivante : `PUT /api/venues/{id}`, l'adresse seule (position inchangée, aucun recalcul des trajets). */
    #[When('/^je corrige l\'adresse du « (?P<venue>[^»]+) » dans la saison suivante$/u')]
    public function jeCorrigeLAdresse(string $venue): void
    {
        $nextVenue = $this->venueOfSeason($venue, $this->nextSeasonId);
        $updated = $this->apiPut(\sprintf('venues/%s', $nextVenue['id']), [
            'name' => $venue,
            'source' => 'manual',
            'address' => self::CORRECTED_ADDRESS,
        ], $this->smallClubToken, ['X-Season-Id' => $this->nextSeasonId]);
        if (200 !== $updated['status']) {
            throw new RuntimeException(\sprintf('corriger l\'adresse du %s a répondu %d (200 attendu) : %s', $venue, $updated['status'], json_encode($updated['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Lot 6, PR 7b (ligne 46 du plan) : l'adresse corrigée dans la saison suivante ne touche pas la saison en cours. */
    #[Then('/^le « (?P<venue>[^»]+) » de la saison en cours garde son ancienne adresse$/u')]
    public function leGymnaseDeLaSaisonEnCoursGardeSonAncienneAdresse(string $venue): void
    {
        $corrected = $this->venueOfSeason($venue, $this->nextSeasonId)['address'] ?? null;
        if (self::CORRECTED_ADDRESS !== $corrected) {
            throw new RuntimeException(\sprintf('témoin : dans la saison suivante, le %s est au « %s » (attendu « %s », l\'adresse corrigée)', $venue, \is_string($corrected) ? $corrected : '', self::CORRECTED_ADDRESS));
        }
        $address = $this->venueOfSeason($venue, $this->currentSeasonId)['address'] ?? null;
        if (self::LINKED_ADDRESS !== $address) {
            throw new RuntimeException(\sprintf('dans la saison en cours, le %s est au « %s » (attendu son ancienne adresse « %s » : la correction faite dans la saison suivante ne la touche pas)', $venue, \is_string($address) ? $address : '', self::LINKED_ADDRESS));
        }
    }

    /**
     * Lot 6, PR 7b (ligne 47 du plan) : la saison suivante a SA ligne de trajet entre ses deux gymnases, recopiée de la
     * saison en cours (autre identifiant, mêmes minutes), lue comme la fenêtre des trajets de chaque saison la lit.
     */
    #[Then('/^le temps de trajet Nord–Sud de la saison suivante vaut (?P<minutes>\d+) minutes en voiture, comme en saison en cours$/u')]
    public function leTempsDeTrajetEstRecopie(string $minutes): void
    {
        $current = $this->travelTimeOfSeason('Gymnase Nord', 'Gymnase Sud', $this->currentSeasonId);
        $next = $this->travelTimeOfSeason('Gymnase Nord', 'Gymnase Sud', $this->nextSeasonId);
        if ((int) $minutes !== $current['drivingMinutes']) {
            throw new RuntimeException(\sprintf('témoin : dans la saison en cours, le trajet Nord – Sud vaut %s minutes (attendu %s, saisi au décor)', json_encode($current['drivingMinutes']), $minutes));
        }
        if ($current['id'] === $next['id']) {
            throw new RuntimeException(\sprintf('le trajet Nord – Sud est la même ligne « %s » dans les deux saisons (une ligne par saison attendue)', json_encode($current['id'])));
        }
        if ((int) $minutes !== $next['drivingMinutes']) {
            throw new RuntimeException(\sprintf('dans la saison suivante, le trajet Nord – Sud vaut %s minutes (attendu %s, recopié de la saison en cours)', json_encode($next['drivingMinutes']), $minutes));
        }
    }

    /** Le geste de la fenêtre des trajets, dans la saison suivante : `PUT /api/venue_travel_times/{id}`, couple nommé par les gymnases de cette saison. */
    #[When('/^je le corrige à (?P<minutes>\d+) minutes en voiture dans la saison suivante$/u')]
    public function jeCorrigeLeTempsDeTrajet(string $minutes): void
    {
        $row = $this->travelTimeOfSeason('Gymnase Nord', 'Gymnase Sud', $this->nextSeasonId);
        $updated = $this->apiPut(\sprintf('venue_travel_times/%s', $row['id']), [
            'venueAId' => $row['venueAId'],
            'venueBId' => $row['venueBId'],
            'drivingMinutes' => (int) $minutes,
        ], $this->smallClubToken, ['X-Season-Id' => $this->nextSeasonId]);
        if (200 !== $updated['status']) {
            throw new RuntimeException(\sprintf('corriger le trajet Nord – Sud dans la saison suivante a répondu %d (200 attendu) : %s', $updated['status'], json_encode($updated['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->nextSeasonDrivingMinutes = (int) $minutes;
    }

    /** Lot 6, PR 7b (ligne 47 du plan) : le temps corrigé dans la saison suivante ne touche pas la saison en cours. */
    #[Then('/^il vaut toujours (?P<minutes>\d+) minutes en voiture dans la saison en cours$/u')]
    public function ilVautToujoursDansLaSaisonEnCours(string $minutes): void
    {
        $next = $this->travelTimeOfSeason('Gymnase Nord', 'Gymnase Sud', $this->nextSeasonId);
        if ($this->nextSeasonDrivingMinutes !== $next['drivingMinutes']) {
            throw new RuntimeException(\sprintf('témoin : dans la saison suivante, le trajet Nord – Sud vaut %s minutes (attendu %d, corrigé)', json_encode($next['drivingMinutes']), $this->nextSeasonDrivingMinutes));
        }
        $current = $this->travelTimeOfSeason('Gymnase Nord', 'Gymnase Sud', $this->currentSeasonId);
        if ((int) $minutes !== $current['drivingMinutes']) {
            throw new RuntimeException(\sprintf('dans la saison en cours, le trajet Nord – Sud vaut %s minutes (attendu %s : la correction faite dans la saison suivante ne la touche pas)', json_encode($current['drivingMinutes']), $minutes));
        }
    }

    /** Le geste « Dissocier de sa salle FFBB » de l'étape Gymnases (`VenueIdentityEditor.tsx::confirmDissociate`), dans la saison suivante. */
    #[When('/^je dissocie le « (?P<venue>[^»]+) » de sa salle fédérale dans la saison suivante$/u')]
    public function jeDissocieLeGymnase(string $venue): void
    {
        $this->currentNordBeforeDissociation = $this->venueOfSeason($venue, $this->currentSeasonId);
        if (null === ($this->currentNordBeforeDissociation['address'] ?? null) || null === ($this->currentNordBeforeDissociation['latitude'] ?? null)) {
            throw new RuntimeException(\sprintf('décor : le %s de la saison en cours n\'a ni adresse ni position avant la dissociation', $venue));
        }
        $nextVenue = $this->venueOfSeason($venue, $this->nextSeasonId);
        $dissociated = $this->apiPut(\sprintf('venues/%s', $nextVenue['id']), [
            'name' => $venue,
            'source' => 'manual',
            'externalRef' => '',
        ], $this->smallClubToken, ['X-Season-Id' => $this->nextSeasonId]);
        if (200 !== $dissociated['status']) {
            throw new RuntimeException(\sprintf('dissocier le %s a répondu %d (200 attendu) : %s', $venue, $dissociated['status'], json_encode($dissociated['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** La saison en cours garde numéro fédéral, adresse, position et temps de trajet (les 12 minutes du décor). */
    #[Then('/^le « (?P<venue>[^»]+) » de la saison en cours garde son adresse et ses temps de trajet$/u')]
    public function leGymnaseDeLaSaisonEnCoursGardeTout(string $venue): void
    {
        $after = $this->venueOfSeason($venue, $this->currentSeasonId);
        foreach (['externalRef', 'address', 'latitude', 'longitude'] as $field) {
            if (($after[$field] ?? null) !== ($this->currentNordBeforeDissociation[$field] ?? null)) {
                throw new RuntimeException(\sprintf('dissocier le %s dans la saison suivante a changé son « %s » dans la saison en cours : « %s » devenu « %s »', $venue, $field, json_encode($this->currentNordBeforeDissociation[$field] ?? null), json_encode($after[$field] ?? null)));
            }
        }
        $minutes = $this->drivingMinutesFrom($this->smallClubVenueIds[$venue], $this->currentSeasonId);
        if ([$this->drivingMinutes] !== $minutes) {
            throw new RuntimeException(\sprintf('dans la saison en cours, les temps de trajet du %s sont %s (attendu [%d], saisis avant la dissociation)', $venue, json_encode($minutes), $this->drivingMinutes));
        }
    }

    /**
     * Lot 6, PR 7b (ligne 46 du plan) : dissocier vide la ligne du gymnase de sa saison — numéro fédéral, adresse,
     * position — et ses temps de trajet de cette saison (sans position, plus rien à mesurer), sans créer de ligne :
     * le gymnase garde son identifiant.
     */
    #[Then('/^le « (?P<venue>[^»]+) » de la saison suivante n\'a plus ni adresse, ni position, ni temps de trajet$/u')]
    public function leGymnaseDeLaSaisonSuivanteEstVide(string $venue): void
    {
        $next = $this->venueOfSeason($venue, $this->nextSeasonId);
        if (null !== ($next['address'] ?? null) || null !== ($next['latitude'] ?? null) || null !== ($next['longitude'] ?? null) || null !== ($next['externalRef'] ?? null)) {
            throw new RuntimeException(\sprintf('dans la saison suivante, le %s dissocié garde adresse, position ou numéro fédéral : %s', $venue, json_encode($next, \JSON_UNESCAPED_UNICODE)));
        }
        $minutes = array_values(array_filter($this->drivingMinutesFrom((string) $next['id'], $this->nextSeasonId), static fn (?int $value): bool => null !== $value));
        if ([] !== $minutes) {
            throw new RuntimeException(\sprintf('dans la saison suivante, le %s dissocié garde des temps de trajet : %s', $venue, json_encode($minutes)));
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        $this->releaseDevClock($this->smallClubToken);
        $this->teardownSmallClub();
    }

    /**
     * Les coachs d'une saison, lus comme l'écran les lit : `GET /api/coaches` dans cette saison (`X-Season-Id`).
     *
     * @return list<array<mixed>>
     */
    private function coachesOfSeason(string $seasonId): array
    {
        $listed = $this->apiGet('coaches', $this->smallClubToken, ['X-Season-Id' => $seasonId]);
        if (200 !== $listed['status']) {
            throw new RuntimeException(\sprintf('lire les coachs de la saison %s a répondu %d', $seasonId, $listed['status']));
        }

        return array_values(array_filter(\is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [], 'is_array'));
    }

    /**
     * `PUT /api/coaches/{id}` dans la saison nommée : la fiche renvoyée telle que l'écran l'a lue, champs donnés remplacés.
     *
     * @param array<mixed>          $coach
     * @param array<string, string> $changes
     */
    private function putCoach(array $coach, string $seasonId, array $changes): void
    {
        $body = array_merge([
            'firstName' => $coach['firstName'] ?? '',
            'lastName' => $coach['lastName'] ?? '',
            'email' => $coach['email'] ?? null,
            'phone' => $coach['phone'] ?? null,
        ], $changes);
        $updated = $this->apiPut(\sprintf('coaches/%s', (string) $coach['id']), $body, $this->smallClubToken, ['X-Season-Id' => $seasonId]);
        if (200 !== $updated['status']) {
            throw new RuntimeException(\sprintf('corriger le coach %s a répondu %d (200 attendu) : %s', (string) ($coach['firstName'] ?? ''), $updated['status'], json_encode($updated['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    private function seasonNamed(string $season): string
    {
        return 'saison suivante' === $season ? $this->nextSeasonId : $this->currentSeasonId;
    }

    /**
     * Le coach d'une saison, lu comme l'écran le lit : `GET /api/coaches` dans cette saison (`X-Season-Id`).
     *
     * @return array<mixed>
     */
    private function coachOfSeason(string $firstName, string $seasonId): array
    {
        $listed = $this->apiGet('coaches', $this->smallClubToken, ['X-Season-Id' => $seasonId]);
        $members = \is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [];
        foreach ($members as $member) {
            if (\is_array($member) && ($member['firstName'] ?? null) === $firstName && \is_string($member['id'] ?? null)) {
                return $member;
            }
        }

        throw new RuntimeException(\sprintf('aucun coach « %s » dans la saison %s (HTTP %d)', $firstName, $seasonId, $listed['status']));
    }

    /**
     * Le gymnase d'une saison, lu comme l'écran le lit : `GET /api/venues` dans cette saison (`X-Season-Id`).
     *
     * @return array<mixed>
     */
    private function venueOfSeason(string $name, string $seasonId): array
    {
        $listed = $this->apiGet('venues', $this->smallClubToken, ['X-Season-Id' => $seasonId]);
        $members = \is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [];
        foreach ($members as $member) {
            if (\is_array($member) && ($member['name'] ?? null) === $name && \is_string($member['id'] ?? null)) {
                return $member;
            }
        }

        throw new RuntimeException(\sprintf('aucun gymnase « %s » dans la saison %s (HTTP %d)', $name, $seasonId, $listed['status']));
    }

    /**
     * Les minutes en voiture des trajets d'un gymnase, lues comme la fenêtre des trajets les lit dans cette saison.
     *
     * @return list<int|null>
     */
    private function drivingMinutesFrom(string $venueId, string $seasonId): array
    {
        // Comme l'écran (`wizard/api.ts::listVenueTravelTimes`) : la saison voyage par l'en-tête seul.
        $listed = $this->apiGet('venue_travel_times', $this->smallClubToken, ['X-Season-Id' => $seasonId]);
        $members = \is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [];
        $minutes = [];
        foreach ($members as $member) {
            if (\is_array($member) && \in_array($venueId, [$member['venueAId'] ?? null, $member['venueBId'] ?? null], true)) {
                $minutes[] = \is_int($member['drivingMinutes'] ?? null) ? $member['drivingMinutes'] : null;
            }
        }

        return $minutes;
    }

    /**
     * Le trajet entre deux gymnases d'une saison, lu comme la fenêtre des trajets le lit dans cette saison
     * (`GET /api/venue_travel_times`, `X-Season-Id`). Le couple servi est rangé selon les identifiants des gymnases
     * DE CETTE SAISON (plus petit d'abord) : une ligne rangée autrement, ou nommant un gymnase d'une autre saison,
     * n'est pas trouvée.
     *
     * @return array{id: mixed, venueAId: string, venueBId: string, drivingMinutes: mixed}
     */
    private function travelTimeOfSeason(string $a, string $b, string $seasonId): array
    {
        $ids = [(string) $this->venueOfSeason($a, $seasonId)['id'], (string) $this->venueOfSeason($b, $seasonId)['id']];
        sort($ids, \SORT_STRING);
        $listed = $this->apiGet('venue_travel_times', $this->smallClubToken, ['X-Season-Id' => $seasonId]);
        $members = \is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [];
        $matches = array_values(array_filter($members, static fn (mixed $member): bool => \is_array($member) && [$member['venueAId'] ?? null, $member['venueBId'] ?? null] === $ids));
        // Une seule valeur par couple : deux lignes servies pour la même paire seraient une recopie.
        if (1 === \count($matches) && \is_array($matches[0])) {
            return ['id' => $matches[0]['id'] ?? null, 'venueAId' => $ids[0], 'venueBId' => $ids[1], 'drivingMinutes' => $matches[0]['drivingMinutes'] ?? null];
        }

        throw new RuntimeException(\sprintf('%d trajet(s) %s – %s rangé(s) %s dans la saison %s, un seul attendu (HTTP %d) : %s', \count($matches), $a, $b, json_encode($ids), $seasonId, $listed['status'], json_encode($members, \JSON_UNESCAPED_UNICODE)));
    }

    /** @return array<string, mixed> le réglage du trajet d'une saison, tel que l'encart de cette saison le lit */
    private function travelRuleOfSeason(string $seasonId): array
    {
        $read = $this->apiGet('venue_travel_rule_settings/travelTime?schedulePlanId=' . $this->seasonPlanIdFor($this->smallClubToken, ['X-Season-Id' => $seasonId]), $this->smallClubToken, ['X-Season-Id' => $seasonId]);
        if (200 !== $read['status']) {
            throw new RuntimeException(\sprintf('lire le réglage du trajet de la saison %s a répondu %d (200 attendu)', $seasonId, $read['status']));
        }

        return $read['json'];
    }

    /**
     * L'équipe d'une saison, lue comme l'étape Équipes la lit : `GET /api/teams` dans cette saison (`X-Season-Id`).
     *
     * @return array<mixed>
     */
    private function teamOfSeason(string $name, string $seasonId): array
    {
        $listed = $this->apiGet('teams', $this->smallClubToken, ['X-Season-Id' => $seasonId]);
        $members = \is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [];
        foreach ($members as $member) {
            if (\is_array($member) && ($member['name'] ?? null) === $name && \is_string($member['id'] ?? null)) {
                return $member;
            }
        }

        throw new RuntimeException(\sprintf('aucune équipe « %s » dans la saison %s (HTTP %d)', $name, $seasonId, $listed['status']));
    }

    /**
     * Modifie une équipe de la saison en cours comme l'étape Équipes : sa fiche relue, les champs changés, renvoyée.
     *
     * @param array<string, mixed> $changes
     */
    private function putTeam(string $team, array $changes): void
    {
        $id = $this->smallClubTeamIds[$team];
        $current = $this->apiGet(\sprintf('teams/%s', $id), $this->smallClubToken);
        $this->expectStatus($current, [200], \sprintf('la lecture des %s', $team));
        $this->expectStatus($this->apiPut(\sprintf('teams/%s', $id), [...$current['json'], ...$changes], $this->smallClubToken), [200], \sprintf('la modification des %s', $team));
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

    /** @return array<string, int> libellé → nombre de lignes de la saison */
    private function structureOf(string $seasonId): array
    {
        $counts = [];
        foreach (self::STRUCTURE as $label => $table) {
            $counts[$label] = (int) $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM "%s" WHERE season_id=\'%s\'', $table, $seasonId), admin: true);
        }

        return $counts;
    }
}
