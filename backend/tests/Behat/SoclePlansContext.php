<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use App\Plans\LoadFeasibility;
use App\Service\SocleGuard;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * Chaque planning vit dans sa bulle (ADR-0008), sur la stack qui tourne.
 *
 * Prouve : valider le planning de saison (régénéré puis validé, sans jeton ; ou « Valider ces modifications ») annonce
 * ce qui change (`GET /api/schedules/{id}/validate-impact`, `GET /api/schedule_plans/{id}/pending-impact`) et ne
 * supprime aucun planning de période, à venir ou commencé ; une règle ajoutée au planning de saison ne part pas avec la
 * génération d'une période déjà née (sa ligne y arrive décochée, chantier « bulle » PR 1), elle part avec celle d'une
 * fermeture née ensuite ; une doléance reçue avant porte la mention ; une équipe ou un gymnase créé après la naissance
 * de vacances y arrive décoché et n'y reçoit aucune séance, coché dans une fermeture née ensuite (décor : petit club
 * jetable, palier 60 s) ; un nom, un verrou ne s'annoncent pas, une séance déplacée s'annonce sans être du froid (club
 * de démonstration pour les gestes sans génération, remis en place en fin de scénario) ;
 * le retravailler (lot 5, PR 5) ne détruit rien, garde ce qui attend la validation, et l'état « en
 * attente » (`GET /api/schedule_plans/{id}/pending-changes`) le dit ; revenir au planning en vigueur
 * (« Charger » la version en vigueur) abandonne les modifications ; des vacances nées pendant des
 * modifications prennent la grille en vigueur ; aucun planning de période ne naît sans socle jamais
 * validé (`SocleGuard::assertSeasonPlanChosen`, décor : un petit club neuf). Lot 6, PR 8b : une règle modifiée, éteinte
 * ou supprimée dans des vacances, par la liste des règles de leur plan (`GET /api/constraints?schedulePlanId=`), ne
 * touche ni le planning de saison ni d'autres vacances, et part ainsi avec leur génération ; une règle datée d'une
 * fermeture découpée, modifiée depuis une semaine, change pour la fermeture entière. Lot 6, PR 8b2 : « Reprendre les
 * règles du planning de saison » (`POST /api/schedule_plans/{id}/retake-season-rules`) remet les règles et les passerelles
 * de février à l'état validé du planning de saison, garde sa règle datée, ne touche ni Pâques ni le planning de saison.
 * Lot 6, PR 8d : décocher une équipe d'un planning (`GET /api/plan_teams/{id}/uncheck-impact`, puis `PUT`) retire ses
 * réservations et sa séance verrouillée de ce planning, endort ses règles, sa passerelle et son groupe, qui reviennent
 * recochée ; l'autre planning ne bouge pas.
 *
 * Décor : club de démonstration. Chaque scénario forge SES deux plannings de période — un à venir
 * (par le vrai geste « Adapter », POST /schedule_plans) et un déjà commencé (semé en base : l'API
 * refuse une fenêtre passée) — puis restaure le pointeur du socle et retire ce qu'il a créé, quoi
 * qu'il arrive. Le geste « valider » ne détruit que lorsqu'il DÉPLACE la base : on dépointe le socle
 * en silence avant de re-valider la même version, exactement le cas « pointeur NULL » que la garde
 * destructive n'exempte pas.
 */
final class SoclePlansContext extends BaseContext
{
    use PlanCheckboxTrait;
    use SmallClubFixtureTrait;

    private const string USER_EMAIL = 'dev-bccl@amateo.local';

    /**
     * La famille de la ligne « séances déplacées » de l'annonce (`changes`), pour information seulement : elle porte
     * toujours `cold: false`. Nom choisi par le test (contrat de la PR 6) ; un renommage côté code est mécanique.
     */
    private const string MOVED_SESSIONS = 'ScheduleSlotTemplate';

    /**
     * Lot 6, PR 8d (ligne 53 du plan, annexe 2 C1, C4) : l'annonce « décocher » attendue, par ligne `clé => nombre|effet`
     * (`GET /api/plan_teams/{id}/uncheck-impact`). Le groupe de trois (`plan_team_group_left`, « elle sort du groupe ») se
     * prouve plus bas : `PlanLinesApiTest::testInAGroupOfThreeSheLeavesTheGroupAndOnlyHerShareOfItsReservationGoes`.
     */
    private const array UNCHECK_ANNOUNCEMENTS = [
        '1 créneau réservé et 1 séance verrouillée retirés, 1 règle et 1 passerelle en sommeil' => [
            'plan_team_link' => '1|dormant', 'plan_team_locked_session' => '1|removed', 'plan_team_reservation' => '1|removed', 'plan_team_rule' => '1|dormant',
        ],
        '1 créneau réservé et 1 réservation de groupe retirés, 1 règle, 1 passerelle et 1 groupe en sommeil' => [
            'plan_team_group' => '1|dormant', 'plan_team_group_reservation' => '1|removed', 'plan_team_link' => '1|dormant', 'plan_team_reservation' => '1|removed', 'plan_team_rule' => '1|dormant',
        ],
    ];

    /** Lot 6, PR 4 (ligne 17 du plan) : l'objet dont la dernière étape a touché la case, `team|<id>` ou `venue|<id>`. */
    private string $checkboxObject = '';

    private string $token = '';

    private string $clubId = '';

    private string $seasonId = '';

    /** Version que le socle pointait à l'entrée du scénario (à restaurer). */
    private string $chosenAtEntry = '';

    /** Planning de période à venir, né du vrai geste « Adapter » (destiné à disparaître). */
    private string $futureEntryId = '';

    private string $futurePlanId = '';

    /** Planning de période déjà commencé, semé en base (destiné à subsister). */
    private string $startedEntryId = '';

    private string $startedPlanId = '';

    /** Collecte de doléances sur des vacances à venir (Q8bis : détruite par la bascule du socle). */
    private string $collecteEntryId = '';

    private string $collecteCampaignId = '';

    private string $collecteWishId = '';

    /** Entrée de la période dont on tente l'ouverture sans socle (scénario refus). */
    private string $refusedEntryId = '';

    /** Vacances à venir adaptées sur la grille du socle (scénario des deux grilles). */
    private string $holidayEntryId = '';

    private string $holidayPlanId = '';

    /** Créneau ajouté à la grille du socle par le scénario, retiré en fin. */
    private string $addedSocleSlotId = '';

    private int $refusedStatus = 0;

    private string $refusedError = '';

    /** La copie de travail née de « Retravailler ». */
    private string $workCopyId = '';

    /** Créneau ajouté à la grille du socle sans valider (scénario des deux grilles), retiré en fin. */
    private string $pendingSocleSlotId = '';

    private string $pendingSocleSlot = '';

    /**
     * Le lien de coach principal changé sans valider : la ligne d'origine (id|équipe|coach|saison|créée le), et le lien
     * posé à sa place. Le nettoyage remet la ligne d'origine, sous son identifiant : la copie en vigueur la cite.
     */
    private string $originalMainLink = '';

    private string $replacingMainLinkId = '';

    private string $replacingCoachId = '';

    /** Le planning de période du scénario de la bulle et sa version (née avant la règle). */
    private string $periodPlanId = '';

    private string $periodVersionId = '';

    /** Le plan de période dont la prochaine étape « sa génération » parle : celui du scénario, puis la fermeture née ensuite. */
    private string $currentPeriodPlanId = '';

    /** La règle « pas le vendredi » ajoutée au planning de saison. */
    private string $fridayRuleId = '';

    /** La règle « SM1 pas avant 20:30 » du planning de saison (bulle, PR 3b, ligne 22 du plan). */
    private string $sm1RuleId = '';

    /** Les vacances de février du scénario des objets créés après coup, et l'objet créé : `team|<id>` ou `venue|<id>`. */
    private string $februaryPlanId = '';

    /** Lot 6, PR 8b (ligne 31 du plan) : les vacances de Pâques, nées avec février. */
    private string $easterPlanId = '';

    /** Lot 6, PR 8b (annexe de la v4, point 3) : les plans des deux semaines de la fermeture découpée. */
    private string $firstWeekPlanId = '';

    private string $secondWeekPlanId = '';

    /** L'entrée de la fermeture découpée, qui porte la règle datée. */
    private string $splitClosureEntryId = '';

    private string $createdObject = '';

    /** La règle « U17M1 pas le mercredi », ajoutée au planning de saison après la naissance de février. */
    private string $u17RuleId = '';

    /** La fermeture du Gymnase Nord, règle datée sur l'entrée de février. */
    private string $nordClosureRuleId = '';

    private string $februaryEntryId = '';

    /** @var array<string, string> lot 11, C5 : « A ↔ B » → id de la passerelle créée dans la structure */
    private array $retakeLinkIds = [];

    /** @var array<string, mixed> les règles et les passerelles de Pâques et du planning de saison, relevées avant la reprise */
    private array $beforeRetake = [];

    /** @var array<mixed> la dernière annonce lue (`GET /api/schedules/{id}/validate-impact`) */
    private array $impact = [];

    /** @var array{status: int, json: array<mixed>} la réponse à « Charger » le planning de saison en vigueur */
    private array $reloadInForce = ['status' => 0, 'json' => []];

    /** L'équipe renommée par le scénario et son nom d'avant (remis en fin). */
    private string $renamedTeamId = '';

    private string $renamedTeamName = '';

    /** Le groupe mutualisé renommé et son libellé d'avant (remis en fin). */
    private string $renamedGroupId = '';

    private string $renamedGroupLabel = '';

    /** La séance déplacée ou verrouillée, et sa place d'avant : `gymnase|jour|heure|verrou|origine` (remise en fin). */
    private string $touchedSessionId = '';

    private string $touchedSessionBefore = '';

    /** Lot 12, PR 2 : la marque du planning de saison du club de démonstration à l'entrée (`null` ou l'instant), remise en fin. */
    private string $seasonMarkAtEntry = '';

    /** Lot 12, PR 2 (ligne 7 du plan) : le lien de coach adjoint posé par le scénario, retiré en fin. */
    private string $assistantLinkId = '';

    /** Lot 6, PR 8d (ligne 53 du plan) : la règle « U17F1 pas avant 19:30 » du planning de saison (l'origine de sa copie de février). */
    private string $u17fRuleId = '';

    /** Le groupe de « U17F1 » dans le planning où on la décoche, et ses autres membres (`''`, `[]` sans groupe). */
    private string $u17fGroupId = '';

    /** @var list<string> */
    private array $u17fGroupPartnerIds = [];

    /** La dernière version générée du planning où on décoche « U17F1 ». */
    private string $u17fVersionId = '';

    /** Le jeton de l'annonce lue avant de décocher (E4 : un retrait n'a lieu que sur l'alerte vue), `''` si l'annonce n'en sert pas. */
    private string $u17fConfirmToken = '';

    #[Given('le club de démonstration, connecté, dont le planning de saison est en vigueur')]
    public function leClubConnecteAvecSocleEnVigueur(): void
    {
        $this->token = $this->mintToken(self::USER_EMAIL);

        $me = $this->apiGet('me', $this->token);
        $club = $me['json']['club'] ?? null;
        $clubId = \is_array($club) ? ($club['id'] ?? null) : null;
        if (!\is_string($clubId) || '' === $clubId) {
            throw new RuntimeException('aucun club pour le gestionnaire de démonstration — la base est-elle seedée ?');
        }
        $this->clubId = $clubId;

        $this->seasonId = $this->dbalScalar(
            \sprintf('SELECT season_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->clubId),
            admin: true,
        );
        if ('' === $this->seasonId) {
            throw new RuntimeException('aucun planning de saison — la base est-elle seedée ?');
        }

        // Ouvrir un planning de période exige le socle en vigueur : s'il ne pointe rien, on pose la
        // version COMPLETED la plus fraîche le temps du scénario (restaurée en fin).
        $this->chosenAtEntry = $this->dbalScalar(
            \sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->clubId),
            admin: true,
        );
        if ('' === $this->chosenAtEntry) {
            $this->chosenAtEntry = $this->freshestCompletedSeasonVersion();
            if ('' === $this->chosenAtEntry) {
                throw new RuntimeException('aucun planning de saison COMPLETED — la base est-elle seedée ?');
            }
            $this->pointSocleTo($this->chosenAtEntry);
        }
        // Lot 12, PR 2 : une écriture de structure marque le planning de saison généré ; la marque d'entrée revient en fin.
        $this->seasonMarkAtEntry = $this->dbalScalar(
            \sprintf('SELECT COALESCE(structure_changed_at::text, \'null\') AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' AND season_id=\'%s\'', $this->clubId, $this->seasonId),
            admin: true,
        );
    }

    /**
     * Lot 12, PR 2 (ligne 7 du plan) : un planning de période à venir, ouvert par « Adapter », jamais généré ; témoin :
     * il n'a aucune version, et ni lui ni le planning de saison ne sont « à revoir » avant le geste.
     */
    #[Given('un planning de période à venir, jamais généré, et rien n\'est à revoir')]
    public function unPlanningAVenirJamaisGenere(): void
    {
        $start = date('Y-m-d', (int) strtotime('next monday +105 days'));
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period', 'periodType' => 'closure', 'title' => 'Fermeture à venir, jamais générée (marque)',
            'startDate' => $start, 'endDate' => date('Y-m-d', (int) strtotime($start . ' +4 days')),
        ], $this->token);
        $this->futureEntryId = $this->idOf($entry, 'période à venir');
        $this->futurePlanId = $this->idOf($this->apiPost('schedule_plans', ['calendarEntryId' => $this->futureEntryId], $this->token), 'planning de période à venir');
        if ('0' !== $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule WHERE schedule_plan_id=\'%s\'', $this->futurePlanId), admin: true)) {
            throw new RuntimeException('témoin : le planning de période à venir ne devrait avoir aucune version');
        }
        $this->dbalExec(\sprintf('UPDATE schedule_plan SET structure_changed_at = NULL WHERE id IN (\'%s\', \'%s\')', $this->soclePlanId(), $this->futurePlanId), admin: true);
    }

    /** Lot 12, PR 2 (ligne 7 du plan) : un adjoint ajouté à une équipe — un coach du club qui ne l'entraîne pas encore. */
    #[When('un coach adjoint est ajouté à une équipe')]
    public function unCoachAdjointEstAjoute(): void
    {
        $pair = $this->dbalScalar(
            \sprintf(
                'SELECT t.id || \'|\' || c.id AS behatval FROM team t JOIN coach c ON c.club_id = t.club_id AND c.season_id = t.season_id'
                . ' WHERE t.club_id = \'%s\' AND t.season_id = \'%s\' AND NOT EXISTS (SELECT 1 FROM team_coach x WHERE x.team_id = t.id AND x.coach_id = c.id) ORDER BY t.id, c.id LIMIT 1',
                $this->clubId,
                $this->seasonId,
            ),
            admin: true,
        );
        $parts = explode('|', $pair);
        if (2 !== \count($parts)) {
            throw new RuntimeException('aucune équipe et aucun coach libres pour un adjoint — la base est-elle seedée ?');
        }
        $this->assistantLinkId = $this->idOf($this->apiPost('team_coaches', ['teamId' => $parts[0], 'coachId' => $parts[1], 'role' => 'ASSISTANT'], $this->token), 'coach adjoint');
    }

    #[Then('/^le planning de saison (?P<verdict>est|n\'est pas) à revoir$/u')]
    public function lePlanningDeSaisonDuClubEstARevoir(string $verdict): void
    {
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->soclePlanId()), $this->token);
        if (('est' === $verdict) !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('le planning de saison, généré, %s à revoir (HTTP %d, structureChanged = %s)', 'est' === $verdict ? 'devrait être' : 'ne devrait pas être', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    #[Then('le planning de période à venir, jamais généré, n\'est pas à revoir')]
    public function lePlanningAVenirJamaisGenereNEstPasARevoir(): void
    {
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->futurePlanId), $this->token);
        if (200 !== $plan['status'] || false !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('une période jamais générée n\'est jamais marquée (HTTP %d, structureChanged = %s)', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    #[Given('un planning de période à venir et un planning de période déjà commencé')]
    public function unPlanAVenirEtUnPlanCommence(): void
    {
        // À VENIR : le vrai geste « Adapter » sur une fermeture d'une semaine pleine (lun→ven = un
        // seul segment, accepté « d'un bloc »), bien au-delà des fenêtres seedées.
        $start = date('Y-m-d', (int) strtotime('next monday +105 days'));
        $end = date('Y-m-d', (int) strtotime($start . ' +4 days'));
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period',
            'periodType' => 'closure',
            'title' => 'Fermeture à venir (fonctionnel socle)',
            'startDate' => $start,
            'endDate' => $end,
        ], $this->token);
        $this->futureEntryId = $this->idOf($entry, 'période à venir');

        $plan = $this->apiPost('schedule_plans', ['calendarEntryId' => $this->futureEntryId], $this->token);
        $this->futurePlanId = $this->idOf($plan, 'planning de période à venir');

        // DÉJÀ COMMENCÉ : semé en base (l'API refuse une fenêtre passée). Fenêtre à cheval sur
        // aujourd'hui → date de début ≤ aujourd'hui, donc hors du critère « à venir ».
        $this->startedEntryId = $this->uuid();
        $this->startedPlanId = $this->uuid();
        $startedStart = date('Y-m-d', (int) strtotime('-3 days'));
        $startedEnd = date('Y-m-d', (int) strtotime('+3 days'));
        $this->dbalExec(
            \sprintf(
                'INSERT INTO calendar_entry (id, created_at, updated_at, club_id, season_id, kind, title, start_date, end_date, is_disruptive, period_type, status)'
                . ' VALUES (\'%s\', now(), now(), \'%s\', \'%s\', \'period\', \'Fermeture déjà commencée (fonctionnel socle)\', \'%s\', \'%s\', false, \'closure\', \'active\')',
                $this->startedEntryId,
                $this->clubId,
                $this->seasonId,
                $startedStart,
                $startedEnd,
            ),
            admin: true,
        );
        $this->dbalExec(
            \sprintf(
                'INSERT INTO schedule_plan (id, created_at, updated_at, club_id, season_id, type, name, start_date, end_date, calendar_entry_id)'
                . ' VALUES (\'%s\', now(), now(), \'%s\', \'%s\', \'CLOSURE\', \'Fermeture déjà commencée (fonctionnel socle)\', \'%s\', \'%s\', \'%s\')',
                $this->startedPlanId,
                $this->clubId,
                $this->seasonId,
                $startedStart,
                $startedEnd,
                $this->startedEntryId,
            ),
            admin: true,
        );
    }

    #[Given('une collecte de doléances ouverte sur des vacances à venir')]
    public function uneCollecteSurVacancesAVenir(): void
    {
        // Vacances À VENIR, adaptées par le vrai geste « Adapter » → un plan de période qui entre
        // dans la bascule du socle (`findWithPlanNotStarted`). Fenêtre bien au-delà des seeds et
        // des autres scénarios (qui utilisent +105/+112 jours).
        $start = date('Y-m-d', (int) strtotime('next monday +126 days'));
        $end = date('Y-m-d', (int) strtotime($start . ' +11 days'));
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period',
            'periodType' => 'holiday',
            'title' => 'Vacances à venir (collecte fonctionnel)',
            'startDate' => $start,
            'endDate' => $end,
        ], $this->token);
        $this->collecteEntryId = $this->idOf($entry, 'vacances à venir');

        $plan = $this->apiPost('schedule_plans', ['calendarEntryId' => $this->collecteEntryId], $this->token);
        $this->idOf($plan, 'planning des vacances à venir'); // overlay futur → entre dans la bascule

        // Collecte + une doléance, semées en base, ancrées à la MÈRE des vacances (coach facultatif).
        $this->collecteCampaignId = $this->uuid();
        $this->collecteWishId = $this->uuid();
        $this->dbalExec(
            \sprintf(
                'INSERT INTO coach_wish_campaign (id, version, created_at, updated_at, club_id, season_id, calendar_entry_id, deadline, weeks, team_ids)'
                . ' VALUES (\'%s\', 1, now(), now(), \'%s\', \'%s\', \'%s\', \'%s\', \'[]\', \'[]\')',
                $this->collecteCampaignId,
                $this->clubId,
                $this->seasonId,
                $this->collecteEntryId,
                $end,
            ),
            admin: true,
        );
        // Reçue une minute avant : la date du froid validé est à la seconde, et « Valider ces modifications » suit la
        // doléance de moins d'une seconde — une réponse de la même seconde ne serait pas « avant ».
        $this->dbalExec(
            \sprintf(
                'INSERT INTO coach_wish (id, version, created_at, updated_at, club_id, season_id, calendar_entry_id, week_start, team_id, slots_wanted, unavailable_days)'
                . ' VALUES (\'%s\', 1, now() - interval \'1 minute\', now() - interval \'1 minute\',\'%s\', \'%s\', \'%s\', \'%s\', \'%s\', 2, \'[]\')',
                $this->collecteWishId,
                $this->clubId,
                $this->seasonId,
                $this->collecteEntryId,
                $start,
                // Une équipe du club : la doléance désigne une équipe qui existe (clé `(team_id, club_id)`).
                $this->dbalScalar(\sprintf('SELECT id AS behatval FROM team WHERE club_id=\'%s\' AND season_id=\'%s\' ORDER BY id LIMIT 1', $this->clubId, $this->seasonId), admin: true),
            ),
            admin: true,
        );
    }

    #[Given('un petit club dont le planning de saison est en vigueur')]
    public function unPetitClubDontLeSocleEstEnVigueur(): void
    {
        $this->buildSmallClub();
        $this->chosenAtEntry = $this->generateAndValidateSmallClubSocle();
        $this->token = $this->smallClubToken;
        $this->clubId = $this->smallClubId;
        $this->seasonId = $this->dbalScalar(
            \sprintf('SELECT season_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->clubId),
            admin: true,
        );
        if (!$this->smallClubSocleIsChosen($this->chosenAtEntry)) {
            throw new RuntimeException('témoin : le planning de saison du petit club devrait être en vigueur');
        }
    }

    #[Given('/^le planning (?P<periode>de vacances à venir|d\'une fermeture commencée), préparé avec une version$/u')]
    public function lePlanningDePeriodePrepareAvecUneVersion(string $periode): void
    {
        $holiday = 'de vacances à venir' === $periode;
        $start = $this->smallClubFutureMonday($holiday ? 35 : 91, $holiday ? 5 : 4);
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period',
            'periodType' => $holiday ? 'holiday' : 'closure',
            'title' => $holiday ? 'Vacances à venir (bulle)' : 'Fermeture commencée (bulle)',
            'startDate' => $start,
            'endDate' => date('Y-m-d', (int) strtotime($start . ' +4 days')),
        ], $this->token);
        $this->periodPlanId = $this->openSmallClubPeriodPlan($this->idOf($entry, 'période du scénario'));
        $this->currentPeriodPlanId = $this->periodPlanId;
        // Une version, sans solve : la transcription du planning de saison en vigueur.
        $this->periodVersionId = $this->transcribeSmallClubSocleToPlan($this->periodPlanId);
        if (!$holiday) {
            // Pointage : l'API refuse une fenêtre passée ; la fermeture, née à venir, a commencé hier.
            $today = date('Y-m-d');
            $startedOn = date('Y-m-d', (int) strtotime($today . ' -1 day'));
            $endsOn = date('Y-m-d', (int) strtotime($today . ' +4 days'));
            $this->dbalExec(\sprintf('UPDATE calendar_entry SET start_date=\'%s\', end_date=\'%s\' WHERE id=(SELECT calendar_entry_id FROM schedule_plan WHERE id=\'%s\')', $startedOn, $endsOn, $this->periodPlanId), admin: true);
            $this->dbalExec(\sprintf('UPDATE schedule_plan SET start_date=\'%s 00:00:00+00\', end_date=\'%s 00:00:00+00\' WHERE id=\'%s\'', $startedOn, $endsOn, $this->periodPlanId), admin: true);
        }
    }

    #[Given('la règle « pas le vendredi » pour tout le club ajoutée au planning de saison')]
    public function laReglePasLeVendrediAjouteeAuPlanningDeSaison(): void
    {
        $rule = $this->apiPost('constraints', [
            'name' => 'Pas le vendredi (bulle)', 'scope' => 'CLUB', 'family' => 'DAY', 'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [5]], 'isActive' => true,
        ], $this->token);
        $this->fridayRuleId = $this->idOf($rule, 'règle « pas le vendredi »');
    }

    /** Les deux voies de la validation : régénérer puis valider (sans jeton), ou valider ces modifications sans régénérer. */
    #[When('/^(?P<voie>je régénère puis je valide|je valide ces modifications)$/u')]
    public function jeValideLePlanningDeSaison(string $voie): void
    {
        if ('je régénère puis je valide' === $voie) {
            $regenerated = $this->generateSmallClubSeason();
            $this->impact = $this->validateImpactOf($regenerated);
            $this->confirmValidationOf($regenerated);

            return;
        }
        $impact = $this->apiGet(\sprintf('schedule_plans/%s/pending-impact', $this->soclePlanId()), $this->token);
        if (200 !== $impact['status'] || !\is_string($impact['json']['changesToken'] ?? null)) {
            throw new RuntimeException(\sprintf('l\'annonce de « Valider ces modifications » a répondu %d, sans jeton ?', $impact['status']));
        }
        $this->impact = $impact['json'];
        $applied = $this->apiPost(\sprintf('schedule_plans/%s/apply-pending-changes', $this->soclePlanId()), ['confirmChanges' => $this->impact['changesToken']], $this->token);
        if (200 !== $applied['status']) {
            throw new RuntimeException(\sprintf('valider ces modifications a répondu %d (200 attendu) — corps : %s', $applied['status'], json_encode($applied['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /**
     * La règle est la seule ligne de froid annoncée (sa ligne de plan, quand la copie en porte une, comptée avec elle) ;
     * seules les séances déplacées d'une régénération s'annoncent en plus, sans être du froid. L'annonce ne porte plus
     * aucune liste de plannings supprimés ni de plannings ou doléances gardés.
     */
    #[Then('l\'annonce dit que 1 règle change et ne nomme aucun planning de période')]
    public function lAnnonceDitQueUneRegleChange(): void
    {
        $cold = [];
        foreach ($this->impactLines() as $line) {
            if (true === $line['cold']) {
                $cold[(string) $line['family']] = $line['count'];
            } elseif (self::MOVED_SESSIONS !== $line['family'] || false !== $line['cold']) {
                throw new RuntimeException(\sprintf('seules les séances déplacées s\'annoncent sans être du froid ; ligne lue : %s', json_encode($line, \JSON_UNESCAPED_UNICODE)));
            }
        }
        unset($cold['PlanConstraint']);
        if (['Constraint' => 1] !== $cold) {
            throw new RuntimeException(\sprintf('l\'annonce devrait dire que 1 règle change ; lu : %s', json_encode($this->impact['changes'] ?? null, \JSON_UNESCAPED_UNICODE)));
        }
        foreach (['destroyedPeriodPlans', 'keptPeriodPlans', 'keptWishes'] as $retired) {
            if (\array_key_exists($retired, $this->impact)) {
                throw new RuntimeException(\sprintf('l\'annonce ne nomme plus aucun planning de période : « %s » servi (%s)', $retired, json_encode($this->impact[$retired], \JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    #[Then('le planning de période subsiste, avec sa version')]
    public function lePlanningDePeriodeSubsiste(): void
    {
        $plan = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_plan WHERE id=\'%s\'', $this->periodPlanId), admin: true);
        $version = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule WHERE id=\'%s\' AND schedule_plan_id=\'%s\'', $this->periodVersionId, $this->periodPlanId), admin: true);
        if ('1' !== $plan || '1' !== $version) {
            throw new RuntimeException(\sprintf('valider le planning de saison ne supprime aucun planning de période : plan %s, version %s (1 et 1 attendus)', $plan, $version));
        }
    }

    /**
     * Une version du plan de période courant, générée maintenant. « respecte » : la règle part au moteur avec la demande
     * (lue dans la demande enregistrée de la version). « ignore » : elle n'y part pas. Témoin : la version a des séances.
     */
    #[Then('/^sa génération (?P<verdict>ignore|respecte) « pas le vendredi »$/u')]
    public function saGenerationRespecteOuIgnore(string $verdict): void
    {
        $version = $this->generateSmallClubPeriodVersion($this->currentPeriodPlanId);
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la génération du planning de période n\'a pas abouti (statut « %s »)', $version['status']));
        }
        $total = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\'', $version['id']), admin: true);
        if ('0' === $total) {
            throw new RuntimeException('la version du planning de période est vide : le verdict ne prouverait rien');
        }
        $sent = '1' === $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM schedule WHERE id=\'%s\' AND snapshot_data::text LIKE \'%%%s%%\'', $version['id'], $this->fridayRuleId),
            admin: true,
        );
        if ('ignore' === $verdict && $sent) {
            throw new RuntimeException('la règle « pas le vendredi », ajoutée au planning de saison après la naissance de la période, est partie au moteur avec sa demande');
        }
        if ('respecte' === $verdict && !$sent) {
            throw new RuntimeException('la règle « pas le vendredi » n\'est pas partie au moteur avec la demande de la période née après elle');
        }
    }

    /**
     * Bulle, PR 3b (ligne 22 du plan) : une règle d'équipe « SM1 pas avant 20:30 », souhaitée, rendue en vigueur par
     * « Valider ces modifications », puis une fermeture de février née d'elle (le geste « Adapter »). Souhaitée : élargie
     * à tout le club, une règle dure ne laisserait que les créneaux de 21:00, trop peu pour les séances du club.
     */
    #[Given('/^« SM1 pas avant 20:30 » dans le planning de saison en vigueur et une fermeture de février créée$/u')]
    public function sm1PasAvant2030EnVigueurEtUneFermetureDeFevrier(): void
    {
        $rule = $this->apiPost('constraints', [
            'name' => 'SM1 pas avant 20:30 (bulle)', 'scope' => 'TEAM', 'scopeTargetId' => $this->smallClubTeamIds['SM1'],
            'family' => 'TIME', 'ruleType' => 'PREFERRED', 'config' => ['minStartTime' => '20:30'], 'isActive' => true,
        ], $this->token);
        $this->sm1RuleId = $this->idOf($rule, 'règle « SM1 pas avant 20:30 »');
        $this->jeValideLePlanningDeSaison('je valide ces modifications');
        $start = $this->smallClubFutureMonday(35);
        $entryId = $this->createSmallClubClosureEntry($start, date('Y-m-d', (int) strtotime($start . ' +4 days')), 'Fermeture de février (bulle)');
        $this->februaryPlanId = $this->openSmallClubPeriodPlan($entryId);
        $this->currentPeriodPlanId = $this->februaryPlanId;
    }

    /** Le geste sur la règle du planning de saison, puis une version régénérée et validée (sans jeton). */
    #[When('/^(?P<geste>je passe la règle à 21:00|je supprime la règle|je l\'élargis à tout le club) dans le planning de saison, puis je régénère et je valide$/u')]
    public function jeTouchePuisJeRegenereEtJeValide(string $geste): void
    {
        $path = \sprintf('constraints/%s', $this->sm1RuleId);
        if ('je supprime la règle' === $geste) {
            $deleted = $this->apiDelete($path, $this->token);
            if (204 !== $deleted['status']) {
                throw new RuntimeException(\sprintf('supprimer la règle a répondu %d (204 attendu)', $deleted['status']));
            }
        } else {
            $current = $this->apiGet($path, $this->token)['json'];
            $changes = 'je passe la règle à 21:00' === $geste
                ? ['config' => ['minStartTime' => '21:00']]
                : ['scope' => 'CLUB', 'scopeTargetId' => null];
            $updated = $this->apiPut($path, [...$current, ...$changes], $this->token);
            if (200 !== $updated['status']) {
                throw new RuntimeException(\sprintf('« %s » a répondu %d (200 attendu) — corps : %s', $geste, $updated['status'], json_encode($updated['json'], \JSON_UNESCAPED_UNICODE)));
            }
        }
        $this->jeValideLePlanningDeSaison('je régénère puis je valide');
    }

    #[When('je crée une fermeture en avril')]
    public function jeCreeUneFermetureEnAvril(): void
    {
        $start = $this->smallClubFutureMonday(70);
        $entryId = $this->createSmallClubClosureEntry($start, date('Y-m-d', (int) strtotime($start . ' +4 days')), 'Fermeture d\'avril (bulle)');
        $this->currentPeriodPlanId = $this->openSmallClubPeriodPlan($entryId);
    }

    /**
     * Une version du plan de période nommé, générée maintenant ; le verdict se lit dans la demande enregistrée de la
     * version : les lignes émises pour la règle (son identifiant, ou ses suffixes par équipe pour une règle de tout le
     * club), leur équipe et leur heure. La règle étant souhaitée, la preuve qu'une heure saisie est honorée par le
     * moteur vit ailleurs (`une-contrainte-saisie-est-honoree.feature`) ; ici, ce qui part avec la demande de la période.
     */
    #[Then('/^(?P<plan>la génération de la fermeture de février|sa génération) (?P<verdict>respecte « SM1 pas avant (?P<heure>\d\d:\d\d) »|ne connaît pas « SM1 pas avant 20:30 »|applique « pas avant 20:30 » à toutes les équipes)$/u')]
    public function laGenerationPorteLaRegleSm1(string $plan, string $verdict, string $heure = ''): void
    {
        $planId = 'sa génération' === $plan ? $this->currentPeriodPlanId : $this->februaryPlanId;
        [$version, $rows] = $this->sm1LinesOfANewVersion($planId);
        if (str_starts_with($verdict, 'respecte')) {
            $expected = $this->smallClubTeamIds['SM1'] . '=' . $heure;
            if ($expected !== $rows) {
                throw new RuntimeException(\sprintf('la demande de la période devrait porter « SM1 pas avant %s » pour SM1 seule ; lignes émises pour la règle : « %s »', $heure, $rows));
            }

            return;
        }
        if (str_starts_with($verdict, 'ne connaît pas')) {
            if ('' !== $rows) {
                throw new RuntimeException(\sprintf('la règle supprimée avant la naissance de la période part avec sa demande : « %s »', $rows));
            }

            return;
        }
        $teams = $this->dbalScalar(
            \sprintf('SELECT string_agg((t->>\'id\') || \'=20:30\', \',\' ORDER BY t->>\'id\') AS behatval FROM schedule s, jsonb_array_elements(s.snapshot_data::jsonb->\'teams\') t WHERE s.id=\'%s\'', $version['id']),
            admin: true,
        );
        if ('' === $teams || $teams !== $rows) {
            throw new RuntimeException(\sprintf('la règle élargie avant la naissance de la période devrait s\'y appliquer à toutes ses équipes, à 20:30 ; équipes : « %s », lignes émises : « %s »', $teams, $rows));
        }
    }

    /**
     * Lot 6, PR 8b (ligne 31 du plan) : « SM1 pas avant 20:30 », souhaitée, rendue en vigueur par « Valider ces
     * modifications », puis des vacances de février et de Pâques nées d'elle. Une règle d'équipe naît éteinte dans des
     * vacances (défaut de leur nature) : le gestionnaire l'allume dans chacune, par la liste des règles du planning des
     * vacances (`GET /api/constraints?schedulePlanId=`), celle que lit leur étape Contraintes. Témoins : SM1 est cochée
     * dans les deux, et chaque copie est servie par son plan, avec son origine.
     */
    #[Given('/^« SM1 pas avant 20:30 » dans le planning de saison en vigueur, et les vacances de février et de Pâques créées, où je l\'allume$/u')]
    public function sm1PasAvant2030EnVigueurEtDesVacancesOuJeLAllume(): void
    {
        $rule = $this->apiPost('constraints', [
            'name' => 'SM1 pas avant 20:30 (bulle)', 'scope' => 'TEAM', 'scopeTargetId' => $this->smallClubTeamIds['SM1'],
            'family' => 'TIME', 'ruleType' => 'PREFERRED', 'config' => ['minStartTime' => '20:30'], 'isActive' => true,
        ], $this->token);
        $this->sm1RuleId = $this->idOf($rule, 'règle « SM1 pas avant 20:30 »');
        $this->jeValideLePlanningDeSaison('je valide ces modifications');
        $this->februaryPlanId = $this->holidayPlanBornNow('Vacances de février (bulle)', $this->smallClubFutureMonday(35, 5));
        $this->easterPlanId = $this->holidayPlanBornNow('Vacances de Pâques (bulle)', $this->smallClubFutureMonday(70, 5));
        $this->currentPeriodPlanId = $this->februaryPlanId;
        foreach (['février' => $this->februaryPlanId, 'Pâques' => $this->easterPlanId] as $label => $planId) {
            if ('true' !== $this->caseIn($planId, 'team', $this->smallClubTeamIds['SM1'])) {
                throw new RuntimeException(\sprintf('témoin : SM1 devrait être cochée dans les vacances de %s', $label));
            }
            $copy = $this->sm1CopyIn($planId);
            $lit = $this->apiPut(\sprintf('constraints/%s', $copy['id']), [...$copy, 'isActive' => true], $this->token);
            if (200 !== $lit['status']) {
                throw new RuntimeException(\sprintf('allumer la règle dans les vacances de %s a répondu %d (200 attendu) — corps : %s', $label, $lit['status'], json_encode($lit['json'], \JSON_UNESCAPED_UNICODE)));
            }
            if (true !== ($this->sm1CopyIn($planId)['isActive'] ?? null)) {
                throw new RuntimeException(\sprintf('témoin : la règle devrait être allumée dans les vacances de %s', $label));
            }
        }
    }

    /** Le geste sur la copie de février, trouvée dans la liste des règles de son planning : la modifier, la supprimer, l'éteindre. */
    #[When('/^(?P<geste>je passe la règle à 21:00|je supprime la règle|je l\'éteins) dans les vacances de février$/u')]
    public function jeToucheLaRegleDansFevrier(string $geste): void
    {
        $copy = $this->sm1CopyIn($this->februaryPlanId);
        $path = \sprintf('constraints/%s', $copy['id']);
        if ('je supprime la règle' === $geste) {
            $deleted = $this->apiDelete($path, $this->token);
            if (204 !== $deleted['status']) {
                throw new RuntimeException(\sprintf('supprimer la règle dans février a répondu %d (204 attendu)', $deleted['status']));
            }

            return;
        }
        $changes = 'je passe la règle à 21:00' === $geste ? ['config' => ['minStartTime' => '21:00']] : ['isActive' => false];
        $updated = $this->apiPut($path, [...$copy, ...$changes], $this->token);
        if (200 !== $updated['status']) {
            throw new RuntimeException(\sprintf('« %s » dans février a répondu %d (200 attendu) — corps : %s', $geste, $updated['status'], json_encode($updated['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /**
     * Une version de février, générée maintenant ; le verdict se lit dans sa demande enregistrée (les lignes émises sous
     * l'identifiant de la règle d'origine), et dans ce que la liste de février sert : la copie supprimée n'y est plus,
     * la copie éteinte y est, éteinte.
     */
    #[Then('/^la génération des vacances de février (?P<verdict>respecte « SM1 pas avant 21:00 »|ne connaît plus « SM1 pas avant 20:30 »|ignore « SM1 pas avant 20:30 »)$/u')]
    public function laGenerationDeFevrier(string $verdict): void
    {
        if (str_starts_with($verdict, 'respecte')) {
            $this->laGenerationPorteLaRegleSm1('sa génération', 'respecte « SM1 pas avant 21:00 »', '21:00');

            return;
        }
        [, $rows] = $this->sm1LinesOfANewVersion($this->februaryPlanId);
        if ('' !== $rows) {
            throw new RuntimeException(\sprintf('« %s » : la règle part encore avec la demande de février : « %s »', $verdict, $rows));
        }
        $copy = $this->sm1CopyIn($this->februaryPlanId, false);
        if (str_starts_with($verdict, 'ne connaît plus') && [] !== $copy) {
            throw new RuntimeException(\sprintf('la règle supprimée dans février y est encore servie : %s', json_encode($copy, \JSON_UNESCAPED_UNICODE)));
        }
        if (str_starts_with($verdict, 'ignore') && false !== ($copy['isActive'] ?? null)) {
            throw new RuntimeException(\sprintf('la règle éteinte dans février devrait y rester, éteinte : %s', json_encode($copy, \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Ni le planning de saison ni Pâques ne bougent : chacun sert sa règle, à 20:30, allumée. */
    #[Then('/^le planning de saison et les vacances de Pâques gardent « SM1 pas avant 20:30 », allumée$/u')]
    public function leSocleEtPaquesGardentLaRegle(): void
    {
        $seasonRule = null;
        foreach ($this->rulesOfPlan($this->soclePlanId()) as $rule) {
            if ($this->sm1RuleId === ($rule['id'] ?? null)) {
                $seasonRule = $rule;
            }
        }
        foreach (['le planning de saison' => $seasonRule, 'les vacances de Pâques' => $this->sm1CopyIn($this->easterPlanId, false)] as $where => $rule) {
            if (!\is_array($rule) || '20:30' !== ($rule['config']['minStartTime'] ?? null) || true !== ($rule['isActive'] ?? null)) {
                throw new RuntimeException(\sprintf('%s devrait garder « SM1 pas avant 20:30 », allumée ; servi : %s', $where, json_encode($rule, \JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    /**
     * Lot 6, PR 8b (annexe de la v4, point 3) : une fermeture du Mercredi de sa première semaine au Vendredi de la
     * seconde, découpée en deux semaines (deux entrées enfants, chacune née avec son plan), qui porte la règle datée
     * « SM1 pas avant 20:30 ». Une règle datée n'est pas copiée : elle vit sur l'entrée de la fermeture.
     */
    #[Given('/^une fermeture découpée en deux semaines, qui porte la règle datée « SM1 pas avant 20:30 »$/u')]
    public function uneFermetureDecoupeeQuiPorteUneRegleDatee(): void
    {
        $monday = (int) strtotime($this->smallClubFutureMonday(91, 13));
        $day = static fn (int $offset): string => date('Y-m-d', (int) strtotime(\sprintf('+%d days', $offset), $monday));
        $this->splitClosureEntryId = $this->createSmallClubClosureEntry($day(2), $day(11), 'Fermeture découpée (bulle)');
        $rule = $this->apiPost('constraints', [
            'name' => 'SM1 pas avant 20:30 (datée)', 'scope' => 'TEAM', 'scopeTargetId' => $this->smallClubTeamIds['SM1'],
            'family' => 'TIME', 'ruleType' => 'PREFERRED', 'config' => ['minStartTime' => '20:30'], 'isActive' => true,
            'calendarEntryId' => $this->splitClosureEntryId,
        ], $this->token);
        $this->sm1RuleId = $this->idOf($rule, 'règle datée « SM1 pas avant 20:30 »');
        $weeks = [];
        foreach ([[$day(0), $day(6)], [$day(7), $day(13)]] as $i => [$start, $end]) {
            $child = $this->apiPost('calendar_entries', [
                'kind' => 'period', 'periodType' => 'closure', 'title' => \sprintf('Semaine %d (bulle)', $i + 1),
                'startDate' => $start, 'endDate' => $end, 'parentEntryId' => $this->splitClosureEntryId,
            ], $this->token);
            $childId = $this->idOf($child, \sprintf('semaine %d de la fermeture', $i + 1));
            $weeks[] = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE calendar_entry_id=\'%s\'', $childId), admin: true);
        }
        [$this->firstWeekPlanId, $this->secondWeekPlanId] = $weeks;
        if ('' === $this->firstWeekPlanId || '' === $this->secondWeekPlanId) {
            throw new RuntimeException('témoin : chaque semaine de la fermeture devrait naître avec son plan');
        }
    }

    /**
     * La règle datée, trouvée dans la liste des règles de la première semaine, où elle est servie marquée datée (`dated`),
     * passe à 21:00 par le même geste qu'une règle de la semaine.
     */
    #[When('/^depuis sa première semaine, je passe la règle datée à 21:00$/u')]
    public function depuisLaPremiereSemaineJePasseLaRegleDatee(): void
    {
        $rule = $this->datedRuleServedTo($this->firstWeekPlanId, 'la première semaine');
        $updated = $this->apiPut(\sprintf('constraints/%s', $this->sm1RuleId), [...$rule, 'config' => ['minStartTime' => '21:00']], $this->token);
        if (200 !== $updated['status']) {
            throw new RuntimeException(\sprintf('modifier la règle datée depuis la première semaine a répondu %d (200 attendu) — corps : %s', $updated['status'], json_encode($updated['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** L'effet sur la fermeture entière : la règle reste celle de l'entrée de la fermeture, à 21:00, et la seconde semaine la lit ainsi. */
    #[Then('/^la fermeture porte « SM1 pas avant 21:00 », et sa seconde semaine la lit ainsi$/u')]
    public function laFermeturePorteLaRegleModifiee(): void
    {
        $own = $this->apiGet(\sprintf('constraints/%s', $this->sm1RuleId), $this->token)['json'];
        if ($this->splitClosureEntryId !== ($own['calendarEntryId'] ?? null) || '21:00' !== ($own['config']['minStartTime'] ?? null)) {
            throw new RuntimeException(\sprintf('la règle datée devrait rester celle de la fermeture, à 21:00 ; lue : %s', json_encode($own, \JSON_UNESCAPED_UNICODE)));
        }
        $served = $this->datedRuleServedTo($this->secondWeekPlanId, 'la seconde semaine');
        if ('21:00' !== ($served['config']['minStartTime'] ?? null)) {
            throw new RuntimeException(\sprintf('la seconde semaine devrait lire la règle datée à 21:00 ; servie : %s', json_encode($served, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('/^la génération de sa seconde semaine respecte « SM1 pas avant 21:00 »$/u')]
    public function laGenerationDeLaSecondeSemaine(): void
    {
        $this->currentPeriodPlanId = $this->secondWeekPlanId;
        $this->laGenerationPorteLaRegleSm1('sa génération', 'respecte « SM1 pas avant 21:00 »', '21:00');
    }

    /**
     * La fermeture du Gymnase Nord le premier jour des vacances de février : une règle datée, attachée à leur entrée (le
     * geste du calendrier). Témoin : la liste de février la sert, datée.
     */
    #[Given('/^la fermeture du « Gymnase Nord » datée sur les vacances de février$/u')]
    public function laFermetureDuGymnaseNordDateeSurFevrier(): void
    {
        $this->februaryEntryId = $this->dbalScalar(\sprintf('SELECT calendar_entry_id AS behatval FROM schedule_plan WHERE id=\'%s\'', $this->februaryPlanId), admin: true);
        $start = $this->dbalScalar(\sprintf('SELECT start_date::text AS behatval FROM calendar_entry WHERE id=\'%s\'', $this->februaryEntryId), admin: true);
        $rule = $this->apiPost('constraints', [
            'name' => 'Gymnase Nord fermé (bulle)', 'scope' => 'FACILITY', 'scopeTargetId' => $this->smallClubVenueIds['Gymnase Nord'],
            'family' => 'FACILITY', 'ruleType' => 'HARD', 'config' => ['type' => 'venue_closed', 'startDate' => $start, 'endDate' => $start],
            'calendarEntryId' => $this->februaryEntryId, 'isActive' => true,
        ], $this->token);
        $this->nordClosureRuleId = $this->idOf($rule, 'fermeture du « Gymnase Nord »');
        $this->theNordClosureIsServedToFebruary();
    }

    /** Une règle d'équipe saisie au planning de saison après la naissance de février, puis « Valider ces modifications ». */
    #[Given('/^« U17M1 pas le mercredi » ajoutée depuis au planning de saison et validée$/u')]
    public function u17PasLeMercrediAjouteeEtValidee(): void
    {
        $rule = $this->apiPost('constraints', [
            'name' => 'U17M1 pas le mercredi (bulle)', 'scope' => 'TEAM', 'scopeTargetId' => $this->smallClubTeamIds['U17M1'],
            'family' => 'DAY', 'ruleType' => 'PREFERRED', 'config' => ['forbiddenDays' => [3]], 'isActive' => true,
        ], $this->token);
        $this->u17RuleId = $this->idOf($rule, 'règle « U17M1 pas le mercredi »');
        $this->jeValideLePlanningDeSaison('je valide ces modifications');
        if ([] !== $this->copyOf($this->februaryPlanId, $this->u17RuleId)) {
            throw new RuntimeException('témoin : la règle validée après la naissance de février ne devrait pas y être avant la reprise');
        }
    }

    /**
     * Lot 11, C5 : une passerelle créée dans la structure alors que le planning de saison est en vigueur y arrive
     * décochée ; le gestionnaire la coche au planning de saison. La validation de l'étape suivante la rend en vigueur,
     * cochée et préférée, et février naît d'elle.
     */
    #[Given('/^la passerelle « (?P<link>[^»]+) » créée dans la structure et cochée au planning de saison$/u')]
    public function laPasserelleCreeeEtCocheeAuPlanningDeSaison(string $link): void
    {
        $linkId = $this->createRetakeLink($link);
        if ('false:PREFERRED' !== $this->smallClubLinkCaseIn($this->soclePlanId(), $linkId)) {
            throw new RuntimeException(\sprintf('témoin : « %s », créée sous un planning de saison en vigueur, devrait y arriver décochée et préférée', $link));
        }
        $this->writeSmallClubLinkCase($this->soclePlanId(), $linkId, ['participates' => true]);
        if ('true:PREFERRED' !== $this->smallClubLinkCaseIn($this->soclePlanId(), $linkId)) {
            throw new RuntimeException(\sprintf('témoin : « %s » devrait être cochée au planning de saison', $link));
        }
    }

    /** Lot 11, C5 : février, né cochée et préférée de la version en vigueur, la décoche et la passe en obligatoire. */
    #[Given('/^dans les vacances de février, je décoche « (?P<link>[^»]+) » et la passe en obligatoire$/u')]
    public function dansFevrierJeDecocheEtPasseEnObligatoire(string $link): void
    {
        $linkId = $this->retakeLinkIds[$link];
        if ('true:PREFERRED' !== $this->smallClubLinkCaseIn($this->februaryPlanId, $linkId)) {
            throw new RuntimeException(\sprintf('témoin : février, né du planning de saison en vigueur, devrait porter « %s » cochée et préférée ; lue : « %s »', $link, $this->smallClubLinkCaseIn($this->februaryPlanId, $linkId)));
        }
        $this->writeSmallClubLinkCase($this->februaryPlanId, $linkId, ['participates' => false, 'trainingIntensity' => 'HARD']);
        if ('false:HARD' !== $this->smallClubLinkCaseIn($this->februaryPlanId, $linkId)) {
            throw new RuntimeException(\sprintf('témoin : « %s » devrait être décochée et obligatoire dans février', $link));
        }
    }

    /**
     * Lot 11, C5 : une passerelle créée après la dernière validation n'a pas de case en vigueur ; elle arrive décochée au
     * planning de saison validé et cochée dans février, en préparation (témoins seulement).
     */
    #[Given('/^la passerelle « (?P<link>[^»]+) » créée depuis, décochée au planning de saison et cochée dans les vacances de février$/u')]
    public function laPasserelleCreeeDepuis(string $link): void
    {
        $linkId = $this->createRetakeLink($link);
        foreach (['au planning de saison' => [$this->soclePlanId(), 'false:PREFERRED'], 'dans février' => [$this->februaryPlanId, 'true:PREFERRED']] as $where => [$planId, $expected]) {
            $case = $this->smallClubLinkCaseIn($planId, $linkId);
            if ($expected !== $case) {
                throw new RuntimeException(\sprintf('témoin : « %s », créée depuis la validation, devrait être « %s » %s ; lue : « %s »', $link, $expected, $where, $case));
            }
        }
    }

    /**
     * Lot 11, C5 (T11) : la reprise remet chaque case de février à celle du planning de saison en vigueur, case et
     * intensité ; une passerelle sans case en vigueur prend la case de travail du planning de saison. Les cas, un à un :
     * `Api/PlanRulesApiTest::testOnlyWhatTheSeasonPlanValidatedIsRetaken`.
     */
    #[Then('/^février porte « (?P<inForce>[^»]+) » cochée et préférée, et « (?P<since>[^»]+) » décochée$/u')]
    public function fevrierPorteLesCasesDuPlanningDeSaison(string $inForce, string $since): void
    {
        foreach ([$inForce => 'true:PREFERRED', $since => 'false:PREFERRED'] as $link => $expected) {
            $case = $this->smallClubLinkCaseIn($this->februaryPlanId, $this->retakeLinkIds[$link]);
            if ($expected !== $case) {
                throw new RuntimeException(\sprintf('après la reprise, février devrait porter « %s » en « %s » ; lue : « %s »', $link, $expected, $case));
            }
        }
    }

    /**
     * Le geste du bouton de l'étape Contraintes (contrat A3 du plan) : `POST /api/schedule_plans/{id}/retake-season-rules`,
     * 200 et les comptes repris. Avant : relevé de ce que servent Pâques et le planning de saison.
     */
    #[When('/^je reprends les règles du planning de saison dans les vacances de février$/u')]
    public function jeReprendsLesReglesDuPlanningDeSaison(): void
    {
        $this->beforeRetake = $this->rulesAndLinksServedTo([$this->easterPlanId, $this->soclePlanId()]);
        $retaken = $this->apiPost(\sprintf('schedule_plans/%s/retake-season-rules', $this->februaryPlanId), [], $this->token);
        if (200 !== $retaken['status'] || !\is_int($retaken['json']['rules'] ?? null) || !\is_int($retaken['json']['links'] ?? null)) {
            throw new RuntimeException(\sprintf('reprendre les règles du planning de saison a répondu %d (200 {rules, links} attendu) — corps : %s', $retaken['status'], json_encode($retaken['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $copies = \count(array_filter($this->uniqueById($this->rulesOfPlan($this->februaryPlanId)), fn (array $rule): bool => $this->februaryPlanId === ($rule['schedulePlanId'] ?? null) && true !== ($rule['dated'] ?? null)));
        if ($copies !== $retaken['json']['rules']) {
            throw new RuntimeException(\sprintf('la reprise compte %d règle(s) ; février en sert %d', $retaken['json']['rules'], $copies));
        }
    }

    /**
     * Ce que février sert après la reprise : la copie de « SM1 pas avant 20:30 » telle qu'au planning de saison, allumée
     * comme lui (décision 11 du plan : ce que février avait éteint revient) ; la copie de « U17M1 pas le mercredi »,
     * allumée. Les cases de passerelle reprises : l'étape suivante du scénario.
     */
    #[Then('/^février porte « SM1 pas avant 20:30 » et « U17M1 pas le mercredi », allumées$/u')]
    public function fevrierPorteLesReglesDuPlanningDeSaison(): void
    {
        $sm1 = $this->sm1CopyIn($this->februaryPlanId);
        if ('20:30' !== ($sm1['config']['minStartTime'] ?? null) || true !== ($sm1['isActive'] ?? null)) {
            throw new RuntimeException(\sprintf('février devrait porter « SM1 pas avant 20:30 », allumée ; servi : %s', json_encode($sm1, \JSON_UNESCAPED_UNICODE)));
        }
        $u17 = $this->copyOf($this->februaryPlanId, $this->u17RuleId);
        if ([3] !== ($u17['config']['forbiddenDays'] ?? null) || true !== ($u17['isActive'] ?? null)) {
            throw new RuntimeException(\sprintf('février devrait porter « U17M1 pas le mercredi », allumée ; servi : %s', json_encode($u17, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('/^sa fermeture du « Gymnase Nord » est toujours là$/u')]
    public function saFermetureDuGymnaseNordEstToujoursLa(): void
    {
        $this->theNordClosureIsServedToFebruary();
    }

    #[Then('/^les vacances de Pâques et le planning de saison n\'ont pas changé$/u')]
    public function paquesEtLePlanningDeSaisonNOntPasChange(): void
    {
        $after = $this->rulesAndLinksServedTo([$this->easterPlanId, $this->soclePlanId()]);
        if ($this->beforeRetake !== $after) {
            throw new RuntimeException(\sprintf('la reprise dans février a changé Pâques ou le planning de saison ; avant : %s ; après : %s', json_encode($this->beforeRetake, \JSON_UNESCAPED_UNICODE), json_encode($after, \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Une version de février, générée maintenant : sa demande enregistrée porte « SM1 pas avant 20:30 » et « U17M1 pas le mercredi ». */
    #[Then('/^la génération de février respecte les deux règles$/u')]
    public function laGenerationDeFevrierRespecteLesDeuxRegles(): void
    {
        [$version, $rows] = $this->sm1LinesOfANewVersion($this->februaryPlanId);
        if ($this->smallClubTeamIds['SM1'] . '=20:30' !== $rows) {
            throw new RuntimeException(\sprintf('la demande de février devrait porter « SM1 pas avant 20:30 » ; lignes émises : « %s »', $rows));
        }
        $u17 = $this->dbalScalar(
            \sprintf(
                'SELECT COALESCE(string_agg((c->>\'scopeTargetId\') || \'=\' || (c->\'config\'->>\'forbiddenDays\'), \',\'), \'\') AS behatval'
                . ' FROM schedule s, jsonb_array_elements(s.snapshot_data::jsonb->\'constraints\') c WHERE s.id=\'%s\' AND (c->>\'id\' = \'%s\' OR c->>\'id\' LIKE \'%s:%%\')',
                $version['id'],
                $this->u17RuleId,
                $this->u17RuleId,
            ),
            admin: true,
        );
        if ($this->smallClubTeamIds['U17M1'] . '=[3]' !== $u17) {
            throw new RuntimeException(\sprintf('la demande de février devrait porter « U17M1 pas le mercredi » ; lignes émises : « %s »', $u17));
        }
    }

    #[When('je crée une fermeture pour la semaine suivante')]
    public function jeCreeUneFermeturePourLaSemaineSuivante(): void
    {
        $start = $this->smallClubFutureMonday(70);
        $entryId = $this->createSmallClubClosureEntry($start, date('Y-m-d', (int) strtotime($start . ' +4 days')), 'Fermeture née ensuite (bulle)');
        $this->currentPeriodPlanId = $this->openSmallClubPeriodPlan($entryId);
    }

    #[Given('des vacances de février préparées')]
    public function desVacancesDeFevrierPreparees(): void
    {
        $start = $this->smallClubFutureMonday(35, 5);
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period', 'periodType' => 'holiday', 'title' => 'Vacances de février (bulle)',
            'startDate' => $start, 'endDate' => date('Y-m-d', (int) strtotime($start . ' +4 days')),
        ], $this->token);
        $this->februaryPlanId = $this->openSmallClubPeriodPlan($this->idOf($entry, 'vacances de février'));
        $this->currentPeriodPlanId = $this->februaryPlanId;
    }

    /**
     * Lot 6, PR 4 (ligne 17 du plan) : des vacances de février nées du planning de saison en vigueur, avec une version
     * (la transcription, sans solve) ; témoin : la case de l'objet y est cochée (par la nature des vacances pour une
     * équipe des deux premiers rangs, d'office pour un gymnase).
     */
    #[Given('/^des vacances de février préparées avec une version, où « (?P<name>[^»]+) » est coché$/u')]
    public function desVacancesDeFevrierPrepareesAvecUneVersion(string $name): void
    {
        $this->desVacancesDeFevrierPreparees();
        $this->periodPlanId = $this->februaryPlanId;
        $this->periodVersionId = $this->transcribeSmallClubSocleToPlan($this->februaryPlanId);
        $this->checkboxObject = $this->namedObject($name);
        [$kind, $id] = explode('|', $this->checkboxObject);
        if ('true' !== $this->caseIn($this->februaryPlanId, $kind, $id)) {
            throw new RuntimeException(\sprintf('témoin : « %s » devrait être coché dans les vacances de février ; case lue : « %s »', $name, $this->caseIn($this->februaryPlanId, $kind, $id)));
        }
    }

    /**
     * Lot 12, PR 2 (lignes 7 et 8 du plan, §7 bis) : seule une période déjà générée se marque. Février reçoit une version
     * (la transcription, sans solve) ; Pâques naît sans version. Témoin : aucune marque avant le geste.
     */
    #[Given('des vacances de février préparées avec une version, et des vacances de Pâques jamais générées')]
    public function desVacancesDeFevrierAvecVersionEtPaquesJamaisGenerees(): void
    {
        $this->desVacancesDeFevrierPreparees();
        $this->periodPlanId = $this->februaryPlanId;
        $this->periodVersionId = $this->transcribeSmallClubSocleToPlan($this->februaryPlanId);
        // Pâques loin de la « semaine suivante » (offset 70) que le scénario ouvre ensuite : une même semaine = 409 `window_already_planned`.
        $this->easterPlanId = $this->holidayPlanBornNow('Vacances de Pâques (bulle)', $this->smallClubFutureMonday(112, 5));
        $this->dbalExec(\sprintf('UPDATE schedule_plan SET structure_changed_at = NULL WHERE id IN (\'%s\', \'%s\', \'%s\')', $this->soclePlanId(), $this->februaryPlanId, $this->easterPlanId), admin: true);
        $versions = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule WHERE schedule_plan_id = \'%s\'', $this->easterPlanId), admin: true);
        if ('0' !== $versions) {
            throw new RuntimeException(\sprintf('témoin : les vacances de Pâques ne devraient avoir aucune version ; lu : %s', $versions));
        }
    }

    /** Lot 12, PR 2 (ligne 8 du plan) : créer un objet marque aussi le planning de saison généré, où il arrive coché. */
    #[Then('le planning de saison affiche « à revoir »')]
    public function lePlanningDeSaisonEstARevoir(): void
    {
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->soclePlanId()), $this->token);
        if (true !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('le planning de saison, généré, où l\'objet créé arrive coché, devrait être « à revoir » (HTTP %d, structureChanged = %s)', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    /** Lot 12, PR 2 (ligne 7 du plan) : une période jamais générée n'est jamais marquée, quel que soit l'objet écrit. */
    #[Then('les vacances de Pâques, jamais générées, n\'affichent pas « à revoir »')]
    public function lesVacancesDePaquesNeSontPasARevoir(): void
    {
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->easterPlanId), $this->token);
        if (200 !== $plan['status'] || false !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('les vacances de Pâques, sans version, ne devraient pas être « à revoir » (HTTP %d, structureChanged = %s)', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    /** Le geste de la case au planning de saison, puis « Valider ces modifications » (l'annonce, puis la validation sur son jeton). */
    #[When('/^je (?P<geste>décoche|recoche) « (?P<name>[^»]+) » du planning de saison et valide$/u')]
    public function jeTouchLaCaseDuPlanningDeSaisonEtValide(string $geste, string $name): void
    {
        $this->checkboxObject = $this->namedObject($name);
        [$kind, $id] = explode('|', $this->checkboxObject);
        $this->checkInPlan($this->soclePlanId(), $kind, $id, 'recoche' === $geste, $this->token);
        $this->jeValideLePlanningDeSaison('je valide ces modifications');
    }

    #[When('/^je décoche « (?P<name>[^»]+) » des vacances de février$/u')]
    public function jeDecocheDesVacancesDeFevrier(string $name): void
    {
        $this->checkboxObject = $this->namedObject($name);
        [$kind, $id] = explode('|', $this->checkboxObject);
        if ('true' !== $this->caseIn($this->soclePlanId(), $kind, $id)) {
            throw new RuntimeException(\sprintf('témoin : « %s » devrait être coché au planning de saison avant le geste', $name));
        }
        $this->checkInPlan($this->februaryPlanId, $kind, $id, false, $this->token);
        if ('false' !== $this->caseIn($this->februaryPlanId, $kind, $id)) {
            throw new RuntimeException(\sprintf('témoin : « %s » devrait être décoché dans les vacances de février après le geste', $name));
        }
    }

    /** Aucune case n'en écrit une autre (ADR-0008) : la case de l'objet de la dernière étape reste cochée dans l'autre planning. */
    #[Then('/^sa case reste cochée dans (?P<plan>les vacances de février|le planning de saison)$/u')]
    public function saCaseResteCochee(string $plan): void
    {
        [$kind, $id] = explode('|', $this->checkboxObject);
        $planId = 'le planning de saison' === $plan ? $this->soclePlanId() : $this->februaryPlanId;
        $case = $this->caseIn($planId, $kind, $id);
        if ('true' !== $case) {
            throw new RuntimeException(\sprintf('une case écrite dans un planning ne doit écrire aucune autre : dans %s, la case lue est « %s » (true attendu)', $plan, $case));
        }
    }

    #[Then('les vacances de février subsistent, avec leur version')]
    public function lesVacancesDeFevrierSubsistent(): void
    {
        $this->lePlanningDePeriodeSubsiste();
    }

    /** Bulle, annexe de la v4 point 7 : une case du planning de saison, décochée ou recochée puis validée, ne rend aucune période « à revoir ». */
    #[Then('les vacances de février n\'affichent pas « à revoir »')]
    public function lesVacancesDeFevrierNeSontPasARevoir(): void
    {
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->februaryPlanId), $this->token);
        if (200 !== $plan['status'] || false !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('les vacances de février ne devraient pas être « à revoir » (HTTP %d, structureChanged = %s)', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    #[When('/^je crée (?P<objet>l\'équipe « Loisir 2 »|le gymnase « Est », ouvert dans la grille des vacances)$/u')]
    public function jeCreeUnObjet(string $objet): void
    {
        if ('l\'équipe « Loisir 2 »' === $objet) {
            $model = $this->apiGet(\sprintf('teams/%s', $this->smallClubTeamIds['Loisir']), $this->token)['json'];
            $team = $this->apiPost('teams', [
                'name' => 'Loisir 2', 'sportCategoryId' => $model['sportCategoryId'] ?? null, 'priorityTierId' => 5,
                'sessionsPerWeek' => 1, 'maxSessionsPerDay' => 1, 'isActive' => true,
            ], $this->token);
            $this->createdObject = 'team|' . $this->idOf($team, 'équipe « Loisir 2 »');

            return;
        }
        $venueId = $this->idOf($this->apiPost('venues', ['name' => 'Gymnase Est', 'source' => 'manual'], $this->token), 'gymnase « Est »');
        $this->createdObject = 'venue|' . $venueId;
        foreach ([1, 2] as $day) {
            $slot = $this->apiPost('venue_training_slots', ['venueId' => $venueId, 'dayOfWeek' => $day, 'startTime' => '17:00', 'durationMinutes' => 90, 'capacity' => 1, 'schedulePlanId' => $this->februaryPlanId], $this->token);
            if (201 !== $slot['status']) {
                throw new RuntimeException(\sprintf('ouvrir le Gymnase Est dans la grille des vacances a répondu %d (201 attendu) — corps : %s', $slot['status'], json_encode($slot['json'], \JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    #[Then('sa ligne est décochée dans les vacances de février')]
    public function saLigneEstDecocheeDansLesVacances(): void
    {
        $participates = $this->createdObjectParticipatesIn($this->februaryPlanId);
        if ('false' !== $participates) {
            throw new RuntimeException(\sprintf('créé après la naissance des vacances, il devrait y être décoché ; ligne lue : « %s »', $participates));
        }
    }

    /** Bulle, PR 2 (ligne 10 du plan) : la ligne posée décochée d'un objet créé depuis marque la période « à revoir » (`structureChanged`). */
    #[Then('les vacances de février affichent « La structure du club a changé : ce planning est à revoir. »')]
    public function lesVacancesDeFevrierSontARevoir(): void
    {
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->februaryPlanId), $this->token);
        if (true !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('les vacances de février, où il arrive décoché, devraient être « à revoir » (HTTP %d, structureChanged = %s)', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    #[Then('leur génération ne lui donne aucune séance')]
    public function leurGenerationNeLuiDonneAucuneSeance(): void
    {
        $version = $this->generateSmallClubPeriodVersion($this->februaryPlanId);
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la génération des vacances n\'a pas abouti (statut « %s »)', $version['status']));
        }
        [$kind, $id] = explode('|', $this->createdObject);
        $counts = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) || \'|\' || COUNT(*) FILTER (WHERE %s_id = \'%s\') AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\'', $kind, $id, $version['id']),
            admin: true,
        );
        [$total, $own] = explode('|', $counts) + [1 => ''];
        if ('0' === $total) {
            throw new RuntimeException('la version des vacances est vide : « aucune séance » ne prouverait rien');
        }
        if ('0' !== $own) {
            throw new RuntimeException(\sprintf('décoché dans les vacances, il y reçoit %s séance(s)', $own));
        }
    }

    #[Then('sa ligne y est cochée')]
    public function saLigneYEstCochee(): void
    {
        $participates = $this->createdObjectParticipatesIn($this->currentPeriodPlanId);
        if ('true' !== $participates) {
            throw new RuntimeException(\sprintf('une fermeture née après lui devrait le cocher ; ligne lue : « %s »', $participates));
        }
    }

    #[Then('la doléance reçue porte la mention « réponse donnée avant la modification du planning de saison »')]
    public function laDoleanceRecuePorteLaMention(): void
    {
        $wishes = $this->apiGet(\sprintf('coach_wishes?calendarEntryId=%s', $this->collecteEntryId), $this->token);
        $members = $wishes['json']['member'] ?? $wishes['json'];
        foreach (\is_array($members) ? $members : [] as $wish) {
            if (\is_array($wish) && $this->collecteWishId === ($wish['id'] ?? null)) {
                if (true !== ($wish['answeredBeforeSocleChange'] ?? null)) {
                    throw new RuntimeException(\sprintf('la doléance reçue avant la validation du froid porte la mention (answeredBeforeSocleChange vrai attendu) ; lu : %s', json_encode($wish, \JSON_UNESCAPED_UNICODE)));
                }

                return;
            }
        }

        throw new RuntimeException(\sprintf('la doléance reçue est introuvable côté gestionnaire (HTTP %d)', $wishes['status']));
    }

    #[When('/^je (?P<geste>renomme une équipe|renomme un groupe mutualisé|verrouille une séance sans la déplacer|déplace une séance à la main|déplace une séance à la main et la verrouille) puis je valide la copie de travail$/u')]
    public function jeFaisUnGestePuisJeValideLaCopie(string $geste): void
    {
        match ($geste) {
            'renomme une équipe' => $this->renameATeam(),
            'renomme un groupe mutualisé' => $this->renameAGroup(),
            'verrouille une séance sans la déplacer' => $this->lockASession($this->aFreeSessionOfTheWorkCopy()),
            'déplace une séance à la main' => $this->moveASession(),
            'déplace une séance à la main et la verrouille' => $this->lockASession($this->moveASession()),
        };
        $this->impact = $this->validateImpactOf($this->workCopyId);
        $this->confirmValidationOf($this->workCopyId);
    }

    #[Then('/^la liste annonce (?P<liste>rien|1 séance déplacée)$/u')]
    public function laListeAnnonce(string $liste): void
    {
        $expected = 'rien' === $liste ? [] : [['family' => self::MOVED_SESSIONS, 'count' => 1, 'cold' => false]];
        if ($expected !== $this->impactLines()) {
            throw new RuntimeException(\sprintf('la liste devrait annoncer « %s » ; lu : %s', $liste, json_encode($this->impact['changes'] ?? null, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('les plannings de période à venir sont gardés')]
    public function lesPlanningsDePeriodeAVenirSontGardes(): void
    {
        $plans = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM schedule_plan WHERE calendar_entry_id=\'%s\' OR id=\'%s\'', $this->futureEntryId, $this->startedPlanId),
            admin: true,
        );
        if ('2' !== $plans) {
            throw new RuntimeException(\sprintf('les deux plannings de période (à venir, commencé) devraient subsister, %s trouvé(s)', $plans));
        }
    }

    #[When('je retravaille le planning de saison')]
    public function jeRetravailleLePlanningDeSaison(): void
    {
        $reworked = $this->apiPost(\sprintf('schedules/%s/rework', $this->chosenAtEntry), [], $this->token);
        if (201 !== $reworked['status']) {
            throw new RuntimeException(\sprintf('retravailler le planning de saison a répondu %d (201 attendu) — corps : %s', $reworked['status'], json_encode($reworked['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->workCopyId = $this->idOf($reworked, 'copie de travail');
    }

    #[Then('les plannings de période subsistent et les matchs restent ouverts')]
    public function lesPlanningsDePeriodeSubsistentEtLesMatchsRestentOuverts(): void
    {
        $plans = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM schedule_plan WHERE calendar_entry_id=\'%s\' OR id=\'%s\'', $this->futureEntryId, $this->startedPlanId),
            admin: true,
        );
        if ('2' !== $plans) {
            throw new RuntimeException(\sprintf('retravailler ne détruit rien : les deux plannings de période (à venir, commencé) devraient subsister, %s trouvé(s)', $plans));
        }
        // Un geste du module des matchs qui bâtit sur le planning de saison en vigueur (SocleGuard) : jamais refusé.
        $matches = $this->apiGet('fixtures/league-validation', $this->token);
        if (409 === $matches['status']) {
            throw new RuntimeException('les matchs devraient rester ouverts pendant qu\'on retravaille le planning de saison (409 obtenu)');
        }
    }

    #[Then('la collecte et ses doléances des vacances à venir subsistent')]
    public function laCollecteSubsiste(): void
    {
        $campaign = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM coach_wish_campaign WHERE id=\'%s\'', $this->collecteCampaignId), admin: true);
        $wish = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM coach_wish WHERE id=\'%s\'', $this->collecteWishId), admin: true);
        if ('1' !== $campaign || '1' !== $wish) {
            throw new RuntimeException(\sprintf('retravailler ne détruit rien : la collecte (%s) et sa doléance (%s) devraient subsister', $campaign, $wish));
        }
    }

    #[Then('le planning de saison en vigueur reste le même, et la copie de travail est la version chargée')]
    public function lEnVigueurResteLeMeme(): void
    {
        $pointers = $this->dbalScalar(
            \sprintf('SELECT COALESCE(chosen_schedule_id::text, \'-\') || \'|\' || COALESCE(lock_source_schedule_id::text, \'-\') AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' AND season_id=\'%s\'', $this->clubId, $this->seasonId),
            admin: true,
        );
        if ($pointers !== $this->chosenAtEntry . '|' . $this->workCopyId) {
            throw new RuntimeException(\sprintf('attendu : en vigueur %s, chargée %s (la copie de travail) ; lu : %s', $this->chosenAtEntry, $this->workCopyId, $pointers));
        }
    }

    #[Then('la copie de travail est à jour')]
    public function laCopieDeTravailEstAJour(): void
    {
        $version = $this->apiGet(\sprintf('schedules/%s', $this->workCopyId), $this->token);
        $snapshotHash = $version['json']['snapshotHash'] ?? null;
        $current = $this->apiGet(\sprintf('schedule_plans/%s/structure-hash', $this->soclePlanId()), $this->token);
        $currentHash = $current['json']['currentStructureHash'] ?? null;
        if (!\is_string($snapshotHash) || !\is_string($currentHash)) {
            throw new RuntimeException(\sprintf('empreintes illisibles : copie de travail (HTTP %d), plan (HTTP %d)', $version['status'], $current['status']));
        }
        if ($snapshotHash !== $currentHash) {
            throw new RuntimeException('la copie de travail, née sans rien en attente, devrait être à jour (son empreinte = celle du plan)');
        }
    }

    #[Given('le coach principal d\'une équipe est changé, sans valider')]
    public function leCoachPrincipalDUneEquipeEstChange(): void
    {
        // Une équipe tenue par UN coach principal — de préférence qui tient ses séances au planning en vigueur : seules
        // celles-là changent de coach à la validation (`SessionCoaches::align`) ; la version du club de démonstration n'en
        // tient aucune — et un autre coach du club qui ne l'entraîne pas. Le geste du Wizard :
        // retirer le lien, poser le nouveau. Lot 12, PR 2 : la copie de la version ne porte plus la structure, le lien se
        // lit dans la structure seule.
        $row = $this->dbalScalar(
            \sprintf(
                'SELECT tc.id || \'|\' || tc.team_id || \'|\' || tc.coach_id || \'|\' || tc.season_id || \'|\' || tc.created_at::text AS behatval FROM team_coach tc'
                . ' WHERE tc.club_id = \'%s\' AND tc.season_id = \'%s\' AND tc.role = \'MAIN\''
                . ' AND (SELECT COUNT(*) FROM team_coach o WHERE o.team_id = tc.team_id AND o.role = \'MAIN\') = 1'
                . ' ORDER BY EXISTS (SELECT 1 FROM schedule_slot_template s WHERE s.schedule_id = \'%s\' AND s.team_id = tc.team_id AND s.coach_id = tc.coach_id) DESC, tc.id LIMIT 1',
                $this->clubId,
                $this->seasonId,
                $this->chosenAtEntry,
            ),
            admin: true,
        );
        $parts = explode('|', $row);
        if (5 !== \count($parts)) {
            throw new RuntimeException('aucune équipe tenue par un seul coach principal — la base est-elle seedée ?');
        }
        [$linkId, $teamId, $coachId] = $parts;
        $this->replacingCoachId = $this->dbalScalar(
            \sprintf(
                'SELECT c.id AS behatval FROM coach c WHERE c.club_id = \'%s\' AND c.season_id = \'%s\' AND c.id <> \'%s\' AND NOT EXISTS (SELECT 1 FROM team_coach x WHERE x.team_id = \'%s\' AND x.coach_id = c.id) ORDER BY c.id LIMIT 1',
                $this->clubId,
                $this->seasonId,
                $coachId,
                $teamId,
            ),
            admin: true,
        );
        if ('' === $this->replacingCoachId) {
            throw new RuntimeException('aucun autre coach du club pour reprendre l\'équipe');
        }

        $removed = $this->apiDelete(\sprintf('team_coaches/%s', $linkId), $this->token);
        if (204 !== $removed['status']) {
            throw new RuntimeException(\sprintf('retirer le coach principal a répondu %d (204 attendu)', $removed['status']));
        }
        $this->originalMainLink = $row;
        $this->replacingMainLinkId = $this->idOf($this->apiPost('team_coaches', ['teamId' => $teamId, 'coachId' => $this->replacingCoachId, 'role' => 'MAIN'], $this->token), 'nouveau coach principal');
    }

    /**
     * Lot 12, PR 2 : la copie ne porte plus la structure ; un changement de coach principal se dit par la marque
     * (`review: structure`), pas par `changes`. Retravailler garde la marque, ouvre la copie de travail (plus de
     * « Ne pas retravailler ») et ne remet pas l'ancien coach.
     */
    #[Then('le changement de coach est toujours en attente')]
    public function leChangementDeCoachEstToujoursEnAttente(): void
    {
        $pending = $this->pendingChanges();
        if ('structure' !== ($pending['review'] ?? null) || true !== ($pending['hasWorkVersion'] ?? null) || false !== ($pending['canApply'] ?? null)) {
            throw new RuntimeException(\sprintf('le changement de coach principal devrait toujours attendre la validation ; lu : %s', json_encode($pending, \JSON_UNESCAPED_UNICODE)));
        }
        [, $teamId] = explode('|', $this->originalMainLink);
        $live = $this->dbalScalar(\sprintf('SELECT coach_id AS behatval FROM team_coach WHERE team_id = \'%s\' AND role = \'MAIN\'', $teamId), admin: true);
        if ($live !== $this->replacingCoachId) {
            throw new RuntimeException('retravailler ne remet pas l\'état de travail : le nouveau coach principal devrait rester posé');
        }
    }

    #[Then('rien n\'attend la validation')]
    public function rienNAttendLaValidation(): void
    {
        $pending = $this->pendingChanges();
        if (false !== ($pending['pending'] ?? null) || false !== ($pending['hasWorkVersion'] ?? null) || [] !== ($pending['changes'] ?? null) || !\array_key_exists('review', $pending) || null !== $pending['review']) {
            throw new RuntimeException(\sprintf('rien ne devrait attendre la validation ; lu : %s', json_encode($pending, \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Lot 12, PR 2 : le coach principal changé marque le planning de saison (`review: structure`), sans copie de travail, et « Ne pas retravailler » est offert. */
    #[Then('des modifications attendent la validation')]
    public function desModificationsAttendent(): void
    {
        $pending = $this->pendingChanges();
        if ('structure' !== ($pending['review'] ?? null) || false !== ($pending['hasWorkVersion'] ?? null) || true !== ($pending['canApply'] ?? null)) {
            throw new RuntimeException(\sprintf('le coach principal changé devrait attendre la validation, sans copie de travail ; lu : %s', json_encode($pending, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('des modifications attendent la validation, sur une copie de travail')]
    public function desModificationsAttendentSurUneCopie(): void
    {
        $pending = $this->pendingChanges();
        if (true !== ($pending['pending'] ?? null) || true !== ($pending['hasWorkVersion'] ?? null)) {
            throw new RuntimeException(\sprintf('une copie de travail devrait attendre la validation ; lu : %s', json_encode($pending, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[When('je tente de recharger le planning en vigueur')]
    public function jeTenteDeRechargerLePlanningEnVigueur(): void
    {
        $this->reloadInForce = $this->apiPost(\sprintf('schedules/%s/load', $this->chosenAtEntry), [], $this->token);
    }

    /**
     * La structure décide, le planning suit : « Charger » la version en vigueur du planning de saison n'annule pas un
     * changement de coach (409 `load_blocked`, motif de `LoadFeasibility`), et le nouveau coach principal reste posé.
     */
    #[Then('c\'est refusé : le planning en vigueur ne se recharge pas')]
    public function cEstRefuseLePlanningEnVigueurNeSeRechargePas(): void
    {
        $refusal = $this->reloadInForce;
        if (409 !== $refusal['status'] || 'load_blocked' !== ($refusal['json']['code'] ?? null)) {
            throw new RuntimeException(\sprintf('recharger le planning en vigueur devrait être refusé (409 load_blocked) ; lu %d — corps : %s', $refusal['status'], json_encode($refusal['json'], \JSON_UNESCAPED_UNICODE)));
        }
        if (LoadFeasibility::IN_FORCE_SEASON_MESSAGE !== ($refusal['json']['error'] ?? null)) {
            throw new RuntimeException(\sprintf('le refus devrait dire que le planning en vigueur ne se recharge pas ; lu : %s', json_encode($refusal['json'], \JSON_UNESCAPED_UNICODE)));
        }
        [, $teamId] = explode('|', $this->originalMainLink);
        $live = $this->dbalScalar(\sprintf('SELECT string_agg(coach_id::text, \',\') AS behatval FROM team_coach WHERE team_id = \'%s\' AND role = \'MAIN\'', $teamId), admin: true);
        if ($live !== $this->replacingCoachId) {
            throw new RuntimeException(\sprintf('le refus ne doit rien écrire : le nouveau coach principal (%s) devrait rester posé ; lu : %s', $this->replacingCoachId, $live));
        }
    }

    #[When('je valide la copie de travail')]
    public function jeValideLaCopieDeTravail(): void
    {
        $this->impact = $this->validateImpactOf($this->workCopyId);
        $this->confirmValidationOf($this->workCopyId);
    }

    /**
     * Lot 12 (ligne 12 du plan) : valider la copie de travail née de « Retravailler » pendant qu'un changement de coach
     * attend fait tenir les séances de l'équipe par son nouveau coach principal (`SessionCoaches::align`), plus aucune par
     * l'ancien, et éteint « à revoir » sur le planning de saison.
     */
    #[Then('les séances de l\'équipe y sont tenues par son nouveau coach principal, et le planning de saison n\'est plus à revoir')]
    public function lesSeancesDeLEquipeSontTenuesParLeNouveauCoach(): void
    {
        [, $teamId, $formerCoachId] = explode('|', $this->originalMainLink);
        $count = fn (string $coachId): int => (int) $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id = \'%s\' AND team_id = \'%s\' AND coach_id = \'%s\'', $this->workCopyId, $teamId, $coachId),
            admin: true,
        );
        if ($count($this->replacingCoachId) < 1 || 0 !== $count($formerCoachId)) {
            throw new RuntimeException(\sprintf('la version validée devrait tenir les séances de l\'équipe par le nouveau coach principal (%d séance(s)), plus aucune par l\'ancien (%d)', $count($this->replacingCoachId), $count($formerCoachId)));
        }
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->soclePlanId()), $this->token);
        if (false !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('le planning de saison ne devrait plus être « à revoir » (HTTP %d, structureChanged = %s)', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    #[Given('un créneau ajouté à la grille du planning de saison, sans valider')]
    public function unCreneauAjouteSansValider(): void
    {
        $venueId = $this->dbalScalar(
            \sprintf('SELECT venue_id AS behatval FROM venue_training_slot WHERE schedule_plan_id = \'%s\' ORDER BY id LIMIT 1', $this->soclePlanId()),
            admin: true,
        );
        if ('' === $venueId) {
            throw new RuntimeException('la grille du planning de saison est vide — la base est-elle seedée ?');
        }
        // Le dimanche à 8 h : hors de toute grille seedée, et distinct du créneau de l'étape suivante (7 h).
        $slot = $this->apiPost('venue_training_slots', ['schedulePlanId' => $this->seasonPlanIdFor($this->token), 'venueId' => $venueId, 'dayOfWeek' => 7, 'startTime' => '08:00', 'durationMinutes' => 60, 'capacity' => 1], $this->token);
        if (201 !== $slot['status']) {
            throw new RuntimeException(\sprintf('ajouter un créneau à la grille du planning de saison a répondu %d (201 attendu)', $slot['status']));
        }
        $this->pendingSocleSlotId = $this->idOf($slot, 'créneau de saison en attente');
        $this->pendingSocleSlot = \sprintf('%s|7|08:00|60|1', $venueId);
    }

    #[Then('la grille des vacances est celle du planning de saison en vigueur, sans le créneau ajouté depuis')]
    public function laGrilleDesVacancesEstCelleEnVigueur(): void
    {
        $socle = $this->gridOf('');
        if (!\in_array($this->pendingSocleSlot, $socle, true)) {
            throw new RuntimeException('témoin : le créneau ajouté sans valider devrait figurer dans la grille de travail du planning de saison');
        }
        $inForce = array_values(array_filter($socle, fn (string $slot): bool => $slot !== $this->pendingSocleSlot));
        $holiday = $this->gridOf($this->holidayPlanId);
        if ($inForce !== $holiday) {
            throw new RuntimeException(\sprintf('la grille des vacances (%d créneaux) devrait être celle du planning de saison en vigueur (%d créneaux), sans le créneau ajouté depuis', \count($holiday), \count($inForce)));
        }
    }

    #[Given('un petit club neuf, dont le planning de saison n\'a jamais été validé')]
    public function unPetitClubNeufJamaisValide(): void
    {
        $this->registerSmallClub();
        $this->token = $this->smallClubToken;
        $this->clubId = $this->smallClubId;
        $chosen = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' AND chosen_schedule_id IS NOT NULL', $this->clubId), admin: true);
        if ('0' !== $chosen) {
            throw new RuntimeException('témoin : le planning de saison d\'un club neuf n\'a jamais été validé');
        }
    }

    #[Given('des vacances à venir, adaptées sur la grille du planning de saison')]
    public function desVacancesAVenirAdaptees(): void
    {
        // Fenêtre au-delà de celles des autres scénarios (+105, +112, +126 jours).
        $start = date('Y-m-d', (int) strtotime('next monday +140 days'));
        $end = date('Y-m-d', (int) strtotime($start . ' +6 days'));
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period',
            'periodType' => 'holiday',
            'title' => 'Vacances à venir (fonctionnel grilles)',
            'startDate' => $start,
            'endDate' => $end,
        ], $this->token);
        $this->holidayEntryId = $this->idOf($entry, 'vacances à venir');

        $plan = $this->apiPost('schedule_plans', ['calendarEntryId' => $this->holidayEntryId], $this->token);
        $this->holidayPlanId = $this->idOf($plan, 'planning des vacances à venir');
    }

    #[Then('modifier la grille du planning de saison ne change pas la grille des vacances')]
    public function modifierLaGrilleDuSocleNeChangePasLesVacances(): void
    {
        $holidayBefore = $this->gridOf($this->holidayPlanId);
        $venueId = explode('|', $holidayBefore[0])[0];

        // Un créneau de saison neuf, le dimanche à 7 h : hors de toute grille seedée.
        $slot = $this->apiPost('venue_training_slots', [
            'schedulePlanId' => $this->seasonPlanIdFor($this->token), 'venueId' => $venueId,
            'dayOfWeek' => 7,
            'startTime' => '07:00',
            'durationMinutes' => 60,
            'capacity' => 1,
        ], $this->token);
        if (201 !== $slot['status']) {
            throw new RuntimeException(\sprintf('ajouter un créneau à la grille du planning de saison a répondu %d (201 attendu)', $slot['status']));
        }
        $this->addedSocleSlotId = $this->idOf($slot, 'créneau de saison');

        $added = \sprintf('%s|7|07:00|60|1', $venueId);
        $socle = $this->gridOf('');
        if (!\in_array($added, $socle, true)) {
            throw new RuntimeException(\sprintf('le créneau ajouté (%s) devrait figurer dans la grille du planning de saison (%d créneaux lus)', $added, \count($socle)));
        }
        if ($holidayBefore !== $this->gridOf($this->holidayPlanId)) {
            throw new RuntimeException('ajouter un créneau au planning de saison a changé la grille des vacances — chacun devrait garder la sienne');
        }
    }

    #[When('je tente d\'ouvrir le planning d\'une période à venir')]
    public function jeTenteDouvrirUnPlanSansSocle(): void
    {
        // Le geste « Adapter » (naissance du plan) ne dépend PAS du socle ; c'est GÉNÉRER une
        // version de période — bâtie SUR le calendrier de base — qui l'exige. On adapte donc la
        // période, puis on tente d'en ouvrir une version : c'est CE geste qui est refusé sans socle.
        $start = date('Y-m-d', (int) strtotime('next monday +112 days'));
        $end = date('Y-m-d', (int) strtotime($start . ' +4 days'));
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period',
            'periodType' => 'closure',
            'title' => 'Fermeture sans socle (fonctionnel)',
            'startDate' => $start,
            'endDate' => $end,
        ], $this->token);
        $this->refusedEntryId = $this->idOf($entry, 'période à venir');

        $plan = $this->apiPost('schedule_plans', ['calendarEntryId' => $this->refusedEntryId], $this->token);
        $planId = $this->idOf($plan, 'plan de période');

        $refused = $this->apiPost('schedules', ['schedulePlanId' => $planId, 'status' => 'DRAFT'], $this->token);
        $this->refusedStatus = $refused['status'];
        $this->refusedError = \is_string($refused['json']['error'] ?? null) ? $refused['json']['error'] : (\is_string($refused['json']['detail'] ?? null) ? $refused['json']['detail'] : '');
    }

    #[Then('l\'ouverture est refusée faute de planning de saison en vigueur')]
    public function louvertureEstRefusee(): void
    {
        if (409 !== $this->refusedStatus) {
            throw new RuntimeException(\sprintf('l\'ouverture aurait dû être refusée (409), obtenu %d', $this->refusedStatus));
        }
        if (SocleGuard::SEASON_PLAN_REQUIRED_MESSAGE !== $this->refusedError) {
            throw new RuntimeException(\sprintf('le refus aurait dû être celui du socle (« %s »), message obtenu « %s »', SocleGuard::SEASON_PLAN_REQUIRED_MESSAGE, $this->refusedError));
        }
    }

    /**
     * Lot 6, PR 8d (ligne 53 du plan) : la règle (dure, pour que « respecte » se lise sur les séances) et la passerelle,
     * saisies au planning de saison et validées, puis les vacances de février nées de lui ; « U17F1 » et « U15F1 », du
     * troisième rang, y naissent décochées : on les coche, on allume la copie de la règle (née éteinte en vacances). Le
     * créneau réservé : mardi 21:00 au planning de saison, jeudi 21:00 en février (posé dans février, une réservation
     * d'équipe décochée ne se recopie pas à la naissance, annexe 2 C3).
     */
    #[Given('/^« U17F1 » cochée dans le planning de saison et dans les vacances de février, avec dans chacun la règle « pas avant 19:30 », une passerelle avec « U15F1 » et un créneau réservé$/u')]
    public function u17fCocheeDansLesDeuxPlanningsAvecCeQuiLaConcerne(): void
    {
        $u17f = $this->smallClubTeamIds['U17F1'];
        $rule = $this->apiPost('constraints', [
            'name' => 'U17F1 pas avant 19:30 (bulle)', 'scope' => 'TEAM', 'scopeTargetId' => $u17f,
            'family' => 'TIME', 'ruleType' => 'HARD', 'config' => ['minStartTime' => '19:30'], 'isActive' => true,
        ], $this->token);
        $this->u17fRuleId = $this->idOf($rule, 'règle « U17F1 pas avant 19:30 »');
        $linkId = $this->idOf($this->apiPost('team_links', [
            'teamAId' => $u17f, 'teamBId' => $this->smallClubTeamIds['U15F1'], 'linkType' => 'NOT_SIMULTANEOUS',
        ], $this->token), 'passerelle « U17F1 ↔ U15F1 »');
        // Lot 11 : créée dans la structure, la passerelle arrive décochée dans le planning de saison validé ; on coche sa
        // case avant la validation (en SQL : la route de la case arrive en PR 2), février la prend à sa naissance.
        $this->dbalExec(\sprintf('UPDATE plan_team_link SET participates = true WHERE schedule_plan_id=\'%s\' AND team_link_id=\'%s\'', $this->soclePlanId(), $linkId), admin: true);
        $this->reserveU17f($this->soclePlanId());
        $this->jeValideLePlanningDeSaison('je valide ces modifications');

        $this->desVacancesDeFevrierPreparees();
        foreach (['U17F1', 'U15F1'] as $name) {
            $this->checkInPlan($this->februaryPlanId, 'team', $this->smallClubTeamIds[$name], true, $this->token);
        }
        $copy = $this->copyOf($this->februaryPlanId, $this->u17fRuleId);
        if ([] === $copy) {
            throw new RuntimeException('témoin : les vacances de février devraient porter la copie de « U17F1 pas avant 19:30 »');
        }
        $lit = $this->apiPut(\sprintf('constraints/%s', $copy['id']), [...$copy, 'isActive' => true], $this->token);
        if (200 !== $lit['status']) {
            throw new RuntimeException(\sprintf('allumer la règle dans les vacances de février a répondu %d (200 attendu) — corps : %s', $lit['status'], json_encode($lit['json'], \JSON_UNESCAPED_UNICODE)));
        }
        if ('0' === $this->u17fLinkCount($this->februaryPlanId)) {
            throw new RuntimeException('témoin : les vacances de février devraient porter la passerelle « U17F1 ↔ U15F1 » cochée');
        }
        $this->reserveU17f($this->februaryPlanId);
    }

    /**
     * Ce qui la concerne en plus, dans le planning où on la décoche : une séance verrouillée (une version générée, dont on
     * verrouille une séance de « U17F1 ») ou un groupe de deux réservé le mercredi à 19:30 au « Gymnase Sud » (geste de
     * la réservation de groupe : une réservation par membre).
     */
    #[Given('/^dans (?P<planning>le planning de saison|les vacances de février), (?P<plus>une séance verrouillée|un groupe avec « U15F1 », réservé le mercredi à 19:30)$/u')]
    public function ceQuiLaConcerneEnPlus(string $planning, string $plus): void
    {
        $planId = $this->u17fPlanId($planning);
        if ('une séance verrouillée' === $plus) {
            $version = $this->generateSmallClubPeriodVersion($planId);
            if ('COMPLETED' !== $version['status']) {
                throw new RuntimeException(\sprintf('la génération où verrouiller une séance n\'a pas abouti (statut « %s »)', $version['status']));
            }
            $slotId = $this->dbalScalar(
                \sprintf('SELECT COALESCE(MIN(id::text), \'\') AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\' AND lock_level=\'NONE\' AND NOT (day_of_week=%d AND start_time=\'21:00\')', $version['id'], $this->smallClubTeamIds['U17F1'], $this->u17fOwnDay($planId)),
                admin: true,
            );
            if ('' === $slotId) {
                throw new RuntimeException('témoin : la version générée devrait donner à « U17F1 » une séance libre à verrouiller');
            }
            $locked = $this->apiPost(\sprintf('schedule-slots/%s/manual-edit/lock', $slotId), ['lockLevel' => 'HARD'], $this->token);
            if (200 !== $locked['status']) {
                throw new RuntimeException(\sprintf('verrouiller la séance de « U17F1 » a répondu %d (200 attendu)', $locked['status']));
            }

            return;
        }
        $members = ['U17F1', 'U15F1'];
        $teamIds = array_map(fn (string $name): string => $this->smallClubTeamIds[$name], $members);
        $this->u17fGroupId = $this->idOf($this->apiPost('shared_training_blocks', ['teamIds' => $teamIds, 'commonSessions' => 1, 'schedulePlanId' => $planId], $this->token), 'groupe de « U17F1 »');
        $reserved = $this->apiPost('reservations/group', [
            'sharedTrainingBlockId' => $this->u17fGroupId, 'venueId' => $this->smallClubVenueIds['Gymnase Sud'], 'dayOfWeek' => 3,
            'startTime' => '19:30', 'durationMinutes' => 90, 'schedulePlanId' => $planId,
        ], $this->token);
        if (!\in_array($reserved['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('réserver le groupe a répondu %d (201 attendu) — corps : %s', $reserved['status'], json_encode($reserved['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->u17fGroupPartnerIds = \array_slice($teamIds, 1);
    }

    /** L'annonce lue avant la fenêtre (ligne 53, annexe 2 C1, C4) : ce qui part, ce qui dort, rien d'autre. */
    #[Then('/^décocher « U17F1 » dans (?P<planning>le planning de saison|les vacances de février) annonce (?P<annonce>.+)$/u')]
    public function decocherU17fAnnonce(string $planning, string $annonce): void
    {
        $expected = self::UNCHECK_ANNOUNCEMENTS[$annonce] ?? throw new RuntimeException(\sprintf('annonce « %s » inconnue du test', $annonce));
        $read = $this->apiGet(\sprintf('plan_teams/%s/uncheck-impact', $this->u17fLineId($this->u17fPlanId($planning))), $this->token);
        if (200 !== $read['status']) {
            throw new RuntimeException(\sprintf('l\'annonce « décocher » a répondu %d (200 attendu) — corps : %s', $read['status'], json_encode($read['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $lines = [];
        foreach (\is_array($read['json']['lines'] ?? null) ? $read['json']['lines'] : [] as $line) {
            if (\is_array($line) && \is_string($line['key'] ?? null)) {
                $lines[$line['key']] = \sprintf('%s|%s', json_encode($line['count'] ?? null), \is_string($line['effect'] ?? null) ? $line['effect'] : '?');
            }
        }
        ksort($lines);
        if ($expected !== $lines) {
            throw new RuntimeException(\sprintf('l\'annonce « décocher » devrait dire « %s » : attendu %s, lu %s', $annonce, json_encode($expected), json_encode($lines)));
        }
        $token = $read['json']['confirmToken'] ?? null;
        if (!\is_string($token) || '' === $token) {
            throw new RuntimeException('l\'annonce « décocher » doit servir un jeton (E4 : décocher ce qui retire une réservation ou un verrou l\'exige)');
        }
        $this->u17fConfirmToken = $token;
    }

    /** Le geste de la case, sur l'alerte vue : le jeton de l'annonce part toujours avec lui (E4, annexe 2). */
    #[When('/^je décoche « U17F1 » dans (?P<planning>le planning de saison|les vacances de février)$/u')]
    public function jeDecocheU17f(string $planning): void
    {
        $planId = $this->u17fPlanId($planning);
        $written = $this->apiPut(\sprintf('plan_teams/%s?confirm=%s', $this->u17fLineId($planId), rawurlencode($this->u17fConfirmToken)), ['participates' => false], $this->token);
        if (200 !== $written['status'] || 'false' !== $this->caseIn($planId, 'team', $this->smallClubTeamIds['U17F1'])) {
            throw new RuntimeException(\sprintf('décocher « U17F1 » a répondu %d (200 attendu), ou sa case est restée cochée — corps : %s', $written['status'], json_encode($written['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Annexe 2 C1, C4 : ses réservations (la sienne, sa part du groupe) et sa séance verrouillée partent ; les autres membres gardent la leur. */
    #[Then('ses créneaux réservés et sa séance verrouillée y sont retirés, pas ceux des autres membres de son groupe')]
    public function sesReservationsEtSonVerrouSontRetires(): void
    {
        $planId = $this->currentPeriodPlanId;
        $u17f = $this->smallClubTeamIds['U17F1'];
        $own = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM reservation WHERE schedule_plan_id=\'%s\' AND team_id=\'%s\'', $planId, $u17f), admin: true);
        if ('0' !== $own) {
            throw new RuntimeException(\sprintf('décochée, « U17F1 » garde %s créneau(x) réservé(s) dans ce planning', $own));
        }
        foreach ($this->u17fGroupPartnerIds as $partnerId) {
            $kept = $this->dbalScalar(
                \sprintf('SELECT COUNT(*) AS behatval FROM reservation WHERE schedule_plan_id=\'%s\' AND team_id=\'%s\' AND day_of_week=3 AND start_time=\'19:30\'', $planId, $partnerId),
                admin: true,
            );
            if ('1' !== $kept) {
                throw new RuntimeException(\sprintf('un autre membre du groupe devrait garder sa réservation du mercredi 19:30 (lignes lues : %s)', $kept));
            }
        }
        $locks = $this->dbalScalar(
            \sprintf(
                'SELECT COUNT(t.id) AS behatval FROM schedule_plan p JOIN schedule_slot_template t ON t.schedule_id = p.lock_source_schedule_id'
                . ' WHERE p.id=\'%s\' AND t.team_id=\'%s\' AND t.lock_level=\'HARD\' AND t.lock_origin=\'MANUAL\'',
                $planId,
                $u17f,
            ),
            admin: true,
        );
        if ('0' !== $locks) {
            throw new RuntimeException(\sprintf('décochée, « U17F1 » garde %s séance(s) verrouillée(s) que « Régénérer » reprendrait', $locks));
        }
    }

    #[When('/^je génère (?P<planning>le planning de saison|les vacances de février)$/u')]
    public function jeGenereLePlanningDeU17f(string $planning): void
    {
        $this->u17fVersionId = $this->u17fGenerate($this->u17fPlanId($planning));
    }

    /** Ligne 53 : décochée, l'équipe n'a aucune séance ; ses règles, sa passerelle et son groupe restent en base, hors de la demande au moteur. */
    #[Then('« U17F1 » n\'y a aucune séance, et sa règle, sa passerelle et son groupe, gardés, ne partent pas au moteur')]
    public function u17fSansSeanceEtCeQuiLaConcerneDort(): void
    {
        $u17f = $this->smallClubTeamIds['U17F1'];
        $counts = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) || \'|\' || COUNT(*) FILTER (WHERE team_id = \'%s\') AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\'', $u17f, $this->u17fVersionId),
            admin: true,
        );
        [$total, $own] = explode('|', $counts) + [1 => ''];
        if ('0' === $total) {
            throw new RuntimeException('la version est vide : « aucune séance » ne prouverait rien');
        }
        if ('0' !== $own) {
            throw new RuntimeException(\sprintf('décochée, « U17F1 » reçoit %s séance(s)', $own));
        }
        $sent = $this->u17fSentToEngine($this->u17fVersionId);
        if ('0|0|0|0' !== $sent) {
            throw new RuntimeException(\sprintf('décochée, « U17F1 » part au moteur (équipe|règle|passerelle|groupe = %s, 0|0|0|0 attendu)', $sent));
        }
        $kept = $this->u17fKeptIn($this->currentPeriodPlanId);
        $expected = '' === $this->u17fGroupId ? '1|1|1|' : '1|1|1|1';
        if ($expected !== $kept) {
            throw new RuntimeException(\sprintf('décochée, sa règle, sa passerelle et son groupe restent dans ce planning (règle|allumée|passerelle|groupe = %s, %s attendu)', $kept, $expected));
        }
    }

    /** Ligne 53 : rien ne bouge dans l'autre planning ; sa case, sa réservation, sa règle allumée et sa passerelle y sont. */
    #[Then('/^(?P<autre>le planning de saison|les vacances de février) garde « U17F1 » cochée, son créneau réservé, sa règle et sa passerelle$/u')]
    public function lAutrePlanningGardeU17f(string $autre): void
    {
        $planId = $this->u17fPlanId($autre, false);
        $case = $this->caseIn($planId, 'team', $this->smallClubTeamIds['U17F1']);
        $day = $this->u17fOwnDay($planId);
        $reserved = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM reservation WHERE schedule_plan_id=\'%s\' AND team_id=\'%s\' AND day_of_week=%d AND start_time=\'21:00\'', $planId, $this->smallClubTeamIds['U17F1'], $day),
            admin: true,
        );
        $kept = $this->u17fKeptIn($planId);
        if ('true' !== $case || '1' !== $reserved || !str_starts_with($kept, '1|1|1|')) {
            throw new RuntimeException(\sprintf('%s devrait rester tel quel : case « %s », créneau réservé %s (1 attendu), règle|allumée|passerelle|groupe = %s', $autre, $case, $reserved, $kept));
        }
    }

    #[When('/^je recoche « U17F1 » dans (?P<planning>le planning de saison|les vacances de février) et je régénère$/u')]
    public function jeRecocheU17fEtRegenere(string $planning): void
    {
        $planId = $this->u17fPlanId($planning);
        $this->checkInPlan($planId, 'team', $this->smallClubTeamIds['U17F1'], true, $this->token);
        $this->u17fVersionId = $this->u17fGenerate($planId);
    }

    /** Ligne 53 : recochée, ses règles, sa passerelle et son groupe reviennent tels quels ; ses réservations ne reviennent pas. */
    #[Then('/^« U17F1 » y respecte « pas avant 19:30 », sa passerelle et son groupe repartent au moteur, et elle n\'a plus de créneau réservé$/u')]
    public function u17fRecocheeRetrouveSesReglesSansReservation(): void
    {
        $u17f = $this->smallClubTeamIds['U17F1'];
        $sessions = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) || \'|\' || COUNT(*) FILTER (WHERE start_time < \'19:30\') AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'', $this->u17fVersionId, $u17f),
            admin: true,
        );
        [$total, $early] = explode('|', $sessions) + [1 => ''];
        if ('0' === $total || '0' !== $early) {
            throw new RuntimeException(\sprintf('recochée, « U17F1 » devrait avoir des séances, toutes à 19:30 ou après (séances %s, avant 19:30 : %s)', $total, $early));
        }
        $sent = $this->u17fSentToEngine($this->u17fVersionId);
        $expected = '' === $this->u17fGroupId ? '1|1|1|0' : '1|1|1|1';
        if ($expected !== $sent) {
            throw new RuntimeException(\sprintf('recochée, « U17F1 », sa règle, sa passerelle et son groupe repartent au moteur (équipe|règle|passerelle|groupe = %s, %s attendu)', $sent, $expected));
        }
        $reserved = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM reservation WHERE schedule_plan_id=\'%s\' AND team_id=\'%s\'', $this->currentPeriodPlanId, $u17f), admin: true);
        if ('0' !== $reserved) {
            throw new RuntimeException(\sprintf('recochée, « U17F1 » retrouve %s créneau(x) réservé(s) : une réservation retirée ne revient pas', $reserved));
        }
    }

    /**
     * Restaure le pointeur du socle (comme SeasonGenerationContext) et retire tout ce que le
     * scénario a créé — quoi qu'il arrive (succès, échec, exception).
     */
    #[AfterScenario]
    public function nettoyer(): void
    {
        if ('' === $this->token) {
            return;
        }

        // Restaure « socle en vigueur » : la version d'entrée si elle existe encore, sinon la plus
        // fraîche COMPLETED. Ce qui compte pour les autres scénarios, c'est l'état « en vigueur ».
        if ('' !== $this->clubId) {
            $target = '';
            if ('' !== $this->chosenAtEntry
                && '1' === $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule WHERE id=\'%s\'', $this->chosenAtEntry), admin: true)) {
                $target = $this->chosenAtEntry;
            }
            if ('' === $target) {
                $target = $this->freshestCompletedSeasonVersion();
            }
            if ('' !== $target) {
                $this->pointSocleTo($target);
            }
        }

        // La séance déplacée ou verrouillée d'une copie de travail validée (désormais en vigueur) : remise à sa place.
        if ('' !== $this->touchedSessionId && '' !== $this->touchedSessionBefore) {
            [$venueId, $day, $start, $lock, $origin] = explode('|', $this->touchedSessionBefore);
            $this->dbalExec(
                \sprintf(
                    'UPDATE schedule_slot_template SET venue_id=\'%s\', day_of_week=%d, start_time=\'%s\', lock_level=\'%s\', lock_origin=%s WHERE id=\'%s\'',
                    $venueId,
                    (int) $day,
                    $start,
                    $lock,
                    '' === $origin ? 'NULL' : \sprintf('\'%s\'', $origin),
                    $this->touchedSessionId,
                ),
                admin: true,
            );
        }
        if ('' !== $this->renamedTeamId) {
            $this->putTeamName($this->renamedTeamId, $this->renamedTeamName);
        }
        if ('' !== $this->renamedGroupId) {
            $this->putGroupLabel($this->renamedGroupId, $this->renamedGroupLabel);
        }

        if ('' !== $this->addedSocleSlotId) {
            $this->apiDelete(\sprintf('venue_training_slots/%s', $this->addedSocleSlotId), $this->token);
        }
        if ('' !== $this->pendingSocleSlotId) {
            $this->apiDelete(\sprintf('venue_training_slots/%s', $this->pendingSocleSlotId), $this->token);
        }

        // Le coach principal changé sans valider : le lien posé part, la ligne d'origine revient sous son identifiant
        // (la copie en vigueur la cite) — si elle n'est pas déjà là.
        if ('' !== $this->replacingMainLinkId) {
            $this->dbalExec(\sprintf('DELETE FROM team_coach WHERE id=\'%s\'', $this->replacingMainLinkId), admin: true);
        }
        if ('' !== $this->originalMainLink) {
            [$linkId, $teamId, $coachId, $seasonId, $createdAt] = explode('|', $this->originalMainLink);
            $this->dbalExec(
                \sprintf(
                    'INSERT INTO team_coach (id, version, created_at, updated_at, club_id, season_id, team_id, coach_id, role, wish_recipient) VALUES (\'%s\', 1, \'%s\', now(), \'%s\', \'%s\', \'%s\', \'%s\', \'MAIN\', false) ON CONFLICT (id) DO NOTHING',
                    $linkId,
                    $createdAt,
                    $this->clubId,
                    $seasonId,
                    $teamId,
                    $coachId,
                ),
                admin: true,
            );
        }

        // La copie de travail jamais validée part ; l'étoile revient sur la version en vigueur.
        if ('' !== $this->workCopyId && '' !== $this->clubId) {
            $chosen = $this->dbalScalar(\sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' AND season_id=\'%s\'', $this->clubId, $this->seasonId), admin: true);
            if ($chosen !== $this->workCopyId) {
                $this->dbalExec(\sprintf('UPDATE schedule_plan SET lock_source_schedule_id=chosen_schedule_id WHERE club_id=\'%s\' AND type=\'SEASON\' AND season_id=\'%s\'', $this->clubId, $this->seasonId), admin: true);
                $this->dbalExec(\sprintf('DELETE FROM schedule_slot_template WHERE schedule_id=\'%s\'', $this->workCopyId), admin: true);
                $this->dbalExec(\sprintf('DELETE FROM schedule WHERE id=\'%s\'', $this->workCopyId), admin: true);
            }
        }

        // La collecte des vacances à venir : purgée par la bascule en cas de succès, retirée
        // ici défensivement si le scénario s'est arrêté avant (DELETE tolérant).
        if ('' !== $this->collecteWishId) {
            $this->dbalExec(\sprintf('DELETE FROM coach_wish WHERE id=\'%s\'', $this->collecteWishId), admin: true);
        }
        if ('' !== $this->collecteCampaignId) {
            $this->dbalExec(\sprintf('DELETE FROM coach_wish_campaign WHERE id=\'%s\'', $this->collecteCampaignId), admin: true);
        }

        // Le planning de période à venir : son entrée survit à la bascule (l'entrée n'est jamais
        // détruite), on la retire ; DELETE tolérant si elle a déjà disparu.
        foreach ([$this->futureEntryId, $this->refusedEntryId, $this->collecteEntryId, $this->holidayEntryId] as $entryId) {
            if ('' !== $entryId) {
                $this->apiDelete(\sprintf('calendar_entries/%s', $entryId), $this->token);
            }
        }

        // Le planning déjà commencé, semé en base : on le retire en base (plan puis entrée).
        if ('' !== $this->startedPlanId) {
            $this->dbalExec(\sprintf('DELETE FROM schedule_plan WHERE id=\'%s\'', $this->startedPlanId), admin: true);
        }
        if ('' !== $this->startedEntryId) {
            $this->dbalExec(\sprintf('DELETE FROM calendar_entry WHERE id=\'%s\'', $this->startedEntryId), admin: true);
        }

        if ('' !== $this->assistantLinkId) {
            $this->dbalExec(\sprintf('DELETE FROM team_coach WHERE id=\'%s\'', $this->assistantLinkId), admin: true);
        }
        // Lot 12, PR 2 : la marque que les gestes du scénario ont posée sur le planning de saison du club de démonstration part.
        if ('' !== $this->seasonMarkAtEntry && '' !== $this->clubId) {
            $this->dbalExec(
                \sprintf(
                    'UPDATE schedule_plan SET structure_changed_at = %s WHERE club_id=\'%s\' AND type=\'SEASON\' AND season_id=\'%s\'',
                    'null' === $this->seasonMarkAtEntry ? 'NULL' : \sprintf('\'%s\'', $this->seasonMarkAtEntry),
                    $this->clubId,
                    $this->seasonId,
                ),
                admin: true,
            );
        }

        $this->teardownSmallClub();
    }

    /**
     * Le plan du planning nommé ; celui où on décoche devient le planning courant des étapes qui suivent.
     */
    private function u17fPlanId(string $planning, bool $current = true): string
    {
        $planId = 'le planning de saison' === $planning ? $this->soclePlanId() : $this->februaryPlanId;
        if ($current) {
            $this->currentPeriodPlanId = $planId;
        }

        return $planId;
    }

    /** La case de « U17F1 » dans un plan (`plan_team`). */
    private function u17fLineId(string $planId): string
    {
        $lineId = $this->dbalScalar(
            \sprintf('SELECT COALESCE(MIN(id::text), \'\') AS behatval FROM plan_team WHERE schedule_plan_id=\'%s\' AND team_id=\'%s\'', $planId, $this->smallClubTeamIds['U17F1']),
            admin: true,
        );
        if ('' === $lineId) {
            throw new RuntimeException(\sprintf('« U17F1 » n\'a pas de case dans le plan %s', $planId));
        }

        return $lineId;
    }

    /** Le jour du créneau réservé de « U17F1 » d'un plan : mardi au planning de saison, jeudi en février, à 21:00 au « Gymnase Nord ». */
    private function u17fOwnDay(string $planId): int
    {
        return $planId === $this->februaryPlanId ? 4 : 2;
    }

    private function reserveU17f(string $planId): void
    {
        $day = $this->u17fOwnDay($planId);
        $reserved = $this->apiPost('reservations', [
            'teamId' => $this->smallClubTeamIds['U17F1'], 'venueId' => $this->smallClubVenueIds['Gymnase Nord'], 'dayOfWeek' => $day,
            'startTime' => '21:00', 'durationMinutes' => 90, 'schedulePlanId' => $planId,
        ], $this->token);
        if (201 !== $reserved['status']) {
            throw new RuntimeException(\sprintf('réserver un créneau pour « U17F1 » a répondu %d (201 attendu) — corps : %s', $reserved['status'], json_encode($reserved['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Une version générée du plan (planning de saison ou période), aboutie ; rend son id. */
    private function u17fGenerate(string $planId): string
    {
        if ($planId === $this->soclePlanId()) {
            return $this->generateSmallClubSeason();
        }
        $version = $this->generateSmallClubPeriodVersion($planId);
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la génération des vacances de février n\'a pas abouti (statut « %s »)', $version['status']));
        }

        return $version['id'];
    }

    private function u17fLinkCount(string $planId): string
    {
        $u17f = $this->smallClubTeamIds['U17F1'];

        return $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM plan_team_link WHERE schedule_plan_id=\'%s\' AND participates AND (team_a_id=\'%s\' OR team_b_id=\'%s\')', $planId, $u17f, $u17f),
            admin: true,
        );
    }

    /**
     * Ce qui reste de « U17F1 » dans un plan : `règle|allumée|passerelle|groupe` (1 ou 0 ; groupe vide sans groupe au scénario).
     * La règle est celle du planning de saison, ou sa copie dans la période.
     */
    private function u17fKeptIn(string $planId): string
    {
        $where = $planId === $this->februaryPlanId
            ? \sprintf('copied_from_id=\'%s\' AND schedule_plan_id=\'%s\'', $this->u17fRuleId, $planId)
            : \sprintf('id=\'%s\'', $this->u17fRuleId);
        $rule = $this->dbalScalar(\sprintf('SELECT COUNT(*) || \'|\' || COUNT(*) FILTER (WHERE is_active) AS behatval FROM "constraint" WHERE %s', $where), admin: true);
        $link = '0' === $this->u17fLinkCount($planId) ? '0' : '1';
        $group = '';
        if ('' !== $this->u17fGroupId && $planId === $this->currentPeriodPlanId) {
            $group = $this->dbalScalar(
                \sprintf('SELECT COUNT(*) AS behatval FROM shared_training_block_team WHERE block_id=\'%s\' AND team_id=\'%s\'', $this->u17fGroupId, $this->smallClubTeamIds['U17F1']),
                admin: true,
            );
        }

        return \sprintf('%s|%s|%s', $rule, $link, $group);
    }

    /**
     * Ce que la demande au moteur d'une version porte de « U17F1 » : `équipe|règle|passerelle|groupe`, chacun compté (la
     * règle par son id d'origine, que la période envoie avec un suffixe).
     */
    private function u17fSentToEngine(string $versionId): string
    {
        $u17f = $this->smallClubTeamIds['U17F1'];

        return $this->dbalScalar(
            \sprintf(
                'SELECT'
                . ' (SELECT COUNT(*) FROM jsonb_array_elements(s.snapshot_data::jsonb->\'teams\') t WHERE t->>\'id\' = \'%1$s\')'
                . ' || \'|\' || (SELECT COUNT(*) FROM jsonb_array_elements(s.snapshot_data::jsonb->\'constraints\') c WHERE c->>\'id\' = \'%2$s\' OR c->>\'id\' LIKE \'%2$s:%%\')'
                . ' || \'|\' || (SELECT COUNT(*) FROM jsonb_array_elements(s.snapshot_data::jsonb->\'teamLinks\') l WHERE l->>\'teamAId\' = \'%1$s\' OR l->>\'teamBId\' = \'%1$s\')'
                . ' || \'|\' || (SELECT COUNT(*) FROM jsonb_array_elements(s.snapshot_data::jsonb->\'sharedBlocks\') b WHERE b->\'teamIds\' @> to_jsonb(\'%1$s\'::text))'
                . ' AS behatval FROM schedule s WHERE s.id=\'%3$s\'',
                $u17f,
                $this->u17fRuleId,
                $versionId,
            ),
            admin: true,
        );
    }

    /**
     * Une version du plan, générée maintenant (témoins : elle aboutit et n'est pas vide), et les lignes que sa demande
     * enregistrée émet pour « SM1 pas avant … » (son identifiant, ou ses suffixes par équipe) : `équipe=heure`, triées.
     *
     * @return array{0: array{id: string, status: string}, 1: string}
     */
    private function sm1LinesOfANewVersion(string $planId): array
    {
        $version = $this->generateSmallClubPeriodVersion($planId);
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la génération du planning de période n\'a pas abouti (statut « %s »)', $version['status']));
        }
        if ('0' === $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\'', $version['id']), admin: true)) {
            throw new RuntimeException('la version du planning de période est vide : le verdict ne prouverait rien');
        }
        $rows = $this->dbalScalar(
            \sprintf(
                'SELECT COALESCE(string_agg((c->>\'scopeTargetId\') || \'=\' || COALESCE(c->\'config\'->>\'minStartTime\', \'\'), \',\' ORDER BY c->>\'scopeTargetId\'), \'\') AS behatval'
                . ' FROM schedule s, jsonb_array_elements(s.snapshot_data::jsonb->\'constraints\') c WHERE s.id=\'%s\' AND (c->>\'id\' = \'%s\' OR c->>\'id\' LIKE \'%s:%%\')',
                $version['id'],
                $this->sm1RuleId,
                $this->sm1RuleId,
            ),
            admin: true,
        );

        return [$version, $rows];
    }

    /** Des vacances nées maintenant du planning de saison en vigueur (le geste « Adapter ») ; rend leur plan. */
    private function holidayPlanBornNow(string $title, string $monday): string
    {
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period', 'periodType' => 'holiday', 'title' => $title,
            'startDate' => $monday, 'endDate' => date('Y-m-d', (int) strtotime($monday . ' +4 days')),
        ], $this->token);

        return $this->openSmallClubPeriodPlan($this->idOf($entry, $title));
    }

    /**
     * Les règles d'un plan, telles que les sert la liste que lit l'étape Contraintes, toutes pages.
     *
     * @return list<array<mixed>>
     */
    private function rulesOfPlan(string $planId): array
    {
        $rules = [];
        for ($page = 1; $page <= 20; ++$page) {
            $response = $this->apiGet(\sprintf('constraints?schedulePlanId=%s&page=%d', $planId, $page), $this->token);
            if (200 !== $response['status']) {
                throw new RuntimeException(\sprintf('lire les règles du plan %s a répondu %d (200 attendu)', $planId, $response['status']));
            }
            $members = $response['json']['member'] ?? [];
            $members = array_values(array_filter(\is_array($members) ? $members : [], 'is_array'));
            if ([] === $members) {
                break;
            }
            array_push($rules, ...$members);
        }

        return $rules;
    }

    /**
     * La copie de « SM1 pas avant 20:30 » que sert la liste d'un plan de période : rangée dans ce plan, d'origine la règle
     * du planning de saison. Absente : lève, ou `[]` quand `$required` est faux.
     *
     * @return array<mixed>
     */
    private function sm1CopyIn(string $planId, bool $required = true): array
    {
        foreach ($this->rulesOfPlan($planId) as $rule) {
            if ($this->sm1RuleId === ($rule['copiedFromId'] ?? null) && $planId === ($rule['schedulePlanId'] ?? null)) {
                return $rule;
            }
        }
        if ($required) {
            throw new RuntimeException(\sprintf('la liste des règles du plan %s ne sert pas sa copie de « SM1 pas avant 20:30 » (règle d\'origine %s)', $planId, $this->sm1RuleId));
        }

        return [];
    }

    /**
     * La copie d'une règle du planning de saison que sert la liste d'un plan de période ; `[]` sans elle.
     *
     * @return array<mixed>
     */
    private function copyOf(string $planId, string $originId): array
    {
        foreach ($this->rulesOfPlan($planId) as $rule) {
            if ($originId === ($rule['copiedFromId'] ?? null) && $planId === ($rule['schedulePlanId'] ?? null)) {
                return $rule;
            }
        }

        return [];
    }

    /**
     * Lot 11 : les cases de passerelle d'un plan (`passerelle:cochée:intensité`, triées). La passerelle vit dans la
     * structure ; ce qu'un planning en retient est sa case, lue ici en base.
     */
    /** Lot 11, C5 : « A ↔ B » créée dans la structure (`POST /api/team_links`, sans planning) ; rend son id. */
    private function createRetakeLink(string $link): string
    {
        $names = explode(' ↔ ', $link);
        if (2 !== \count($names) || !isset($this->smallClubTeamIds[$names[0]], $this->smallClubTeamIds[$names[1]])) {
            throw new RuntimeException(\sprintf('passerelle inconnue du petit club : « %s »', $link));
        }
        $created = $this->apiPost('team_links', [
            'teamAId' => $this->smallClubTeamIds[$names[0]], 'teamBId' => $this->smallClubTeamIds[$names[1]], 'linkType' => 'NOT_SIMULTANEOUS',
        ], $this->token);

        return $this->retakeLinkIds[$link] = $this->idOf($created, \sprintf('passerelle « %s »', $link));
    }

    private function linkCasesOf(string $planId): string
    {
        return $this->dbalScalar(
            \sprintf('SELECT COALESCE(string_agg(team_link_id || \':\' || participates || \':\' || training_intensity, \',\' ORDER BY team_link_id), \'\') AS behatval FROM plan_team_link WHERE schedule_plan_id=\'%s\'', $planId),
            admin: true,
        );
    }

    /**
     * Une ligne par identifiant : une liste non paginée resservie à chaque page n'est comptée qu'une fois.
     *
     * @param list<array<mixed>> $rows
     *
     * @return list<array<mixed>>
     */
    private function uniqueById(array $rows): array
    {
        $unique = [];
        foreach ($rows as $row) {
            $unique[(string) ($row['id'] ?? '')] = $row;
        }
        ksort($unique);

        return array_values($unique);
    }

    /**
     * Ce que servent les listes de règles des plans nommés, triées par identifiant, et leurs cases de passerelle.
     *
     * @param list<string> $planIds
     *
     * @return array<string, mixed>
     */
    private function rulesAndLinksServedTo(array $planIds): array
    {
        $state = [];
        foreach ($planIds as $planId) {
            $state[$planId] = ['rules' => $this->uniqueById($this->rulesOfPlan($planId)), 'links' => $this->linkCasesOf($planId)];
        }

        return $state;
    }

    /** La fermeture du Gymnase Nord reste la règle de l'entrée de février, et la liste de février la sert, datée. */
    private function theNordClosureIsServedToFebruary(): void
    {
        foreach ($this->rulesOfPlan($this->februaryPlanId) as $rule) {
            if ($this->nordClosureRuleId === ($rule['id'] ?? null)) {
                if (true !== ($rule['dated'] ?? null) || $this->februaryEntryId !== ($rule['calendarEntryId'] ?? null) || true !== ($rule['isActive'] ?? null)) {
                    throw new RuntimeException(\sprintf('la fermeture du Gymnase Nord devrait rester la règle datée de février, allumée ; servie : %s', json_encode($rule, \JSON_UNESCAPED_UNICODE)));
                }

                return;
            }
        }

        throw new RuntimeException(\sprintf('février ne sert plus la fermeture du Gymnase Nord (%s)', $this->nordClosureRuleId));
    }

    /**
     * La règle datée de la fermeture, telle que la sert la liste d'une de ses semaines : présente, marquée `dated`.
     *
     * @return array<mixed>
     */
    private function datedRuleServedTo(string $planId, string $where): array
    {
        foreach ($this->rulesOfPlan($planId) as $rule) {
            if ($this->sm1RuleId === ($rule['id'] ?? null)) {
                if (true !== ($rule['dated'] ?? null)) {
                    throw new RuntimeException(\sprintf('%s sert la règle datée sans la dire datée (`dated: true` attendu) : %s', $where, json_encode($rule, \JSON_UNESCAPED_UNICODE)));
                }

                return $rule;
            }
        }

        throw new RuntimeException(\sprintf('%s ne sert pas la règle datée de sa fermeture (%s)', $where, $this->sm1RuleId));
    }

    /** `team|<id>` ou `venue|<id>` : l'équipe ou le gymnase du petit club qui porte ce nom. */
    private function namedObject(string $name): string
    {
        if (isset($this->smallClubTeamIds[$name])) {
            return 'team|' . $this->smallClubTeamIds[$name];
        }
        if (isset($this->smallClubVenueIds[$name])) {
            return 'venue|' . $this->smallClubVenueIds[$name];
        }

        throw new RuntimeException(\sprintf('« %s » ne nomme ni une équipe ni un gymnase du petit club', $name));
    }

    /**
     * L'état « en attente » du planning de saison, tel que l'écran le lit.
     *
     * @return array<mixed>
     */
    private function pendingChanges(): array
    {
        $pending = $this->apiGet(\sprintf('schedule_plans/%s/pending-changes', $this->soclePlanId()), $this->token);
        if (200 !== $pending['status']) {
            throw new RuntimeException(\sprintf('lire ce qui attend la validation a répondu %d (200 attendu)', $pending['status']));
        }

        return $pending['json'];
    }

    private function soclePlanId(): string
    {
        return $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' AND season_id=\'%s\'', $this->clubId, $this->seasonId), admin: true);
    }

    /**
     * La grille d'un plan lue par l'API, toutes pages : `gymnase|jour|heure|durée|capacité`, triée. `''` = la
     * liste par défaut, celle du planning de saison.
     *
     * @return list<string>
     */
    private function gridOf(string $planId): array
    {
        $query = \sprintf('venue_training_slots?schedulePlanId=%s&', '' === $planId ? $this->soclePlanId() : $planId);
        $grid = [];
        for ($page = 1; $page <= 50; ++$page) {
            $response = $this->apiGet($query . 'page=' . $page, $this->token);
            if (200 !== $response['status']) {
                throw new RuntimeException(\sprintf('lire la grille a répondu %d (200 attendu)', $response['status']));
            }
            $members = $response['json']['member'] ?? [];
            $members = array_values(array_filter(\is_array($members) ? $members : [], 'is_array'));
            foreach ($members as $slot) {
                $start = \is_string($slot['startTime'] ?? null) ? $slot['startTime'] : '';
                $grid[] = \sprintf('%s|%s|%s|%s|%s', \is_string($slot['venueId'] ?? null) ? $slot['venueId'] : '', \is_int($slot['dayOfWeek'] ?? null) ? $slot['dayOfWeek'] : '', 1 === preg_match('/T?(\d{2}:\d{2})/', $start, $m) ? $m[1] : $start, \is_int($slot['durationMinutes'] ?? null) ? $slot['durationMinutes'] : '', \is_int($slot['capacity'] ?? null) ? $slot['capacity'] : '');
            }
            // Jusqu'à la page vide : `totalItems` de cette liste ne compte que la page (30 lus, 82 en base).
            if ([] === $members) {
                break;
            }
        }
        sort($grid);

        return $grid;
    }

    private function freshestCompletedSeasonVersion(): string
    {
        $id = $this->dbalScalar(
            \sprintf('SELECT s.id AS behatval FROM schedule s JOIN schedule_plan p ON p.id=s.schedule_plan_id WHERE s.club_id=\'%s\' AND p.type=\'SEASON\' AND s.status=\'COMPLETED\' ORDER BY s.created_at DESC LIMIT 1', $this->clubId),
            admin: true,
        );

        // dbal:run-sql rend une ligne « [OK] … empty result set. » quand rien ne sort : ce n'est pas
        // un identifiant. On ne garde qu'une valeur en forme d'UUID.
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) ? $id : '';
    }

    private function pointSocleTo(string $scheduleId): void
    {
        $value = '' === $scheduleId ? 'NULL' : \sprintf('\'%s\'', $scheduleId);
        $this->dbalExec(
            \sprintf('UPDATE schedule_plan SET chosen_schedule_id=%s WHERE club_id=\'%s\' AND type=\'SEASON\'', $value, $this->clubId),
            admin: true,
        );
    }

    /**
     * @param array{status: int, json: array<mixed>} $response
     */
    private function idOf(array $response, string $what): string
    {
        $id = $response['json']['id'] ?? null;
        if (!\is_string($id) || '' === $id) {
            throw new RuntimeException(\sprintf('création %s sans identifiant en retour (HTTP %d)', $what, $response['status']));
        }

        return $id;
    }

    /**
     * L'annonce de la validation d'une version, telle que le dialogue la lit.
     *
     * @return array<mixed>
     */
    private function validateImpactOf(string $versionId): array
    {
        $impact = $this->apiGet(\sprintf('schedules/%s/validate-impact', $versionId), $this->token);
        if (200 !== $impact['status'] || !\is_string($impact['json']['changesToken'] ?? null)) {
            throw new RuntimeException(\sprintf('l\'annonce de la validation a répondu %d, sans jeton de liste ? corps : %s', $impact['status'], json_encode($impact['json'], \JSON_UNESCAPED_UNICODE)));
        }

        return $impact['json'];
    }

    /** Le geste « Valider » du dialogue, après l'annonce : sans jeton, rien n'est supprimé (ADR-0008). */
    private function confirmValidationOf(string $versionId): void
    {
        $validated = $this->apiPost(\sprintf('schedules/%s/validate', $versionId), [], $this->token);
        if (200 !== $validated['status']) {
            throw new RuntimeException(\sprintf('valider, sans jeton, a répondu %d (200 attendu) — corps : %s', $validated['status'], json_encode($validated['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** @return list<array{family: mixed, count: mixed, cold: mixed}> les lignes de l'annonce, triées par famille */
    private function impactLines(): array
    {
        $lines = [];
        foreach (\is_array($this->impact['changes'] ?? null) ? $this->impact['changes'] : [] as $line) {
            if (\is_array($line)) {
                $lines[] = ['family' => $line['family'] ?? null, 'count' => $line['count'] ?? null, 'cold' => $line['cold'] ?? null];
            }
        }
        usort($lines, static fn (array $a, array $b): int => strcmp((string) $a['family'], (string) $b['family']));

        return $lines;
    }

    private function renameATeam(): void
    {
        $this->renamedTeamId = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM team WHERE club_id=\'%s\' AND season_id=\'%s\' ORDER BY id LIMIT 1', $this->clubId, $this->seasonId),
            admin: true,
        );
        $team = $this->apiGet(\sprintf('teams/%s', $this->renamedTeamId), $this->token)['json'];
        $this->renamedTeamName = \is_string($team['name'] ?? null) ? $team['name'] : '';
        if ('' === $this->renamedTeamName) {
            throw new RuntimeException('aucune équipe à renommer — la base est-elle seedée ?');
        }
        $this->putTeamName($this->renamedTeamId, $this->renamedTeamName . ' (renommée)');
    }

    private function putTeamName(string $teamId, string $name): void
    {
        $current = $this->apiGet(\sprintf('teams/%s', $teamId), $this->token)['json'];
        $written = $this->apiPut(\sprintf('teams/%s', $teamId), [
            'name' => $name,
            'sportCategoryId' => $current['sportCategoryId'] ?? null,
            'priorityTierId' => $current['priorityTierId'] ?? null,
            'sessionsPerWeek' => $current['sessionsPerWeek'] ?? null,
            'level' => $current['level'] ?? null,
            'gender' => $current['gender'] ?? null,
            'maxSessionsPerDay' => $current['maxSessionsPerDay'] ?? null,
        ], $this->token);
        if (200 !== $written['status']) {
            throw new RuntimeException(\sprintf('renommer l\'équipe a répondu %d — corps : %s', $written['status'], json_encode($written['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    private function renameAGroup(): void
    {
        $this->renamedGroupId = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM shared_training_block WHERE club_id=\'%s\' AND schedule_plan_id=\'%s\' ORDER BY id LIMIT 1', $this->clubId, $this->soclePlanId()),
            admin: true,
        );
        if ('' === $this->renamedGroupId) {
            throw new RuntimeException('aucun groupe mutualisé au planning de saison — la base est-elle seedée ?');
        }
        $group = $this->apiGet(\sprintf('shared_training_blocks/%s', $this->renamedGroupId), $this->token)['json'];
        $this->renamedGroupLabel = \is_string($group['label'] ?? null) ? $group['label'] : '';
        $this->putGroupLabel($this->renamedGroupId, ('' === $this->renamedGroupLabel ? 'Groupe' : $this->renamedGroupLabel) . ' (renommé)');
    }

    private function putGroupLabel(string $groupId, string $label): void
    {
        $current = $this->apiGet(\sprintf('shared_training_blocks/%s', $groupId), $this->token);
        $written = $this->apiPut(\sprintf('shared_training_blocks/%s', $groupId), [...$current['json'], 'label' => '' === $label ? null : $label], $this->token);
        if (200 !== $written['status']) {
            throw new RuntimeException(\sprintf('renommer le groupe mutualisé a répondu %d — corps : %s', $written['status'], json_encode($written['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Une séance de la copie de travail, libre (ni verrouillée, ni d'un groupe) ; sa place d'avant est retenue. */
    private function aFreeSessionOfTheWorkCopy(): string
    {
        $row = $this->dbalScalar(
            \sprintf(
                'SELECT id || \'|\' || venue_id || \'|\' || day_of_week || \'|\' || to_char(start_time, \'HH24:MI\') || \'|\' || lock_level || \'|\' || COALESCE(lock_origin, \'\') AS behatval'
                . ' FROM schedule_slot_template WHERE schedule_id=\'%s\' AND lock_level=\'NONE\' AND shared_training_block_id IS NULL ORDER BY id LIMIT 1',
                $this->workCopyId,
            ),
            admin: true,
        );
        $parts = explode('|', $row);
        if (6 !== \count($parts)) {
            throw new RuntimeException('aucune séance libre dans la copie de travail — la base est-elle seedée ?');
        }
        $this->touchedSessionId = array_shift($parts);
        $this->touchedSessionBefore = implode('|', $parts);

        return $this->touchedSessionId;
    }

    private function lockASession(string $sessionId): void
    {
        $locked = $this->apiPost(\sprintf('schedule-slots/%s/manual-edit/lock', $sessionId), ['lockLevel' => 'HARD'], $this->token);
        if (200 !== $locked['status']) {
            throw new RuntimeException(\sprintf('verrouiller la séance a répondu %d — corps : %s', $locked['status'], json_encode($locked['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /**
     * Le vrai geste « déplacer » sur la copie de travail : une séance libre vers une case vide de la grille, le même jour.
     * Le verdict du moteur peut refuser une case (règle de l'équipe) : on essaie au plus huit couples séance → case.
     */
    private function moveASession(): string
    {
        $rows = $this->dbalScalar(
            \sprintf(
                'SELECT string_agg(pair, \';\') AS behatval FROM (SELECT s.id || \'|\' || s.venue_id || \'|\' || s.day_of_week || \'|\' || to_char(s.start_time, \'HH24:MI\') || \'|\' || s.lock_level || \'|\' || COALESCE(s.lock_origin, \'\')'
                . ' || \'>\' || g.venue_id || \'|\' || to_char(g.start_time, \'HH24:MI\') AS pair'
                . ' FROM schedule_slot_template s JOIN venue_training_slot g ON g.schedule_plan_id = \'%2$s\' AND g.day_of_week = s.day_of_week AND g.start_time <> s.start_time'
                . ' WHERE s.schedule_id = \'%1$s\' AND s.lock_level = \'NONE\' AND s.shared_training_block_id IS NULL'
                . ' AND NOT EXISTS (SELECT 1 FROM schedule_slot_template o WHERE o.schedule_id = \'%1$s\' AND o.venue_id = g.venue_id AND o.day_of_week = g.day_of_week'
                . ' AND o.start_time < g.start_time + make_interval(mins => g.duration_minutes) AND g.start_time < o.start_time + make_interval(mins => o.duration_minutes))'
                . ' AND NOT EXISTS (SELECT 1 FROM reservation r WHERE r.schedule_plan_id = \'%2$s\' AND r.venue_id = g.venue_id AND r.day_of_week = g.day_of_week AND r.start_time = g.start_time)'
                . ' ORDER BY s.id, g.start_time, g.venue_id LIMIT 8) pairs',
                $this->workCopyId,
                $this->soclePlanId(),
            ),
            admin: true,
        );
        $tried = [];
        foreach ('' === $rows ? [] : explode(';', $rows) as $pair) {
            [$session, $target] = explode('>', $pair);
            $parts = explode('|', $session);
            [$venueId, $start] = explode('|', $target);
            $moved = $this->apiPost(\sprintf('schedule-slots/%s/move', $parts[0]), ['venueId' => $venueId, 'dayOfWeek' => (int) $parts[2], 'startTime' => $start], $this->token);
            if (200 === $moved['status']) {
                $this->touchedSessionId = array_shift($parts);
                $this->touchedSessionBefore = implode('|', $parts);

                return $this->touchedSessionId;
            }
            $tried[] = \sprintf('%d %s', $moved['status'], json_encode($moved['json']['code'] ?? $moved['json']['error'] ?? null, \JSON_UNESCAPED_UNICODE));
        }

        throw new RuntimeException(\sprintf('décor : aucun déplacement accepté sur la copie de travail (%d essais : %s)', \count($tried), implode(' ; ', $tried)));
    }

    /** La coche de l'objet créé dans un plan (`true`, `false`), ou `''` si sa ligne manque. */
    private function createdObjectParticipatesIn(string $planId): string
    {
        [$kind, $id] = explode('|', $this->createdObject);

        return $this->dbalScalar(
            \sprintf('SELECT participates::text AS behatval FROM plan_%s WHERE schedule_plan_id=\'%s\' AND %s_id=\'%s\'', $kind, $planId, $kind, $id),
            admin: true,
        );
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
