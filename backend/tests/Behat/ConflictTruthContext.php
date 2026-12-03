<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use DateTimeImmutable;
use RuntimeException;

/**
 * Les conflits d'un match disent la vérité, sur la stack qui tourne (axes planning lifecycle +
 * constraint semantics, P4-188 & P4-191).
 *
 * Cas Matéo : une fermeture racine (large, sans plan) découpée en milieu · fin, la racine
 * et le « milieu » PARTAGEANT leur date de départ. `CalendarEntryRepository::findActivePeriodsOrdered`
 * trie par startDate puis id (UUIDv4 aléatoire) : la racine peut donc précéder son enfant. Le plan
 * du « milieu » pointe une version portant un entraînement le jeudi à 20h45 ; un match à domicile
 * est posé ce même jeudi avec coup d'envoi à 20h45 (l'échauffement empiète sur la séance). Le radar
 * doit voir le conflit d'entraînement (la
 * période la plus ÉTROITE gagne — jamais un repli silencieux sur la racine sans plan, faux négatif
 * P4-188), et sa borne de début doit être l'heure murale du club, sans décalage (P4-191).
 *
 * Autosuffisant : équipe, coach, gymnase JETABLES (POST API) ; pointeur de socle posé s'il manque
 * puis restauré (à NULL) ; la suppression de la racine cascade ses enfants, leurs plans et leurs
 * versions. Aucune génération moteur (la version du « milieu » est peuplée à la main). La grille du
 * club réel n'est jamais touchée.
 */
final class ConflictTruthContext extends BaseContext
{
    private const string USER_EMAIL = 'dev-bccl@amateo.local';

    /** Catégorie DISTINCTIVE (aucune vraie équipe ne la porte → zéro collision d'enveloppe). */
    private const string CUP_CATEGORY_NAME = 'BEHAT Coupe P4-194';

    /**
     * Horloge de l'app épinglée le temps du scénario (foyer ClubDay → SimulatedClock
     * → DevClockStore Redis, honoré app-wide en dev). Elle rend le décor daté (fermeture
     * janv. 2027, week-end, coupe) STABLE quelle que soit la date réelle : sans ça, la
     * règle 3 de D1 tairait ces matchs une fois janvier 2027 passé. Dans la MÊME saison
     * que « aujourd'hui » réel (2026-2027), donc le socle en vigueur reste celui de la
     * saison courante. Relâchée en AfterScenario, quoi qu'il arrive.
     */
    private const string PINNED_NOW = '2026-12-01T09:00:00';

    private string $token = '';

    private string $clubId = '';

    private bool $pointerSetBySelf = false;

    private string $teamId = '';

    private string $sisterTeamId = '';

    private string $coachId = '';

    private string $venueId = '';

    private string $teamCoachId = '';

    private string $sisterTeamCoachId = '';

    /** Paire de matchs même-gymnase (scénarios enchaînement ET match d'hier). */
    private string $gymFixtureAId = '';

    private string $gymFixtureBId = '';

    /** Décor D1 étendu « personnes déjà sur place » : second gymnase + catégorie à durée épinglée. */
    private string $secondVenueId = '';

    private string $durationCategoryId = '';

    /** Paire de matchs enchaînés de la MÊME personne (deux équipes coachées). */
    private string $personGymMatchAId = '';

    private string $personGymMatchBId = '';

    private string $rootId = '';

    private string $pointedChildId = '';

    private string $debutPlanId = '';

    private string $versionId = '';

    private string $matchThursday = '';

    private string $fixtureId = '';

    private string $competitionId = '';

    private string $championshipFixtureId = '';

    private string $friendlyId = '';

    private string $cupCategoryId = '';

    private string $cupWindowId = '';

    private string $cupCompetitionId = '';

    private string $cupFixtureId = '';

    private string $cupSaturday = '';

    /** PR2 « jours fériés » — rencontre à domicile un jour férié, cadrée par une fenêtre de ligue. */
    private string $holidayCupFixtureId = '';

    /** Décor du scénario coach↔joueuse (une personne = ses équipes coachées + jouées). */
    private string $coachedTeamId = '';

    private string $playedTeamId = '';

    private string $personCoachId = '';

    private string $personTeamCoachId = '';

    private string $membershipId = '';

    private string $coachedMatchId = '';

    private string $playedMatchId = '';

    /** Chantier H — indispo déclarée du coach principal au coup d'envoi d'un match à domicile. */
    private string $matchCoachFixtureId = '';

    private string $coachUnavailabilityId = '';

    private string $matchAdjointCoachId = '';

    private string $matchAdjointLinkId = '';

    /**
     * Lot 5, PR 5 — un coach principal et des équipes de la copie EN VIGUEUR (pas des jetables, qui naissent après la
     * validation et se lisent en direct) ; ce que le scénario y change sans valider est défait au nettoyage.
     */
    private string $inForceSeasonId = '';

    private string $inForceCoachId = '';

    private string $inForceTeamAId = '';

    private string $inForceTeamBId = '';

    private string $inForceMatchAId = '';

    private string $inForceMatchBId = '';

    /** Le lien retiré : id|équipe|coach|saison|créé le — remis sous son identifiant, la copie en vigueur le cite. */
    private string $inForceOriginalLink = '';

    private string $inForceReplacingLinkId = '';

    private string $inForceMembershipId = '';

    private string $inForceUnavailabilityId = '';

    private string $inForceAdjointCoachId = '';

    private string $inForceAdjointLinkId = '';

    /** Décor du statut de traitement « joue/coache » (empreinte écrite + code HTTP obtenu). */
    private string $resolvedFingerprint = '';

    private int $resolutionWriteStatus = 0;

    /** @var list<mixed> Conflits rendus par GET /api/fixtures/conflicts. */
    private array $conflicts = [];

    /** Les lignes qu'un autre coach tient, servies à part des conflits. */
    private array $held = [];

    #[Given('le club de démonstration, connecté, dont le planning de saison est en vigueur')]
    public function leClubConnecteAvecSocleEnVigueur(): void
    {
        $this->token = $this->mintToken(self::USER_EMAIL);
        // Épingle l'horloge AVANT toute lecture datée : le décor reste stable et la
        // règle 3 (D1) ne tait aucun match du décor.
        $this->pinClock(self::PINNED_NOW);

        $me = $this->apiGet('me', $this->token);
        $club = $me['json']['club'] ?? null;
        $clubId = \is_array($club) ? ($club['id'] ?? null) : null;
        if (!\is_string($clubId) || '' === $clubId) {
            throw new RuntimeException('aucun club pour le gestionnaire de démonstration — la base est-elle seedée ?');
        }
        $this->clubId = $clubId;

        // Poser un match exige que le socle pointe une version (SocleGuard, 409 sinon).
        $chosen = $this->dbalScalar(
            \sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->clubId),
            admin: true,
        );
        if ('' === $chosen) {
            $completed = $this->dbalScalar(
                \sprintf('SELECT id AS behatval FROM schedule WHERE club_id=\'%s\' AND status=\'COMPLETED\' AND schedule_plan_id=(SELECT id FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\') ORDER BY created_at DESC LIMIT 1', $this->clubId, $this->clubId),
                admin: true,
            );
            if ('' === $completed) {
                throw new RuntimeException('aucun planning de saison COMPLETED — la base est-elle seedée ?');
            }
            $this->dbalExec(
                \sprintf('UPDATE schedule_plan SET chosen_schedule_id=\'%s\' WHERE club_id=\'%s\' AND type=\'SEASON\'', $completed, $this->clubId),
                admin: true,
            );
            $this->pointerSetBySelf = true;
        }
    }

    #[Given('une équipe, un coach et un gymnase jetables')]
    public function uneEquipeUnCoachUnGymnaseJetables(): void
    {
        // Cloner une catégorie et un palier de priorité valides du club (FK NOT NULL de team).
        $clone = $this->dbalScalar(
            \sprintf('SELECT sport_category_id || \'|\' || priority_tier_id || \'|\' || COALESCE(tier_order::text, \'0\') AS behatval FROM team WHERE club_id=\'%s\' LIMIT 1', $this->clubId),
            admin: true,
        );
        $parts = '' === $clone ? [] : explode('|', $clone);
        if (3 !== \count($parts)) {
            throw new RuntimeException('impossible de cloner une catégorie/palier valide (le club a-t-il des équipes seedées ?)');
        }
        [$sportCategoryId, $priorityTierId, $tierOrder] = $parts;

        $team = $this->apiPost('teams', [
            'name' => 'Équipe jetable (vérité conflits)',
            'sportCategoryId' => $sportCategoryId,
            'priorityTierId' => (int) $priorityTierId,
            'tierOrder' => (int) $tierOrder,
        ], $this->token);
        $this->teamId = $this->idOf($team, 'équipe jetable');

        $coach = $this->apiPost('coaches', [
            'firstName' => 'Coach',
            'lastName' => 'Jetable',
        ], $this->token);
        $this->coachId = $this->idOf($coach, 'coach jetable');

        $venue = $this->apiPost('venues', [
            'name' => 'Gymnase jetable (vérité conflits)',
            'source' => 'manual',
        ], $this->token);
        $this->venueId = $this->idOf($venue, 'gymnase jetable');

        $teamCoach = $this->apiPost('team_coaches', [
            'teamId' => $this->teamId,
            'coachId' => $this->coachId,
            'role' => 'MAIN',
        ], $this->token);
        $this->teamCoachId = $this->idOf($teamCoach, 'affectation coach↔équipe');

        // Équipe SŒUR du MÊME coach : la règle 2 de D1 tait l'entraînement de la
        // PROPRE équipe du match ; le conflit vit sur la séance de la sœur (Coach 01
        // SM1 + U18M1). Utilisée par le scénario « enfant milieu ».
        $sister = $this->apiPost('teams', [
            'name' => 'Équipe sœur jetable (vérité conflits)',
            'sportCategoryId' => $sportCategoryId,
            'priorityTierId' => (int) $priorityTierId,
            'tierOrder' => (int) $tierOrder,
        ], $this->token);
        $this->sisterTeamId = $this->idOf($sister, 'équipe sœur jetable');

        $sisterTeamCoach = $this->apiPost('team_coaches', [
            'teamId' => $this->sisterTeamId,
            'coachId' => $this->coachId,
            'role' => 'MAIN',
        ], $this->token);
        $this->sisterTeamCoachId = $this->idOf($sisterTeamCoach, 'affectation coach↔équipe sœur');
    }

    #[Given('une fermeture racine découpée en milieu et fin, la racine et le milieu partageant leur date de départ')]
    public function uneFermetureRacineDecoupee(): void
    {
        // Fenêtre FIXE et CLAIRE : hors des vacances scolaires seedées (Noël s'achève le 3 janv.,
        // l'hiver commence en février) et hors des fenêtres des autres scénarios (novembre 2026,
        // +49/+63/+77 j). Forme imposée par la règle de découpe : un enfant est une semaine
        // Mon→Dim entière, les semaines COMPLÈTES de la mère forment UN « milieu », la dernière
        // semaine entamée est le « fin ». Une racine qui part un lundi n'a donc pas de « début » :
        // son « milieu » PARTAGE sa date de départ — c'est l'aléa d'ordre de tri (`startDate, id`,
        // ids aléatoires) à reproduire. Le jeudi 14 janv. est couvert par la racine ET le milieu.
        $this->purgerDecorCalendaire();
        $this->rootId = $this->createEntry('Fermeture racine (vérité conflits)', '2027-01-11', '2027-01-26', null);
        $this->pointedChildId = $this->createEntry('Milieu', '2027-01-11', '2027-01-24', $this->rootId);
        $this->createEntry('Fin', '2027-01-25', '2027-01-31', $this->rootId);

        $this->matchThursday = '2027-01-14';
    }

    #[Given('le plan du milieu pointe une version portant un entraînement de l\'équipe sœur le jeudi à 20h45 sur ce gymnase')]
    public function lePlanDuDebutPointeUneVersionAvecEntrainementSoeur(): void
    {
        $this->poserOverlayAvecEntrainement($this->sisterTeamId);
    }

    #[Given('un match à domicile de l\'équipe ce jeudi, coup d\'envoi à 20h45, sur ce gymnase')]
    public function unMatchADomicileCeJeudiSoir(): void
    {
        $fixture = $this->apiPost('fixtures', [
            'teamId' => $this->teamId,
            'matchDate' => $this->matchThursday,
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire jetable',
            'venueId' => $this->venueId,
            'kickoffTime' => '20:45',
        ], $this->token);
        $this->fixtureId = $this->idOf($fixture, 'match à domicile');
    }

    #[Given('la même personne coache deux équipes dont les matchs à domicile se chevauchent vraiment, le second commençant avant la fin du premier')]
    public function enchainementMemePersonneRecouvrementReel(): void
    {
        // Contre-exemple à recouvrement RÉEL : B à 19h30 commence AVANT la fin de A
        // (20h00) → conflit de personne, quel que soit le gymnase. Deux gymnases
        // différents pour isoler le conflit de PERSONNE (aucune collision de gymnase).
        $this->poserEnchainementMemePersonne($this->creerSecondGymnase(), '19:30');
    }

    /**
     * Lot 7, PR 4a : le week-end fixe du décor de ligue (`prepareCupTeamAndCategory`, samedi 16 janv. 2027, dimanche
     * 17), hors des vacances scolaires seedées. Le championnat du samedi, à domicile à 18h00, sort de la fenêtre de
     * ligue 10h00-10h30 et fait du week-end un « week-end de match ». L'amical est posé le dimanche à 15h00, jour sans
     * fenêtre de ligue : jugé comme un championnat, il en sortirait. Deux arrivées d'un amical, une même nature :
     * créé sans compétition (rangé dans « Amicaux »), ou rangé dans une compétition amicale créée par l'API.
     */
    #[Given('/^une rencontre de championnat à domicile le samedi, coup d\'envoi le soir hors de la fenêtre, et un amical (?P<friendly>posé à la main dans « Amicaux »|de la compétition amicale « AMICAL PNM ») placé le dimanche du même week-end$/u')]
    public function unChampionnatHorsFenetreEtUnAmicalLeMemeWeekend(string $friendly): void
    {
        $saturday = $this->cupSaturday;
        $sunday = new DateTimeImmutable($saturday)->modify('+1 day')->format('Y-m-d');

        $this->competitionId = $this->idOf(
            $this->apiPost('competitions', ['teamId' => $this->teamId, 'name' => 'Championnat jetable (vérité conflits)', 'competitionType' => 'CHAMPIONSHIP'], $this->token),
            'compétition jetable',
        );
        $this->championshipFixtureId = $this->idOf(
            $this->apiPost('fixtures', ['teamId' => $this->teamId, 'matchDate' => $saturday, 'homeAway' => 'HOME', 'opponentLabel' => 'Adversaire championnat', 'competitionId' => $this->competitionId, 'kickoffTime' => '18:00'], $this->token),
            'rencontre de championnat',
        );

        $friendlyCompetitionId = null;
        if (str_contains($friendly, 'AMICAL PNM')) {
            $friendlyCompetitionId = $this->idOf(
                $this->apiPost('competitions', ['teamId' => $this->teamId, 'name' => 'AMICAL PNM', 'competitionType' => 'FRIENDLY'], $this->token),
                'compétition amicale « AMICAL PNM »',
            );
        }
        $this->friendlyId = $this->idOf(
            $this->apiPost('fixtures', array_filter(['teamId' => $this->teamId, 'matchDate' => $sunday, 'homeAway' => 'HOME', 'opponentLabel' => 'Amical de gala', 'competitionId' => $friendlyCompetitionId], static fn (mixed $value): bool => null !== $value), $this->token),
            'amical',
        );
        $current = $this->apiGet(\sprintf('fixtures/%s', $this->friendlyId), $this->token)['json'];
        $placed = $this->apiPut(\sprintf('fixtures/%s', $this->friendlyId), [
            'teamId' => $this->teamId,
            'competitionId' => $current['competitionId'] ?? null,
            'matchDate' => $sunday,
            'homeAway' => 'HOME',
            'opponentLabel' => 'Amical de gala',
            'venueId' => $this->venueId,
            'kickoffTime' => '15:00',
            'status' => 'PLACED',
        ], $this->token);
        if (200 !== $placed['status']) {
            throw new RuntimeException(\sprintf('placement manuel de l\'amical en échec (HTTP %d) : %s', $placed['status'], json_encode($placed['json'], \JSON_UNESCAPED_UNICODE)));
        }
        if ('FRIENDLY' !== ($placed['json']['competitionType'] ?? null)) {
            throw new RuntimeException(\sprintf('décor : l\'amical %s est servi avec la nature « %s » au lieu de FRIENDLY', $friendly, \is_string($placed['json']['competitionType'] ?? null) ? $placed['json']['competitionType'] : 'absente'));
        }
    }

    #[Then('le radar signale le championnat hors fenêtre de ligue')]
    public function leRadarSignaleLeChampionnatHorsFenetre(): void
    {
        if ([] === $this->conflictTypesOf($this->championshipFixtureId, ['LEAGUE_WINDOW_VIOLATION'])) {
            throw new RuntimeException('aucune violation de fenêtre de ligue ne porte le championnat du samedi à 18h00 : la fenêtre de ligue ne borne plus le championnat (témoin du décor)');
        }
    }

    #[Then('le radar ne juge jamais l\'amical contre la fenêtre de ligue ni les règles du club')]
    public function leRadarNeJugeJamaisLAmicalContreLaLigue(): void
    {
        $found = $this->conflictTypesOf($this->friendlyId, ['LEAGUE_WINDOW_VIOLATION', 'CLUB_RULE_VIOLATION']);
        if ([] !== $found) {
            throw new RuntimeException(\sprintf('l\'amical est jugé comme un championnat : %s', implode(', ', $found)));
        }
    }

    #[Given('une fenêtre de ligue étroite le samedi matin cadre cette équipe')]
    public function uneFenetreDeLigueEtroiteLeSamedi(): void
    {
        $seasonId = $this->prepareCupTeamAndCategory();

        // Ligue effective (provenance stockée sur la copie ; le radar scope par
        // club+saison, la valeur de `league` n'entre pas dans la résolution).
        $clubLeague = $this->dbalScalar(\sprintf('SELECT COALESCE(league, \'\') AS behatval FROM club WHERE id=\'%s\'', $this->clubId), admin: true);
        $hasWindows = '' !== $this->dbalScalar(\sprintf('SELECT id AS behatval FROM league_match_window WHERE league=\'%s\' LIMIT 1', $clubLeague), admin: true);
        $effectiveLeague = ('' !== $clubLeague && $hasWindows) ? $clubLeague : 'AURA';

        // Fenêtre étroite : samedi (ISO 6) 10:00-10:30 — un coup d'envoi le soir sera
        // hors fenêtre. Genre NULL = catalogue-large → cadre l'équipe quel que soit
        // son genre. Niveau REGIONAL = celui de l'équipe.
        $this->cupWindowId = $this->dbalScalar('SELECT gen_random_uuid()::text AS behatval', admin: true);
        $this->dbalExec(\sprintf(
            'INSERT INTO club_league_window (id, version, created_at, updated_at, club_id, season_id, league, category, level, gender, day_of_week, kickoff_min, kickoff_max)'
            . ' VALUES (\'%s\', 1, now(), now(), \'%s\', \'%s\', \'%s\', \'%s\', \'REGIONAL\', NULL, 6, \'10:00\', \'10:30\')',
            $this->cupWindowId,
            $this->clubId,
            $seasonId,
            $effectiveLeague,
            self::CUP_CATEGORY_NAME,
        ), admin: true);
    }

    /**
     * Lot 7, PR 4b : une rencontre à domicile, coupe ou championnat, posée par l'API avec son coup d'envoi et sans
     * gymnase (le radar juge un domicile sur son coup d'envoi). Jours du décor : le samedi 16 janv. 2027 de la fenêtre
     * de ligue, le dimanche 17, le mercredi 20 (aucune fenêtre ce jour-là), Noël 2026 (férié national seedé, après
     * l'horloge épinglée). « Déplacée au dimanche » : posée le samedi, puis « Modifier le match », champ Date, comme
     * le gestionnaire choisit son dimanche.
     */
    #[Given('/^une rencontre (?P<nature>de coupe|de championnat) à domicile (?P<day>un mercredi|le samedi|le dimanche|un jour férié|le samedi, déplacée au dimanche par « Modifier le match »), coup d\'envoi à (?P<hour>\d{2})h(?P<minute>\d{2})$/u')]
    public function uneRencontreADomicileAvecSonCoupDEnvoi(string $nature, string $day, string $hour, string $minute): void
    {
        $cup = 'de coupe' === $nature;
        $this->cupCompetitionId = $this->idOf(
            $this->apiPost('competitions', ['teamId' => $this->teamId, 'name' => $cup ? 'Coupe du Rhône (vérité conflits)' : 'Championnat jetable (vérité conflits)', 'competitionType' => $cup ? 'CUP' : 'CHAMPIONSHIP'], $this->token),
            $cup ? 'compétition coupe' : 'compétition championnat',
        );
        $saturday = new DateTimeImmutable($this->cupSaturday);
        $date = match ($day) {
            'un mercredi' => $saturday->modify('+4 days')->format('Y-m-d'),
            'le dimanche' => $saturday->modify('+1 day')->format('Y-m-d'),
            'un jour férié' => '2026-12-25',
            default => $this->cupSaturday,
        };
        $body = [
            'teamId' => $this->teamId,
            'matchDate' => $date,
            'homeAway' => 'HOME',
            'opponentLabel' => $cup ? 'Adversaire coupe' : 'Adversaire championnat',
            'competitionId' => $this->cupCompetitionId,
            'kickoffTime' => $hour . ':' . $minute,
        ];
        $this->cupFixtureId = $this->idOf($this->apiPost('fixtures', $body, $this->token), 'rencontre ' . $nature);

        if (!str_contains($day, 'déplacée au dimanche')) {
            return;
        }
        $sunday = $saturday->modify('+1 day')->format('Y-m-d');
        $moved = $this->apiPut(\sprintf('fixtures/%s', $this->cupFixtureId), ['matchDate' => $sunday] + $body, $this->token);
        if (200 !== $moved['status'] || $sunday !== ($moved['json']['matchDate'] ?? null)) {
            throw new RuntimeException(\sprintf('« Modifier le match » n\'a pas porté la coupe au dimanche (HTTP %d) : %s', $moved['status'], json_encode($moved['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('/^le radar porte sur ce match (?P<verdict>aucun conflit de règle|« coupe hors horaires », en gravité 3, entre 08:00 et 21:00|« hors fenêtre ligue »)$/u')]
    public function leRadarPorteSurCeMatch(string $verdict): void
    {
        $league = $this->conflictTypesOf($this->cupFixtureId, ['LEAGUE_WINDOW_VIOLATION']);
        $cupItems = array_values(array_filter(
            $this->conflicts,
            fn (mixed $conflict): bool => \is_array($conflict) && 'CUP_KICKOFF_OUT_OF_HOURS' === ($conflict['type'] ?? null) && \is_array($conflict['fixture'] ?? null) && $this->cupFixtureId === ($conflict['fixture']['fixtureId'] ?? null),
        ));

        if ('« hors fenêtre ligue »' === $verdict) {
            if ([] === $league || [] !== $cupItems) {
                throw new RuntimeException(\sprintf('un championnat hors de sa fenêtre de ligue doit porter « hors fenêtre ligue » et jamais « coupe hors horaires » (ligue : %d, coupe : %d)', \count($league), \count($cupItems)));
            }

            return;
        }
        if ([] !== $league) {
            throw new RuntimeException('une coupe est jugée contre la fenêtre de ligue : « hors fenêtre ligue » porté par la coupe');
        }
        if ('aucun conflit de règle' === $verdict) {
            if ([] !== $cupItems) {
                throw new RuntimeException(\sprintf('une coupe dans ses horaires porte « coupe hors horaires » : %s', json_encode($cupItems, \JSON_UNESCAPED_UNICODE)));
            }

            return;
        }
        if (1 !== \count($cupItems)) {
            throw new RuntimeException(\sprintf('« coupe hors horaires » attendu une fois sur la coupe, obtenu %d', \count($cupItems)));
        }
        $item = $cupItems[0];
        if (3 !== ($item['severity'] ?? null) || '08:00' !== ($item['kickoffMin'] ?? null) || '21:00' !== ($item['kickoffMax'] ?? null)) {
            throw new RuntimeException(\sprintf('« coupe hors horaires » attendu en gravité 3, bornes 08:00 et 21:00 : %s', json_encode($item, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('le radar ne signale jamais ce match comme un amical sur un créneau de match')]
    public function leRadarNeSignaleJamaisCeMatchCommeUnAmical(): void
    {
        if ([] !== $this->conflictTypesOf($this->cupFixtureId, ['FRIENDLY_ON_MATCH_SLOT'])) {
            throw new RuntimeException('le match est signalé comme un amical sur un créneau de match : une coupe ou un championnat est un vrai match');
        }
    }

    #[Given('une rencontre à domicile un jour férié, cadrée par une fenêtre de ligue que son coup d\'envoi viole un jour ordinaire')]
    public function uneRencontreADomicileUnJourFerie(): void
    {
        // Même mapping que la coupe (catégorie DISTINCTIVE + niveau REGIONAL) : l'équipe est CADRÉE
        // par l'enveloppe de ligue, sans collision avec une vraie équipe. Date = VENDREDI 25 déc.
        // 2026 (Noël), jour férié NATIONAL seedé (`app:public-holidays:seed`), POSTÉRIEUR à l'horloge
        // épinglée (01/12/2026) donc jamais tari par la règle 3 (match passé) de D1.
        $seasonId = $this->prepareCupTeamAndCategory();

        $clubLeague = $this->dbalScalar(\sprintf('SELECT COALESCE(league, \'\') AS behatval FROM club WHERE id=\'%s\'', $this->clubId), admin: true);
        $hasWindows = '' !== $this->dbalScalar(\sprintf('SELECT id AS behatval FROM league_match_window WHERE league=\'%s\' LIMIT 1', $clubLeague), admin: true);
        $effectiveLeague = ('' !== $clubLeague && $hasWindows) ? $clubLeague : 'AURA';

        // Fenêtre étroite VENDREDI (ISO 5) 10:00-10:30 : un coup d'envoi le soir la viole un jour
        // ORDINAIRE. Mais le 25/12 est férié → le radar ne doit JAMAIS crier hors fenêtre de ligue.
        $this->cupWindowId = $this->dbalScalar('SELECT gen_random_uuid()::text AS behatval', admin: true);
        $this->dbalExec(\sprintf(
            'INSERT INTO club_league_window (id, version, created_at, updated_at, club_id, season_id, league, category, level, gender, day_of_week, kickoff_min, kickoff_max)'
            . ' VALUES (\'%s\', 1, now(), now(), \'%s\', \'%s\', \'%s\', \'%s\', \'REGIONAL\', NULL, 5, \'10:00\', \'10:30\')',
            $this->cupWindowId,
            $this->clubId,
            $seasonId,
            $effectiveLeague,
            self::CUP_CATEGORY_NAME,
        ), admin: true);

        // Une rencontre de championnat (PORTE une compétition → soumise à la ligue, jamais un
        // amical) à domicile le 25/12, coup d'envoi 18:00 — hors de la fenêtre 10:00-10:30.
        $this->cupCompetitionId = $this->idOf(
            $this->apiPost('competitions', ['teamId' => $this->teamId, 'name' => 'Championnat férié (vérité conflits)', 'competitionType' => 'CHAMPIONSHIP'], $this->token),
            'compétition férié',
        );
        $this->holidayCupFixtureId = $this->idOf(
            $this->apiPost('fixtures', [
                'teamId' => $this->teamId,
                'matchDate' => '2026-12-25',
                'homeAway' => 'HOME',
                'opponentLabel' => 'Adversaire férié',
                'competitionId' => $this->cupCompetitionId,
                'kickoffTime' => '18:00',
            ], $this->token),
            'rencontre un jour férié',
        );
    }

    #[Then('le radar ne signale jamais ce match férié hors fenêtre de ligue')]
    public function leRadarNeSignaleJamaisCeMatchFerieHorsFenetre(): void
    {
        foreach ($this->conflicts as $conflict) {
            if (!\is_array($conflict) || 'LEAGUE_WINDOW_VIOLATION' !== ($conflict['type'] ?? null)) {
                continue;
            }
            $fixtureBlock = $conflict['fixture'] ?? null;
            $fixtureId = \is_array($fixtureBlock) ? ($fixtureBlock['fixtureId'] ?? null) : null;
            if ($fixtureId === $this->holidayCupFixtureId) {
                throw new RuntimeException('le radar a crié LEAGUE_WINDOW_VIOLATION sur un match un jour férié — la ligue a pourtant posé ce jour exprès');
            }
        }
    }

    #[Given('une personne qui coache une équipe et joue dans une autre, leurs deux matchs se chevauchant')]
    public function unePersonneQuiCoacheEtJoue(): void
    {
        // Deux équipes JETABLES (catégorie/palier clonés du club — FK NOT NULL de team),
        // une personne (coach) qui coache la première (team_coach MAIN) et JOUE la seconde
        // (coach_player_membership actif — jamais un team_coach : c'est le cœur du lot).
        $clone = $this->dbalScalar(
            \sprintf('SELECT sport_category_id || \'|\' || priority_tier_id || \'|\' || COALESCE(tier_order::text, \'0\') AS behatval FROM team WHERE club_id=\'%s\' LIMIT 1', $this->clubId),
            admin: true,
        );
        $parts = '' === $clone ? [] : explode('|', $clone);
        if (3 !== \count($parts)) {
            throw new RuntimeException('impossible de cloner une catégorie/palier valide (le club a-t-il des équipes seedées ?)');
        }
        [$sportCategoryId, $priorityTierId, $tierOrder] = $parts;
        $teamBody = static fn (string $name): array => [
            'name' => $name,
            'sportCategoryId' => $sportCategoryId,
            'priorityTierId' => (int) $priorityTierId,
            'tierOrder' => (int) $tierOrder,
        ];

        $this->coachedTeamId = $this->idOf($this->apiPost('teams', $teamBody('Équipe coachée (personne en double)'), $this->token), 'équipe coachée');
        $this->playedTeamId = $this->idOf($this->apiPost('teams', $teamBody('Équipe où elle joue (personne en double)'), $this->token), 'équipe jouée');
        $this->personCoachId = $this->idOf($this->apiPost('coaches', ['firstName' => 'Mara', 'lastName' => 'Polyvalente'], $this->token), 'personne polyvalente');

        // Elle coache la première équipe (MAIN)…
        $this->personTeamCoachId = $this->idOf(
            $this->apiPost('team_coaches', ['teamId' => $this->coachedTeamId, 'coachId' => $this->personCoachId, 'role' => 'MAIN'], $this->token),
            'affectation coach↔équipe coachée',
        );
        // …et JOUE dans la seconde (membership actif, jamais coach de cette équipe).
        $this->membershipId = $this->idOf(
            $this->apiPost('coach_player_memberships', ['coachId' => $this->personCoachId, 'teamId' => $this->playedTeamId, 'isActive' => true], $this->token),
            'adhésion joueuse',
        );

        // Deux matchs À L'EXTÉRIEUR (donc SANS gymnase → aucune collision de gymnase à
        // brouiller le radar), un samedi À VENIR (conservé par D1 règle 3), avec des coups
        // d'envoi qui se chevauchent : 15:30 pour l'équipe coachée, 16:00 pour l'équipe jouée.
        $saturday = new DateTimeImmutable(self::PINNED_NOW)->modify('next saturday')->format('Y-m-d');
        $this->coachedMatchId = $this->poserMatchExterieur($this->coachedTeamId, $saturday, '15:30');
        $this->playedMatchId = $this->poserMatchExterieur($this->playedTeamId, $saturday, '16:00');
    }

    // ── Chantier H volet matchs : coach principal indisponible au coup d'envoi (famille MATCH_COACH_UNAVAILABLE) ──

    #[Given('une indisponibilité déclarée du coach principal couvre le coup d\'envoi d\'un match à domicile ce samedi')]
    public function uneIndisponibiliteCouvreLeCoupDEnvoi(): void
    {
        // Samedi 2026-12-05 (après l'horloge épinglée 2026-12-01) : match à domicile, coup d'envoi 15:00.
        $this->matchCoachFixtureId = $this->idOf($this->apiPost('fixtures', [
            'teamId' => $this->teamId,
            'matchDate' => '2026-12-05',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire (indispo coach)',
            'kickoffTime' => '15:00',
            'venueId' => $this->venueId,
        ], $this->token), 'match à domicile');

        // Correctif fondateur : l'alerte radar de match ne lit QUE les contraintes coach du MODULE
        // MATCHS. On déclare donc l'indispo par l'API des contraintes de matchs (MatchConstraint scope
        // COACH, onglet Contraintes des matchs), PAS par une COACH_AVAILABILITY du wizard (qui ne vaut
        // que pour les entraînements et ne doit jamais lever cette alerte). Samedi 14:00-16:00 : 15:00 y tombe.
        $this->coachUnavailabilityId = $this->idOf($this->apiPost('match_constraints', [
            'scope' => 'COACH',
            'scopeTargetId' => $this->coachId,
            // Une indisponibilité d'entraîneur de match est TOUJOURS une préférence (MatchConstraintStateProcessor refuse HARD en 422).
            'ruleType' => 'PREFERRED',
            'daysOfWeek' => [6],
            'kickoffMin' => '14:00',
            'kickoffMax' => '16:00',
        ], $this->token), 'indisponibilité coach (module Matchs)');
    }

    #[Given('cette équipe a un adjoint disponible ce samedi')]
    public function cetteEquipeAUnAdjointDisponible(): void
    {
        $this->matchAdjointCoachId = $this->idOf($this->apiPost('coaches', ['firstName' => 'Jules', 'lastName' => 'Adjoint'], $this->token), 'adjoint');
        $this->matchAdjointLinkId = $this->idOf($this->apiPost('team_coaches', [
            'teamId' => $this->teamId,
            'coachId' => $this->matchAdjointCoachId,
            'role' => 'ASSISTANT',
        ], $this->token), 'lien adjoint');
    }

    #[Given('l\'équipe sœur a un second coach principal et un entraînement du vendredi soir, coach stocké le coach jetable')]
    public function lEquipeSoeurAUnSecondCoachEtUnEntrainement(): void
    {
        // Le second coach réutilise les champs nettoyés de l'adjoint : même cycle de vie, même scénario jamais les deux.
        $this->matchAdjointCoachId = $this->idOf($this->apiPost('coaches', ['firstName' => 'Emma', 'lastName' => 'Seconde'], $this->token), 'second coach');
        $this->matchAdjointLinkId = $this->idOf($this->apiPost('team_coaches', [
            'teamId' => $this->sisterTeamId,
            'coachId' => $this->matchAdjointCoachId,
            'role' => 'MAIN',
        ], $this->token), 'lien second coach');

        // Le créneau part avec l'équipe sœur (nettoyer() le supprime par team_id).
        $chosen = $this->dbalScalar(
            \sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->clubId),
            admin: true,
        );
        $seasonId = $this->dbalScalar(\sprintf('SELECT season_id AS behatval FROM schedule WHERE id=\'%s\'', $chosen), admin: true);
        $this->dbalExec(
            \sprintf(
                'INSERT INTO schedule_slot_template'
                . ' (id, version, created_at, updated_at, club_id, season_id, schedule_id, team_id, venue_id, coach_id, day_of_week, start_time, duration_minutes, lock_level)'
                . ' VALUES (gen_random_uuid(), 1, now(), now(), \'%s\', \'%s\', \'%s\', \'%s\', \'%s\', \'%s\', 5, \'20:00\', 90, \'NONE\')',
                $this->clubId,
                $seasonId,
                $chosen,
                $this->sisterTeamId,
                $this->venueId,
                $this->coachId,
            ),
            admin: true,
        );
    }

    #[Given('un match à domicile de l\'équipe ce vendredi soir, pendant cet entraînement')]
    public function unMatchPendantCetEntrainement(): void
    {
        // Vendredi 2026-12-04, juste après l'horloge épinglée 2026-12-01.
        $this->fixtureId = $this->idOf($this->apiPost('fixtures', [
            'teamId' => $this->teamId,
            'matchDate' => '2026-12-04',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire (séance tenue)',
            'kickoffTime' => '20:30',
            'venueId' => $this->venueId,
        ], $this->token), 'match à domicile du vendredi');
    }

    #[Then('aucun conflit d\'entraînement ne porte ce match, et une ligne tenue nomme le second coach')]
    public function aucunConflitEtUneLigneTenue(): void
    {
        foreach ($this->conflicts as $conflict) {
            if (\is_array($conflict) && 'MATCH_TRAINING' === ($conflict['type'] ?? null) && $this->fixtureId === ($conflict['fixture']['fixtureId'] ?? null)) {
                throw new RuntimeException('le match ne devrait plus porter de conflit d\'entraînement : le second coach tient la séance');
            }
        }
        foreach ($this->held as $line) {
            if (\is_array($line) && $this->fixtureId === ($line['fixture']['fixtureId'] ?? null) && $this->matchAdjointCoachId === ($line['heldBy'] ?? null)) {
                return;
            }
        }

        throw new RuntimeException('le radar aurait dû servir une ligne tenue par le second coach pour ce match');
    }

    #[Then('le radar signale le coach principal indisponible, en rouge')]
    public function leRadarSignaleCoachEnRouge(): void
    {
        $this->assertCoachUnavailableSeverity(3, 'rouge');
    }

    #[Then('le radar signale le coach principal indisponible, en orange')]
    public function leRadarSignaleCoachEnOrange(): void
    {
        $this->assertCoachUnavailableSeverity(4, 'orange');
    }

    #[Given('un match à domicile de l\'équipe posé ce jeudi à 20h45 sur ce gymnase')]
    public function unMatchPoseCeJeudiSoir(): void
    {
        $fixture = $this->apiPost('fixtures', [
            'teamId' => $this->teamId,
            'matchDate' => $this->matchThursday,
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire jetable',
            'venueId' => $this->venueId,
            'kickoffTime' => '20:45',
            'status' => 'PLACED',
        ], $this->token);
        $this->fixtureId = $this->idOf($fixture, 'match posé');
    }

    #[Then('le radar signale l\'entraînement de l\'équipe sœur dans le gymnase de ce match, en gravité 5')]
    public function leRadarSignaleLEntrainementDansLeGymnase(): void
    {
        foreach ($this->conflicts as $conflict) {
            if (!\is_array($conflict) || 'VENUE_TRAINING_OVERLAP' !== ($conflict['type'] ?? null)) {
                continue;
            }
            $fixtureBlock = $conflict['fixture'] ?? null;
            if (!\is_array($fixtureBlock) || $this->fixtureId !== ($fixtureBlock['fixtureId'] ?? null)) {
                continue;
            }
            $teams = array_column(\is_array($conflict['trainings'] ?? null) ? $conflict['trainings'] : [], 'teamId');
            if (5 !== ($conflict['severity'] ?? null) || !\in_array($this->sisterTeamId, $teams, true)) {
                throw new RuntimeException(\sprintf('signal inattendu : %s', json_encode($conflict, \JSON_THROW_ON_ERROR)));
            }

            return;
        }

        throw new RuntimeException('aucun VENUE_TRAINING_OVERLAP ne porte ce match');
    }

    // ── Le radar lit le coach principal et le coach-joueur DU JOUR (lot 12) : le décor part d'un lien
    // présent dans la copie en vigueur, pour prouver que le geste vaut sans attendre la validation ──

    #[Given('un coach principal du planning en vigueur entraîne deux équipes dont les matchs à l\'extérieur se chevauchent')]
    public function unCoachEnVigueurSurDeuxEquipes(): void
    {
        $row = $this->dbalScalar(
            \sprintf(
                'SELECT tc1.coach_id || \'|\' || tc1.team_id || \'|\' || tc2.team_id || \'|\' || tc1.id || \'|\' || tc1.season_id || \'|\' || tc1.created_at::text AS behatval'
                . ' FROM team_coach tc1 JOIN team_coach tc2 ON tc2.coach_id = tc1.coach_id AND tc2.team_id <> tc1.team_id AND tc2.role = \'MAIN\''
                . ' %s WHERE tc1.club_id = \'%s\' AND tc1.season_id = \'%s\' AND tc1.role = \'MAIN\''
                . ' AND jsonb_exists(ss.data::jsonb -> \'TeamCoach\', tc1.id::text) AND jsonb_exists(ss.data::jsonb -> \'TeamCoach\', tc2.id::text)'
                . ' ORDER BY tc1.id, tc2.team_id LIMIT 1',
                $this->inForceCopyJoin('tc1'),
                $this->clubId,
                $this->disposableSeasonId(),
            ),
            admin: true,
        );
        $parts = explode('|', $row);
        if (6 !== \count($parts)) {
            throw new RuntimeException('aucun coach principal de la copie en vigueur sur deux équipes — la base est-elle seedée ?');
        }
        [$this->inForceCoachId, $this->inForceTeamAId, $this->inForceTeamBId] = $parts;
        $this->inForceOriginalLink = implode('|', [$parts[3], $parts[1], $parts[0], $parts[4], $parts[5]]);
        $this->poserLesDeuxMatchsEnVigueur();
        // Témoin : avant tout geste, le radar porte bien le conflit de ce coach en double.
        $this->jeDemandeLesConflits();
        if (null === $this->conflictBetween($this->inForceMatchAId, $this->inForceMatchBId)) {
            throw new RuntimeException('témoin : le coach principal sur les deux équipes devrait mettre leurs deux matchs en conflit avant tout geste');
        }
    }

    #[Given('un coach principal du planning en vigueur entraîne une équipe dont le match chevauche celui d\'une autre équipe')]
    public function unCoachEnVigueurEtUneAutreEquipe(): void
    {
        $links = '(SELECT coach_id, team_id FROM team_coach UNION SELECT coach_id, team_id FROM coach_player_membership)';
        $row = $this->dbalScalar(
            \sprintf(
                'SELECT tc.coach_id || \'|\' || tc.team_id || \'|\' || b.id AS behatval FROM team_coach tc %s'
                . ' JOIN team b ON b.club_id = tc.club_id AND b.season_id = tc.season_id AND b.id <> tc.team_id AND jsonb_exists(ss.data::jsonb -> \'Team\', b.id::text)'
                . ' WHERE tc.club_id = \'%s\' AND tc.season_id = \'%s\' AND tc.role = \'MAIN\' AND jsonb_exists(ss.data::jsonb -> \'TeamCoach\', tc.id::text)'
                . ' AND NOT EXISTS (SELECT 1 FROM %s l1 JOIN %s l2 ON l2.coach_id = l1.coach_id WHERE l1.team_id = tc.team_id AND l2.team_id = b.id)'
                . ' ORDER BY tc.id, b.id LIMIT 1',
                $this->inForceCopyJoin('tc'),
                $this->clubId,
                $this->disposableSeasonId(),
                $links,
                $links,
            ),
            admin: true,
        );
        $parts = explode('|', $row);
        if (3 !== \count($parts)) {
            throw new RuntimeException('aucun coach principal de la copie en vigueur et aucune équipe sans personne commune — la base est-elle seedée ?');
        }
        [$this->inForceCoachId, $this->inForceTeamAId, $this->inForceTeamBId] = $parts;
        $this->poserLesDeuxMatchsEnVigueur();
    }

    #[Given('le coach principal d\'une équipe du planning en vigueur est indisponible au coup d\'envoi de son match à domicile ce samedi')]
    public function leCoachEnVigueurIndisponible(): void
    {
        $row = $this->dbalScalar(
            \sprintf(
                'SELECT tc.coach_id || \'|\' || tc.team_id AS behatval FROM team_coach tc %s'
                . ' WHERE tc.club_id = \'%s\' AND tc.season_id = \'%s\' AND tc.role = \'MAIN\' AND jsonb_exists(ss.data::jsonb -> \'TeamCoach\', tc.id::text)'
                . ' AND (SELECT COUNT(*) FROM team_coach o WHERE o.team_id = tc.team_id) = 1 ORDER BY tc.id LIMIT 1',
                $this->inForceCopyJoin('tc'),
                $this->clubId,
                $this->disposableSeasonId(),
            ),
            admin: true,
        );
        $parts = explode('|', $row);
        if (2 !== \count($parts)) {
            throw new RuntimeException('aucune équipe de la copie en vigueur tenue par un seul coach principal, sans adjoint — la base est-elle seedée ?');
        }
        [$this->inForceCoachId, $this->inForceTeamAId] = $parts;
        // Samedi 2026-12-05 (après l'horloge épinglée) : domicile à 15:00 ; indisponibilité du module Matchs 14:00-16:00.
        $this->inForceMatchAId = $this->idOf($this->apiPost('fixtures', [
            'teamId' => $this->inForceTeamAId,
            'matchDate' => '2026-12-05',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire (coach en vigueur)',
            'kickoffTime' => '15:00',
            'venueId' => $this->venueId,
        ], $this->token), 'match à domicile');
        $this->inForceUnavailabilityId = $this->idOf($this->apiPost('match_constraints', [
            'scope' => 'COACH',
            'scopeTargetId' => $this->inForceCoachId,
            'ruleType' => 'PREFERRED',
            'daysOfWeek' => [6],
            'kickoffMin' => '14:00',
            'kickoffMax' => '16:00',
        ], $this->token), 'indisponibilité du coach (module Matchs)');
    }

    #[When('je confie la première équipe à un autre coach principal, sans valider le planning de saison')]
    public function jeConfieLaPremiereEquipeAUnAutreCoach(): void
    {
        $other = $this->dbalScalar(
            \sprintf(
                'SELECT c.id AS behatval FROM coach c WHERE c.club_id = \'%s\' AND c.season_id = \'%s\' AND c.id <> \'%s\' AND NOT EXISTS (SELECT 1 FROM team_coach x WHERE x.coach_id = c.id AND x.team_id IN (\'%s\', \'%s\')) AND NOT EXISTS (SELECT 1 FROM coach_player_membership m WHERE m.coach_id = c.id AND m.team_id IN (\'%s\', \'%s\')) ORDER BY c.id LIMIT 1',
                $this->clubId,
                $this->disposableSeasonId(),
                $this->inForceCoachId,
                $this->inForceTeamAId,
                $this->inForceTeamBId,
                $this->inForceTeamAId,
                $this->inForceTeamBId,
            ),
            admin: true,
        );
        if ('' === $other) {
            throw new RuntimeException('aucun autre coach du club pour reprendre l\'équipe');
        }
        [$linkId] = explode('|', $this->inForceOriginalLink);
        $removed = $this->apiDelete(\sprintf('team_coaches/%s', $linkId), $this->token);
        if (204 !== $removed['status']) {
            throw new RuntimeException(\sprintf('retirer le coach principal a répondu %d (204 attendu)', $removed['status']));
        }
        $this->inForceReplacingLinkId = $this->idOf($this->apiPost('team_coaches', ['teamId' => $this->inForceTeamAId, 'coachId' => $other, 'role' => 'MAIN'], $this->token), 'nouveau coach principal');
    }

    #[When('j\'inscris ce coach comme joueur de l\'autre équipe, sans valider le planning de saison')]
    public function jInscrisCeCoachCommeJoueur(): void
    {
        $this->inForceMembershipId = $this->idOf(
            $this->apiPost('coach_player_memberships', ['coachId' => $this->inForceCoachId, 'teamId' => $this->inForceTeamBId, 'isActive' => true], $this->token),
            'coach-joueur',
        );
    }

    #[When('j\'ajoute à cette équipe un adjoint disponible ce samedi, sans valider le planning de saison')]
    public function jAjouteUnAdjointDisponible(): void
    {
        $this->inForceAdjointCoachId = $this->idOf($this->apiPost('coaches', ['firstName' => 'Lou', 'lastName' => 'Adjointe'], $this->token), 'adjoint');
        $this->inForceAdjointLinkId = $this->idOf($this->apiPost('team_coaches', ['teamId' => $this->inForceTeamAId, 'coachId' => $this->inForceAdjointCoachId, 'role' => 'ASSISTANT'], $this->token), 'lien adjoint');
    }

    #[Then('le radar ne porte plus le conflit de ce coach en double')]
    public function leRadarNePortePlusLeConflitEnDouble(): void
    {
        if (null !== $this->conflictBetween($this->inForceMatchAId, $this->inForceMatchBId)) {
            throw new RuntimeException('la structure se lit en direct : la première équipe a changé de coach principal, le conflit MATCH_MATCH de ces deux matchs devrait disparaître sans attendre la validation');
        }
    }

    #[Then('le radar porte le conflit de ce coach entre ces deux matchs')]
    public function leRadarPorteLeConflitEntreCesDeuxMatchs(): void
    {
        if (null === $this->conflictBetween($this->inForceMatchAId, $this->inForceMatchBId)) {
            throw new RuntimeException('la structure se lit en direct : le coach-joueur inscrit vaut tout de suite pour les matchs, un conflit MATCH_MATCH devrait porter ces deux matchs');
        }
    }

    #[Then('le radar signale ce coach principal indisponible, en orange')]
    public function leRadarSignaleCeCoachEnOrange(): void
    {
        $this->assertCoachUnavailableSeverity(4, 'orange', $this->inForceCoachId);
    }

    #[When('je demande les conflits des matchs')]
    public function jeDemandeLesConflits(): void
    {
        $response = $this->apiGet('fixtures/conflicts', $this->token);
        if (200 !== $response['status']) {
            throw new RuntimeException(\sprintf('GET /api/fixtures/conflicts a répondu %d (200 attendu)', $response['status']));
        }
        $conflicts = $response['json']['conflicts'] ?? null;
        $this->conflicts = \is_array($conflicts) ? array_values($conflicts) : [];
        $held = $response['json']['held'] ?? null;
        $this->held = \is_array($held) ? array_values($held) : [];
    }

    #[Then('un conflit d\'entraînement porte ce match et sa borne de début est l\'heure murale sans décalage')]
    public function unConflitDEntrainementEnHeureMurale(): void
    {
        $start = null;
        foreach ($this->conflicts as $conflict) {
            if (!\is_array($conflict)) {
                continue;
            }
            $fixtureBlock = $conflict['fixture'] ?? null;
            $fixtureId = \is_array($fixtureBlock) ? ($fixtureBlock['fixtureId'] ?? null) : null;
            if ('MATCH_TRAINING' === ($conflict['type'] ?? null) && $fixtureId === $this->fixtureId) {
                $start = $conflict['start'] ?? null;

                break;
            }
        }

        if (!\is_string($start)) {
            throw new RuntimeException('aucun conflit MATCH_TRAINING ne porte ce match — le repli sur la racine sans plan a masqué l\'entraînement (faux négatif P4-188)');
        }

        // Heure murale, sans offset : « <date>T20:45:00 » (le recouvrement commence au coup d'envoi
        // de la case, aligné sur le kickoff) — jamais « …+02:00 ».
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}T20:45:00$/', $start)) {
            throw new RuntimeException(\sprintf('borne de début attendue en heure murale « …T20:45:00 » sans décalage, obtenue « %s »', $start));
        }
    }

    #[Then('le radar signale l\'amical sur un créneau de match, pour cause de week-end de match')]
    public function leRadarSignaleLAmicalSurUnCreneau(): void
    {
        $found = null;
        foreach ($this->conflicts as $conflict) {
            if (!\is_array($conflict) || 'FRIENDLY_ON_MATCH_SLOT' !== ($conflict['type'] ?? null)) {
                continue;
            }
            $fixtureBlock = $conflict['fixture'] ?? null;
            $fixtureId = \is_array($fixtureBlock) ? ($fixtureBlock['fixtureId'] ?? null) : null;
            if ($fixtureId === $this->friendlyId) {
                $found = $conflict;

                break;
            }
        }

        if (null === $found) {
            throw new RuntimeException('aucune alerte FRIENDLY_ON_MATCH_SLOT ne porte cet amical — le week-end de match n\'a pas été vu');
        }
        $reasons = $found['reasons'] ?? null;
        if (!\is_array($reasons) || !\in_array('MATCH_WEEKEND', $reasons, true)) {
            throw new RuntimeException(\sprintf('l\'alerte n\'invoque pas MATCH_WEEKEND (raisons : %s)', \is_array($reasons) ? implode(',', array_map(strval(...), $reasons)) : 'aucune'));
        }
    }

    #[Then('un conflit de personne en double porte ses deux matchs, en gravité 3, coach d\'un côté et joueuse de l\'autre')]
    public function unConflitDePersonneEnDouble(): void
    {
        $pair = [$this->coachedMatchId, $this->playedMatchId];
        $found = null;
        foreach ($this->conflicts as $conflict) {
            if (!\is_array($conflict) || 'MATCH_MATCH' !== ($conflict['type'] ?? null)) {
                continue;
            }
            $left = $conflict['left'] ?? null;
            $right = $conflict['right'] ?? null;
            $leftId = \is_array($left) ? ($left['fixtureId'] ?? null) : null;
            $rightId = \is_array($right) ? ($right['fixtureId'] ?? null) : null;
            if (\in_array($leftId, $pair, true) && \in_array($rightId, $pair, true)) {
                $found = $conflict;

                break;
            }
        }

        if (null === $found) {
            throw new RuntimeException('aucun conflit MATCH_MATCH ne porte ces deux matchs — la joueuse n\'a pas rejoint le coach dans la carte personne→équipes');
        }
        if (3 !== ($found['severity'] ?? null)) {
            throw new RuntimeException(\sprintf('gravité 3 attendue (double MAIN×PLAYER), obtenue « %s »', json_encode($found['severity'] ?? null)));
        }
        if ('PLAYER' !== ($found['coachRole'] ?? null)) {
            throw new RuntimeException(\sprintf('coachRole agrégé « PLAYER » attendu (MAIN + PLAYER), obtenu « %s »', json_encode($found['coachRole'] ?? null)));
        }
        // Ordre chronologique : le match coaché (15:30) est à gauche, rôle coach ; le match
        // joué (16:00) à droite, rôle joueuse.
        $leftRole = \is_array($found['left'] ?? null) ? ($found['left']['role'] ?? null) : null;
        $rightRole = \is_array($found['right'] ?? null) ? ($found['right']['role'] ?? null) : null;
        $leftId = \is_array($found['left'] ?? null) ? ($found['left']['fixtureId'] ?? null) : null;
        if ($leftId !== $this->coachedMatchId || 'MAIN' !== $leftRole || 'PLAYER' !== $rightRole) {
            throw new RuntimeException(\sprintf('rôles par côté attendus (gauche = match coaché « MAIN », droite « PLAYER »), obtenus gauche=%s/%s droite=%s', json_encode($leftId), json_encode($leftRole), json_encode($rightRole)));
        }
    }

    #[When('le gestionnaire pose « Coache, ne joue pas » sur ce conflit de personne')]
    public function poseCoacheNeJouePas(): void
    {
        $this->resolvedFingerprint = $this->empreinteDuConflitDePersonne();
        $response = $this->apiPut($this->resolutionPath($this->resolvedFingerprint), ['status' => 'COACHES_NOT_PLAYING'], $this->token);
        $this->resolutionWriteStatus = $response['status'];
    }

    #[When('le gestionnaire tente « Joue, ne coache pas » sur ce conflit de personne')]
    public function tenteJoueNeCoachePas(): void
    {
        // Un 422 n'écrit AUCUNE ligne → rien à nettoyer, `resolvedFingerprint` reste vide.
        $fingerprint = $this->empreinteDuConflitDePersonne();
        $response = $this->apiPut($this->resolutionPath($fingerprint), ['status' => 'PLAYS_NOT_COACHING'], $this->token);
        $this->resolutionWriteStatus = $response['status'];
    }

    #[Then('le statut est accepté et le conflit le porte')]
    public function leStatutEstAccepteEtLeConflitLePorte(): void
    {
        if (200 !== $this->resolutionWriteStatus) {
            throw new RuntimeException(\sprintf('« Coache, ne joue pas » aurait dû être accepté (200) sur un conflit où la personne joue, obtenu %d', $this->resolutionWriteStatus));
        }
        $this->jeDemandeLesConflits();
        $status = null;
        foreach ($this->conflicts as $conflict) {
            if (\is_array($conflict) && ($conflict['fingerprint'] ?? null) === $this->resolvedFingerprint) {
                $resolution = $conflict['resolution'] ?? null;
                $status = \is_array($resolution) ? ($resolution['status'] ?? null) : null;

                break;
            }
        }
        if ('COACHES_NOT_PLAYING' !== $status) {
            throw new RuntimeException(\sprintf('le conflit ne porte pas « Coache, ne joue pas » (un statut ne masque jamais le conflit ; obtenu %s)', json_encode($status)));
        }
    }

    #[Then('le statut lui est refusé faute de joueur')]
    public function leStatutRefuseFauteDeJoueur(): void
    {
        if (422 !== $this->resolutionWriteStatus) {
            throw new RuntimeException(\sprintf('un statut « joue/coache » aurait dû être refusé (422) sur un conflit sans joueur, obtenu %d', $this->resolutionWriteStatus));
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        if ('' === $this->token) {
            return;
        }

        // Relâche l'horloge en PREMIER : quoi qu'il advienne du reste du nettoyage, le
        // bac à sable ne doit jamais rester bloqué dans un « aujourd'hui » figé.
        $this->releaseClock();

        // La ligne de résolution AVANT les rencontres (sinon elle reste orpheline, jamais
        // nettoyée à la volée — même précaution que ConflictResolutionContext).
        if ('' !== $this->resolvedFingerprint) {
            $this->apiDelete($this->resolutionPath($this->resolvedFingerprint), $this->token);
        }

        foreach ([$this->fixtureId, $this->friendlyId, $this->championshipFixtureId, $this->cupFixtureId, $this->holidayCupFixtureId, $this->gymFixtureAId, $this->gymFixtureBId, $this->coachedMatchId, $this->playedMatchId, $this->personGymMatchAId, $this->personGymMatchBId, $this->matchCoachFixtureId, $this->inForceMatchAId, $this->inForceMatchBId] as $id) {
            if ('' !== $id) {
                $this->apiDelete(\sprintf('fixtures/%s', $id), $this->token);
            }
        }
        // Lot 5, PR 5 : ce qui a été changé sur des équipes en vigueur, défait ; le lien d'origine revient sous son identifiant.
        if ('' !== $this->inForceUnavailabilityId) {
            $this->apiDelete(\sprintf('match_constraints/%s', $this->inForceUnavailabilityId), $this->token);
        }
        if ('' !== $this->inForceMembershipId) {
            $this->apiDelete(\sprintf('coach_player_memberships/%s', $this->inForceMembershipId), $this->token);
        }
        foreach ([$this->inForceAdjointLinkId, $this->inForceReplacingLinkId] as $id) {
            if ('' !== $id) {
                $this->apiDelete(\sprintf('team_coaches/%s', $id), $this->token);
            }
        }
        if ('' !== $this->inForceAdjointCoachId) {
            $this->apiDeleteConfirmed('coaches', $this->inForceAdjointCoachId, $this->token);
        }
        if ('' !== $this->inForceReplacingLinkId && '' !== $this->inForceOriginalLink) {
            [$linkId, $teamId, $coachId, $seasonId, $createdAt] = explode('|', $this->inForceOriginalLink);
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
        // Chantier H : l'indispo déclarée (contrainte du module Matchs) + le lien adjoint (avant
        // l'équipe/le coach qu'ils référencent).
        if ('' !== $this->coachUnavailabilityId) {
            $this->apiDelete(\sprintf('match_constraints/%s', $this->coachUnavailabilityId), $this->token);
        }
        // Les compétitions (championnat + coupe) sont portées par l'équipe jetable :
        // elles partent avec elle (cascade teams → competitions), les matchs ayant été
        // supprimés juste au-dessus (l'équipe n'est alors plus engagée).
        // L'adhésion joueuse AVANT l'équipe qu'elle référence.
        if ('' !== $this->membershipId) {
            $this->apiDelete(\sprintf('coach_player_memberships/%s', $this->membershipId), $this->token);
        }
        foreach ([$this->teamCoachId, $this->sisterTeamCoachId, $this->personTeamCoachId, $this->matchAdjointLinkId] as $id) {
            if ('' !== $id) {
                $this->apiDelete(\sprintf('team_coaches/%s', $id), $this->token);
            }
        }
        // La suppression de la racine cascade ses enfants, leurs plans et leurs versions (dont la
        // version overlay et son créneau).
        if ('' !== $this->rootId) {
            $this->apiDelete(\sprintf('calendar_entries/%s', $this->rootId), $this->token);
        }

        // Ceinture et bretelles : rien ne doit référencer les équipes/le gymnase avant leur suppression.
        foreach ([$this->teamId, $this->sisterTeamId] as $teamId) {
            if ('' !== $teamId) {
                $this->dbalExec(\sprintf('DELETE FROM schedule_slot_template WHERE team_id=\'%s\'', $teamId), admin: true);
            }
        }
        foreach ([$this->teamId, $this->sisterTeamId, $this->coachedTeamId, $this->playedTeamId] as $teamId) {
            if ('' !== $teamId) {
                $this->apiDeleteConfirmed('teams', $teamId, $this->token);
            }
        }
        foreach ([$this->coachId, $this->personCoachId, $this->matchAdjointCoachId] as $id) {
            if ('' !== $id) {
                $this->apiDeleteConfirmed('coaches', $id, $this->token);
            }
        }
        foreach ([$this->venueId, $this->secondVenueId] as $venueId) {
            if ('' !== $venueId) {
                $this->apiDeleteConfirmed('venues', $venueId, $this->token);
            }
        }

        // Décor P4-194 : la fenêtre de ligue seedée dans la COPIE club (par catégorie
        // DISTINCTIVE → sûr) et la catégorie jetable (après la suppression de
        // l'équipe qui la référençait).
        $this->dbalExec(\sprintf('DELETE FROM club_league_window WHERE category=\'%s\'', self::CUP_CATEGORY_NAME), admin: true);
        // Décor D1 étendu : la catégorie à durée épinglée (après suppression des
        // deux équipes qui la référençaient ci-dessus).
        foreach ([$this->cupCategoryId, $this->durationCategoryId] as $categoryId) {
            if ('' !== $categoryId) {
                $this->dbalExec(\sprintf('DELETE FROM sport_category WHERE id=\'%s\'', $categoryId), admin: true);
            }
        }

        // Le DELETE d'API d'une racine découpée peut être refusé sans lever ici : on
        // repasse en SQL pour ne jamais laisser de décor derrière soi.
        $this->purgerDecorCalendaire();

        if ($this->pointerSetBySelf && '' !== $this->clubId) {
            $this->dbalExec(
                \sprintf('UPDATE schedule_plan SET chosen_schedule_id=NULL WHERE club_id=\'%s\' AND type=\'SEASON\'', $this->clubId),
                admin: true,
            );
        }
    }

    /**
     * @param list<string> $types
     *
     * @return list<string> les types parmi `$types` que le radar porte sur ce match
     */
    private function conflictTypesOf(string $fixtureId, array $types): array
    {
        $found = [];
        foreach ($this->conflicts as $conflict) {
            if (!\is_array($conflict) || !\in_array($conflict['type'] ?? null, $types, true)) {
                continue;
            }
            $fixtureBlock = $conflict['fixture'] ?? null;
            if (\is_array($fixtureBlock) && ($fixtureBlock['fixtureId'] ?? null) === $fixtureId) {
                $found[] = (string) $conflict['type'];
            }
        }

        return $found;
    }

    /**
     * La jointure qui donne la copie de la version en vigueur (`ss.data`) de la saison des lignes `$alias` (lot 5).
     */
    private function inForceCopyJoin(string $alias): string
    {
        return \sprintf(
            'JOIN schedule_plan p ON p.club_id = %1$s.club_id AND p.season_id = %1$s.season_id AND p.type = \'SEASON\' JOIN schedule_state ss ON ss.schedule_id = p.chosen_schedule_id',
            $alias,
        );
    }

    /** La saison des équipes jetables (la saison active du gestionnaire). */
    private function disposableSeasonId(): string
    {
        if ('' === $this->inForceSeasonId) {
            $this->inForceSeasonId = $this->dbalScalar(\sprintf('SELECT season_id AS behatval FROM team WHERE id=\'%s\'', $this->teamId), admin: true);
        }

        return $this->inForceSeasonId;
    }

    /** Deux matchs à l'extérieur, un samedi à venir, qui se chevauchent : 15:30 pour la première équipe, 16:00 pour l'autre. */
    private function poserLesDeuxMatchsEnVigueur(): void
    {
        $saturday = new DateTimeImmutable(self::PINNED_NOW)->modify('next saturday')->format('Y-m-d');
        $this->inForceMatchAId = $this->poserMatchExterieur($this->inForceTeamAId, $saturday, '15:30');
        $this->inForceMatchBId = $this->poserMatchExterieur($this->inForceTeamBId, $saturday, '16:00');
    }

    /**
     * Le conflit de personne (MATCH_MATCH) qui porte ces deux matchs, ou null.
     *
     * @return array<mixed>|null
     */
    private function conflictBetween(string $matchA, string $matchB): ?array
    {
        foreach ($this->conflicts as $conflict) {
            if (!\is_array($conflict) || 'MATCH_MATCH' !== ($conflict['type'] ?? null)) {
                continue;
            }
            $ids = [\is_array($conflict['left'] ?? null) ? ($conflict['left']['fixtureId'] ?? null) : null, \is_array($conflict['right'] ?? null) ? ($conflict['right']['fixtureId'] ?? null) : null];
            if (\in_array($matchA, $ids, true) && \in_array($matchB, $ids, true)) {
                return $conflict;
            }
        }

        return null;
    }

    private function assertCoachUnavailableSeverity(int $expected, string $colour, ?string $coachId = null): void
    {
        foreach ($this->conflicts as $conflict) {
            if (\is_array($conflict)
                && 'MATCH_COACH_UNAVAILABLE' === ($conflict['type'] ?? null)
                && ($conflict['coachId'] ?? null) === ($coachId ?? $this->coachId)
            ) {
                if ((int) ($conflict['severity'] ?? 0) !== $expected) {
                    throw new RuntimeException(\sprintf('conflit « coach indisponible » attendu en %s (gravité %d), obtenu gravité %s', $colour, $expected, var_export($conflict['severity'] ?? null, true)));
                }

                return;
            }
        }

        throw new RuntimeException('le radar aurait dû signaler « coach principal indisponible » pour ce match à domicile');
    }

    /**
     * Isolation TOTALE partagée par les deux variantes ci-dessus : une catégorie
     * DISTINCTIVE réaffectée à l'équipe jetable (aucune vraie équipe ne la porte →
     * zéro collision d'enveloppe) + un niveau REGIONAL connu. Purge d'un éventuel
     * orphelin d'un run tué (catégorie distinctive → sûr). Renvoie la saison ACTIVE.
     */
    private function prepareCupTeamAndCategory(): string
    {
        $this->dbalExec(\sprintf('DELETE FROM club_league_window WHERE category=\'%s\'', self::CUP_CATEGORY_NAME), admin: true);

        $sportId = $this->dbalScalar(
            \sprintf('SELECT sport_id AS behatval FROM sport_category WHERE id=(SELECT sport_category_id FROM team WHERE id=\'%s\')', $this->teamId),
            admin: true,
        );
        if ('' === $sportId) {
            throw new RuntimeException('le sport de la catégorie de l\'équipe jetable est introuvable');
        }
        $this->cupCategoryId = $this->dbalScalar('SELECT gen_random_uuid()::text AS behatval', admin: true);
        $this->dbalExec(\sprintf(
            'INSERT INTO sport_category (id, version, created_at, updated_at, club_id, sport_id, name, is_custom, sort_order)'
            . ' VALUES (\'%s\', 1, now(), now(), \'%s\', \'%s\', \'%s\', true, 0)',
            $this->cupCategoryId,
            $this->clubId,
            $sportId,
            self::CUP_CATEGORY_NAME,
        ), admin: true);
        // L'équipe porte cette catégorie distinctive + un niveau REGIONAL connu.
        $this->dbalExec(\sprintf('UPDATE team SET sport_category_id=\'%s\', level=\'REGIONAL\' WHERE id=\'%s\'', $this->cupCategoryId, $this->teamId), admin: true);

        // La copie appartient à la saison de l'équipe jetable — la même que le radar
        // résout depuis la requête (l'équipe a été créée sous la saison courante).
        $seasonId = $this->dbalScalar(\sprintf('SELECT season_id AS behatval FROM team WHERE id=\'%s\'', $this->teamId), admin: true);
        if ('' === $seasonId) {
            throw new RuntimeException('la saison de l\'équipe jetable est introuvable pour la copie de fenêtre de ligue');
        }

        $this->cupSaturday = '2027-01-16';

        return $seasonId;
    }

    /** L'empreinte de l'UNIQUE conflit MATCH_MATCH du radar (un décor = un conflit de personne). */
    private function empreinteDuConflitDePersonne(): string
    {
        foreach ($this->conflicts as $conflict) {
            if (\is_array($conflict) && 'MATCH_MATCH' === ($conflict['type'] ?? null) && \is_string($conflict['fingerprint'] ?? null) && '' !== $conflict['fingerprint']) {
                return $conflict['fingerprint'];
            }
        }

        throw new RuntimeException('aucun conflit MATCH_MATCH sur le radar — le décor a-t-il bien produit un conflit de personne ?');
    }

    private function resolutionPath(string $fingerprint): string
    {
        return \sprintf('fixtures/conflicts/%s/resolution', rawurlencode($fingerprint));
    }

    /**
     * Crée la version overlay du « milieu », y pose un entraînement JEUDI 20:45 (90 min)
     * porté par $slotTeamId (l'équipe sœur → conflit ; la propre équipe → silence, D1
     * règle 2), sur le gymnase et le coach jetables, et fait pointer le plan du milieu
     * sur cette version.
     */
    private function poserOverlayAvecEntrainement(string $slotTeamId): void
    {
        // Chaque enfant naît AVEC son plan (rail « 1 entrée = 1 plan »).
        $this->debutPlanId = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM schedule_plan WHERE calendar_entry_id=\'%s\'', $this->pointedChildId),
            admin: true,
        );
        if ('' === $this->debutPlanId) {
            throw new RuntimeException('le plan du segment « milieu » est introuvable');
        }

        $version = $this->apiPost('schedules', ['schedulePlanId' => $this->debutPlanId, 'status' => 'DRAFT'], $this->token);
        $this->versionId = $this->idOf($version, 'version overlay du milieu');

        // La saison de la version : le créneau doit la porter pour rester tenant-visible.
        $seasonId = $this->dbalScalar(
            \sprintf('SELECT season_id AS behatval FROM schedule WHERE id=\'%s\'', $this->versionId),
            admin: true,
        );
        if ('' === $seasonId) {
            throw new RuntimeException('la saison de la version overlay est introuvable');
        }

        // Un entraînement JEUDI (ISO 4) 20:45, 90 min, sur $slotTeamId + le gymnase + le coach
        // jetables. Aucune génération moteur : la case est posée à la main (décision de cadrage).
        $this->dbalExec(
            \sprintf(
                'INSERT INTO schedule_slot_template'
                . ' (id, version, created_at, updated_at, club_id, season_id, schedule_id, team_id, venue_id, coach_id, day_of_week, start_time, duration_minutes, lock_level)'
                . ' VALUES (gen_random_uuid(), 1, now(), now(), \'%s\', \'%s\', \'%s\', \'%s\', \'%s\', \'%s\', 4, \'20:45\', 90, \'NONE\')',
                $this->clubId,
                $seasonId,
                $this->versionId,
                $slotTeamId,
                $this->venueId,
                $this->coachId,
            ),
            admin: true,
        );

        // Le plan du « milieu » pointe cette version : elle devient l'overlay effectif de la période.
        $this->dbalExec(
            \sprintf('UPDATE schedule_plan SET chosen_schedule_id=\'%s\' WHERE id=\'%s\'', $this->versionId, $this->debutPlanId),
            admin: true,
        );
    }

    /**
     * Démonte tout le décor jetable et repose le pointeur du socle. Quoi qu'il arrive.
     */
    /**
     * Purge SQL du décor calendaire de CE scénario, par TITRE : les enfants et leurs
     * plans/versions/créneaux d'abord, la racine ensuite. Idempotente, et jouée AUSSI
     * avant la création — un run précédent tué (ou un DELETE d'API refusé, qui ne lève
     * rien ici) laissait sinon une racine derrière lui, et la découpe suivante partait
     * en 422 « semaines complètes ».
     */
    private function purgerDecorCalendaire(): void
    {
        if ('' === $this->clubId) {
            return;
        }
        $titles = '(\'Fermeture racine (vérité conflits)\', \'Milieu\', \'Fin\')';
        $scope = \sprintf('club_id=\'%s\' AND title IN %s', $this->clubId, $titles);
        $plans = \sprintf('SELECT id FROM schedule_plan WHERE calendar_entry_id IN (SELECT id FROM calendar_entry WHERE %s)', $scope);
        $this->dbalExec(\sprintf('DELETE FROM schedule_slot_template WHERE schedule_id IN (SELECT id FROM schedule WHERE schedule_plan_id IN (%s))', $plans), admin: true);
        $this->dbalExec(\sprintf('UPDATE schedule_plan SET chosen_schedule_id=NULL WHERE id IN (%s)', $plans), admin: true);
        $this->dbalExec(\sprintf('DELETE FROM schedule WHERE schedule_plan_id IN (%s)', $plans), admin: true);
        $this->dbalExec(\sprintf('DELETE FROM schedule_plan WHERE calendar_entry_id IN (SELECT id FROM calendar_entry WHERE %s)', $scope), admin: true);
        $this->dbalExec(\sprintf('DELETE FROM calendar_entry WHERE %s AND parent_entry_id IS NOT NULL', $scope), admin: true);
        $this->dbalExec(\sprintf('DELETE FROM calendar_entry WHERE %s', $scope), admin: true);
    }

    /** Pose un match À L'EXTÉRIEUR (aucun gymnase) avec un coup d'envoi et renvoie son id. */
    private function poserMatchExterieur(string $teamId, string $date, string $kickoff): string
    {
        return $this->idOf(
            $this->apiPost('fixtures', [
                'teamId' => $teamId,
                'matchDate' => $date,
                'homeAway' => 'AWAY',
                'opponentLabel' => 'Adversaire jetable',
                'kickoffTime' => $kickoff,
            ], $this->token),
            'match extérieur jetable',
        );
    }

    /** Pose un match à domicile (gymnase + coup d'envoi) et renvoie son id. */
    /**
     * Épingle une catégorie à durée CONNUE (match 90 / échauffement 30) sur les deux
     * équipes jetables du MÊME coach, puis pose deux matchs à domicile enchaînés : A à
     * 18h30 (gymnase primaire), B à $secondKickoff ($secondVenueId).
     *
     * ⚠ Lot M — l'échauffement sort de l'empreinte de PERSONNE, quel que soit le
     * gymnase : le côté conflit de chaque match est [coup d'envoi, fin du match]. Avec
     * 90/30, A occupe la personne 18h30→20h00.
     *  - $secondKickoff = 20h15 (défaut) : B commence à 20h15, APRÈS la fin de A (20h00)
     *    → aucun recouvrement, aucun conflit de personne — MÊME dans deux gymnases (la
     *    personne arrive à B pour son coup d'envoi).
     *  - $secondKickoff = 19h30 : B (19h30→21h00) recouvre RÉELLEMENT la fin de A →
     *    conflit de personne, quel que soit le gymnase.
     */
    /** Crée un second gymnase jetable (nettoyé en AfterScenario) et renvoie son id. */
    private function creerSecondGymnase(): string
    {
        $second = $this->apiPost('venues', [
            'name' => 'Second gymnase jetable (vérité conflits)',
            'source' => 'manual',
        ], $this->token);
        $this->secondVenueId = $this->idOf($second, 'second gymnase jetable');

        return $this->secondVenueId;
    }

    private function poserEnchainementMemePersonne(string $secondVenueId, string $secondKickoff = '20:15'): void
    {
        // Catégorie DISTINCTIVE à durée épinglée, réaffectée aux deux équipes jetables :
        // la durée du match ne dépend plus de la catégorie clonée du club (indéterminée).
        $sportId = $this->dbalScalar(
            \sprintf('SELECT sport_id AS behatval FROM sport_category WHERE id=(SELECT sport_category_id FROM team WHERE id=\'%s\')', $this->teamId),
            admin: true,
        );
        if ('' === $sportId) {
            throw new RuntimeException('le sport de la catégorie de l\'équipe jetable est introuvable');
        }
        $this->durationCategoryId = $this->dbalScalar('SELECT gen_random_uuid()::text AS behatval', admin: true);
        $this->dbalExec(\sprintf(
            'INSERT INTO sport_category (id, version, created_at, updated_at, club_id, sport_id, name, is_custom, sort_order, match_minutes, warmup_minutes)'
            . ' VALUES (\'%s\', 1, now(), now(), \'%s\', \'%s\', \'BEHAT Durée D1 (vérité conflits)\', true, 0, 90, 30)',
            $this->durationCategoryId,
            $this->clubId,
            $sportId,
        ), admin: true);
        $this->dbalExec(\sprintf(
            'UPDATE team SET sport_category_id=\'%s\' WHERE id IN (\'%s\', \'%s\')',
            $this->durationCategoryId,
            $this->teamId,
            $this->sisterTeamId,
        ), admin: true);

        // Deux matchs à domicile enchaînés un samedi À VENIR (conservé par D1 règle 3).
        $saturday = new DateTimeImmutable(self::PINNED_NOW)->modify('next saturday')->format('Y-m-d');
        $this->personGymMatchAId = $this->idOf($this->apiPost('fixtures', [
            'teamId' => $this->teamId,
            'matchDate' => $saturday,
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire jetable',
            'venueId' => $this->venueId,
            'kickoffTime' => '18:30',
        ], $this->token), 'match enchaîné A');
        $this->personGymMatchBId = $this->idOf($this->apiPost('fixtures', [
            'teamId' => $this->sisterTeamId,
            'matchDate' => $saturday,
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire jetable',
            'venueId' => $secondVenueId,
            'kickoffTime' => $secondKickoff,
        ], $this->token), 'match enchaîné B');
    }

    private function createEntry(string $title, string $start, string $end, ?string $parentEntryId): string
    {
        $body = [
            'kind' => 'period',
            'periodType' => 'closure',
            'title' => $title,
            'startDate' => $start,
            'endDate' => $end,
        ];
        if (null !== $parentEntryId) {
            $body['parentEntryId'] = $parentEntryId;
        }

        return $this->idOf($this->apiPost('calendar_entries', $body, $this->token), \sprintf('entrée « %s »', $title));
    }

    /**
     * @param array{status: int, json: array<mixed>} $response
     */
    private function idOf(array $response, string $what): string
    {
        $id = $response['json']['id'] ?? null;
        if (!\is_string($id) || '' === $id) {
            throw new RuntimeException(\sprintf('création %s sans identifiant en retour (HTTP %d) : %s', $what, $response['status'], json_encode($response['json'], \JSON_UNESCAPED_UNICODE)));
        }

        return $id;
    }

    /** Épingle l'horloge de l'app (POST /api/dev/clock, dev-only, honoré app-wide). */
    private function pinClock(string $iso): void
    {
        $response = $this->apiPost('dev/clock', ['at' => $iso], $this->token);
        if (200 !== $response['status']) {
            throw new RuntimeException(\sprintf('impossible d\'épingler l\'horloge de dev (HTTP %d) — la stack tourne-t-elle bien en dev ?', $response['status']));
        }
    }

    /** Relâche l'horloge → temps réel. Ne lève pas : le nettoyage doit toujours continuer. */
    private function releaseClock(): void
    {
        $this->apiPost('dev/clock', ['at' => null], $this->token);
    }
}
