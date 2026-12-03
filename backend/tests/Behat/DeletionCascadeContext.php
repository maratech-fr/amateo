<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use App\Tests\PersonTraceSweep;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use DateTimeImmutable;
use DateTimeZone;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

/**
 * Promesse : supprimer une équipe (sans compétition), un gymnase ou un coach emporte ce qui ne
 * vit que par lui — séances, réservations, règles qui le VISENT (portée + cible), liens — et laisse
 * le reste du club tel quel ; la remise à zéro de la saison efface la structure et garde le club,
 * sa saison et son gestionnaire. Lot 6, PR 7b : l'adresse d'un gymnase est sur sa ligne de la saison, et le temps de
 * trajet entre deux gymnases est celui de leur saison ; supprimer un gymnase annonce ses temps de trajet et les emporte
 * avec son adresse (pointage : le balayage de toute la base, {@see PersonTraceSweep}). Supprimer une période emporte tout ce que
 * son planning porte (lot 4, PR 2), et la grille du planning de saison reste.
 *
 * Chantier « bulle », PR 2 (ADR-0008 décisions 3 et 4) : supprimer un objet de la structure (gymnase, équipe, coach) ne
 * supprime aucun planning ; la fenêtre liste chaque planning touché, période terminée comprise, avec ses séances ; après,
 * le planning de saison et la période en cours sont « à revoir » (`structureChanged`), la période terminée ne l'est pas ;
 * « J'ai vu » et une régénération réussie l'éteignent. Décor : `SmallClubFixtureTrait` complet, socle généré et validé,
 * deux vacances transcrites du socle (une version chacune, sans solve) puis datées par pointage (l'API refuse une
 * fenêtre passée), une génération des vacances de février. Les cas nombreux (comptes par planning, autres lignes,
 * participation décochée) : `Integration/Service/DeletionImpactParityTest::testTheAnnouncedPlansAreTheTouchedOnesAndOnlyTheUnfinishedAreMarked`.
 *
 * Décor DÉDIÉ et léger ({@see SmallClubFixtureTrait::registerSmallClub}, puis 3 équipes, 2 gymnases
 * de 6 créneaux, 2 coachs par l'API), une génération du socle (non validé). Les vérités sont des
 * POINTAGES SQL (admin) table par table. Plus bas : `Integration/Api/CascadeDeleteApiTest`
 * (chaque étape du plan de cascade), `Security/ResetSeasonControllerTest` (remise à zéro).
 *
 * Lot 6, PR 2 (la suppression forte) : chaque suppression passe par le geste de la fenêtre — l'annonce lue, puis la
 * confirmation par son jeton ({@see BaseContext::apiDeleteConfirmed}). Une équipe engagée en compétition se supprime,
 * ses matchs et son engagement avec elle ; un gymnase qui accueille des matchs aussi, ses matchs redevenant « à placer ».
 * Décor des matchs : {@see self::buildMatchClub}, matchs déposés par un fichier FBI. Les cas nombreux : `Api/StrongDeletionTest`
 * (jeton), `Api/DeletionTakesClubLocksTest` (verrous), `Security/StrongDeletionAbuseTest` (abus),
 * `Integration/Service/DeletionImpactParityTest` (annoncé == fait, matchs compris).
 */
final class DeletionCascadeContext extends BaseContext
{
    use PlanCheckboxTrait;
    use SmallClubFixtureTrait;

    /** La division FBI jetable du décor des matchs. */
    private const string DIVISION = 'BEHAT SUPPRESSION SM1';

    private const string SALLE_NORD = 'SALLE NORD BEHAT';

    private const string SALLE_SUD = 'SALLE SUD BEHAT';

    private const string KICKOFF = '15:30';

    /** Une date bien passée : le premier match joué fait démarrer le championnat, que le dépôt valide alors seul. */
    private const string PLAYED_DATE = '2020-09-19';

    /** Les colonnes des versions déjà générées : la demande figée garde le nom d'un coach supprimé depuis (lot 6, PR 7a). */
    private const array FROZEN_VERSION_COLUMNS = ['schedule.snapshot_data', 'schedule.payload_graft'];

    private string $clubName = '';

    /** Le samedi de la semaine suivante, au jour du club. */
    private string $matchDate = '';

    /** @var list<list<string>> les lignes du fichier FBI déposé, rejouées par « je réimporte le même fichier FBI » */
    private array $fbiRows = [];

    /** @var array{status: int, json: array<mixed>} */
    private array $lastDelete = ['status' => 0, 'json' => []];

    /** @var array<mixed> la réponse du dernier dépôt FBI */
    private array $lastImport = [];

    /** Le match du gymnase supprimé, et sa date et son heure d'avant la suppression. */
    private string $doomedFixtureId = '';

    /** @var array{matchDate: string, kickoffTime: string} */
    private array $doomedFixtureBefore = ['matchDate' => '', 'kickoffTime' => ''];

    private string $seasonId = '';

    private string $scheduleId = '';

    private int $sudSessionsBefore = 0;

    private int $sessionsOfU15Before = 0;

    /** @var array<string, string> type de règle → id */
    private array $ruleIds = [];

    /** @var array<string, string> nom du gymnase → son adresse, propre au scénario « trois équipes » (lot 6, PR 7b) */
    private array $venueAddresses = [];

    /** @var array<string, string> titre de la période → id de son entrée de calendrier */
    private array $periodEntryIds = [];

    /** @var array<string, string> titre de la période → id de son planning */
    private array $periodPlanIds = [];

    /** @var array<string, int> titre de la période → ses copies de règles, relevées avant sa suppression (bulle, PR 3b) */
    private array $closureRuleCopiesBefore = [];

    /** Les règles du planning de saison, relevées avant la suppression de la période (bulle, PR 3b). */
    private int $seasonRulesBefore = 0;

    /** @var array<string, string> nom de la compétition → id */
    private array $competitionIds = [];

    /** @var array<string, string> nom de l'équipe → id de son amical posé à la main */
    private array $friendlyIds = [];

    /** La compétition d'office « Amicaux » de la saison, relue après le premier amical. */
    private string $amicauxId = '';

    /** @var array<string, string> planning du scénario « à revoir » (saison, février, Noël) → id de son plan */
    private array $structurePlans = [];

    /** L'objet de structure que le scénario « à revoir » supprime : `teams|<id>`, `venues|<id>` ou `coaches|<id>`. */
    private string $doomed = '';

    /** Faux pour le seul coach sans séance : tout autre objet du scénario tient des séances dans chaque planning. */
    private bool $doomedHoldsSessions = true;

    /** Ce dont dépend l'objet du scénario « jeton » et qui sera remplacé par autant : `reservations|<id>` ou `team_coaches|<id>`. */
    private string $dependency = '';

    /** @var array{confirmToken: string, lines: mixed, plans: mixed} l'annonce lue AVANT le remplacement (scénario « jeton ») */
    private array $readImpact = ['confirmToken' => '', 'lines' => null, 'plans' => null];

    /** @var array{status: int, json: array<mixed>} la réponse à la suppression tentée avec le jeton de l'annonce lue */
    private array $staleDeletion = ['status' => 0, 'json' => []];

    /** Le plan du créneau supprimé (saison, ou vacances de février) : la séance verrouillée doit quitter TOUTES ses versions. */
    private string $slotPlanId = '';

    /** Les versions verrouillées de « U15M1 » au créneau, relevées au décor : le refus n'en retire aucune. */
    private int $lockedU15Before = 0;

    /** La version en vigueur du planning de saison, et sa version de travail une fois le planning retravaillé. */
    private string $inForceVersionId = '';

    private string $workVersionId = '';

    /** Le planning des vacances de février, transcrit du socle : chaque séance recopiée y est verrouillée. */
    private string $februaryPlanId = '';

    /** @var array{status: int, json: array<mixed>} la réponse à la suppression d'un créneau sans jeton */
    private array $slotDeletion = ['status' => 0, 'json' => []];

    /** Le coach sans séance « Lou » et son indisponibilité, posés avant la validation du socle : chaque période en a la copie. */
    private string $louCoachId = '';

    private string $louRuleId = '';

    /** @var array{lastName?: string, email?: string, phone?: string} le nom, l'e-mail et le téléphone de Camille, propres au scénario « trois équipes » */
    private array $camilleIdentity = [];

    #[Given('un petit club de trois équipes sans compétition, deux gymnases et deux coachs, dont le planning de saison est généré')]
    public function unPetitClubDeTroisEquipes(): void
    {
        $this->registerSmallClub();
        $this->seasonId = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM season WHERE club_id=\'%s\'', $this->smallClubId), admin: true);

        $categories = $this->apiGet('sport_categories', $this->smallClubToken);
        $category = $categories['json']['member'][0]['id'] ?? null;
        if (!\is_string($category)) {
            throw new RuntimeException('aucune catégorie sportive pour le petit club');
        }
        foreach (['U13M1', 'U15M1', 'SM1'] as $name) {
            $this->smallClubTeamIds[$name] = $this->createdId($this->apiPost('teams', [
                'name' => $name, 'sportCategoryId' => $category, 'priorityTierId' => 3, 'sessionsPerWeek' => 2,
            ], $this->smallClubToken), 'équipe ' . $name);
        }
        foreach (['Gymnase Nord', 'Gymnase Sud'] as $venue) {
            // Lot 6, PR 7b : une adresse propre au scénario, cherchée dans toute la base après la suppression du gymnase.
            $this->venueAddresses[$venue] = \sprintf('%s rue du %s', strtolower(substr($this->smallClubAra, -6)), $venue);
            $venueId = $this->createdId($this->apiPost('venues', ['name' => $venue, 'source' => 'manual', 'address' => $this->venueAddresses[$venue]], $this->smallClubToken), $venue);
            $this->smallClubVenueIds[$venue] = $venueId;
            foreach ([1, 2, 4] as $day) {
                foreach (['18:00', '19:30'] as $start) {
                    $this->createdId($this->apiPost('venue_training_slots', [
                        'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken), 'venueId' => $venueId, 'dayOfWeek' => $day, 'startTime' => $start, 'durationMinutes' => 90, 'capacity' => 1,
                    ], $this->smallClubToken), 'créneau de ' . $venue);
                }
            }
        }
        // Lot 6, PR 7a : Camille porte un nom, un e-mail et un téléphone propres au scénario, cherchés dans toute la base
        // après sa suppression ; Dominique, le prénom seul.
        $this->camilleIdentity = [
            'lastName' => 'Durand-' . ucfirst(strtr(strtolower(substr($this->smallClubAra, -8)), '0123456789', 'ghijklmnop')),
            'email' => 'camille.' . strtolower($this->smallClubAra) . '@smoke.fr',
            'phone' => '06' . substr(str_pad((string) crc32($this->smallClubAra), 8, '0', \STR_PAD_LEFT), 0, 8),
        ];
        $this->smallClubCoachIds['Camille'] = $this->createdId($this->apiPost('coaches', ['firstName' => 'Camille'] + $this->camilleIdentity, $this->smallClubToken), 'coach Camille');
        $this->smallClubCoachIds['Dominique'] = $this->createdId($this->apiPost('coaches', ['firstName' => 'Dominique'], $this->smallClubToken), 'coach Dominique');
        $this->assignSmallClubCoach('Camille', 'U13M1');
        $this->assignSmallClubCoach('Camille', 'U15M1');
        $this->assignSmallClubCoach('Dominique', 'SM1');
    }

    #[Given('/^l\'équipe « (?P<team>[^»]+) » a une réservation au « (?P<venue>[^»]+) » et une règle à elle$/u')]
    public function uneReservationEtUneRegle(string $team, string $venue): void
    {
        $this->createdId($this->apiPost('reservations', [
            'teamId' => $this->smallClubTeamIds[$team], 'venueId' => $this->smallClubVenueIds[$venue],
            'dayOfWeek' => 1, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
        ], $this->smallClubToken), 'réservation de ' . $team);
        $this->ruleIds['équipe'] = $this->createdId($this->apiPost('constraints', [
            'name' => $team . ' · pas avant 18:00', 'scope' => 'TEAM', 'scopeTargetId' => $this->smallClubTeamIds[$team],
            'family' => 'TIME', 'ruleType' => 'HARD', 'config' => ['minStartTime' => '18:00'], 'isActive' => true,
        ], $this->smallClubToken), 'règle de ' . $team);
    }

    #[Given('/^l\'équipe « (?P<team>[^»]+) » a une réservation au « (?P<venue>[^»]+) »$/u')]
    public function uneReservation(string $team, string $venue): void
    {
        $this->createdId($this->apiPost('reservations', [
            'teamId' => $this->smallClubTeamIds[$team], 'venueId' => $this->smallClubVenueIds[$venue],
            'dayOfWeek' => 2, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
        ], $this->smallClubToken), 'réservation de ' . $team);
    }

    #[Given('/^le « (?P<venue>[^»]+) » a une règle à lui$/u')]
    public function leGymnaseAUneRegle(string $venue): void
    {
        $this->ruleIds['gymnase'] = $this->createdId($this->apiPost('constraints', [
            'name' => $venue . ' · au moins une séance', 'scope' => 'FACILITY', 'scopeTargetId' => $this->smallClubVenueIds[$venue],
            'family' => 'FACILITY', 'ruleType' => 'PREFERRED', 'config' => ['minAtVenueCount' => 1], 'isActive' => true,
        ], $this->smallClubToken), 'règle du ' . $venue);
    }

    #[Given('/^le coach « (?P<coach>[^»]+) », qui entraîne « (?P<a>[^»]+) » et « (?P<b>[^»]+) », a une indisponibilité$/u')]
    public function leCoachAUneIndisponibilite(string $coach): void
    {
        $this->ruleIds['coach'] = $this->createdId($this->apiPost('constraints', [
            'name' => $coach . ' · indisponible le vendredi', 'scope' => 'COACH', 'scopeTargetId' => $this->smallClubCoachIds[$coach],
            'family' => 'COACH_AVAILABILITY', 'ruleType' => 'HARD', 'config' => ['unavailableDays' => [5]], 'isActive' => true,
        ], $this->smallClubToken), 'indisponibilité de ' . $coach);

        $this->scheduleId = $this->generateSmallClubSeason();
        foreach (['U13M1', 'U15M1', 'SM1'] as $team) {
            if (0 === $this->count('schedule_slot_template', \sprintf('schedule_id=\'%s\' AND team_id=\'%s\'', $this->scheduleId, $this->smallClubTeamIds[$team]))) {
                throw new RuntimeException(\sprintf('décor : le socle généré ne place aucune séance de %s', $team));
            }
        }
        foreach (['Gymnase Nord', 'Gymnase Sud'] as $venue) {
            if (0 === $this->count('schedule_slot_template', \sprintf('schedule_id=\'%s\' AND venue_id=\'%s\' AND team_id IS NOT NULL', $this->scheduleId, $this->smallClubVenueIds[$venue]))) {
                throw new RuntimeException(\sprintf('décor : le socle généré ne place aucune séance au %s', $venue));
            }
        }
    }

    /**
     * Posée APRÈS la génération du décor : la règle ne change rien aux séances que les étapes
     * suivantes comptent ; elle n'existe que pour être nommée par la suppression du gymnase.
     */
    #[Given('/^l\'équipe « (?P<team>[^»]+) » a une règle qui lui impose le « (?P<venue>[^»]+) »$/u')]
    public function uneRegleQuiImposeLeGymnase(string $team, string $venue): void
    {
        $this->ruleIds['gymnase imposé'] = $this->createdId($this->apiPost('constraints', [
            'name' => $team . ' · s\'entraîne au ' . $venue, 'scope' => 'TEAM', 'scopeTargetId' => $this->smallClubTeamIds[$team],
            'family' => 'FACILITY', 'ruleType' => 'HARD', 'config' => ['forcedVenueId' => $this->smallClubVenueIds[$venue]], 'isActive' => true,
        ], $this->smallClubToken), 'règle qui impose le ' . $venue . ' à ' . $team);
    }

    /** La fenêtre des trajets : une durée saisie à la main (`POST /api/venue_travel_times`), posée après la génération du décor. */
    #[Given('/^le trajet entre le « (?P<a>[^»]+) » et le « (?P<b>[^»]+) » est saisi à (?P<minutes>\d+) minutes en voiture$/u')]
    public function leTrajetEstSaisi(string $a, string $b, string $minutes): void
    {
        $this->createdId($this->apiPost('venue_travel_times', [
            'venueAId' => $this->smallClubVenueIds[$a],
            'venueBId' => $this->smallClubVenueIds[$b],
            'drivingMinutes' => (int) $minutes,
        ], $this->smallClubToken), \sprintf('trajet %s – %s', $a, $b));
    }

    /**
     * Lot 6, PR 7b (ligne 47 du plan) : le temps de trajet entre deux gymnases est celui de leur saison ; la fenêtre de
     * suppression d'un gymnase l'annonce. Le couple se range « plus petit identifiant d'abord » : le gymnase peut tenir
     * l'une ou l'autre colonne, d'où la somme de toutes les lignes qui parlent de « barème de trajet ».
     */
    #[Then('/^la suppression du « (?P<venue>[^»]+) » annonce (?P<count>\d+) barèmes? de trajet$/u')]
    public function laSuppressionAnnonceLesBaremes(string $venue, string $count): void
    {
        $impact = $this->apiGet(\sprintf('venues/%s/deletion-impact', $this->smallClubVenueIds[$venue]), $this->smallClubToken);
        $lines = \is_array($impact['json']['lines'] ?? null) ? $impact['json']['lines'] : [];
        if (200 !== $impact['status']) {
            throw new RuntimeException(\sprintf('l\'annonce de suppression du %s a répondu %d : %s', $venue, $impact['status'], json_encode($impact['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $announced = 0;
        foreach ($lines as $line) {
            if (\is_array($line) && ('barème de trajet' === ($line['one'] ?? null) || 'barèmes de trajet' === ($line['many'] ?? null))) {
                $announced += \is_int($line['count'] ?? null) ? $line['count'] : 0;
            }
        }
        if ((int) $count !== $announced) {
            throw new RuntimeException(\sprintf('la suppression du %s annonce %d barème(s) de trajet (attendu %s) ; lignes servies : %s', $venue, $announced, $count, json_encode($lines, \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Ce que la fenêtre de suppression du gymnase affiche : la ligne servie par `/deletion-impact`, au texte près. */
    #[Then('/^la suppression du « (?P<venue>[^»]+) » annonce (?P<count>\d+) (?P<label>contraintes? qu.+)$/u')]
    public function laSuppressionDuGymnaseAnnonce(string $venue, string $count, string $label): void
    {
        $impact = $this->apiGet(\sprintf('venues/%s/deletion-impact', $this->smallClubVenueIds[$venue]), $this->smallClubToken);
        if (200 !== $impact['status']) {
            throw new RuntimeException(\sprintf('l\'annonce de suppression du %s a répondu %d : %s', $venue, $impact['status'], json_encode($impact['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $expected = (int) $count;
        $lines = \is_array($impact['json']['lines'] ?? null) ? $impact['json']['lines'] : [];
        foreach ($lines as $line) {
            if (\is_array($line) && ($line[1 === $expected ? 'one' : 'many'] ?? null) === $label && ($line['count'] ?? null) === $expected) {
                return;
            }
        }

        throw new RuntimeException(\sprintf('la suppression du %s n\'annonce pas « %d %s » ; lignes servies : %s', $venue, $expected, $label, json_encode($lines, \JSON_UNESCAPED_UNICODE)));
    }

    #[Then('/^plus aucune règle ne nomme le « (?P<venue>[^»]+) »$/u')]
    public function plusAucuneRegleNeNommeLeGymnase(string $venue): void
    {
        $this->assertNone([
            'règle qui impose le gymnase' => ['constraint', \sprintf('id=\'%s\'', $this->ruleIds['gymnase imposé'])],
            'règle dont un réglage nomme le gymnase' => ['constraint', \sprintf('season_id=\'%s\' AND config::text LIKE \'%%%s%%\'', $this->seasonId, $this->smallClubVenueIds[$venue])],
        ], 'après la suppression du ' . $venue);
    }

    /**
     * Lot 7, PR 3b : une compétition créée par l'API (`POST /api/competitions`), l'équipe engagée, sans aucun match —
     * l'équipe reste supprimable. Témoin du décor : la compétition et son engagement existent.
     */
    #[Given('/^l\'équipe « (?P<team>[^»]+) » est engagée dans « (?P<competition>[^»]+) », sans aucun match$/u')]
    public function lEquipeEstEngageeSansMatch(string $team, string $competition): void
    {
        $this->competitionIds[$competition] = $this->createdId($this->apiPost('competitions', [
            'name' => $competition, 'competitionType' => 'CHAMPIONSHIP', 'teamId' => $this->smallClubTeamIds[$team],
        ], $this->smallClubToken), 'compétition ' . $competition);
        if (1 !== $this->count('engagement', \sprintf('competition_id=\'%s\' AND team_id=\'%s\'', $this->competitionIds[$competition], $this->smallClubTeamIds[$team]))) {
            throw new RuntimeException(\sprintf('décor : %s devrait être engagée dans « %s »', $team, $competition));
        }
    }

    /**
     * Lot 7, PR 4a : l'amical est créé comme l'écran le fait pour un client minimal, sans compétition (`POST
     * /api/fixtures`) ; il est rangé dans « Amicaux », l'équipe y est engagée au passage. Un match exige le socle en
     * vigueur : il est validé le temps du geste, puis rouvert (pointage), pour que la suite du décor reste celle d'un
     * socle généré, non validé. Témoins : le match existe, rangé dans « Amicaux », et l'équipe y est engagée.
     */
    #[Given('/^l\'équipe « (?P<team>[^»]+) » a un amical posé à la main, rangé dans « Amicaux »$/u')]
    public function lEquipeAUnAmicalDansAmicaux(string $team): void
    {
        $this->validateSmallClubSchedule($this->scheduleId);
        try {
            $this->friendlyIds[$team] = $this->createdId($this->apiPost('fixtures', [
                'teamId' => $this->smallClubTeamIds[$team],
                'matchDate' => date('Y-m-d', (int) strtotime('next saturday +14 days')),
                'homeAway' => 'AWAY',
                'opponentLabel' => 'Amical de rentrée',
            ], $this->smallClubToken), 'amical de ' . $team);
        } finally {
            $this->reopenSmallClubSocle();
        }
        $this->amicauxId = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM competition WHERE season_id=\'%s\' AND default_friendly AND name=\'Amicaux\'', $this->seasonId), admin: true);
        if ('' === $this->amicauxId || 1 !== $this->count('fixture', \sprintf('id=\'%s\' AND competition_id=\'%s\'', $this->friendlyIds[$team], $this->amicauxId))) {
            throw new RuntimeException(\sprintf('l\'amical de %s n\'est pas rangé dans la compétition d\'office « Amicaux » de la saison (« %s »)', $team, $this->amicauxId));
        }
        if (1 !== $this->count('engagement', \sprintf('competition_id=\'%s\' AND team_id=\'%s\'', $this->amicauxId, $this->smallClubTeamIds[$team]))) {
            throw new RuntimeException(\sprintf('%s n\'est pas engagée dans « Amicaux » après y avoir posé un amical', $team));
        }
    }

    /** Ce que la fenêtre de suppression de l'équipe affiche : les lignes servies par `/deletion-impact`, au texte près. */
    #[Then('/^la suppression de (?:l\'équipe )?« (?P<team>[^»]+) » annonce (?P<matches>\d+) matchs? et (?P<engagements>\d+) engagements? en compétition$/u')]
    public function laSuppressionDeLEquipeAnnonce(string $team, string $matches, string $engagements): void
    {
        $impact = $this->apiGet(\sprintf('teams/%s/deletion-impact', $this->smallClubTeamIds[$team]), $this->smallClubToken);
        if (200 !== $impact['status']) {
            throw new RuntimeException(\sprintf('l\'annonce de suppression de %s a répondu %d : %s', $team, $impact['status'], json_encode($impact['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $served = [];
        foreach (\is_array($impact['json']['lines'] ?? null) ? $impact['json']['lines'] : [] as $line) {
            if (\is_array($line) && \is_string($line['one'] ?? null)) {
                $served[$line['one']] = $line['count'] ?? null;
            }
        }
        foreach (['match' => (int) $matches, 'engagement en compétition' => (int) $engagements] as $label => $expected) {
            if (($served[$label] ?? null) !== $expected) {
                throw new RuntimeException(\sprintf('la suppression de %s annonce %s « %s » (attendu %d) ; lignes servies : %s', $team, json_encode($served[$label] ?? null), $label, $expected, json_encode($impact['json']['lines'] ?? [], \JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    #[Then('/^l\'amical de « (?P<team>[^»]+) » est parti avec elle, et son engagement dans « Amicaux » aussi$/u')]
    public function lAmicalEstParti(string $team): void
    {
        $this->assertNone([
            'amical' => ['fixture', \sprintf('id=\'%s\'', $this->friendlyIds[$team])],
            'match de l\'équipe' => ['fixture', \sprintf('team_id=\'%s\'', $this->smallClubTeamIds[$team])],
            'engagement dans « Amicaux »' => ['engagement', \sprintf('competition_id=\'%s\' AND team_id=\'%s\'', $this->amicauxId, $this->smallClubTeamIds[$team])],
        ], 'l\'équipe ' . $team . ' supprimée');
    }

    #[Then('« Amicaux » reste la compétition des amicaux de la saison')]
    public function amicauxReste(): void
    {
        if (1 !== $this->count('competition', \sprintf('id=\'%s\' AND season_id=\'%s\' AND default_friendly AND competition_type=\'FRIENDLY\'', $this->amicauxId, $this->seasonId))) {
            throw new RuntimeException('la compétition d\'office « Amicaux » a disparu avec la dernière équipe qui y était engagée');
        }
    }

    #[Then('/^sa compétition « (?P<competition>[^»]+) », vidée, a disparu avec son engagement$/u')]
    public function saCompetitionVideeADisparu(string $competition): void
    {
        $this->assertNone([
            'compétition' => ['competition', \sprintf('id=\'%s\'', $this->competitionIds[$competition])],
            'engagement' => ['engagement', \sprintf('competition_id=\'%s\'', $this->competitionIds[$competition])],
        ], 'la compétition « ' . $competition . ' »');
    }

    #[Then('/^« (?P<team>[^»]+) » reste engagée dans « (?P<competition>[^»]+) »$/u')]
    public function resteEngagee(string $team, string $competition): void
    {
        if (1 !== $this->count('engagement', \sprintf('competition_id=\'%s\' AND team_id=\'%s\'', $this->competitionIds[$competition], $this->smallClubTeamIds[$team]))) {
            throw new RuntimeException(\sprintf('%s n\'est plus engagée dans « %s » après la suppression d\'une autre équipe', $team, $competition));
        }
    }

    #[When('/^je supprime l\'équipe « (?P<team>[^»]+) »$/u')]
    public function jeSupprimeLEquipe(string $team): void
    {
        $this->assertDeleted($this->apiDeleteConfirmed('teams', $this->smallClubTeamIds[$team], $this->smallClubToken), 'l\'équipe ' . $team);
    }

    #[Then('/^l\'équipe « (?P<team>[^»]+) » n\'a plus ni séance, ni réservation, ni règle, ni lien de coach$/u')]
    public function lEquipeNAPlusRien(string $team): void
    {
        $teamId = $this->smallClubTeamIds[$team];
        $this->assertNone([
            'équipe' => ['team', \sprintf('id=\'%s\'', $teamId)],
            'séance' => ['schedule_slot_template', \sprintf('team_id=\'%s\'', $teamId)],
            'réservation' => ['reservation', \sprintf('team_id=\'%s\'', $teamId)],
            'règle' => ['constraint', \sprintf('id=\'%s\'', $this->ruleIds['équipe'])],
            'lien de coach' => ['team_coach', \sprintf('team_id=\'%s\'', $teamId)],
        ], 'l\'équipe ' . $team);
    }

    #[Then('/^« (?P<coach>[^»]+) » entraîne toujours « (?P<team>[^»]+) », et les séances des autres équipes sont intactes$/u')]
    public function leCoachEntraineToujours(string $coach, string $team): void
    {
        if (1 !== $this->count('team_coach', \sprintf('team_id=\'%s\' AND coach_id=\'%s\'', $this->smallClubTeamIds[$team], $this->smallClubCoachIds[$coach]))) {
            throw new RuntimeException(\sprintf('%s n\'entraîne plus %s après la suppression d\'une autre équipe', $coach, $team));
        }
        foreach (['U15M1', 'SM1'] as $other) {
            if (2 !== $this->count('schedule_slot_template', \sprintf('schedule_id=\'%s\' AND team_id=\'%s\'', $this->scheduleId, $this->smallClubTeamIds[$other]))) {
                throw new RuntimeException(\sprintf('%s n\'a plus ses deux séances après la suppression d\'une autre équipe', $other));
            }
        }
    }

    #[When('/^je supprime le gymnase « (?P<venue>[^»]+) »$/u')]
    public function jeSupprimeLeGymnase(string $venue): void
    {
        // Témoin du balayage : avant la suppression, il trouve l'adresse du gymnase.
        if (isset($this->venueAddresses[$venue]) && '' === $this->dbalScalar(PersonTraceSweep::sql([$this->venueAddresses[$venue]]), admin: true)) {
            throw new RuntimeException(\sprintf('témoin : avant sa suppression, le balayage ne trouve pas l\'adresse du %s', $venue));
        }
        $this->sudSessionsBefore = $this->count('schedule_slot_template', \sprintf('schedule_id=\'%s\' AND venue_id=\'%s\' AND team_id IS NOT NULL', $this->scheduleId, $this->smallClubVenueIds['Gymnase Sud']));
        $this->assertDeleted($this->apiDeleteConfirmed('venues', $this->smallClubVenueIds[$venue], $this->smallClubToken), 'le ' . $venue);
    }

    #[Then('/^le « (?P<venue>[^»]+) » n\'a plus ni créneau, ni séance, ni règle$/u')]
    public function leGymnaseNAPlusRien(string $venue): void
    {
        $venueId = $this->smallClubVenueIds[$venue];
        $this->assertNone([
            'gymnase' => ['venue', \sprintf('id=\'%s\'', $venueId)],
            'créneau' => ['venue_training_slot', \sprintf('venue_id=\'%s\'', $venueId)],
            'séance' => ['schedule_slot_template', \sprintf('venue_id=\'%s\'', $venueId)],
            'règle' => ['constraint', \sprintf('id=\'%s\'', $this->ruleIds['gymnase'])],
        ], 'le ' . $venue);
    }

    #[Then('/^le « (?P<venue>[^»]+) » garde ses créneaux et ses séances$/u')]
    public function leGymnaseGardeSesCreneaux(string $venue): void
    {
        $venueId = $this->smallClubVenueIds[$venue];
        if (6 !== $this->count('venue_training_slot', \sprintf('venue_id=\'%s\'', $venueId))) {
            throw new RuntimeException(\sprintf('le %s n\'a plus ses 6 créneaux', $venue));
        }
        $sessions = $this->count('schedule_slot_template', \sprintf('schedule_id=\'%s\' AND venue_id=\'%s\' AND team_id IS NOT NULL', $this->scheduleId, $venueId));
        if (0 === $sessions || $sessions !== $this->sudSessionsBefore) { // la réservation de U15M1 garantit au moins une séance
            throw new RuntimeException(\sprintf('le %s porte %d séances (avant la suppression de l\'autre gymnase : %d)', $venue, $sessions, $this->sudSessionsBefore));
        }
    }

    #[When('/^je supprime le coach « (?P<coach>[^»]+) »$/u')]
    public function jeSupprimeLeCoach(string $coach): void
    {
        $this->sessionsOfU15Before = $this->count('schedule_slot_template', \sprintf('schedule_id=\'%s\' AND team_id=\'%s\'', $this->scheduleId, $this->smallClubTeamIds['U15M1']));
        if (0 === $this->count('schedule_slot_template', \sprintf('schedule_id=\'%s\' AND team_id=\'%s\' AND coach_id=\'%s\'', $this->scheduleId, $this->smallClubTeamIds['U15M1'], $this->smallClubCoachIds[$coach]))) {
            throw new RuntimeException(\sprintf('décor : aucune séance de U15M1 ne nomme %s avant sa suppression', $coach));
        }
        if ('Camille' === $coach && [] !== $this->camilleIdentity) {
            // Témoin du balayage : avant la suppression, il trouve son nom, son e-mail et son téléphone.
            foreach ($this->camilleIdentity as $field => $value) {
                if ('' === $this->dbalScalar(PersonTraceSweep::sql([$value]), admin: true)) {
                    throw new RuntimeException(\sprintf('témoin : avant sa suppression, le balayage ne trouve pas le %s de Camille', $field));
                }
            }
        }
        $this->assertDeleted($this->apiDeleteConfirmed('coaches', $this->smallClubCoachIds[$coach], $this->smallClubToken), 'le coach ' . $coach);
    }

    #[Then('/^« (?P<coach>[^»]+) » n\'a plus ni lien d\'équipe, ni indisponibilité$/u')]
    public function leCoachNAPlusRien(string $coach): void
    {
        $coachId = $this->smallClubCoachIds[$coach];
        $this->assertNone([
            'coach' => ['coach', \sprintf('id=\'%s\'', $coachId)],
            'lien d\'équipe' => ['team_coach', \sprintf('coach_id=\'%s\'', $coachId)],
            'indisponibilité' => ['constraint', \sprintf('id=\'%s\'', $this->ruleIds['coach'])],
        ], $coach);
    }

    #[Then('/^l\'équipe « (?P<team>[^»]+) » garde ses séances, sans coach nommé$/u')]
    public function lEquipeGardeSesSeancesSansCoach(string $team): void
    {
        $teamId = $this->smallClubTeamIds[$team];
        $sessions = $this->count('schedule_slot_template', \sprintf('schedule_id=\'%s\' AND team_id=\'%s\'', $this->scheduleId, $teamId));
        if (0 === $sessions || $sessions !== $this->sessionsOfU15Before) {
            throw new RuntimeException(\sprintf('%s porte %d séances après la suppression de son coach (avant : %d)', $team, $sessions, $this->sessionsOfU15Before));
        }
        $named = $this->count('schedule_slot_template', \sprintf('schedule_id=\'%s\' AND team_id=\'%s\' AND coach_id IS NOT NULL', $this->scheduleId, $teamId));
        if (0 !== $named) {
            throw new RuntimeException(\sprintf('%d séances de %s nomment encore le coach supprimé', $named, $team));
        }
    }

    /**
     * Lot 6, PR 7a (ligne 43 du plan) : supprimer un coach supprime sa ligne de la saison, identité comprise. Le balayage
     * de toute la base (connexion d'administration, {@see PersonTraceSweep}) ne trouve plus ni son e-mail ni son
     * téléphone, nulle part ; son nom ne reste que dans les demandes figées des versions déjà générées, que seul
     * l'effacement (`app:people:erase`) réécrit. Témoin dans {@see self::jeSupprimeLeCoach} : avant, il trouve les trois.
     */
    #[Then('/^plus aucune ligne de la saison ne porte le nom, l\'e-mail ni le téléphone de « Camille »$/u')]
    public function plusAucuneLigneNePorteSonIdentite(): void
    {
        $contacts = $this->dbalScalar(PersonTraceSweep::sql([(string) $this->camilleIdentity['email'], (string) $this->camilleIdentity['phone']]), admin: true);
        if ('' !== $contacts) {
            throw new RuntimeException(\sprintf('après la suppression de Camille, son e-mail ou son téléphone reste dans : %s', $contacts));
        }
        $found = $this->dbalScalar(PersonTraceSweep::sql([(string) $this->camilleIdentity['lastName']]), admin: true);
        $left = array_diff('' === $found ? [] : explode(', ', $found), self::FROZEN_VERSION_COLUMNS);
        if ([] !== $left) {
            throw new RuntimeException(\sprintf('après la suppression de Camille, son nom reste hors des versions déjà générées, dans : %s', implode(', ', $left)));
        }
    }

    /**
     * Lot 6, PR 7b (ligne 47 du plan) : l'adresse du gymnase est sur sa ligne de la saison — le balayage de toute la base
     * (connexion d'administration, {@see PersonTraceSweep}) ne la trouve plus nulle part ; aucun temps de trajet ne
     * désigne plus le gymnase. Témoin dans {@see self::jeSupprimeLeGymnase} : avant, le balayage trouve l'adresse.
     */
    #[Then('/^le « (?P<venue>[^»]+) » n\'a plus ni adresse ni temps de trajet$/u')]
    public function leGymnaseNAPlusNiAdresseNiTempsDeTrajet(string $venue): void
    {
        $address = $this->dbalScalar(PersonTraceSweep::sql([$this->venueAddresses[$venue]]), admin: true);
        if ('' !== $address) {
            throw new RuntimeException(\sprintf('après la suppression du %s, son adresse reste dans : %s', $venue, $address));
        }
        $venueId = $this->smallClubVenueIds[$venue];
        $this->assertNone([
            'temps de trajet' => ['venue_travel_time', \sprintf('venue_a_id=\'%s\' OR venue_b_id=\'%s\'', $venueId, $venueId)],
        ], 'le ' . $venue);
    }

    /**
     * Lot 6, PR 7b : la remise à zéro emporte les gymnases de la saison, adresses comprises, et leurs temps de trajet.
     * Témoin dans {@see self::jeRemetsLaSaisonAZero} : avant, le balayage trouve l'adresse du gymnase qui reste.
     */
    #[Then('la saison n\'a plus ni adresse de gymnase ni temps de trajet')]
    public function laSaisonNAPlusNiAdresseNiTempsDeTrajet(): void
    {
        $addresses = $this->dbalScalar(PersonTraceSweep::sql(array_values($this->venueAddresses)), admin: true);
        if ('' !== $addresses) {
            throw new RuntimeException(\sprintf('après la remise à zéro, une adresse de gymnase de la saison reste dans : %s', $addresses));
        }
        $this->assertNone([
            'temps de trajet' => ['venue_travel_time', \sprintf('season_id=\'%s\'', $this->seasonId)],
        ], 'la saison remise à zéro');
    }

    /**
     * Lot 4, PR 2 : une fermeture adaptée (son plan naît avec la copie de la grille du « Gymnase Sud » et ses
     * règles de bien-être), plus une réservation et un groupe mutualisé posés dans ce plan. Témoin : le plan porte
     * bien chacune de ces lignes avant la suppression.
     */
    #[When('/^j\'adapte la fermeture « (?P<title>[^»]+) », avec une réservation et un groupe mutualisé à elle$/u')]
    public function jAdapteLaFermeture(string $title): void
    {
        $start = date('Y-m-d', (int) strtotime('next monday +21 days'));
        $this->periodEntryIds[$title] = $this->createdId($this->apiPost('calendar_entries', [
            'kind' => 'period', 'periodType' => 'closure', 'title' => $title,
            'startDate' => $start, 'endDate' => date('Y-m-d', (int) strtotime($start . ' +4 days')),
        ], $this->smallClubToken), 'fermeture ' . $title);
        $planId = $this->createdId($this->apiPost('schedule_plans', ['calendarEntryId' => $this->periodEntryIds[$title]], $this->smallClubToken), 'planning de ' . $title);
        $this->periodPlanIds[$title] = $planId;
        $this->createdId($this->apiPost('reservations', [
            'teamId' => $this->smallClubTeamIds['U15M1'], 'venueId' => $this->smallClubVenueIds['Gymnase Sud'],
            'dayOfWeek' => 4, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => $planId,
        ], $this->smallClubToken), 'réservation de ' . $title);
        $this->createdId($this->apiPost('shared_training_blocks', [
            'schedulePlanId' => $planId, 'teamIds' => [$this->smallClubTeamIds['U15M1'], $this->smallClubTeamIds['SM1']], 'commonSessions' => 1,
        ], $this->smallClubToken), 'groupe mutualisé de ' . $title);

        foreach (['créneau' => 'venue_training_slot', 'réservation' => 'reservation', 'groupe' => 'shared_training_block', 'membre de groupe' => 'shared_training_block_team', 'règle de bien-être' => 'implicit_rule_setting'] as $label => $table) {
            if (0 === $this->count($table, \sprintf('schedule_plan_id=\'%s\'', $planId))) {
                throw new RuntimeException(\sprintf('décor : le planning de %s n\'a aucune ligne « %s » avant sa suppression', $title, $label));
            }
        }
        // Bulle, PR 3b (ligne 25 du plan) : relevés avant la suppression, lus par l'étape qui la juge — la fermeture porte
        // ses copies des règles du planning de saison, nées avec elle ; le planning de saison porte ses règles (permanentes,
        // et datées des autres périodes : une règle datée de la fermeture part avec son entrée, par construction).
        $this->closureRuleCopiesBefore[$title] = $this->count('constraint', \sprintf('schedule_plan_id=\'%s\'', $planId));
        $this->seasonRulesBefore = $this->count('constraint', $this->seasonRulesOutside($this->periodEntryIds[$title]));
    }

    #[When('/^je supprime la fermeture « (?P<title>[^»]+) »$/u')]
    public function jeSupprimeLaFermeture(string $title): void
    {
        $this->assertDeleted($this->apiDelete(\sprintf('calendar_entries/%s', $this->periodEntryIds[$title]), $this->smallClubToken), 'la fermeture ' . $title);
    }

    #[Then('/^la fermeture « (?P<title>[^»]+) » n\'a plus ni planning, ni créneau, ni réservation, ni groupe, ni règle de bien-être$/u')]
    public function laFermetureNAPlusRien(string $title): void
    {
        $plan = \sprintf('schedule_plan_id=\'%s\'', $this->periodPlanIds[$title]);
        $this->assertNone([
            'planning' => ['schedule_plan', \sprintf('id=\'%s\'', $this->periodPlanIds[$title])],
            'créneau' => ['venue_training_slot', $plan],
            'occupation' => ['venue_occupancy', $plan],
            'réservation' => ['reservation', $plan],
            'groupe' => ['shared_training_block', $plan],
            'membre de groupe' => ['shared_training_block_team', $plan],
            'règle de bien-être' => ['implicit_rule_setting', $plan],
        ], 'la fermeture ' . $title . ' supprimée');
    }

    /**
     * Bulle, PR 3b (ligne 25 du plan) : supprimer la période emporte les copies de règles que son planning portait, et
     * aucune règle du planning de saison. Témoin : la fermeture portait au moins une copie avant sa suppression (le petit
     * club a les règles semées à son inscription, en vigueur depuis la validation du décor).
     */
    #[Then('/^la fermeture « (?P<title>[^»]+) » a emporté ses copies de règles, et les règles du planning de saison restent$/u')]
    public function laFermetureAEmporteSesCopies(string $title): void
    {
        $before = $this->closureRuleCopiesBefore[$title] ?? 0;
        if (0 === $before) {
            throw new RuntimeException(\sprintf('née d\'un planning de saison qui porte des règles, la fermeture « %s » n\'en portait aucune copie : la suppression ne prouverait rien', $title));
        }
        $left = $this->count('constraint', \sprintf('schedule_plan_id=\'%s\'', $this->periodPlanIds[$title]));
        if (0 !== $left) {
            throw new RuntimeException(\sprintf('la fermeture « %s » supprimée laisse %d copie(s) de règle sur %d', $title, $left, $before));
        }
        $season = $this->count('constraint', $this->seasonRulesOutside($this->periodEntryIds[$title]));
        if ($season !== $this->seasonRulesBefore) {
            throw new RuntimeException(\sprintf('supprimer la fermeture « %s » a changé les règles du planning de saison : %d avant, %d après', $title, $this->seasonRulesBefore, $season));
        }
    }

    #[When('je remets la saison à zéro')]
    public function jeRemetsLaSaisonAZero(): void
    {
        // Témoin du balayage (lot 6, PR 7b) : avant la remise à zéro, il trouve l'adresse du gymnase qui reste.
        if (isset($this->venueAddresses['Gymnase Sud']) && '' === $this->dbalScalar(PersonTraceSweep::sql([$this->venueAddresses['Gymnase Sud']]), admin: true)) {
            throw new RuntimeException('témoin : avant la remise à zéro, le balayage ne trouve pas l\'adresse du Gymnase Sud');
        }
        $reset = $this->apiDelete('reset-season', $this->smallClubToken);
        if (200 !== $reset['status']) {
            throw new RuntimeException(\sprintf('la remise à zéro a répondu %d (200 attendu) : %s', $reset['status'], json_encode($reset['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('la saison n\'a plus ni équipe, ni coach, ni gymnase, ni créneau, ni règle, ni réservation, ni séance')]
    public function laSaisonEstVide(): void
    {
        $season = \sprintf('season_id=\'%s\'', $this->seasonId);
        $this->assertNone([
            'équipe' => ['team', $season],
            'coach' => ['coach', $season],
            'gymnase' => ['venue', $season],
            'créneau' => ['venue_training_slot', $season],
            'règle' => ['constraint', $season],
            'réservation' => ['reservation', $season],
            'séance' => ['schedule_slot_template', $season],
        ], 'la saison remise à zéro');
    }

    #[Then('le club existe toujours, avec sa saison, et j\'en suis toujours le gestionnaire')]
    public function leClubExisteToujours(): void
    {
        if (1 !== $this->count('season', \sprintf('id=\'%s\'', $this->seasonId))) {
            throw new RuntimeException('la remise à zéro a emporté la saison elle-même');
        }
        $me = $this->apiGet('me', $this->smallClubToken);
        $club = $me['json']['club'] ?? null;
        if (200 !== $me['status'] || !\is_array($club) || ($club['id'] ?? null) !== $this->smallClubId) {
            throw new RuntimeException('après la remise à zéro, le gestionnaire ne retrouve plus son club');
        }
        if (1 !== $this->count('club_user', \sprintf('club_id=\'%s\' AND user_id=\'%s\' AND role=\'admin\' AND is_active', $this->smallClubId, $this->smallClubUserId))) {
            throw new RuntimeException('après la remise à zéro, le gestionnaire n\'est plus gestionnaire actif du club');
        }
    }

    #[Given('un petit club dont le planning de saison est en vigueur, avec des vacances de Noël terminées et des vacances de février en cours, chacune avec sa version')]
    public function unPetitClubAvecNoelTermineEtFevrierEnCours(): void
    {
        $this->buildSmallClub();
        // Un coach sans séance et son indisponibilité, en vigueur avant la naissance des vacances : chacune en reçoit la
        // copie (décochée, nature des vacances). Il ne touche aucun autre objet du scénario.
        $this->louCoachId = $this->createdId($this->apiPost('coaches', ['firstName' => 'Lou'], $this->smallClubToken), 'coach Lou');
        $this->louRuleId = $this->createdId($this->apiPost('constraints', [
            'name' => 'Lou · indisponible le vendredi', 'scope' => 'COACH', 'scopeTargetId' => $this->louCoachId,
            'family' => 'COACH_AVAILABILITY', 'ruleType' => 'HARD', 'config' => ['unavailableDays' => [5]], 'isActive' => true,
        ], $this->smallClubToken), 'indisponibilité de Lou');
        $this->generateAndValidateSmallClubSocle();
        $this->seasonId = $this->dbalScalar(\sprintf('SELECT season_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\'', $this->smallClubId), admin: true);
        $this->structurePlans['saison'] = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\'', $this->smallClubId), admin: true);
        $today = date('Y-m-d');
        foreach ([
            'Noël' => ['Vacances de Noël (à revoir)', 63, '-20 days', '-14 days'],
            'février' => ['Vacances de février (à revoir)', 77, '-1 day', '+4 days'],
        ] as $key => [$title, $offset, $startShift, $endShift]) {
            $start = $this->smallClubFutureMonday($offset, 5);
            $entry = $this->apiPost('calendar_entries', [
                'kind' => 'period', 'periodType' => 'holiday', 'title' => $title,
                'startDate' => $start, 'endDate' => date('Y-m-d', (int) strtotime($start . ' +4 days')),
            ], $this->smallClubToken);
            $planId = $this->openSmallClubPeriodPlan($this->createdId($entry, $title));
            $this->transcribeSmallClubSocleToPlan($planId);
            // Pointage : l'API refuse une fenêtre passée ; les vacances, nées à venir, sont datées autour d'aujourd'hui.
            $startsOn = date('Y-m-d', (int) strtotime($today . ' ' . $startShift));
            $endsOn = date('Y-m-d', (int) strtotime($today . ' ' . $endShift));
            $this->dbalExec(\sprintf('UPDATE calendar_entry SET start_date=\'%s\', end_date=\'%s\' WHERE id=(SELECT calendar_entry_id FROM schedule_plan WHERE id=\'%s\')', $startsOn, $endsOn, $planId), admin: true);
            $this->dbalExec(\sprintf('UPDATE schedule_plan SET start_date=\'%s 00:00:00+00\', end_date=\'%s 00:00:00+00\' WHERE id=\'%s\'', $startsOn, $endsOn, $planId), admin: true);
            $this->structurePlans[$key] = $planId;
        }
        foreach ($this->structurePlans as $key => $planId) {
            if (true === ($this->apiGet(\sprintf('schedule_plans/%s', $planId), $this->smallClubToken)['json']['structureChanged'] ?? null)) {
                throw new RuntimeException(\sprintf('témoin : le planning « %s » ne devrait pas être « à revoir » avant toute suppression', $key));
            }
        }
    }

    #[Given('/^(?P<objet>le « Gymnase Nord », sans match|l\'équipe « SM1 »|le coach « Camille », qui tient des séances|un coach sans séance, dont l\'indisponibilité est cochée dans les vacances de février)$/u')]
    public function lObjetDeStructure(string $objet): void
    {
        $this->doomed = match ($objet) {
            'le « Gymnase Nord », sans match' => 'venues|' . $this->smallClubVenueIds['Gymnase Nord'],
            'l\'équipe « SM1 »' => 'teams|' . $this->smallClubTeamIds['SM1'],
            'le coach « Camille », qui tient des séances' => 'coaches|' . $this->smallClubCoachIds['Camille'],
            default => 'coaches|' . $this->coachWithoutSessionsCheckedInFebruary(),
        };
        $this->doomedHoldsSessions = !str_starts_with($objet, 'un coach sans séance');
        [$route, $id] = explode('|', $this->doomed);
        $column = ['venues' => 'venue_id', 'teams' => 'team_id', 'coaches' => 'coach_id'][$route];
        $inForce = $this->sessionsIn($this->structurePlans['saison'], $column, $id);
        if (str_starts_with($objet, 'un coach sans séance') ? 0 !== $inForce : 0 === $inForce) {
            throw new RuntimeException(\sprintf('décor : « %s » a %d séance(s) dans le planning de saison en vigueur', $objet, $inForce));
        }
    }

    /**
     * Chaque planning touché est annoncé, Noël avec « terminé », et ses séances sont celles de l'objet dans sa version en
     * vigueur, à défaut chargée (les vacances transcrites n'ont qu'une version chargée).
     */
    #[Then('sa suppression annonce le planning de saison, les vacances de février et les vacances de Noël terminées, chacun avec ses séances')]
    public function saSuppressionAnnonceLesPlannings(): void
    {
        [$route, $id] = explode('|', $this->doomed);
        $impact = $this->apiGet(\sprintf('%s/%s/deletion-impact', $route, $id), $this->smallClubToken);
        if (200 !== $impact['status']) {
            throw new RuntimeException(\sprintf('l\'annonce de la suppression a répondu %d', $impact['status']));
        }
        $column = ['venues' => 'venue_id', 'teams' => 'team_id', 'coaches' => 'coach_id'][$route];
        $announced = [];
        foreach (\is_array($impact['json']['plans'] ?? null) ? $impact['json']['plans'] : [] as $plan) {
            $announced[(string) ($plan['planId'] ?? '')] = $plan;
        }
        foreach ($this->structurePlans as $key => $planId) {
            $plan = $announced[$planId] ?? null;
            if (!\is_array($plan)) {
                throw new RuntimeException(\sprintf('la fenêtre de suppression devrait lister le planning « %s » ; plans servis : %s', $key, json_encode($impact['json']['plans'] ?? null, \JSON_UNESCAPED_UNICODE)));
            }
            $sessions = $this->sessionsIn($planId, $column, $id);
            // Témoin : un objet qui tient des séances en a dans chaque planning (les vacances sont transcrites du socle) ;
            // sans lui, « 0 annoncé = 0 compté » passerait d'un compte jamais fait.
            if ($this->doomedHoldsSessions && 0 === $sessions) {
                throw new RuntimeException(\sprintf('décor : l\'objet n\'a aucune séance dans le planning « %s » : le compte ne prouverait rien', $key));
            }
            if ($sessions !== ($plan['sessions'] ?? null) || ('Noël' === $key) !== ($plan['finished'] ?? null)) {
                throw new RuntimeException(\sprintf('« %s » devrait s\'annoncer avec %d séance(s) et terminé=%s ; servi : %s', $key, $sessions, 'Noël' === $key ? 'oui' : 'non', json_encode($plan, \JSON_UNESCAPED_UNICODE)));
            }
        }
        if (\count($announced) !== \count($this->structurePlans)) {
            throw new RuntimeException(\sprintf('la fenêtre ne liste que les plannings touchés ; servis : %s', json_encode($impact['json']['plans'] ?? null, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[When('je le supprime')]
    public function jeLeSupprime(): void
    {
        [$route, $id] = explode('|', $this->doomed);
        \assert(\in_array($route, ['teams', 'venues', 'coaches', 'venue_training_slots'], true));
        $this->assertDeleted($this->apiDeleteConfirmed($route, $id, $this->smallClubToken), $this->doomed);
    }

    #[Then('le planning de saison et les vacances de février affichent « La structure du club a changé : ce planning est à revoir. »')]
    public function laSaisonEtFevrierSontARevoir(): void
    {
        foreach (['saison', 'février'] as $key) {
            $this->assertStructureChanged($key, true);
        }
    }

    #[Then('les vacances de Noël ne l\'affichent pas')]
    public function noelNeLAffichePas(): void
    {
        $this->assertStructureChanged('Noël', false);
    }

    /**
     * Lot 12, PR 2 (§7 bis) : « J'ai vu » ne sert plus la structure ; le geste qui éteint la marque est « Ne pas
     * retravailler » — l'annonce (`pending-impact`), puis `apply-pending-changes` sur son jeton.
     */
    #[When('je dis « Ne pas retravailler » sur le planning de saison')]
    public function jeDisNePasRetravaillerSurLaSaison(): void
    {
        $planId = $this->structurePlans['saison'];
        $impact = $this->apiGet(\sprintf('schedule_plans/%s/pending-impact', $planId), $this->smallClubToken);
        if (200 !== $impact['status']) {
            throw new RuntimeException(\sprintf('l\'annonce de « Ne pas retravailler » a répondu %d (200 attendu) : %s', $impact['status'], json_encode($impact['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $applied = $this->apiPost(\sprintf('schedule_plans/%s/apply-pending-changes', $planId), ['confirmChanges' => $impact['json']['changesToken'] ?? null], $this->smallClubToken);
        if (200 !== $applied['status']) {
            throw new RuntimeException(\sprintf('« Ne pas retravailler » sur le planning de saison a répondu %d (200 attendu) : %s', $applied['status'], json_encode($applied['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('le planning de saison ne l\'affiche plus')]
    public function laSaisonNeLAffichePlus(): void
    {
        $this->assertStructureChanged('saison', false);
        $this->assertStructureChanged('février', true);
    }

    #[When('je régénère les vacances de février')]
    public function jeRegenereFevrier(): void
    {
        $version = $this->generateSmallClubPeriodVersion($this->structurePlans['février']);
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la régénération des vacances de février n\'a pas abouti (statut « %s »)', $version['status']));
        }
    }

    #[Then('les vacances de février ne l\'affichent plus')]
    public function fevrierNeLAffichePlus(): void
    {
        $this->assertStructureChanged('février', false);
    }

    /**
     * Lot 6, PR 2 (ligne 3 du plan) : SM1 engagée en championnat par le dépôt d'un fichier FBI de trois matchs (un domicile
     * au « Gymnase Sud », deux extérieurs), le domicile placé à 15:30. Témoins : trois matchs, un placé, un engagement.
     */
    #[Given('« SM1 » engagée en championnat avec 3 matchs, dont 1 placé')]
    public function sm1EngageeAvecTroisMatchs(): void
    {
        $this->buildMatchClub();
        $this->fbiRows = [
            [self::DIVISION, 'BSF-1', $this->clubName, 'Adversaire A', $this->fbiDate($this->matchDate), self::KICKOFF, self::SALLE_SUD],
            [self::DIVISION, 'BSF-2', 'Adversaire B', $this->clubName, $this->fbiDate($this->matchDate . ' +7 days'), self::KICKOFF, 'SALLE ADVERSE B'],
            [self::DIVISION, 'BSF-3', 'Adversaire C', $this->clubName, $this->fbiDate($this->matchDate . ' +14 days'), self::KICKOFF, 'SALLE ADVERSE C'],
        ];
        $this->depositFbi($this->fbiRows, 'SM1', [self::SALLE_SUD => 'Gymnase Sud']);
        $this->putImported('BSF-1', ['venueId' => $this->smallClubVenueIds['Gymnase Sud'], 'kickoffTime' => self::KICKOFF, 'status' => 'PLACED'], 'placer le domicile de SM1');

        $teamId = $this->smallClubTeamIds['SM1'];
        if (3 !== $this->count('fixture', \sprintf('team_id=\'%s\'', $teamId))) {
            throw new RuntimeException('décor : SM1 devrait porter les 3 matchs du fichier');
        }
        if ('PLACED' !== ($this->apiGet(\sprintf('fixtures/%s', $this->fixtureIdOf('BSF-1')), $this->smallClubToken)['json']['status'] ?? null)) {
            throw new RuntimeException('décor : le domicile de SM1 devrait être placé');
        }
        if (1 !== $this->count('engagement', \sprintf('team_id=\'%s\' AND competition_id IN (SELECT id FROM competition WHERE NOT default_friendly)', $teamId))) {
            throw new RuntimeException('décor : SM1 devrait être engagée dans un championnat');
        }
    }

    #[When('/^je supprime « (?P<team>[^»]+) » sans confirmer$/u')]
    public function jeSupprimeSansConfirmer(string $team): void
    {
        $this->lastDelete = $this->apiDelete(\sprintf('teams/%s', $this->smallClubTeamIds[$team]), $this->smallClubToken);
    }

    /** Sans le jeton de l'annonce, une suppression qui emporte quelque chose est refusée et rend l'annonce à relire ; rien n'est écrit. */
    #[Then('/^c\'est refusé et « (?P<team>[^»]+) » garde ses (?P<count>\d+) matchs$/u')]
    public function cEstRefuse(string $team, string $count): void
    {
        $code = $this->lastDelete['json']['code'] ?? null;
        if (409 !== $this->lastDelete['status'] || 'impact_to_confirm' !== $code || !\is_array($this->lastDelete['json']['impact'] ?? null)) {
            throw new RuntimeException(\sprintf('la suppression non confirmée de %s a répondu %d (code « %s ») : attendu 409 « impact_to_confirm », avec l\'annonce à relire ; corps : %s', $team, $this->lastDelete['status'], json_encode($code), json_encode($this->lastDelete['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $teamId = $this->smallClubTeamIds[$team];
        if (1 !== $this->count('team', \sprintf('id=\'%s\'', $teamId)) || (int) $count !== $this->count('fixture', \sprintf('team_id=\'%s\'', $teamId))) {
            throw new RuntimeException(\sprintf('la suppression refusée de %s a écrit : l\'équipe ou ses %s matchs ont changé', $team, $count));
        }
    }

    /** Le geste de la fenêtre : l'annonce lue, le mot écrit, la suppression confirmée par le jeton de l'annonce. */
    #[When('/^je supprime (?:le )?« (?P<object>[^»]+) » en confirmant$/u')]
    public function jeSupprimeEnConfirmant(string $object): void
    {
        [$route, $id] = isset($this->smallClubTeamIds[$object]) ? ['teams', $this->smallClubTeamIds[$object]] : ['venues', $this->smallClubVenueIds[$object]];
        $this->assertDeleted($this->apiDeleteConfirmed($route, $id, $this->smallClubToken, requireToken: true), $object);
    }

    #[Then('/^« (?P<team>[^»]+) », ses matchs et son engagement n\'existent plus$/u')]
    public function lEquipeEtSesMatchsNExistentPlus(string $team): void
    {
        $teamId = $this->smallClubTeamIds[$team];
        $this->assertNone([
            'équipe' => ['team', \sprintf('id=\'%s\'', $teamId)],
            'match' => ['fixture', \sprintf('team_id=\'%s\'', $teamId)],
            'engagement' => ['engagement', \sprintf('team_id=\'%s\'', $teamId)],
        ], 'l\'équipe ' . $team . ' supprimée');
    }

    /** Le même fichier, déposé de nouveau sans correspondance ni appariement : ce que le gestionnaire refait au dépôt suivant. */
    #[When('je réimporte le même fichier FBI')]
    public function jeReimporteLeMemeFichier(): void
    {
        $this->lastImport = $this->depositFbi($this->fbiRows, null, []);
    }

    /** Annexe de la v4, point 8 : ce que dit l'import qui suit la suppression d'une équipe engagée. */
    #[Then('/^l\'import annonce la division de « (?P<team>[^»]+) » sans correspondance, et ne recrée aucun de ses matchs$/u')]
    public function lImportAnnonceLaDivisionSansCorrespondance(string $team): void
    {
        $names = [];
        foreach (\is_array($this->lastImport['unmappedDivisions'] ?? null) ? $this->lastImport['unmappedDivisions'] : [] as $division) {
            if (\is_array($division) && \is_string($division['name'] ?? null)) {
                $names[] = $division['name'];
            }
        }
        if (!\in_array(self::DIVISION, $names, true)) {
            throw new RuntimeException(\sprintf('le dépôt qui suit la suppression de %s devrait annoncer la division « %s » sans correspondance ; servi : %s', $team, self::DIVISION, json_encode($this->lastImport, \JSON_UNESCAPED_UNICODE)));
        }
        $this->assertNone(['match du fichier' => ['fixture', \sprintf('club_id=\'%s\' AND external_ref IN (\'BSF-1\', \'BSF-2\', \'BSF-3\')', $this->smallClubId)]], 'le dépôt qui suit la suppression de ' . $team);
    }

    /**
     * Lot 6, PR 2 (ligne 5 du plan) : le « Gymnase Nord » n'a que deux créneaux, tous deux réservés à U13M1 — le planning de
     * saison en vigueur y porte exactement 2 séances ; un domicile de SM1 y est déposé depuis FBI, puis mis dans l'état voulu
     * par le geste de l'écran (placer, marquer « saisi ») ou, joué, validé par la ligue au dépôt même.
     */
    #[Given('/^au « Gymnase Nord » un match (?P<state>placé, à venir|saisi dans FBI, à venir|joué et validé par la ligue) et 2 séances dans le planning de saison$/u')]
    public function unMatchAuGymnaseNord(string $state): void
    {
        $this->buildMatchClub();
        $played = str_starts_with($state, 'joué');
        $this->fbiRows = [[self::DIVISION, 'BSG-1', $this->clubName, 'Adversaire N', $this->fbiDate($played ? self::PLAYED_DATE : $this->matchDate), self::KICKOFF, self::SALLE_NORD]];
        $this->depositFbi($this->fbiRows, 'SM1', [self::SALLE_NORD => 'Gymnase Nord']);
        $this->doomedFixtureId = $this->fixtureIdOf('BSG-1');
        $nord = $this->smallClubVenueIds['Gymnase Nord'];
        $expected = match ($state) {
            'placé, à venir' => 'PLACED',
            'saisi dans FBI, à venir' => 'SUBMITTED',
            default => 'VALIDATED',
        };
        if (!$played) {
            $this->putImported('BSG-1', ['venueId' => $nord, 'kickoffTime' => self::KICKOFF, 'status' => $expected], 'mettre le domicile au « Gymnase Nord » à l\'état « ' . $state . ' »');
        }
        $served = $this->apiGet(\sprintf('fixtures/%s', $this->doomedFixtureId), $this->smallClubToken)['json'];
        if ($expected !== ($served['status'] ?? null) || $nord !== ($served['venueId'] ?? null)) {
            throw new RuntimeException(\sprintf('décor : le domicile devrait être « %s » au Gymnase Nord ; servi : %s', $expected, json_encode($served, \JSON_UNESCAPED_UNICODE)));
        }
        $this->doomedFixtureBefore = ['matchDate' => substr((string) ($served['matchDate'] ?? ''), 0, 10), 'kickoffTime' => (string) ($served['kickoffTime'] ?? '')];
        $sessions = $this->sessionsIn($this->structurePlans['saison'], 'venue_id', $nord);
        if (2 !== $sessions) {
            throw new RuntimeException(\sprintf('décor : le planning de saison en vigueur devrait porter 2 séances au Gymnase Nord, il en porte %d', $sessions));
        }
    }

    /**
     * Ce que la fenêtre dira : le planning de saison et ses séances au gymnase ; la ligne « match » (clé `venue_fixture`,
     * tout match qui désigne le gymnase) ; parmi eux, ceux déjà déclarés à la fédération (à re-soumettre) et ceux déjà joués.
     */
    #[Then('/^la suppression du « (?P<venue>[^»]+) » annonce le planning de saison et 1 match (?P<detail>à placer|à re-soumettre|dont 1 déjà joué)$/u')]
    public function laSuppressionAnnonceLePlanningEtLeMatch(string $venue, string $detail): void
    {
        $venueId = $this->smallClubVenueIds[$venue];
        $impact = $this->apiGet(\sprintf('venues/%s/deletion-impact', $venueId), $this->smallClubToken);
        $json = $impact['json'];
        $fixtures = null;
        foreach (\is_array($json['lines'] ?? null) ? $json['lines'] : [] as $line) {
            if (\is_array($line) && 'venue_fixture' === ($line['key'] ?? null)) {
                $fixtures = $line['count'] ?? null;
            }
        }
        if (200 !== $impact['status'] || 1 !== $fixtures || false !== ($json['blocked'] ?? null) || true !== ($json['strong'] ?? null)) {
            throw new RuntimeException(\sprintf('la suppression du %s devrait s\'annoncer forte, non refusée, avec « 1 match » (clé venue_fixture) ; servi (HTTP %d) : %s', $venue, $impact['status'], json_encode($json, \JSON_UNESCAPED_UNICODE)));
        }
        [$declared, $played] = match ($detail) {
            'à placer' => [0, 0],
            'à re-soumettre' => [1, 0],
            default => [1, 1],
        };
        if ($declared !== ($json['declaredFixtures'] ?? null) || $played !== ($json['playedFixtures'] ?? null)) {
            throw new RuntimeException(\sprintf('la suppression du %s devrait annoncer %d match à re-soumettre et %d déjà joué ; servi : déclarés %s, joués %s', $venue, $declared, $played, json_encode($json['declaredFixtures'] ?? null), json_encode($json['playedFixtures'] ?? null)));
        }
        $season = null;
        foreach (\is_array($json['plans'] ?? null) ? $json['plans'] : [] as $plan) {
            if (\is_array($plan) && $this->structurePlans['saison'] === ($plan['planId'] ?? null)) {
                $season = $plan;
            }
        }
        if (!\is_array($season) || 2 !== ($season['sessions'] ?? null)) {
            throw new RuntimeException(\sprintf('la suppression du %s devrait annoncer le planning de saison avec ses 2 séances ; plans servis : %s', $venue, json_encode($json['plans'] ?? null, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('ce match est « à placer », sans gymnase, à sa date et son heure')]
    public function ceMatchEstAPlacer(): void
    {
        $served = $this->apiGet(\sprintf('fixtures/%s', $this->doomedFixtureId), $this->smallClubToken);
        $json = $served['json'];
        if (200 !== $served['status']) {
            throw new RuntimeException(\sprintf('le match du gymnase supprimé a disparu (HTTP %d)', $served['status']));
        }
        $now = ['status' => $json['status'] ?? null, 'venueId' => $json['venueId'] ?? null, 'unplacedReason' => $json['unplacedReason'] ?? null, 'matchDate' => substr((string) ($json['matchDate'] ?? ''), 0, 10), 'kickoffTime' => $json['kickoffTime'] ?? null];
        $expected = ['status' => 'UNPLACED', 'venueId' => null, 'unplacedReason' => 'venue_lost'] + $this->doomedFixtureBefore;
        if ($expected !== $now) {
            throw new RuntimeException(\sprintf('le match du gymnase supprimé devrait être « à placer », sans gymnase (salle perdue), à sa date et son heure ; attendu %s, servi %s', json_encode($expected), json_encode($now)));
        }
    }

    /** Le suivi fédéral du match dépointé : « à saisir » (`FederalFollowUp::stateOf` : sans ligne de suivi, un match suivi est à saisir). */
    #[Then('son suivi dans FBI est « à saisir »')]
    public function sonSuiviEstASaisir(): void
    {
        $state = $this->dbalScalar(\sprintf('SELECT COALESCE((SELECT state FROM fixture_federal_tracking WHERE fixture_id=\'%s\'), \'TO_ENTER\') AS behatval', $this->doomedFixtureId), admin: true);
        if ('TO_ENTER' !== $state) {
            throw new RuntimeException(\sprintf('le suivi FBI du match dépointé est « %s » (« à saisir » attendu)', $state));
        }
    }

    #[Then('le planning de saison affiche « La structure du club a changé : ce planning est à revoir. »')]
    public function lePlanningDeSaisonEstARevoir(): void
    {
        $this->assertStructureChanged('saison', true);
    }

    /** Le gymnase supprimé, son libellé de salle n'est plus apparié : le dépôt suivant ne doit pas en faire un écart à trancher. */
    #[Then('aucun écart de salle n\'est levé pour ce match')]
    public function aucunEcartDeSalle(): void
    {
        $json = $this->apiGet(\sprintf('fixtures/%s', $this->doomedFixtureId), $this->smallClubToken)['json'];
        foreach (\is_array($json['pendingDeviations'] ?? null) ? $json['pendingDeviations'] : [] as $deviation) {
            if (\is_array($deviation) && 'venue' === ($deviation['field'] ?? null)) {
                throw new RuntimeException(\sprintf('le dépôt qui suit la suppression du gymnase lève un écart de salle sur le match dépointé : %s', json_encode($deviation, \JSON_UNESCAPED_UNICODE)));
            }
        }
        if (null !== ($json['venueId'] ?? null) || 'UNPLACED' !== ($json['status'] ?? null)) {
            throw new RuntimeException(\sprintf('le dépôt qui suit la suppression du gymnase a changé le match dépointé : %s', json_encode($json, \JSON_UNESCAPED_UNICODE)));
        }
    }

    /**
     * Un planning touché sans séance dit sa cause (PR « Restes », A3-4) : chaque planning annoncé sert `rules`, les règles de
     * l'objet qu'il perd (déjà comprises dans `settings`). Le coach sans séance n'a, dans février, que la copie cochée de son
     * indisponibilité : `rules: 1`, et `sessions: 0` (relu ici, la cause n'a de sens qu'à côté de l'absence de séance).
     */
    #[Then('/^les vacances de février y sont annoncées avec (?P<rules>aucune règle|1 règle) de l\'objet$/u')]
    public function fevrierAnnonceSesRegles(string $rules): void
    {
        [$route, $id] = explode('|', $this->doomed);
        $impact = $this->apiGet(\sprintf('%s/%s/deletion-impact', $route, $id), $this->smallClubToken);
        $february = null;
        foreach (\is_array($impact['json']['plans'] ?? null) ? $impact['json']['plans'] : [] as $plan) {
            if (\is_array($plan) && $this->structurePlans['février'] === ($plan['planId'] ?? null)) {
                $february = $plan;
            }
        }
        $expected = 'aucune règle' === $rules ? 0 : 1;
        if (!\is_array($february) || $expected !== ($february['rules'] ?? null)) {
            throw new RuntimeException(\sprintf('février devrait s\'annoncer avec rules=%d ; servi : %s', $expected, json_encode($february, \JSON_UNESCAPED_UNICODE)));
        }
        if (!$this->doomedHoldsSessions && 0 !== ($february['sessions'] ?? null)) {
            throw new RuntimeException(\sprintf('le coach sans séance devrait s\'annoncer dans février avec sessions=0 ; servi : %s', json_encode($february, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Given('un petit club inscrit, sans planning généré')]
    public function unPetitClubSansPlanningGenere(): void
    {
        $this->buildSmallClub();
    }

    /**
     * L'objet du scénario « jeton » (PR « Restes », A3-1) et ce dont il dépend, posé par le geste réel : une réservation
     * de « U13M1 » au « Gymnase Nord », le mardi à 18:00 (l'équipe et le gymnase), ou le lien d'un coach neuf avec « U13M1 ».
     */
    #[Given('/^(?P<objet>l\'équipe « U13M1 », qui a une réservation au « Gymnase Nord » le mardi à 18:00|le « Gymnase Nord », où « U13M1 » a une réservation le mardi à 18:00|le coach « Eden », qui entraîne « U13M1 »)$/u')]
    public function lObjetEtCeDontIlDepend(string $objet): void
    {
        if (str_starts_with($objet, 'le coach')) {
            $coachId = $this->createdId($this->apiPost('coaches', ['firstName' => 'Eden'], $this->smallClubToken), 'coach Eden');
            $this->doomed = 'coaches|' . $coachId;
            $this->dependency = 'team_coaches|' . $this->createdId($this->apiPost('team_coaches', [
                'teamId' => $this->smallClubTeamIds['U13M1'], 'coachId' => $coachId, 'role' => 'MAIN',
            ], $this->smallClubToken), 'lien d\'Eden avec U13M1');

            return;
        }
        $this->doomed = str_starts_with($objet, 'l\'équipe')
            ? 'teams|' . $this->smallClubTeamIds['U13M1']
            : 'venues|' . $this->smallClubVenueIds['Gymnase Nord'];
        $this->dependency = 'reservations|' . $this->reserveU13AtNorth(2, '18:00');
    }

    #[When('j\'ai lu l\'annonce de sa suppression')]
    public function jAiLuLAnnonce(): void
    {
        $this->readImpact = $this->readStrongImpact();
    }

    /**
     * Le remplacement à l'identique : autant de réservations, autant de liens, la même annonce en nombres. Le témoin le
     * relit — sans lui, un 409 viendrait d'un compte qui a bougé, et ne prouverait pas un jeton par identifiants.
     */
    #[When('/^(?P<swap>sa réservation est remplacée par une autre le jeudi à 19:00|cette réservation est remplacée par une autre le jeudi à 19:00|son lien avec « U13M1 » est remplacé par un lien avec « U15M1 »)$/u')]
    public function ceDontIlDependEstRemplace(string $swap): void
    {
        [$route, $id] = explode('|', $this->dependency);
        $this->assertDeleted($this->apiDelete(\sprintf('%s/%s', $route, $id), $this->smallClubToken), $this->dependency);
        if ('team_coaches' === $route) {
            [, $coachId] = explode('|', $this->doomed);
            $this->dependency = 'team_coaches|' . $this->createdId($this->apiPost('team_coaches', [
                'teamId' => $this->smallClubTeamIds['U15M1'], 'coachId' => $coachId, 'role' => 'MAIN',
            ], $this->smallClubToken), 'lien d\'Eden avec U15M1');
        } else {
            $this->dependency = 'reservations|' . $this->reserveU13AtNorth(4, '19:00');
        }
        $now = $this->readStrongImpact();
        if ($now['lines'] !== $this->readImpact['lines'] || $now['plans'] !== $this->readImpact['plans']) {
            throw new RuntimeException(\sprintf('décor : « %s » devait laisser l\'annonce identique en nombres ; avant %s, après %s', $swap, json_encode([$this->readImpact['lines'], $this->readImpact['plans']], \JSON_UNESCAPED_UNICODE), json_encode([$now['lines'], $now['plans']], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[When('je le supprime avec le jeton de l\'annonce lue')]
    public function jeLeSupprimeAvecLAncienJeton(): void
    {
        [$route, $id] = explode('|', $this->doomed);
        $this->staleDeletion = $this->apiDelete(\sprintf('%s/%s?confirm=%s', $route, $id, rawurlencode($this->readImpact['confirmToken'])), $this->smallClubToken);
    }

    /** Un jeton ne confirme que ce qui a été annoncé : l'ancien est refusé, le 409 sert l'annonce à jour, rien n'est écrit. */
    #[Then('c\'est refusé avec l\'annonce à jour, et il existe toujours')]
    public function cEstRefuseAvecLAnnonceAJour(): void
    {
        $refused = $this->staleDeletion;
        if (409 !== $refused['status'] || 'impact_to_confirm' !== ($refused['json']['code'] ?? null)) {
            throw new RuntimeException(\sprintf('le jeton d\'une annonce dont une dépendance a été remplacée devrait répondre 409 impact_to_confirm ; servi %d : %s', $refused['status'], json_encode($refused['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $served = $refused['json']['impact']['confirmToken'] ?? null;
        if (!\is_string($served) || $served === $this->readImpact['confirmToken'] || $served !== $this->readStrongImpact()['confirmToken']) {
            throw new RuntimeException(\sprintf('le 409 devrait servir l\'annonce à jour, au jeton neuf ; servi : %s', json_encode($refused['json']['impact'] ?? null, \JSON_UNESCAPED_UNICODE)));
        }
        [$route, $id] = explode('|', $this->doomed);
        $still = $this->apiGet(\sprintf('%s/%s', $route, $id), $this->smallClubToken);
        if (200 !== $still['status']) {
            throw new RuntimeException(\sprintf('refusé, %s devrait toujours exister ; GET a répondu %d', $this->doomed, $still['status']));
        }
    }

    #[Then('il n\'existe plus')]
    public function ilNExistePlus(): void
    {
        [$route, $id] = explode('|', $this->doomed);
        $gone = $this->apiGet(\sprintf('%s/%s', $route, $id), $this->smallClubToken);
        if (404 !== $gone['status']) {
            throw new RuntimeException(\sprintf('%s devrait être supprimé ; GET a répondu %d', $this->doomed, $gone['status']));
        }
    }

    /**
     * Le décor du créneau fort (PR « Restes », A3-2/A3-7) : la réservation de « U15M1 » au « Gymnase Nord », le mardi à
     * 18:00, puis le planning de saison généré et validé. Témoin : la réservation générée y est devenue une séance verrouillée.
     */
    #[Given('/^un petit club où « U15M1 » a une réservation au « Gymnase Nord » le mardi à 18:00, et dont le planning de saison généré est en vigueur$/u')]
    public function unPetitClubOuU15EstReserveAuNordEnVigueur(): void
    {
        $this->buildSmallClub();
        $this->reserveU15AtNorth();
        $this->inForceVersionId = $this->generateAndValidateSmallClubSocle();
        if (1 !== $this->lockedU15AtNorthIn($this->seasonPlanIdFor($this->smallClubToken))) {
            throw new RuntimeException('décor : la réservation générée de U15M1 devrait être une séance verrouillée de la version en vigueur');
        }
    }

    #[Given('/^« U15M1 » a une réservation au « Gymnase Nord » le mardi à 18:00$/u')]
    public function u15EstReserveAuNord(): void
    {
        $this->reserveU15AtNorth();
    }

    /**
     * Le créneau visé : celui du planning de saison, retravaillé (la version de travail recopie la séance verrouillée : deux
     * versions la portent, celle en vigueur comprise), ou sa copie dans la grille des vacances de février, transcrites du socle.
     */
    #[Given('/^le créneau du mardi 18:00 au « Gymnase Nord » (?P<ou>du planning de saison, que je retravaille|dans la grille des vacances de février, transcrites du socle)$/u')]
    public function leCreneauDuMardiAuNord(string $ou): void
    {
        if (str_starts_with($ou, 'du planning de saison')) {
            $reworked = $this->apiPost(\sprintf('schedules/%s/rework', $this->inForceVersionId), [], $this->smallClubToken);
            if (201 !== $reworked['status']) {
                throw new RuntimeException(\sprintf('retravailler a répondu %d (201 attendu) : %s', $reworked['status'], json_encode($reworked['json'], \JSON_UNESCAPED_UNICODE)));
            }
            $this->workVersionId = $this->smallClubStringField($reworked['json'], 'id');
            $this->slotPlanId = $this->seasonPlanIdFor($this->smallClubToken);
            $expected = 2;
        } else {
            $this->lesVacancesDeFevrierTranscrites();
            $this->slotPlanId = $this->februaryPlanId;
            $expected = 1;
        }
        $this->doomed = 'venue_training_slots|' . $this->northTuesdaySlotOf($this->slotPlanId);
        $this->lockedU15Before = $this->lockedU15AtNorthIn($this->slotPlanId);
        if ($expected !== $this->lockedU15Before) {
            throw new RuntimeException(\sprintf('décor : %d version(s) du planning devraient porter la séance verrouillée de U15M1 (trouvées : %d)', $expected, $this->lockedU15Before));
        }
    }

    /**
     * Des vacances nées du socle, « U15M1 » cochée : une équipe du troisième rang ne participe pas d'office à des vacances
     * (`PlanTeamDefault::FLAGSHIP_AND_IMPORTANT`), et seule une équipe cochée voit ses séances transcrites.
     */
    #[Given('les vacances de février, transcrites du socle')]
    public function lesVacancesDeFevrierTranscrites(): void
    {
        $start = $this->smallClubFutureMonday(28, 5);
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period', 'periodType' => 'holiday', 'title' => 'Vacances de février',
            'startDate' => $start, 'endDate' => date('Y-m-d', (int) strtotime($start . ' +4 days')),
        ], $this->smallClubToken);
        $this->februaryPlanId = $this->openSmallClubPeriodPlan($this->createdId($entry, 'les vacances de février'));
        $this->checkInPlan($this->februaryPlanId, 'team', $this->smallClubTeamIds['U15M1'], true, $this->smallClubToken);
        $this->transcribeSmallClubSocleToPlan($this->februaryPlanId);
    }

    /** L'annonce nomme la séance une fois, quel que soit le nombre de versions qui la portent, et demande la confirmation. */
    #[Then('/^la suppression de ce créneau annonce la séance verrouillée « U15M1, mardi 18:00 », à confirmer$/u')]
    public function laSuppressionDeCeCreneauAnnonceLaSeance(): void
    {
        $impact = $this->slotImpact();
        $expected = [['teamName' => 'U15M1', 'dayOfWeek' => 2, 'startTime' => '18:00']];
        $token = $impact['confirmToken'] ?? null;
        if ($expected !== ($impact['lockedSessions'] ?? null) || true !== ($impact['strong'] ?? null) || !\is_string($token) || '' === $token) {
            throw new RuntimeException(\sprintf('la suppression du créneau devrait être forte et nommer une fois « U15M1, mardi 18:00 » ; servi : %s', json_encode($impact, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[When('je supprime ce créneau sans confirmer')]
    public function jeSupprimeCeCreneauSansConfirmer(): void
    {
        [, $id] = explode('|', $this->doomed);
        $this->slotDeletion = $this->apiDelete(\sprintf('venue_training_slots/%s', $id), $this->smallClubToken);
    }

    #[Then('c\'est refusé, et le créneau et sa séance verrouillée sont toujours là')]
    public function cEstRefuseEtLeCreneauEstLa(): void
    {
        [, $id] = explode('|', $this->doomed);
        if (409 !== $this->slotDeletion['status'] || 'impact_to_confirm' !== ($this->slotDeletion['json']['code'] ?? null)) {
            throw new RuntimeException(\sprintf('sans jeton, la suppression d\'un créneau qui porte une séance verrouillée devrait répondre 409 impact_to_confirm ; servi %d : %s', $this->slotDeletion['status'], json_encode($this->slotDeletion['json'], \JSON_UNESCAPED_UNICODE)));
        }
        if (1 !== $this->count('venue_training_slot', \sprintf('id=\'%s\'', $id)) || $this->lockedU15Before !== $this->lockedU15AtNorthIn($this->slotPlanId)) {
            throw new RuntimeException('refusé, rien ne devrait être écrit : le créneau et chaque version de la séance verrouillée restent');
        }
    }

    /**
     * Toutes les versions du planning du créneau perdent la séance, celle en vigueur comprise. Témoin « rien d'autre » pour un
     * créneau de période : la séance verrouillée du planning de saison, sur sa propre grille, reste.
     */
    #[Then('/^le créneau n\'existe plus, et aucune version de son planning ne porte la séance verrouillée de « U15M1 » le mardi à 18:00$/u')]
    public function leCreneauEtSaSeanceOntQuitteToutesLesVersions(): void
    {
        [, $id] = explode('|', $this->doomed);
        if (0 !== $this->count('venue_training_slot', \sprintf('id=\'%s\'', $id))) {
            throw new RuntimeException(\sprintf('le créneau %s devrait être supprimé', $id));
        }
        $left = $this->lockedU15AtNorthIn($this->slotPlanId);
        if (0 !== $left) {
            throw new RuntimeException(\sprintf('la séance verrouillée de U15M1 devrait avoir quitté toutes les versions du planning ; %d version(s) la portent encore', $left));
        }
        if ($this->slotPlanId === $this->februaryPlanId && 1 !== $this->lockedU15AtNorthIn($this->seasonPlanIdFor($this->smallClubToken))) {
            throw new RuntimeException('le créneau des vacances de février ne devrait rien emporter du planning de saison : sa séance verrouillée reste');
        }
    }

    /**
     * La version de travail perd la séance ; la version en vigueur la garde : l'annonce, qui nomme chaque séance une fois,
     * reste identique. Le témoin la relit — sans lui, un 409 viendrait d'une annonce qui a changé, pas d'un jeton par identifiants.
     */
    #[When('la séance verrouillée de « U15M1 » est déverrouillée dans la version de travail')]
    public function laSeanceEstDeverrouilleeDansLaVersionDeTravail(): void
    {
        $session = $this->dbalScalar(\sprintf(
            'SELECT id AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\' AND venue_id=\'%s\' AND day_of_week=2 AND to_char(start_time, \'HH24:MI\')=\'18:00\' AND lock_level=\'HARD\'',
            $this->workVersionId,
            $this->smallClubTeamIds['U15M1'],
            $this->smallClubVenueIds['Gymnase Nord'],
        ), admin: true);
        $unlocked = $this->apiPost(\sprintf('schedule-slots/%s/manual-edit/lock', $session), ['lockLevel' => 'NONE'], $this->smallClubToken);
        if (200 !== $unlocked['status']) {
            throw new RuntimeException(\sprintf('décor : déverrouiller la séance de U15M1 dans la version de travail a répondu %d : %s', $unlocked['status'], json_encode($unlocked['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $now = $this->slotImpact();
        if ([['teamName' => 'U15M1', 'dayOfWeek' => 2, 'startTime' => '18:00']] !== ($now['lockedSessions'] ?? null) || 1 !== $this->lockedU15AtNorthIn($this->slotPlanId)) {
            throw new RuntimeException(\sprintf('décor : la version en vigueur garde la séance, l\'annonce devrait la nommer encore, une fois ; servi : %s', json_encode($now, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('/^la suppression du créneau du mardi 18:00 au « Gymnase Nord » annonce 1 réservation d\'équipe, sans séance verrouillée$/u')]
    public function laSuppressionDuCreneauAnnonceUneReservation(): void
    {
        $this->doomed = 'venue_training_slots|' . $this->northTuesdaySlotOf($this->seasonPlanIdFor($this->smallClubToken));
        $impact = $this->slotImpact();
        $reservations = array_values(array_filter(\is_array($impact['lines'] ?? null) ? $impact['lines'] : [], static fn (mixed $line): bool => \is_array($line) && 'slot_reservation' === ($line['key'] ?? null)));
        if ([] !== ($impact['lockedSessions'] ?? null) || false !== ($impact['strong'] ?? null) || 1 !== \count($reservations) || 1 !== ($reservations[0]['count'] ?? null)) {
            throw new RuntimeException(\sprintf('un créneau réservé jamais généré annonce sa réservation, aucune séance verrouillée, sans confirmation forte ; servi : %s', json_encode($impact, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('le créneau n\'existe plus, ni la réservation de « U15M1 »')]
    public function leCreneauEtLaReservationNExistentPlus(): void
    {
        [, $id] = explode('|', $this->doomed);
        if (!\in_array($this->slotDeletion['status'], [200, 204], true) || 0 !== $this->count('venue_training_slot', \sprintf('id=\'%s\'', $id))) {
            throw new RuntimeException(\sprintf('un créneau sans séance verrouillée se supprime sans jeton ; servi %d : %s', $this->slotDeletion['status'], json_encode($this->slotDeletion['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $reservations = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM reservation WHERE team_id=\'%s\' AND venue_id=\'%s\'', $this->smallClubTeamIds['U15M1'], $this->smallClubVenueIds['Gymnase Nord']), admin: true);
        if ('0' !== $reservations) {
            throw new RuntimeException(\sprintf('la réservation de U15M1 devrait être partie avec son créneau (%s restante(s))', $reservations));
        }
    }

    /** Ajouté APRÈS la validation du socle : la grille des vacances le recopie, aucune séance du socle n'y tombe. */
    #[Given('/^un « Gymnase Est » ajouté depuis, avec un créneau le mardi à 18:00$/u')]
    public function unGymnaseEstAjouteDepuis(): void
    {
        $venueId = $this->createdId($this->apiPost('venues', ['name' => 'Gymnase Est', 'source' => 'manual'], $this->smallClubToken), 'Gymnase Est');
        $this->smallClubVenueIds['Gymnase Est'] = $venueId;
        $this->createdId($this->apiPost('venue_training_slots', [
            'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken), 'venueId' => $venueId, 'dayOfWeek' => 2, 'startTime' => '18:00', 'durationMinutes' => 90, 'capacity' => 1,
        ], $this->smallClubToken), 'créneau du Gymnase Est');
    }

    /** Ce que nomme l'annonce de la grille : chaque séance verrouillée des créneaux de ce gymnase, dans ce planning, une fois. */
    #[Then('/^l\'annonce de la grille du « Gymnase Nord » dans les vacances de février nomme chacune de ses séances verrouillées, dont « U15M1, mardi 18:00 »$/u')]
    public function laGrilleDuNordNommeSesSeances(): void
    {
        $served = $this->gridImpact('Gymnase Nord', $this->februaryPlanId);
        $names = array_flip($this->smallClubTeamIds);
        $raw = $this->dbalScalar(\sprintf(
            'SELECT string_agg(DISTINCT t.team_id || \'|\' || t.day_of_week || \'|\' || to_char(t.start_time, \'HH24:MI\'), \';\') AS behatval'
            . ' FROM schedule_slot_template t JOIN schedule s ON s.id = t.schedule_id'
            . ' WHERE s.schedule_plan_id=\'%s\' AND t.venue_id=\'%s\' AND t.lock_level=\'HARD\'',
            $this->februaryPlanId,
            $this->smallClubVenueIds['Gymnase Nord'],
        ), admin: true);
        $expected = [];
        foreach ('' === $raw ? [] : explode(';', $raw) as $row) {
            [$team, $day, $start] = explode('|', $row);
            $expected[] = ['teamName' => $names[$team] ?? $team, 'dayOfWeek' => (int) $day, 'startTime' => $start];
        }
        if (!\in_array(['teamName' => 'U15M1', 'dayOfWeek' => 2, 'startTime' => '18:00'], $expected, true)) {
            throw new RuntimeException('décor : la grille du Gymnase Nord des vacances devrait porter la séance verrouillée de U15M1, le mardi à 18:00');
        }
        $sessions = $served['json']['lockedSessions'] ?? null;
        if (200 !== $served['status'] || !\is_array($sessions) || $this->sortedSessions($expected) !== $this->sortedSessions($sessions) || \count($sessions) !== \count($expected)) {
            throw new RuntimeException(\sprintf('l\'annonce de la grille devrait nommer, une fois chacune, les %d séances verrouillées du gymnase ; servi %d : %s', \count($expected), $served['status'], json_encode($served['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('l\'annonce de la grille du « Gymnase Est » dans les vacances de février ne nomme aucune séance')]
    public function laGrilleDeLEstNeNommeRien(): void
    {
        $slots = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM venue_training_slot WHERE schedule_plan_id=\'%s\' AND venue_id=\'%s\'', $this->februaryPlanId, $this->smallClubVenueIds['Gymnase Est']), admin: true);
        if ('1' !== $slots) {
            throw new RuntimeException(\sprintf('décor : la grille des vacances devrait porter le créneau du Gymnase Est (%s trouvé(s)) — sans lui, une liste vide ne prouverait rien', $slots));
        }
        $served = $this->gridImpact('Gymnase Est', $this->februaryPlanId);
        if (200 !== $served['status'] || [] !== ($served['json']['lockedSessions'] ?? null)) {
            throw new RuntimeException(\sprintf('un gymnase sans séance verrouillée annonce une liste vide ; servi %d : %s', $served['status'], json_encode($served['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('l\'annonce de la grille du « Gymnase Nord » dans le planning de saison est refusée : la grille se règle sur une période')]
    public function laGrilleDuPlanningDeSaisonEstRefusee(): void
    {
        $served = $this->gridImpact('Gymnase Nord', $this->seasonPlanIdFor($this->smallClubToken));
        if (422 !== $served['status'] || ['error' => 'La grille se règle sur une période, pas sur le planning de la saison.'] !== $served['json']) {
            throw new RuntimeException(\sprintf('la grille du planning de saison se refuse en 422 ; servi %d : %s', $served['status'], json_encode($served['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        $this->teardownSmallClub();
    }

    /** @return array{confirmToken: string, lines: mixed, plans: mixed} l'annonce de l'objet du scénario « jeton », forte (témoin) */
    private function readStrongImpact(): array
    {
        [$route, $id] = explode('|', $this->doomed);
        $impact = $this->apiGet(\sprintf('%s/%s/deletion-impact', $route, $id), $this->smallClubToken);
        $token = $impact['json']['confirmToken'] ?? null;
        if (200 !== $impact['status'] || true !== ($impact['json']['strong'] ?? null) || !\is_string($token) || '' === $token) {
            throw new RuntimeException(\sprintf('décor : la suppression de %s devrait être forte, avec un jeton (HTTP %d) : %s', $this->doomed, $impact['status'], json_encode($impact['json'], \JSON_UNESCAPED_UNICODE)));
        }

        return ['confirmToken' => $token, 'lines' => $impact['json']['lines'] ?? null, 'plans' => $impact['json']['plans'] ?? null];
    }

    private function reserveU13AtNorth(int $dayOfWeek, string $start): string
    {
        return $this->createdId($this->apiPost('reservations', [
            'teamId' => $this->smallClubTeamIds['U13M1'], 'venueId' => $this->smallClubVenueIds['Gymnase Nord'],
            'dayOfWeek' => $dayOfWeek, 'startTime' => $start, 'durationMinutes' => 90, 'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
        ], $this->smallClubToken), 'réservation de U13M1');
    }

    private function reserveU15AtNorth(): void
    {
        $this->createdId($this->apiPost('reservations', [
            'teamId' => $this->smallClubTeamIds['U15M1'], 'venueId' => $this->smallClubVenueIds['Gymnase Nord'],
            'dayOfWeek' => 2, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
        ], $this->smallClubToken), 'réservation de U15M1');
    }

    /** Le nombre de versions du plan qui portent la séance verrouillée (HARD) de « U15M1 » au « Gymnase Nord », le mardi à 18:00. */
    private function lockedU15AtNorthIn(string $planId): int
    {
        return (int) $this->dbalScalar(\sprintf(
            'SELECT COUNT(*) AS behatval FROM schedule_slot_template t JOIN schedule s ON s.id = t.schedule_id'
            . ' WHERE s.schedule_plan_id=\'%s\' AND t.team_id=\'%s\' AND t.venue_id=\'%s\' AND t.day_of_week=2 AND to_char(t.start_time, \'HH24:MI\')=\'18:00\' AND t.lock_level=\'HARD\'',
            $planId,
            $this->smallClubTeamIds['U15M1'],
            $this->smallClubVenueIds['Gymnase Nord'],
        ), admin: true);
    }

    /** Le créneau du « Gymnase Nord », le mardi à 18:00, dans la grille du plan donné (saison, ou copie d'une période). */
    private function northTuesdaySlotOf(string $planId): string
    {
        $id = $this->dbalScalar(\sprintf(
            'SELECT id AS behatval FROM venue_training_slot WHERE schedule_plan_id=\'%s\' AND venue_id=\'%s\' AND day_of_week=2 AND to_char(start_time, \'HH24:MI\')=\'18:00\'',
            $planId,
            $this->smallClubVenueIds['Gymnase Nord'],
        ), admin: true);
        if ('' === $id) {
            throw new RuntimeException(\sprintf('décor : la grille du plan %s n\'a pas de créneau au Gymnase Nord le mardi à 18:00', $planId));
        }

        return $id;
    }

    /** @return array<mixed> l'annonce de suppression du créneau du scénario */
    private function slotImpact(): array
    {
        [, $id] = explode('|', $this->doomed);
        $impact = $this->apiGet(\sprintf('venue_training_slots/%s/deletion-impact', $id), $this->smallClubToken);
        if (200 !== $impact['status']) {
            throw new RuntimeException(\sprintf('l\'annonce de suppression du créneau a répondu %d : %s', $impact['status'], json_encode($impact['json'], \JSON_UNESCAPED_UNICODE)));
        }

        return $impact['json'];
    }

    /** @return array{status: int, json: array<mixed>} l'annonce de « Vider la grille » / « Reprendre la grille » du gymnase dans ce plan */
    private function gridImpact(string $venue, string $planId): array
    {
        $line = $this->planLine('plan_venues', $planId, $this->smallClubVenueIds[$venue], $this->smallClubToken);

        return $this->apiGet(\sprintf('plan_venues/%s/grid-impact', (string) $line['id']), $this->smallClubToken);
    }

    /**
     * @param array<mixed> $sessions
     *
     * @return list<string> les séances, rangées pour une comparaison qui ne dépend pas de l'ordre
     */
    private function sortedSessions(array $sessions): array
    {
        $keys = array_map(static fn (mixed $s): string => \is_array($s) ? \sprintf('%s|%s|%s', \is_scalar($s['teamName'] ?? null) ? $s['teamName'] : '', \is_scalar($s['dayOfWeek'] ?? null) ? $s['dayOfWeek'] : '', \is_scalar($s['startTime'] ?? null) ? $s['startTime'] : '') : '', $sessions);
        sort($keys);

        return $keys;
    }

    /**
     * Le décor des matchs (lot 6, PR 2) : SM1 et U13M1, deux séances chacune ; le « Gymnase Nord » à deux créneaux, tous deux
     * réservés à U13M1, le « Gymnase Sud » à six ; le planning de saison généré et validé (le module matchs l'exige) ; un
     * accès match le samedi après-midi dans chaque gymnase ; la date de match, le samedi de la semaine suivante au jour du
     * club (hors de la fenêtre où FBI fait foi : un dépôt y crée, il n'applique rien d'office).
     */
    private function buildMatchClub(): void
    {
        $this->registerSmallClub();
        $me = $this->apiGet('me', $this->smallClubToken);
        $this->clubName = \is_string($me['json']['club']['name'] ?? null) ? $me['json']['club']['name'] : '';
        $this->seasonId = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM season WHERE club_id=\'%s\'', $this->smallClubId), admin: true);
        $category = $this->apiGet('sport_categories', $this->smallClubToken)['json']['member'][0]['id'] ?? null;
        if ('' === $this->clubName || !\is_string($category)) {
            throw new RuntimeException('décor : le petit club n\'a ni nom ni catégorie sportive');
        }
        foreach (['SM1', 'U13M1'] as $name) {
            $this->smallClubTeamIds[$name] = $this->createdId($this->apiPost('teams', [
                'name' => $name, 'sportCategoryId' => $category, 'priorityTierId' => 3, 'sessionsPerWeek' => 2,
            ], $this->smallClubToken), 'équipe ' . $name);
        }
        foreach (['Gymnase Nord' => [[1, '18:00'], [2, '18:00']], 'Gymnase Sud' => [[1, '18:00'], [1, '19:30'], [2, '18:00'], [2, '19:30'], [4, '18:00'], [4, '19:30']]] as $venue => $slots) {
            $venueId = $this->createdId($this->apiPost('venues', ['name' => $venue, 'source' => 'manual'], $this->smallClubToken), $venue);
            $this->smallClubVenueIds[$venue] = $venueId;
            foreach ($slots as [$day, $start]) {
                $this->createdId($this->apiPost('venue_training_slots', [
                    'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken), 'venueId' => $venueId, 'dayOfWeek' => $day, 'startTime' => $start, 'durationMinutes' => 90, 'capacity' => 1,
                ], $this->smallClubToken), 'créneau de ' . $venue);
            }
        }
        foreach ([1, 2] as $day) {
            $this->createdId($this->apiPost('reservations', [
                'teamId' => $this->smallClubTeamIds['U13M1'], 'venueId' => $this->smallClubVenueIds['Gymnase Nord'],
                'dayOfWeek' => $day, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
            ], $this->smallClubToken), 'réservation de U13M1');
        }
        $this->scheduleId = $this->generateAndValidateSmallClubSocle();
        $this->structurePlans['saison'] = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\'', $this->smallClubId), admin: true);

        $clubToday = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
        $this->matchDate = $clubToday->modify(\sprintf('-%d days', (int) $clubToday->format('N') - 1))->modify('+12 days')->format('Y-m-d');
        foreach ($this->smallClubVenueIds as $venue => $venueId) {
            $this->createdId($this->apiPost('venue_match_windows', ['venueId' => $venueId, 'dayOfWeek' => 6, 'startTime' => '14:00', 'endTime' => '18:00'], $this->smallClubToken), 'accès match de ' . $venue);
        }
    }

    /**
     * Dépose un fichier FBI multipart, comme la fenêtre d'import : la division rattachée à l'équipe nommée (aucune
     * correspondance si `null`), les libellés de salle appariés à leur gymnase. Rend la réponse de l'import.
     *
     * @param list<list<string>>    $rows
     * @param array<string, string> $venueLabels libellé de salle → nom du gymnase du décor
     *
     * @return array<mixed>
     */
    private function depositFbi(array $rows, ?string $team, array $venueLabels): array
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([['Division', 'N° de match ', 'Equipe 1', 'Equipe 2', 'Date de rencontre', 'Heure', 'Salle'], ...$rows], null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'bsf') . '.xlsx';
        new Xlsx($spreadsheet)->save($path);

        $parts = ['file' => DataPart::fromPath($path)];
        if (null !== $team) {
            $parts['mappings'] = json_encode([['division' => self::DIVISION, 'teamId' => $this->smallClubTeamIds[$team]]], \JSON_THROW_ON_ERROR);
        }
        if ([] !== $venueLabels) {
            $mappings = [];
            foreach ($venueLabels as $label => $venue) {
                $mappings[] = ['label' => $label, 'venueId' => $this->smallClubVenueIds[$venue]];
            }
            $parts['venueMappings'] = json_encode($mappings, \JSON_THROW_ON_ERROR);
        }
        $form = new FormDataPart($parts);
        $response = $this->client->request('POST', 'fixtures/import', [
            'headers' => array_merge(['Authorization' => 'Bearer ' . $this->smallClubToken], $form->getPreparedHeaders()->toArray()),
            'body' => $form->bodyToIterable(),
        ]);
        $status = $response->getStatusCode();
        $body = $response->getContent(false);
        @unlink($path);
        if (200 !== $status) {
            throw new RuntimeException(\sprintf('le dépôt FBI a répondu %d (200 attendu) : %s', $status, $body));
        }
        $json = json_decode($body, true);

        return \is_array($json) ? $json : [];
    }

    /**
     * Le geste « Modifier le match » : le corps complet que l'écran renvoie, compétition comprise, plus le changement.
     *
     * @param array<string, string> $change
     */
    private function putImported(string $ref, array $change, string $gesture): void
    {
        $id = $this->fixtureIdOf($ref);
        $current = $this->apiGet(\sprintf('fixtures/%s', $id), $this->smallClubToken)['json'];
        $result = $this->apiPut(\sprintf('fixtures/%s', $id), $change + [
            'teamId' => (string) ($current['teamId'] ?? ''),
            'competitionId' => (string) ($current['competitionId'] ?? ''),
            'matchDate' => substr((string) ($current['matchDate'] ?? ''), 0, 10),
            'homeAway' => (string) ($current['homeAway'] ?? ''),
            'opponentLabel' => (string) ($current['opponentLabel'] ?? ''),
        ], $this->smallClubToken);
        if (200 !== $result['status']) {
            throw new RuntimeException(\sprintf('décor : %s a répondu %d (200 attendu) : %s', $gesture, $result['status'], json_encode($result['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    private function fixtureIdOf(string $ref): string
    {
        $id = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM fixture WHERE club_id=\'%s\' AND external_ref=\'%s\'', $this->smallClubId, $ref), admin: true);
        if ('' === $id) {
            throw new RuntimeException(\sprintf('décor : la rencontre %s du fichier FBI est introuvable', $ref));
        }

        return $id;
    }

    private function fbiDate(string $date): string
    {
        return date('d/m/Y', (int) strtotime($date));
    }

    /**
     * Le coach sans séance « Lou » : son indisponibilité, copiée dans février à sa naissance, y est cochée par le geste réel
     * (`PUT` sur la copie servie par la liste de février).
     */
    private function coachWithoutSessionsCheckedInFebruary(): string
    {
        $list = $this->apiGet(\sprintf('constraints?schedulePlanId=%s&itemsPerPage=1000', $this->structurePlans['février']), $this->smallClubToken);
        $copyId = null;
        $copy = [];
        foreach (\is_array($list['json']['member'] ?? null) ? $list['json']['member'] : [] as $row) {
            if (\is_array($row) && $this->louRuleId === ($row['copiedFromId'] ?? null)) {
                $copyId = (string) ($row['id'] ?? '');
                $copy = $row;
            }
        }
        if (null === $copyId || '' === $copyId) {
            throw new RuntimeException(\sprintf('décor : février devrait porter la copie de l\'indisponibilité de Lou (HTTP %d) : %s', $list['status'], json_encode($list['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $ticked = $this->apiPut(\sprintf('constraints/%s', $copyId), [...$copy, 'isActive' => true], $this->smallClubToken);
        if (200 !== $ticked['status']) {
            throw new RuntimeException(\sprintf('cocher l\'indisponibilité de Lou dans février a répondu %d', $ticked['status']));
        }

        return $this->louCoachId;
    }

    /** Les séances de l'objet dans la version en vigueur du plan, à défaut sa version chargée, à défaut sa version terminée la plus récente. */
    private function sessionsIn(string $planId, string $column, string $id): int
    {
        return (int) $this->dbalScalar(\sprintf(
            'SELECT COUNT(*) AS behatval FROM schedule_slot_template s JOIN schedule_plan p ON s.schedule_id = COALESCE(p.chosen_schedule_id, p.lock_source_schedule_id, (SELECT v.id FROM schedule v WHERE v.schedule_plan_id = p.id AND v.status = \'COMPLETED\' ORDER BY v.created_at DESC, v.version_number DESC LIMIT 1)) WHERE p.id=\'%s\' AND s.%s=\'%s\'',
            $planId,
            $column,
            $id,
        ), admin: true);
    }

    private function assertStructureChanged(string $key, bool $expected): void
    {
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->structurePlans[$key]), $this->smallClubToken);
        if ($expected !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('le planning « %s » devrait %s « La structure du club a changé : ce planning est à revoir. » (HTTP %d, structureChanged = %s)', $key, $expected ? 'afficher' : 'ne pas afficher', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    /** @param array{status: int, json: array<mixed>} $response */
    private function assertDeleted(array $response, string $what): void
    {
        if (204 !== $response['status']) {
            throw new RuntimeException(\sprintf('supprimer %s a répondu %d (204 attendu) : %s', $what, $response['status'], json_encode($response['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** @param array<string, array{0: string, 1: string}> $checks libellé → [table, filtre] */
    private function assertNone(array $checks, string $subject): void
    {
        foreach ($checks as $label => [$table, $where]) {
            $count = $this->count($table, $where);
            if (0 !== $count) {
                throw new RuntimeException(\sprintf('%s : il reste %d ligne(s) « %s »', $subject, $count, $label));
            }
        }
    }

    /** Les règles du planning de saison, hors les datées de l'entrée nommée (elles partent avec elle). */
    private function seasonRulesOutside(string $entryId): string
    {
        return \sprintf(
            'schedule_plan_id=(SELECT id FROM schedule_plan WHERE club_id=\'%s\' AND season_id=\'%s\' AND type=\'SEASON\') AND (calendar_entry_id IS NULL OR calendar_entry_id <> \'%s\')',
            $this->smallClubId,
            $this->seasonId,
            $entryId,
        );
    }

    private function count(string $table, string $where): int
    {
        return (int) $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM "%s" WHERE %s', $table, $where), admin: true);
    }

    /** @param array{status: int, json: array<mixed>} $response */
    private function createdId(array $response, string $what): string
    {
        $id = $response['json']['id'] ?? null;
        if (!\in_array($response['status'], [200, 201], true) || !\is_string($id) || '' === $id) {
            throw new RuntimeException(\sprintf('création de « %s » refusée (HTTP %d) : %s', $what, $response['status'], json_encode($response['json'], \JSON_UNESCAPED_UNICODE)));
        }

        return $id;
    }
}
