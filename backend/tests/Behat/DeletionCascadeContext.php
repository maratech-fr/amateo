<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * Promesse : supprimer une équipe (sans compétition), un gymnase ou un coach emporte ce qui ne
 * vit que par lui — séances, réservations, règles qui le VISENT (portée + cible), liens — et laisse
 * le reste du club tel quel ; la remise à zéro de la saison efface la structure et garde le club,
 * sa saison et son gestionnaire. Le temps de trajet entre deux lieux (lot 3, PR 5) n'est ni annoncé ni emporté par la
 * suppression d'un gymnase ; il part avec le lieu, à la remise à zéro. Supprimer une période emporte tout ce que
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
 */
final class DeletionCascadeContext extends BaseContext
{
    use SmallClubFixtureTrait;

    private string $seasonId = '';

    private string $scheduleId = '';

    private int $sudSessionsBefore = 0;

    private int $sessionsOfU15Before = 0;

    /** @var array<string, string> type de règle → id */
    private array $ruleIds = [];

    /** @var array<string, string> nom du gymnase → id de son lieu, relu juste avant sa suppression */
    private array $placeIds = [];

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

    /** Le coach sans séance « Lou » et son indisponibilité, posés avant la validation du socle : chaque période en a la copie. */
    private string $louCoachId = '';

    private string $louRuleId = '';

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
            $venueId = $this->createdId($this->apiPost('venues', ['name' => $venue, 'source' => 'manual'], $this->smallClubToken), $venue);
            $this->smallClubVenueIds[$venue] = $venueId;
            foreach ([1, 2, 4] as $day) {
                foreach (['18:00', '19:30'] as $start) {
                    $this->createdId($this->apiPost('venue_training_slots', [
                        'venueId' => $venueId, 'dayOfWeek' => $day, 'startTime' => $start, 'durationMinutes' => 90, 'capacity' => 1,
                    ], $this->smallClubToken), 'créneau de ' . $venue);
                }
            }
        }
        foreach (['Camille', 'Dominique'] as $firstName) {
            $this->smallClubCoachIds[$firstName] = $this->createdId($this->apiPost('coaches', ['firstName' => $firstName], $this->smallClubToken), 'coach ' . $firstName);
        }
        $this->assignSmallClubCoach('Camille', 'U13M1');
        $this->assignSmallClubCoach('Camille', 'U15M1');
        $this->assignSmallClubCoach('Dominique', 'SM1');
    }

    #[Given('/^l\'équipe « (?P<team>[^»]+) » a une réservation au « (?P<venue>[^»]+) » et une règle à elle$/u')]
    public function uneReservationEtUneRegle(string $team, string $venue): void
    {
        $this->createdId($this->apiPost('reservations', [
            'teamId' => $this->smallClubTeamIds[$team], 'venueId' => $this->smallClubVenueIds[$venue],
            'dayOfWeek' => 1, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => null,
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
            'dayOfWeek' => 2, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => null,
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
     * Lot 3, PR 5 : le temps de trajet est celui des deux lieux, au club ; la fenêtre de suppression d'un gymnase
     * n'annonce plus aucun barème. Témoin : la ligne « contrainte qui nomme ce gymnase » est servie par la même réponse.
     */
    #[Then('/^la suppression du « (?P<venue>[^»]+) » n\'annonce aucun barème de trajet$/u')]
    public function laSuppressionNAnnonceAucunBareme(string $venue): void
    {
        $impact = $this->apiGet(\sprintf('venues/%s/deletion-impact', $this->smallClubVenueIds[$venue]), $this->smallClubToken);
        $lines = \is_array($impact['json']['lines'] ?? null) ? $impact['json']['lines'] : [];
        if (200 !== $impact['status'] || [] === $lines) {
            throw new RuntimeException(\sprintf('l\'annonce de suppression du %s a répondu %d sans ligne (témoin : la règle qui le nomme doit y être) : %s', $venue, $impact['status'], json_encode($impact['json'], \JSON_UNESCAPED_UNICODE)));
        }
        foreach ($lines as $line) {
            // Tout libellé qui parle de trajet, quel que soit son mot (« barème », « temps ») : aucun ne doit être servi.
            if (\is_array($line) && (str_contains((string) ($line['one'] ?? ''), 'trajet') || str_contains((string) ($line['many'] ?? ''), 'trajet'))) {
                throw new RuntimeException(\sprintf('la suppression du %s annonce encore « %s %s » ; lignes servies : %s', $venue, json_encode($line['count'] ?? null), $line['many'] ?? '', json_encode($lines, \JSON_UNESCAPED_UNICODE)));
            }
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
    #[Then('/^la suppression de l\'équipe « (?P<team>[^»]+) » annonce (?P<matches>\d+) match et (?P<engagements>\d+) engagement en compétition$/u')]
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
        $this->assertDeleted($this->apiDelete(\sprintf('teams/%s', $this->smallClubTeamIds[$team]), $this->smallClubToken), 'l\'équipe ' . $team);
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
        $this->placeIds[$venue] = $this->dbalScalar(\sprintf('SELECT place_id AS behatval FROM venue WHERE id=\'%s\'', $this->smallClubVenueIds[$venue]), admin: true);
        $this->sudSessionsBefore = $this->count('schedule_slot_template', \sprintf('schedule_id=\'%s\' AND venue_id=\'%s\' AND team_id IS NOT NULL', $this->scheduleId, $this->smallClubVenueIds['Gymnase Sud']));
        $this->assertDeleted($this->apiDelete(\sprintf('venues/%s', $this->smallClubVenueIds[$venue]), $this->smallClubToken), 'le ' . $venue);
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
        $this->assertDeleted($this->apiDelete(\sprintf('coaches/%s', $this->smallClubCoachIds[$coach]), $this->smallClubToken), 'le coach ' . $coach);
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

    /** Décision 1 du lot 3 (A) : supprimer le coach garde la fiche de la personne, sans rôle, jusqu'à la purge de la saison. */
    #[Then('/^la fiche de « (?P<coach>[^»]+) » existe toujours dans le club$/u')]
    public function laFicheExisteToujours(string $coach): void
    {
        if (1 !== $this->count('person', \sprintf('club_id=\'%s\' AND first_name=\'%s\'', $this->smallClubId, $coach))) {
            throw new RuntimeException(\sprintf('la fiche de %s a disparu avec son rôle de coach', $coach));
        }
    }

    /** La remise à zéro balaie les fiches que plus aucun rôle ne pointe. */
    #[Then('le club n\'a plus aucune fiche de personne')]
    public function leClubNAPlusAucuneFiche(): void
    {
        $this->assertNone(['fiche de personne' => ['person', \sprintf('club_id=\'%s\'', $this->smallClubId)]], 'le club remis à zéro');
    }

    /**
     * Lot 3, PR 4 : supprimer un gymnase garde son lieu, sans gymnase, jusqu'à la purge de la saison (même règle que la
     * fiche d'un coach). PR 5 : le temps de trajet entre ce lieu et celui de l'autre gymnase reste au club, minutes
     * comprises (pointage : aucun gymnase de la saison ne relie plus ce lieu, l'API de la saison ne le montre donc pas).
     */
    #[Then('/^le lieu du « (?P<venue>[^»]+) » existe toujours dans le club, avec son temps de trajet jusqu\'au « (?P<other>[^»]+) »$/u')]
    public function leLieuExisteToujours(string $venue, string $other): void
    {
        $placeId = $this->placeIds[$venue] ?? '';
        if ('' === $placeId || 1 !== $this->count('place', \sprintf('id=\'%s\' AND club_id=\'%s\'', $placeId, $this->smallClubId))) {
            throw new RuntimeException(\sprintf('le lieu du %s a disparu avec le gymnase (lieu relu avant la suppression : « %s »)', $venue, $placeId));
        }
        $otherPlace = $this->dbalScalar(\sprintf('SELECT place_id AS behatval FROM venue WHERE id=\'%s\'', $this->smallClubVenueIds[$other]), admin: true);
        $minutes = $this->dbalScalar(\sprintf(
            'SELECT driving_minutes AS behatval FROM place_travel_time WHERE club_id=\'%s\' AND ((place_a_id=\'%s\' AND place_b_id=\'%s\') OR (place_a_id=\'%s\' AND place_b_id=\'%s\'))',
            $this->smallClubId,
            $placeId,
            $otherPlace,
            $otherPlace,
            $placeId,
        ), admin: true);
        if ('12' !== $minutes) {
            throw new RuntimeException(\sprintf('le temps de trajet entre le lieu du %s et celui du %s vaut « %s » après la suppression du gymnase (attendu 12, saisi avant)', $venue, $other, $minutes));
        }
    }

    /** La remise à zéro balaie les lieux que plus aucun gymnase ne désigne ; leurs temps de trajet partent avec eux. */
    #[Then('le club n\'a plus aucun lieu, ni temps de trajet')]
    public function leClubNAPlusAucunLieu(): void
    {
        $this->assertNone([
            'lieu' => ['place', \sprintf('club_id=\'%s\'', $this->smallClubId)],
            'temps de trajet' => ['place_travel_time', \sprintf('club_id=\'%s\'', $this->smallClubId)],
        ], 'le club remis à zéro');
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
        $this->assertDeleted($this->apiDelete(\sprintf('%s/%s', $route, $id), $this->smallClubToken), $this->doomed);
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

    #[When('je dis « J\'ai vu » sur le planning de saison')]
    public function jeDisJaiVuSurLaSaison(): void
    {
        $seen = $this->apiPost(\sprintf('schedule_plans/%s/alert-seen', $this->structurePlans['saison']), ['kind' => 'structure_changed'], $this->smallClubToken);
        if (200 !== $seen['status']) {
            throw new RuntimeException(\sprintf('« J\'ai vu » sur le planning de saison a répondu %d (200 attendu) : %s', $seen['status'], json_encode($seen['json'], \JSON_UNESCAPED_UNICODE)));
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

    #[AfterScenario]
    public function nettoyer(): void
    {
        $this->teardownSmallClub();
    }

    /**
     * Le coach sans séance « Lou » : son indisponibilité, copiée dans février à sa naissance, y est cochée par le geste réel
     * (`PUT` sur la copie servie par la liste de février).
     */
    private function coachWithoutSessionsCheckedInFebruary(): string
    {
        $list = $this->apiGet(\sprintf('constraint_period_overrides?schedulePlanId=%s&itemsPerPage=1000', $this->structurePlans['février']), $this->smallClubToken);
        $copyId = null;
        foreach (\is_array($list['json']['member'] ?? null) ? $list['json']['member'] : [] as $row) {
            if (\is_array($row) && $this->louRuleId === ($row['constraintId'] ?? null)) {
                $copyId = (string) ($row['id'] ?? '');
            }
        }
        if (null === $copyId || '' === $copyId) {
            throw new RuntimeException(\sprintf('décor : février devrait porter la copie de l\'indisponibilité de Lou (HTTP %d) : %s', $list['status'], json_encode($list['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $ticked = $this->apiPut(\sprintf('constraint_period_overrides/%s', $copyId), ['isActive' => true], $this->smallClubToken);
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
