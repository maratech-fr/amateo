<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Un match fédéral vient de FBI (`un-match-federal-vient-de-fbi.feature`) : il ne se crée ni ne se réécrit à la main,
 * il se pose ; le gymnase d'un match est un gymnase du club, de la saison, à domicile.
 *
 * Le match fédéral du décor naît comme l'import le laisse : créé dans un championnat du club, puis ce championnat passe
 * de source FBI en base (une compétition créée par l'API naît MANUAL, et la règle refuse désormais d'y créer un match
 * une fois FBI). Toutes les ressources sont jetables et nettoyées quoi qu'il arrive ; la saison archivée et son gymnase
 * (gymnase d'une autre saison) sont insérés en base et retirés en fin de scénario.
 */
final class FederalMatchContext extends BaseContext
{
    private const string USER_EMAIL = 'dev-bccl@amateo.local';

    private const string OPPONENT = 'Adversaire fédéral';

    private string $token = '';

    private string $clubId = '';

    private bool $pointerSetBySelf = false;

    private string $saturday = '';

    private string $teamId = '';

    private string $secondTeamId = '';

    private string $venueId = '';

    private string $windowId = '';

    private string $federalId = '';

    private string $federalMatchId = '';

    private string $cupId = '';

    private string $friendlyId = '';

    private string $archivedSeasonId = '';

    private string $archivedVenueId = '';

    /** Empreinte des matchs des équipes jetables, prise juste avant le geste jugé. */
    private string $snapshot = '';

    /** @var array{status: int, json: array<mixed>} */
    private array $last = ['status' => 0, 'json' => []];

    #[Given('le club de démonstration, connecté, dont le planning de saison est en vigueur')]
    public function leClubConnecteAvecSocleEnVigueur(): void
    {
        $this->token = $this->mintToken(self::USER_EMAIL);
        $club = $this->apiGet('me', $this->token)['json']['club'] ?? null;
        $clubId = \is_array($club) ? ($club['id'] ?? null) : null;
        if (!\is_string($clubId) || '' === $clubId) {
            throw new RuntimeException('aucun club pour le gestionnaire de démonstration — la base est-elle seedée ?');
        }
        $this->clubId = $clubId;

        // Le module matchs exige un planning de saison EN VIGUEUR (SocleGuard) : posé le temps du scénario s'il manque.
        $chosen = $this->dbalScalar(\sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->clubId), admin: true);
        if ('' === $chosen) {
            $completed = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule WHERE club_id=\'%s\' AND status=\'COMPLETED\' ORDER BY created_at DESC LIMIT 1', $this->clubId), admin: true);
            if ('' === $completed) {
                throw new RuntimeException('aucun planning de saison COMPLETED — la base est-elle seedée ?');
            }
            $this->dbalExec(\sprintf('UPDATE schedule_plan SET chosen_schedule_id=\'%s\' WHERE club_id=\'%s\' AND type=\'SEASON\'', $completed, $this->clubId), admin: true);
            $this->pointerSetBySelf = true;
        }

        $this->saturday = new DateTimeImmutable('now', new DateTimeZone('Europe/Paris'))->modify('next saturday')->format('Y-m-d');
    }

    #[Given('deux équipes et un gymnase jetables, avec une fenêtre d\'accès le samedi de 14h00 à 18h00')]
    public function deuxEquipesEtUnGymnaseJetables(): void
    {
        $categories = $this->apiGet('sport_categories', $this->token)['json'];
        $members = $categories['member'] ?? $categories;
        $category = \is_array($members) && \is_array($members[0] ?? null) ? ($members[0]['id'] ?? null) : null;
        if (!\is_string($category) || '' === $category) {
            throw new RuntimeException('aucune catégorie sportive pour bâtir une équipe jetable');
        }
        $this->teamId = $this->createdId($this->apiPost('teams', ['name' => 'Fédéral Jetable A', 'sportCategoryId' => $category, 'priorityTierId' => 1], $this->token), 'équipe A');
        $this->secondTeamId = $this->createdId($this->apiPost('teams', ['name' => 'Fédéral Jetable B', 'sportCategoryId' => $category, 'priorityTierId' => 1], $this->token), 'équipe B');
        $this->venueId = $this->createdId($this->apiPost('venues', ['name' => 'Gym Jetable Fédéral', 'source' => 'manual'], $this->token), 'gymnase');
        $this->windowId = $this->createdId(
            $this->apiPost('venue_match_windows', ['venueId' => $this->venueId, 'dayOfWeek' => 6, 'startTime' => '14:00', 'endTime' => '18:00'], $this->token),
            'fenêtre d\'accès',
        );
    }

    /**
     * Le décor d'un match fédéral : la seconde équipe est engagée aussi dans ce championnat, pour que changer l'équipe
     * du match soit jugé par la règle « vient de FBI », pas par le refus d'engagement.
     */
    #[Given('un championnat « Championnat fédéral » de la première équipe, qui vient de FBI, avec un match à domicile le samedi')]
    public function unChampionnatFederalAvecUnMatch(): void
    {
        $this->federalId = $this->createdId(
            $this->apiPost('competitions', ['teamId' => $this->teamId, 'name' => 'Championnat fédéral', 'competitionType' => 'CHAMPIONSHIP'], $this->token),
            'championnat fédéral',
        );
        $this->federalMatchId = $this->createdId(
            $this->apiPost('fixtures', ['teamId' => $this->teamId, 'matchDate' => $this->saturday, 'homeAway' => 'HOME', 'opponentLabel' => self::OPPONENT, 'competitionId' => $this->federalId], $this->token),
            'match du championnat (encore MANUAL)',
        );
        $this->dbalExec(\sprintf(
            'INSERT INTO engagement (id, version, created_at, updated_at, club_id, season_id, competition_id, team_id)'
            . ' SELECT \'%s\', 1, now(), now(), c.club_id, c.season_id, c.id, \'%s\' FROM competition c WHERE c.id = \'%s\'',
            $this->uuid(),
            $this->secondTeamId,
            $this->federalId,
        ), admin: true);
        $this->dbalExec(\sprintf('UPDATE competition SET source = \'FBI\' WHERE id = \'%s\'', $this->federalId), admin: true);
        $source = $this->dbalScalar(\sprintf('SELECT source AS behatval FROM competition WHERE id = \'%s\'', $this->federalId), admin: true);
        if ('FBI' !== $source) {
            throw new RuntimeException(\sprintf('le championnat du décor devait venir de FBI, source lue « %s »', $source));
        }
    }

    #[When('je crée à la main un match à domicile de la première équipe dans « Championnat fédéral »')]
    public function jeCreeUnMatchDansLeChampionnatFederal(): void
    {
        $this->takeSnapshot();
        $this->last = $this->post(['teamId' => $this->teamId, 'matchDate' => $this->saturday, 'homeAway' => 'HOME', 'opponentLabel' => 'Adversaire saisi à la main', 'competitionId' => $this->federalId]);
    }

    #[When('je crée à la main un amical à domicile de la première équipe')]
    public function jeCreeUnAmical(): void
    {
        $this->last = $this->post(['teamId' => $this->teamId, 'matchDate' => $this->saturday, 'homeAway' => 'HOME', 'opponentLabel' => 'Adversaire amical']);
        $this->friendlyId = \is_string($this->last['json']['id'] ?? null) ? $this->last['json']['id'] : '';
    }

    #[When('je crée à la main un match à domicile de la première équipe dans sa coupe « Tournoi du club », créée par le club')]
    public function jeCreeUnMatchDansUneCoupeDuClub(): void
    {
        $this->cupId = $this->createdId(
            $this->apiPost('competitions', ['teamId' => $this->teamId, 'name' => 'Tournoi du club', 'competitionType' => 'CUP'], $this->token),
            'coupe du club',
        );
        $this->last = $this->post(['teamId' => $this->teamId, 'matchDate' => $this->saturday, 'homeAway' => 'HOME', 'opponentLabel' => 'Adversaire de coupe', 'competitionId' => $this->cupId]);
    }

    #[When('je fais entrer l\'amical dans « Championnat fédéral »')]
    public function jeFaisEntrerLAmicalDansLeChampionnatFederal(): void
    {
        if ('' === $this->friendlyId) {
            throw new RuntimeException('aucun amical créé avant de le faire entrer dans le championnat fédéral');
        }
        $this->takeSnapshot();
        $this->last = $this->apiPut(\sprintf('fixtures/%s', $this->friendlyId), [...$this->echoBody($this->friendlyId), 'competitionId' => $this->federalId], $this->token);
    }

    #[Then('le match est créé')]
    public function leMatchEstCree(): void
    {
        if (201 !== $this->last['status'] || !\is_string($this->last['json']['id'] ?? null)) {
            throw new RuntimeException(\sprintf('la création à la main devait aboutir (201), obtenu %d : %s', $this->last['status'], $this->dump($this->last['json'])));
        }
    }

    #[When('/^je change (?P<value>l\'équipe|la compétition|la date|l\'adversaire|le côté) du match fédéral, en renvoyant le reste du match comme l\'écran$/u')]
    public function jeChangeUneValeurDuMatchFederal(string $value): void
    {
        $body = $this->echoBody($this->federalMatchId);
        $body = match ($value) {
            'l\'équipe' => [...$body, 'teamId' => $this->secondTeamId],
            // L'option « Amicaux » de l'écran envoie une chaîne vide.
            'la compétition' => [...$body, 'competitionId' => ''],
            'la date' => [...$body, 'matchDate' => new DateTimeImmutable($this->saturday)->modify('+7 days')->format('Y-m-d')],
            'l\'adversaire' => [...$body, 'opponentLabel' => 'Un autre adversaire'],
            default => [...$body, 'homeAway' => 'AWAY'],
        };
        $this->takeSnapshot();
        $this->last = $this->apiPut(\sprintf('fixtures/%s', $this->federalMatchId), $body, $this->token);
    }

    #[When('je pose le match fédéral le samedi à 15h00 sur le gymnase jetable')]
    public function jePoseLeMatchFederal(): void
    {
        $this->accepted('poser', [...$this->echoBody($this->federalMatchId), 'venueId' => $this->venueId, 'kickoffTime' => '15:00', 'status' => 'PLACED'], ['status' => 'PLACED', 'kickoffTime' => '15:00']);
    }

    #[When('je le déplace à 16h30')]
    public function jeLeDeplace(): void
    {
        $this->accepted('déplacer', [...$this->echoBody($this->federalMatchId), 'kickoffTime' => '16:30', 'status' => 'PLACED'], ['kickoffTime' => '16:30']);
    }

    #[When('je le rends au système')]
    public function jeLeRendsAuSysteme(): void
    {
        $this->accepted('rendre au système', [...$this->echoBody($this->federalMatchId), 'placementSource' => 'SOLVER'], ['placementSource' => 'SOLVER']);
    }

    #[When('je le verrouille')]
    public function jeLeVerrouille(): void
    {
        $this->accepted('verrouiller', $this->echoBody($this->federalMatchId), ['placementSource' => 'MANUAL']);
    }

    #[When('je le marque « saisi »')]
    public function jeLeMarqueSaisi(): void
    {
        $this->accepted('marquer « saisi »', [...$this->echoBody($this->federalMatchId), 'status' => 'SUBMITTED'], ['status' => 'SUBMITTED']);
    }

    #[When('je le supprime')]
    public function jeLeSupprime(): void
    {
        $result = $this->apiDelete(\sprintf('fixtures/%s', $this->federalMatchId), $this->token);
        if (204 !== $result['status']) {
            throw new RuntimeException(\sprintf('supprimer le match fédéral devait aboutir (204), obtenu %d : %s', $result['status'], $this->dump($result['json'])));
        }
    }

    #[Then('le match fédéral n\'existe plus')]
    public function leMatchFederalNExistePlus(): void
    {
        $count = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM fixture WHERE id = \'%s\'', $this->federalMatchId), admin: true);
        if ('0' !== $count) {
            throw new RuntimeException(\sprintf('le match fédéral supprimé est encore en base (%s ligne)', $count));
        }
    }

    #[When('je crée un amical à l\'extérieur de la première équipe sur le gymnase jetable')]
    public function jeCreeUnAmicalALExterieurSurLeGymnase(): void
    {
        $this->takeSnapshot();
        $this->last = $this->post(['teamId' => $this->teamId, 'matchDate' => $this->saturday, 'homeAway' => 'AWAY', 'opponentLabel' => 'Hôte amical', 'venueId' => $this->venueId]);
    }

    #[When('je passe à l\'extérieur un amical à domicile de la première équipe, en gardant son gymnase')]
    public function jePasseALExterieurUnAmicalADomicile(): void
    {
        $friendly = $this->post(['teamId' => $this->teamId, 'matchDate' => $this->saturday, 'homeAway' => 'HOME', 'opponentLabel' => 'Adversaire amical', 'venueId' => $this->venueId]);
        $this->friendlyId = $this->createdId($friendly, 'amical à domicile sur le gymnase jetable');
        $this->takeSnapshot();
        $this->last = $this->apiPut(\sprintf('fixtures/%s', $this->friendlyId), [...$this->echoBody($this->friendlyId), 'homeAway' => 'AWAY', 'venueId' => $this->venueId], $this->token);
    }

    #[When('je crée un amical à domicile de la première équipe sur un gymnase qui n\'existe pas')]
    public function jeCreeUnAmicalSurUnGymnaseInexistant(): void
    {
        $this->takeSnapshot();
        $this->last = $this->post(['teamId' => $this->teamId, 'matchDate' => $this->saturday, 'homeAway' => 'HOME', 'opponentLabel' => 'Adversaire amical', 'venueId' => $this->uuid()]);
    }

    #[When('je crée un amical à domicile de la première équipe sur un gymnase d\'une saison archivée')]
    public function jeCreeUnAmicalSurUnGymnaseDUneSaisonArchivee(): void
    {
        $this->archivedSeasonId = $this->uuid();
        $this->dbalExec(\sprintf(
            'INSERT INTO season (id, created_at, updated_at, club_id, name, start_date, end_date, status, transition_data)'
            . ' VALUES (\'%s\', now(), now(), \'%s\', \'Saison archivée fonctionnelle\', \'%s\', \'%s\', \'archived\', \'{}\')',
            $this->archivedSeasonId,
            $this->clubId,
            date('Y-m-d', (int) strtotime('-1200 days')),
            date('Y-m-d', (int) strtotime('-900 days')),
        ), admin: true);
        $this->archivedVenueId = $this->uuid();
        $this->dbalExec(\sprintf(
            'INSERT INTO venue (id, created_at, updated_at, club_id, season_id, name, is_active, source)'
            . ' VALUES (\'%s\', now(), now(), \'%s\', \'%s\', \'Gymnase d\'\'une saison archivée\', true, \'manual\')',
            $this->archivedVenueId,
            $this->clubId,
            $this->archivedSeasonId,
        ), admin: true);
        $this->takeSnapshot();
        $this->last = $this->post(['teamId' => $this->teamId, 'matchDate' => $this->saturday, 'homeAway' => 'HOME', 'opponentLabel' => 'Adversaire amical', 'venueId' => $this->archivedVenueId]);
    }

    #[Given('un amical à l\'extérieur de la première équipe qui porte le gymnase jetable, écrit avant la règle')]
    public function unAmicalALExterieurQuiPorteLeGymnase(): void
    {
        $this->friendlyId = $this->createdId(
            $this->post(['teamId' => $this->teamId, 'matchDate' => $this->saturday, 'homeAway' => 'AWAY', 'opponentLabel' => 'Hôte amical']),
            'amical à l\'extérieur',
        );
        $this->dbalExec(\sprintf('UPDATE fixture SET venue_id = \'%s\', kickoff_time = \'15:00\' WHERE id = \'%s\'', $this->venueId, $this->friendlyId), admin: true);
    }

    #[When('je change son heure à 17h00, en renvoyant le reste du match comme l\'écran')]
    public function jeChangeSonHeure(): void
    {
        $body = $this->echoBody($this->friendlyId);
        if ($this->venueId !== ($body['venueId'] ?? null)) {
            throw new RuntimeException(\sprintf('le décor devait servir un extérieur qui porte le gymnase jetable : %s', $this->dump($body)));
        }
        $this->last = $this->apiPut(\sprintf('fixtures/%s', $this->friendlyId), [...$body, 'kickoffTime' => '17:00'], $this->token);
    }

    #[Then('la modification est acceptée')]
    public function laModificationEstAcceptee(): void
    {
        if (200 !== $this->last['status'] || '17:00' !== substr((string) ($this->last['json']['kickoffTime'] ?? ''), 0, 5)) {
            throw new RuntimeException(\sprintf('changer l\'heure d\'un match ancien devait aboutir (200, 17:00), obtenu %d : %s', $this->last['status'], $this->dump($this->last['json'])));
        }
    }

    #[Then('/^c\'est refusé : « (?P<message>.+) »$/u')]
    public function cEstRefuse(string $message): void
    {
        $messages = [];
        foreach ((array) ($this->last['json']['violations'] ?? []) as $violation) {
            if (\is_array($violation) && \is_string($violation['message'] ?? null)) {
                $messages[] = $violation['message'];
            }
        }
        if (422 !== $this->last['status'] || !\in_array($message, $messages, true)) {
            throw new RuntimeException(\sprintf('refus attendu (422, « %s »), obtenu %d : %s', $message, $this->last['status'], $this->dump($this->last['json'])));
        }
    }

    #[Then('les matchs des équipes jetables n\'ont pas changé')]
    public function lesMatchsNOntPasChange(): void
    {
        if ('' === $this->snapshot) {
            throw new RuntimeException('aucune empreinte prise avant le geste jugé');
        }
        $now = $this->fixturesFingerprint();
        if ($now !== $this->snapshot) {
            throw new RuntimeException('un match des équipes jetables a été écrit malgré le refus');
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        if ('' === $this->token) {
            return;
        }
        $teams = array_values(array_filter([$this->teamId, $this->secondTeamId], static fn (string $id): bool => '' !== $id));
        if ([] !== $teams) {
            $in = '\'' . implode('\',\'', $teams) . '\'';
            // Les matchs partent d'abord, par l'API (elle emporte leur suivi fédéral), puis le championnat redevient
            // du club pour que les équipes se suppriment comme celles de tout décor jetable.
            $ids = $this->dbalScalar(\sprintf('SELECT COALESCE(string_agg(id::text, \',\'), \'\') AS behatval FROM fixture WHERE team_id IN (%s)', $in), admin: true);
            foreach (array_filter(explode(',', $ids)) as $id) {
                $this->apiDelete(\sprintf('fixtures/%s', $id), $this->token);
            }
            if ('' !== $this->federalId) {
                $this->dbalExec(\sprintf('UPDATE competition SET source = \'MANUAL\' WHERE id = \'%s\'', $this->federalId), admin: true);
            }
        }
        if ('' !== $this->windowId) {
            $this->apiDelete(\sprintf('venue_match_windows/%s', $this->windowId), $this->token);
        }
        foreach ($teams as $id) {
            $this->apiDeleteConfirmed('teams', $id, $this->token);
        }
        if ('' !== $this->venueId) {
            $this->apiDeleteConfirmed('venues', $this->venueId, $this->token);
        }
        if ('' !== $this->archivedVenueId) {
            $this->dbalExec(\sprintf('DELETE FROM venue WHERE id = \'%s\'', $this->archivedVenueId), admin: true);
        }
        if ('' !== $this->archivedSeasonId) {
            $this->dbalExec(\sprintf('DELETE FROM season WHERE id = \'%s\'', $this->archivedSeasonId), admin: true);
        }
        if ($this->pointerSetBySelf && '' !== $this->clubId) {
            $this->dbalExec(\sprintf('UPDATE schedule_plan SET chosen_schedule_id=NULL WHERE club_id=\'%s\' AND type=\'SEASON\'', $this->clubId), admin: true);
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{status: int, json: array<mixed>}
     */
    private function post(array $body): array
    {
        return $this->apiPost('fixtures', $body, $this->token);
    }

    /**
     * Le corps que l'écran renvoie : PUT remplace tout, le match entier est renvoyé (patron `fixtureEchoBody`).
     *
     * @return array<string, mixed>
     */
    private function echoBody(string $fixtureId): array
    {
        $fixture = $this->apiGet(\sprintf('fixtures/%s', $fixtureId), $this->token)['json'];
        if (!\is_string($fixture['id'] ?? null)) {
            throw new RuntimeException(\sprintf('le match %s ne se lit pas : %s', $fixtureId, $this->dump($fixture)));
        }

        return [
            'teamId' => $fixture['teamId'] ?? null,
            'matchDate' => substr((string) ($fixture['matchDate'] ?? ''), 0, 10),
            'homeAway' => $fixture['homeAway'] ?? null,
            'opponentLabel' => $fixture['opponentLabel'] ?? null,
            'competitionId' => $fixture['competitionId'] ?? null,
            'venueId' => \is_string($fixture['venueId'] ?? null) ? $fixture['venueId'] : '',
            'kickoffTime' => \is_string($fixture['kickoffTime'] ?? null) ? substr($fixture['kickoffTime'], 0, 5) : '',
            'status' => $fixture['status'] ?? null,
        ];
    }

    /**
     * Un geste permis sur un match fédéral : 200, et les valeurs servies attendues.
     *
     * @param array<string, mixed>  $body
     * @param array<string, string> $expected
     */
    private function accepted(string $gesture, array $body, array $expected): void
    {
        $result = $this->apiPut(\sprintf('fixtures/%s', $this->federalMatchId), $body, $this->token);
        if (200 !== $result['status']) {
            throw new RuntimeException(\sprintf('%s le match fédéral devait être accepté (200), obtenu %d : %s', $gesture, $result['status'], $this->dump($result['json'])));
        }
        foreach ($expected as $field => $value) {
            $served = (string) ($result['json'][$field] ?? '');
            if ($value !== ('kickoffTime' === $field ? substr($served, 0, 5) : $served)) {
                throw new RuntimeException(\sprintf('%s le match fédéral : %s attendu « %s », servi « %s »', $gesture, $field, $value, $served));
            }
        }
    }

    private function takeSnapshot(): void
    {
        $this->snapshot = $this->fixturesFingerprint();
    }

    /** Empreinte des lignes `fixture` des équipes jetables (connexion admin, hors RLS) : toute écriture la change. */
    private function fixturesFingerprint(): string
    {
        return $this->dbalScalar(\sprintf(
            'SELECT md5(COALESCE(string_agg(row_to_json(f)::text, \'|\' ORDER BY f.id), \'\')) || \':\' || COUNT(*) AS behatval FROM fixture f WHERE f.team_id IN (\'%s\', \'%s\')',
            $this->teamId,
            $this->secondTeamId,
        ), admin: true);
    }

    /**
     * @param array{status: int, json: array<mixed>} $response
     */
    private function createdId(array $response, string $what): string
    {
        $id = $response['json']['id'] ?? null;
        if (!\in_array($response['status'], [200, 201], true) || !\is_string($id) || '' === $id) {
            throw new RuntimeException(\sprintf('création %s refusée (HTTP %d) : %s', $what, $response['status'], $this->dump($response['json'])));
        }

        return $id;
    }

    /** @param array<mixed> $json */
    private function dump(array $json): string
    {
        return (string) json_encode($json, \JSON_UNESCAPED_UNICODE);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
