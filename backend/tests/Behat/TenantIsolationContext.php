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
 * Isolation multi-tenant de bout en bout, sur la stack qui tourne (RLS + filtre Doctrine +
 * providers scopés — backend/docs/TENANT.md).
 *
 * Prouve qu'un club ne voit RIEN d'un autre : il ne liste pas ses équipes, ne peut en lire une par
 * son id (404 « introuvable » — jamais 403, l'existence n'est pas révélée), ni la supprimer ; même
 * cloison pour les occupations de ses gymnases (ni liste, ni lecture, ni modification, ni
 * suppression ; et ni pose ni déplacement d'une occupation dans un gymnase qui n'est pas le sien :
 * « Gymnase inconnu pour ce club. ») ; qu'une règle de planning ne vise jamais l'équipe, le coach ou le gymnase
 * d'un autre club, ni l'équipe d'une saison passée du club (422 nommé par portée, rien d'écrit ni de déplacé — NR
 * bloquant jumeau : `Security/ConstraintScopeTargetTenantIsolationTest`) ; et qu'un membre sans rôle de gestion ne modifie rien : chaque
 * geste d'écriture du gestionnaire lui est refusé 403 avec son motif (SEC-07). Ce que le membre
 * LIT et EXPORTE vit dans `un-membre-lit-le-gestionnaire-ecrit.feature` (MemberReadOnlyContext).
 *
 * Le second club et le membre simple sont SEMÉS en base (club + saison + gestionnaire pour l'un,
 * adhésion « membre » pour l'autre) plutôt que par le rail d'inscription : deux vrais tenants sous
 * RLS suffisent à la promesse d'isolement, et un décor semé se RETIRE proprement (ce que le rail
 * d'inscription, qui matérialise un club entier, ne permet pas). Tout est retiré en fin de scénario.
 */
final class TenantIsolationContext extends BaseContext
{
    use PosesVenueOccupancyTrait;

    private const string USER_EMAIL = 'dev-bccl@amateo.local';

    // Occupation du club de démonstration, et ce que l'autre club en voit / peut en faire.
    private string $venueA = '';

    private string $occupancyA = '';

    private int $occupancyListStatus = 0;

    private bool $occupancyVisibleToB = true;

    private int $occupancyReadStatus = 0;

    private int $occupancyPutStatus = 0;

    private int $occupancyDeleteStatus = 0;

    // Gymnase et occupation propres à l'autre club (pour la tentative de déplacement).
    private string $venueB = '';

    private string $occupancyB = '';

    private string $tokenA = '';

    private string $clubIdA = '';

    private string $teamA = '';

    // Second club (semé).
    private string $tokenB = '';

    private string $clubIdB = '';

    private string $seasonIdB = '';

    private string $userIdB = '';

    // Membre simple du club de démonstration (semé).
    private string $memberUserId = '';

    private string $memberToken = '';

    private int $listStatus = 0;

    private bool $teamVisibleToB = true;

    private int $readStatus = 0;

    private int $deleteStatus = 0;

    // Règle de planning de l'autre club visant une cible interdite (lot 6, Restes A1).
    private string $ruleTarget = '';

    /** @var array{status: int, json: array<mixed>} */
    private array $ruleResponse = ['status' => 0, 'json' => []];

    #[Given('le club de démonstration et un autre club, chacun connecté')]
    public function lesDeuxClubsConnectes(): void
    {
        $this->tokenA = $this->mintToken(self::USER_EMAIL);
        $me = $this->apiGet('me', $this->tokenA);
        $club = $me['json']['club'] ?? null;
        $clubId = \is_array($club) ? ($club['id'] ?? null) : null;
        if (!\is_string($clubId) || '' === $clubId) {
            throw new RuntimeException('aucun club pour le gestionnaire de démonstration — la base est-elle seedée ?');
        }
        $this->clubIdA = $clubId;

        $this->seedSecondClub();
    }

    #[Given('une équipe créée par le club de démonstration')]
    public function uneEquipeCreeeParLeClubDeDemonstration(): void
    {
        $categories = $this->apiGet('sport_categories', $this->tokenA);
        $category = $this->members($categories['json'])[0]['id'] ?? null;
        if (!\is_string($category) || '' === $category) {
            throw new RuntimeException('aucune catégorie sportive pour créer une équipe');
        }

        $team = $this->apiPost('teams', ['name' => 'Équipe isolée (fonctionnel)', 'sportCategoryId' => $category, 'priorityTierId' => 1, 'sessionsPerWeek' => 1], $this->tokenA);
        if (!\in_array($team['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création de l\'équipe refusée (HTTP %d)', $team['status']));
        }
        $id = $team['json']['id'] ?? null;
        if (!\is_string($id) || '' === $id) {
            throw new RuntimeException('création de l\'équipe sans identifiant en retour');
        }
        $this->teamA = $id;

        // Ce que l'autre club voit / peut faire — mesuré une fois, asserté ensuite.
        $list = $this->apiGet('teams?itemsPerPage=200', $this->tokenB);
        $this->listStatus = $list['status'];
        $this->teamVisibleToB = false;
        foreach ($this->members($list['json']) as $t) {
            if (($t['id'] ?? null) === $this->teamA) {
                $this->teamVisibleToB = true;

                break;
            }
        }

        $this->readStatus = $this->apiGet(\sprintf('teams/%s', $this->teamA), $this->tokenB)['status'];
        $this->deleteStatus = $this->apiDelete(\sprintf('teams/%s', $this->teamA), $this->tokenB)['status'];
    }

    #[Then('l\'autre club ne voit pas cette équipe dans sa liste')]
    public function lautreClubNeVoitPasLequipe(): void
    {
        if (200 !== $this->listStatus) {
            throw new RuntimeException(\sprintf('la liste des équipes de l\'autre club a répondu %d (200 attendu)', $this->listStatus));
        }
        if ($this->teamVisibleToB) {
            throw new RuntimeException('l\'autre club voit une équipe qui ne lui appartient pas — fuite d\'isolement');
        }
    }

    #[Then('l\'autre club ne peut pas lire cette équipe : elle est introuvable')]
    public function lautreClubNePeutPasLireLequipe(): void
    {
        if (404 !== $this->readStatus) {
            throw new RuntimeException(\sprintf('lire l\'équipe d\'un autre club aurait dû être introuvable (404), obtenu %d (jamais 403 : l\'existence ne se révèle pas)', $this->readStatus));
        }
    }

    #[Then('l\'autre club ne peut pas supprimer cette équipe : elle est introuvable')]
    public function lautreClubNePeutPasSupprimerLequipe(): void
    {
        if (404 !== $this->deleteStatus) {
            throw new RuntimeException(\sprintf('supprimer l\'équipe d\'un autre club aurait dû être introuvable (404), obtenu %d', $this->deleteStatus));
        }
    }

    #[Given('une occupation posée par le club de démonstration dans l\'un de ses gymnases')]
    public function uneOccupationPoseeParLeClubDeDemonstration(): void
    {
        $this->venueA = $this->seasonVenueOfClubA();
        $free = $this->plageLibre($this->tokenA, $this->venueA, 60, [2, 1, 3, 4, 5, 6, 7]);
        $posed = $this->poseOccupation($this->tokenA, $this->venueA, $free['day'], $free['start'], 60, 'École');
        $id = $posed['json']['id'] ?? null;
        if (201 !== $posed['status'] || !\is_string($id) || '' === $id) {
            throw new RuntimeException(\sprintf('la pose de l\'occupation par le club de démonstration a répondu %d (201 attendu) — %s', $posed['status'], $this->messageDuRefus($posed['json'])));
        }
        $this->occupancyA = $id;

        // Ce que l'autre club voit / peut faire — mesuré une fois, asserté ensuite.
        $list = $this->apiGet(\sprintf('venue_occupancies?venueId=%s&schedulePlanId=%s', $this->venueA, $this->seasonPlanIdFor($this->tokenB)), $this->tokenB);
        $this->occupancyListStatus = $list['status'];
        $this->occupancyVisibleToB = false;
        foreach ($this->members($list['json']) as $o) {
            if (($o['id'] ?? null) === $this->occupancyA) {
                $this->occupancyVisibleToB = true;

                break;
            }
        }

        $this->occupancyReadStatus = $this->apiGet(\sprintf('venue_occupancies/%s', $this->occupancyA), $this->tokenB)['status'];
        $this->occupancyPutStatus = $this->apiPut(\sprintf('venue_occupancies/%s', $this->occupancyA), [
            'venueId' => $this->venueA,
            'dayOfWeek' => $free['day'],
            'startTime' => $free['start'],
            'durationMinutes' => 60,
            'label' => 'Réécrite par un autre club',
        ], $this->tokenB)['status'];
        $this->occupancyDeleteStatus = $this->apiDelete(\sprintf('venue_occupancies/%s', $this->occupancyA), $this->tokenB)['status'];
    }

    #[Then('l\'autre club ne voit pas cette occupation dans la liste de ce gymnase')]
    public function lautreClubNeVoitPasLOccupation(): void
    {
        if (200 !== $this->occupancyListStatus) {
            throw new RuntimeException(\sprintf('la liste des occupations, lue par l\'autre club, a répondu %d (200 attendu)', $this->occupancyListStatus));
        }
        if ($this->occupancyVisibleToB) {
            throw new RuntimeException('l\'autre club voit une occupation qui ne lui appartient pas — fuite d\'isolement');
        }
    }

    #[Then('l\'autre club ne peut ni lire, ni modifier, ni supprimer cette occupation : elle est introuvable')]
    public function lautreClubNeTouchePasLOccupation(): void
    {
        $statuses = ['lire' => $this->occupancyReadStatus, 'modifier' => $this->occupancyPutStatus, 'supprimer' => $this->occupancyDeleteStatus];
        foreach ($statuses as $gesture => $status) {
            if (404 !== $status) {
                throw new RuntimeException(\sprintf('%s l\'occupation d\'un autre club aurait dû être introuvable (404), obtenu %d (jamais 403 : l\'existence ne se révèle pas)', $gesture, $status));
            }
        }

        // L'occupation est intacte, telle que son club la liste.
        $own = $this->apiGet(\sprintf('venue_occupancies/%s', $this->occupancyA), $this->tokenA);
        if (200 !== $own['status'] || 'École' !== ($own['json']['label'] ?? null)) {
            throw new RuntimeException(\sprintf('l\'occupation du club de démonstration n\'est plus intacte après les tentatives de l\'autre club (HTTP %d, motif « %s »)', $own['status'], \is_string($own['json']['label'] ?? null) ? $own['json']['label'] : ''));
        }
    }

    #[Then('/^l\'autre club ne peut ni poser ni déplacer une occupation dans ce gymnase : « (?P<message>.+) »$/u')]
    public function lautreClubNePosePasDansCeGymnase(string $message): void
    {
        $body = ['venueId' => $this->venueA, 'dayOfWeek' => 7, 'startTime' => '08:00', 'durationMinutes' => 60, 'label' => 'Intrusion'];

        $posed = $this->poseOccupation($this->tokenB, $this->venueA, 7, '08:00', 60, 'Intrusion');
        $this->assertUnknownVenue('poser une occupation dans le gymnase d\'un autre club', $posed, $message);

        // Le déplacement part d'une occupation légitime de l'autre club, dans son propre gymnase.
        $venue = $this->apiPost('venues', ['name' => 'Gymnase de l\'autre club', 'source' => 'manual'], $this->tokenB);
        $venueId = $venue['json']['id'] ?? null;
        if (!\in_array($venue['status'], [200, 201], true) || !\is_string($venueId) || '' === $venueId) {
            throw new RuntimeException(\sprintf('la création du gymnase de l\'autre club a répondu %d', $venue['status']));
        }
        $this->venueB = $venueId;
        $own = $this->poseOccupation($this->tokenB, $this->venueB, 7, '08:00', 60, 'Mairie');
        $ownId = $own['json']['id'] ?? null;
        if (201 !== $own['status'] || !\is_string($ownId) || '' === $ownId) {
            throw new RuntimeException(\sprintf('la pose d\'une occupation par l\'autre club dans son propre gymnase a répondu %d (201 attendu) — %s', $own['status'], $this->messageDuRefus($own['json'])));
        }
        $this->occupancyB = $ownId;

        $moved = $this->apiPut(\sprintf('venue_occupancies/%s', $this->occupancyB), $body, $this->tokenB);
        $this->assertUnknownVenue('déplacer une occupation dans le gymnase d\'un autre club', $moved, $message);
    }

    /**
     * L'autre club crée une règle vers la cible interdite, ou corrige vers elle une règle qui visait son propre objet de
     * même portée (semé dans sa saison en cours). « Sa saison passée » : une saison archivée de l'autre club, semée
     * avec une équipe, que la requête (saison en cours) ne connaît pas.
     */
    #[When('/^l\'autre club (?P<geste>crée|corrige) une règle visant (?:l\'|le |son )(?P<objet>équipe|coach|gymnase) (?P<origine>du club de démonstration|de la saison passée)$/u')]
    public function lautreClubVisePourUneRegle(string $geste, string $objet, string $origine): void
    {
        $scope = ['équipe' => 'TEAM', 'coach' => 'COACH', 'gymnase' => 'FACILITY'][$objet];
        $this->ruleTarget = 'du club de démonstration' === $origine
            ? $this->objectOfClub($scope, $this->clubIdA)
            : $this->seedPastSeasonTeamOfB();

        if ('crée' === $geste) {
            $this->ruleResponse = $this->apiPost('constraints', $this->ruleOf($scope, $this->ruleTarget), $this->tokenB);

            return;
        }

        $own = $this->apiPost('constraints', $this->ruleOf($scope, $this->seedOwnObjectOfB($scope)), $this->tokenB);
        $ruleId = $own['json']['id'] ?? null;
        if (201 !== $own['status'] || !\is_string($ruleId) || '' === $ruleId) {
            throw new RuntimeException(\sprintf('la règle de l\'autre club vers son propre objet a répondu %d (201 attendu) — %s', $own['status'], $this->messageDuRefus($own['json'])));
        }
        $this->ruleResponse = $this->apiPut(\sprintf('constraints/%s', $ruleId), $this->ruleOf($scope, $this->ruleTarget), $this->tokenB);
    }

    #[Then('/^la règle est refusée : « (?P<message>.+) »$/u')]
    public function laRegleEstRefusee(string $message): void
    {
        $this->assertUnknownVenue('viser cette cible par une règle', $this->ruleResponse, $message);
    }

    #[Then('aucune règle de l\'autre club ne vise cette cible')]
    public function aucuneRegleNeViseCetteCible(): void
    {
        $count = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM "constraint" WHERE club_id=\'%s\' AND scope_target_id=\'%s\'', $this->clubIdB, $this->ruleTarget), admin: true);
        if ('0' !== $count) {
            throw new RuntimeException(\sprintf('%s règle(s) de l\'autre club visent la cible refusée — écrite à la création ou déplacée à la correction', $count));
        }
    }

    #[Given('le club de démonstration et l\'un de ses membres sans rôle de gestion')]
    public function leClubEtUnMembreSimple(): void
    {
        $this->tokenA = $this->mintToken(self::USER_EMAIL);
        $me = $this->apiGet('me', $this->tokenA);
        $club = $me['json']['club'] ?? null;
        $clubId = \is_array($club) ? ($club['id'] ?? null) : null;
        if (!\is_string($clubId) || '' === $clubId) {
            throw new RuntimeException('aucun club pour le gestionnaire de démonstration — la base est-elle seedée ?');
        }
        $this->clubIdA = $clubId;

        $this->memberUserId = $this->uuid();
        $email = 'membre-simple-' . substr(md5(uniqid('', true)), 0, 8) . '@fonctionnel.test';
        $this->insertUser($this->memberUserId, $email);
        $this->insertMembership($this->memberUserId, $this->clubIdA, 'member');
        $this->memberToken = $this->mintToken($email);
    }

    /**
     * Chaque geste d'écriture du gestionnaire, tenté par un membre simple : refusé 403 ET avec son
     * MESSAGE (un 403 sans le bon motif pourrait venir d'ailleurs — un crédit épuisé, une garde de
     * démonstration). Les gestes qui visent un planning, une séance, une collecte, une équipe, une
     * saison, une adhésion ou une invitation portent un identifiant inconnu : le contrôle central
     * passe AVANT toute lecture (un Membre reçoit 403, jamais le 404 de la ligne absente), et s'il
     * tombait, la réponse serait un 404, jamais une écriture sur le club de démonstration partagé. Le
     * placement vise un week-end passé (rien à placer) pour la même raison.
     */
    #[Then('/^chacun de ces gestes lui est refusé \\(403\\), avec ce message :$/u')]
    public function chacunDeCesGestesLuiEstRefuse(TableNode $table): void
    {
        $failures = [];
        foreach ($table->getColumnsHash() as $row) {
            $response = $this->memberAttempts($row['geste']);
            $served = $this->refusalText($response['json']);
            if (403 !== $response['status'] || $served !== $row['message']) {
                $failures[] = \sprintf('« %s » : %d « %s » (attendu 403 « %s »)', $row['geste'], $response['status'], $served, $row['message']);
            }
        }
        if ([] !== $failures) {
            throw new RuntimeException("un membre sans rôle de gestion n'est pas refusé comme attendu :\n" . implode("\n", $failures));
        }
    }

    /**
     * Retire tout ce qui a été semé/créé — quoi qu'il arrive (succès, échec, exception) :
     * l'équipe du club A, le membre simple (adhésion puis compte), le second club (adhésion,
     * saison, club, puis compte du gestionnaire).
     */
    #[AfterScenario]
    public function nettoyer(): void
    {
        if ('' !== $this->teamA && '' !== $this->tokenA) {
            $this->apiDeleteConfirmed('teams', $this->teamA, $this->tokenA);
        }

        // Occupations : celle de l'autre club par son propre jeton, puis toutes celles posées par le
        // scénario (une occupation déjà partie répond 404, sans erreur), puis le gymnase de l'autre club.
        if ('' !== $this->occupancyB) {
            $this->apiDelete(\sprintf('venue_occupancies/%s', $this->occupancyB), $this->tokenB);
        }
        $this->retireOccupationsPosees($this->tokenA);
        if ('' !== $this->venueB) {
            $this->apiDeleteConfirmed('venues', $this->venueB, $this->tokenB);
            $this->dbalExec(\sprintf('DELETE FROM venue WHERE id=\'%s\'', $this->venueB), admin: true);
        }
        if ('' !== $this->clubIdB) {
            $this->dbalExec(\sprintf('DELETE FROM audit_log WHERE club_id=\'%s\'', $this->clubIdB), admin: true);
        }

        if ('' !== $this->memberUserId) {
            $this->dbalExec(\sprintf('DELETE FROM club_user WHERE user_id=\'%s\'', $this->memberUserId), admin: true);
            $this->dbalExec(\sprintf('DELETE FROM app_user WHERE id=\'%s\'', $this->memberUserId), admin: true);
        }

        if ('' !== $this->clubIdB) {
            // Règles de planning et objets semés de l'autre club (Restes A1), avant sa saison.
            // Lignes de plan d'abord : elles tiennent l'équipe et le gymnase par clé étrangère.
            foreach (['"constraint"', 'plan_team', 'plan_venue', 'team', 'coach', 'venue'] as $table) {
                $this->dbalExec(\sprintf('DELETE FROM %s WHERE club_id=\'%s\'', $table, $this->clubIdB), admin: true);
            }
            $this->dbalExec(\sprintf('DELETE FROM club_user WHERE club_id=\'%s\'', $this->clubIdB), admin: true);
            $this->dbalExec(\sprintf('DELETE FROM season WHERE club_id=\'%s\'', $this->clubIdB), admin: true);
            $this->dbalExec(\sprintf('DELETE FROM club WHERE id=\'%s\'', $this->clubIdB), admin: true);
        }
        if ('' !== $this->userIdB) {
            $this->dbalExec(\sprintf('DELETE FROM app_user WHERE id=\'%s\'', $this->userIdB), admin: true);
        }
    }

    private function seedSecondClub(): void
    {
        $this->clubIdB = $this->uuid();
        $this->seasonIdB = $this->uuid();
        $this->userIdB = $this->uuid();
        $suffix = substr(md5(uniqid('', true)), 0, 8);
        $slug = 'autre-club-fonctionnel-' . $suffix;
        $email = 'autre-club-' . $suffix . '@fonctionnel.test';

        $this->dbalExec(
            \sprintf(
                'INSERT INTO club (id, created_at, updated_at, name, slug, generation_count_season, timezone, locale, onboarding_completed)'
                . ' VALUES (\'%s\', now(), now(), \'Autre club (fonctionnel)\', \'%s\', 0, \'Europe/Paris\', \'fr\', true)',
                $this->clubIdB,
                $slug,
            ),
            admin: true,
        );
        // Saison courante active : le résolveur de saison la sélectionne pour les lectures de B.
        $seasonStart = date('Y-m-d', (int) strtotime('-40 days'));
        $seasonEnd = date('Y-m-d', (int) strtotime('+300 days'));
        $this->dbalExec(
            \sprintf(
                'INSERT INTO season (id, created_at, updated_at, club_id, name, start_date, end_date, status, transition_data)'
                . ' VALUES (\'%s\', now(), now(), \'%s\', \'Saison fonctionnelle\', \'%s\', \'%s\', \'active\', \'{}\')',
                $this->seasonIdB,
                $this->clubIdB,
                $seasonStart,
                $seasonEnd,
            ),
            admin: true,
        );
        // Une saison naît avec son plan de saison (lot 4) : le socle de l'autre club se lit sur lui.
        $this->dbalExec(
            \sprintf(
                'INSERT INTO schedule_plan (id, version, created_at, updated_at, club_id, season_id, type, name, start_date, end_date, last_version_number)'
                . ' VALUES (gen_random_uuid(), 1, now(), now(), \'%s\', \'%s\', \'SEASON\', \'Planning de la saison fonctionnelle\', \'%s\', \'%s\', 0)',
                $this->clubIdB,
                $this->seasonIdB,
                $seasonStart,
                $seasonEnd,
            ),
            admin: true,
        );
        $this->insertUser($this->userIdB, $email);
        $this->insertMembership($this->userIdB, $this->clubIdB, 'admin');
        $this->tokenB = $this->mintToken($email);
    }

    /**
     * Une règle de la portée, la plus simple que le solveur lise, vers la cible donnée.
     *
     * @return array<string, mixed>
     */
    private function ruleOf(string $scope, string $target): array
    {
        return ['name' => 'Règle visant une cible (fonctionnel)', 'scope' => $scope, 'scopeTargetId' => $target, 'isActive' => true] + match ($scope) {
            'TEAM' => ['family' => 'TIME', 'ruleType' => 'HARD', 'config' => ['minStartTime' => '20:00']],
            'COACH' => ['family' => 'COACH_AVAILABILITY', 'ruleType' => 'HARD', 'config' => ['unavailableDays' => [5]]],
            default => ['family' => 'FACILITY', 'ruleType' => 'PREFERRED', 'config' => ['minAtVenueCount' => 1]],
        };
    }

    /** Une équipe, un coach ou un gymnase du club donné, lu en base. */
    private function objectOfClub(string $scope, string $clubId): string
    {
        $table = ['TEAM' => 'team', 'COACH' => 'coach', 'FACILITY' => 'venue'][$scope];
        $id = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM %s WHERE club_id=\'%s\' ORDER BY id LIMIT 1', $table, $clubId), admin: true);
        if (1 !== preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            throw new RuntimeException(\sprintf('aucune ligne %s pour le club de démonstration — la base est-elle seedée ?', $table));
        }

        return $id;
    }

    /** L'équipe, le coach ou le gymnase de l'autre club, semé dans sa saison en cours. */
    private function seedOwnObjectOfB(string $scope): string
    {
        return $this->seedObjectOfB($scope, $this->seasonIdB);
    }

    /** Une saison archivée de l'autre club, finie avant sa saison en cours, et son équipe. */
    private function seedPastSeasonTeamOfB(): string
    {
        $pastSeasonId = $this->uuid();
        $this->dbalExec(
            \sprintf(
                'INSERT INTO season (id, created_at, updated_at, club_id, name, start_date, end_date, status, transition_data)'
                . ' VALUES (\'%s\', now(), now(), \'%s\', \'Saison passée fonctionnelle\', \'%s\', \'%s\', \'archived\', \'{}\')',
                $pastSeasonId,
                $this->clubIdB,
                date('Y-m-d', (int) strtotime('-405 days')),
                date('Y-m-d', (int) strtotime('-45 days')),
            ),
            admin: true,
        );

        return $this->seedObjectOfB('TEAM', $pastSeasonId);
    }

    private function seedObjectOfB(string $scope, string $seasonId): string
    {
        $id = $this->uuid();
        $sql = match ($scope) {
            'TEAM' => \sprintf(
                'INSERT INTO team (id, created_at, updated_at, club_id, season_id, name, is_active, priority_tier_id, sport_category_id)'
                . ' VALUES (\'%s\', now(), now(), \'%s\', \'%s\', \'Équipe de l\'\'autre club\', true, 1, (SELECT sport_category_id FROM team WHERE club_id=\'%s\' LIMIT 1))',
                $id,
                $this->clubIdB,
                $seasonId,
                $this->clubIdA,
            ),
            'COACH' => \sprintf(
                'INSERT INTO coach (id, created_at, updated_at, club_id, season_id, first_name, last_name, is_active, is_employee)'
                . ' VALUES (\'%s\', now(), now(), \'%s\', \'%s\', \'Anna\', \'Autreclub\', true, false)',
                $id,
                $this->clubIdB,
                $seasonId,
            ),
            default => \sprintf(
                'INSERT INTO venue (id, created_at, updated_at, club_id, season_id, name, is_active, source)'
                . ' VALUES (\'%s\', now(), now(), \'%s\', \'%s\', \'Gymnase de l\'\'autre club\', true, \'manual\')',
                $id,
                $this->clubIdB,
                $seasonId,
            ),
        };
        $this->dbalExec($sql, admin: true);

        return $id;
    }

    /** Un gymnase de la saison du club de démonstration qui porte des créneaux de saison (pointage). */
    private function seasonVenueOfClubA(): string
    {
        $venue = $this->dbalScalar(
            \sprintf(
                'SELECT s.venue_id AS behatval FROM venue_training_slot s'
                . ' JOIN schedule_plan p ON p.club_id = s.club_id AND p.season_id = s.season_id AND p.type = \'SEASON\''
                . ' WHERE s.club_id = \'%s\' AND s.schedule_plan_id IN (SELECT id FROM schedule_plan WHERE type = \'SEASON\') ORDER BY s.venue_id LIMIT 1',
                $this->clubIdA,
            ),
            admin: true,
        );
        if (1 !== preg_match('/^[0-9a-f-]{36}$/i', $venue)) {
            throw new RuntimeException('aucun gymnase de saison avec des créneaux pour le club de démonstration — la base est-elle seedée ?');
        }

        return $venue;
    }

    /**
     * @param array{status: int, json: array<mixed>} $response
     */
    private function assertUnknownVenue(string $gesture, array $response, string $message): void
    {
        if (422 !== $response['status']) {
            throw new RuntimeException(\sprintf('%s aurait dû être refusé (422), obtenu %d', $gesture, $response['status']));
        }
        $served = $this->messageDuRefus($response['json']);
        if ($served !== $message) {
            throw new RuntimeException(\sprintf('%s est refusé avec « %s » (attendu « %s »)', $gesture, $served, $message));
        }
    }

    private function insertUser(string $userId, string $email): void
    {
        $this->dbalExec(
            \sprintf(
                'INSERT INTO app_user (id, created_at, updated_at, email, password_hash, first_name, last_name)'
                . ' VALUES (\'%s\', now(), now(), \'%s\', \'$2y$13$abcdefghijklmnopqrstuv\', \'Fonc\', \'Tionnel\')',
                $userId,
                $email,
            ),
            admin: true,
        );
    }

    private function insertMembership(string $userId, string $clubId, string $role): void
    {
        $this->dbalExec(
            \sprintf(
                'INSERT INTO club_user (id, created_at, updated_at, club_id, user_id, role, joined_at, is_active)'
                . ' VALUES (\'%s\', now(), now(), \'%s\', \'%s\', \'%s\', now(), true)',
                $this->uuid(),
                $clubId,
                $userId,
                $role,
            ),
            admin: true,
        );
    }

    /**
     * @param array<mixed> $json
     *
     * @return list<array<string, mixed>>
     */
    private function members(array $json): array
    {
        $members = $json['member'] ?? $json;

        return array_values(array_filter(\is_array($members) ? $members : [], 'is_array'));
    }

    /** @return array{status: int, json: array<mixed>} */
    private function memberAttempts(string $gesture): array
    {
        $unknown = $this->uuid();

        return match ($gesture) {
            'créer une équipe' => $this->apiPost('teams', ['name' => 'Écriture interdite', 'sportCategoryId' => $this->memberReadableCategory(), 'priorityTierId' => 1, 'sessionsPerWeek' => 1], $this->memberToken),
            'poser une occupation dans un gymnase du club' => $this->memberPosesOccupation(),
            'générer un planning' => $this->apiPost(\sprintf('schedules/%s/generate', $unknown), [], $this->memberToken),
            'régénérer un planning' => $this->apiPost(\sprintf('schedules/%s/regenerate', $unknown), [], $this->memberToken),
            'combler un planning de période' => $this->apiPost(\sprintf('schedules/%s/fill', $unknown), [], $this->memberToken),
            'valider un planning' => $this->apiPost(\sprintf('schedules/%s/validate', $unknown), [], $this->memberToken),
            'retravailler un planning' => $this->apiPost(\sprintf('schedules/%s/rework', $unknown), [], $this->memberToken),
            'verrouiller une séance' => $this->apiPost(\sprintf('schedule-slots/%s/manual-edit/lock', $unknown), ['lockLevel' => 'HARD'], $this->memberToken),
            'placer les matchs' => $this->apiPost('fixtures/place', ['from' => '2020-01-04', 'to' => '2020-01-05'], $this->memberToken),
            'importer les rencontres' => $this->apiPost('fixtures/import', [], $this->memberToken),
            'importer des équipes' => $this->apiPost(\sprintf('clubs/%s/import-teams', $this->clubIdA), [], $this->memberToken),
            'modifier une équipe' => $this->apiPut(\sprintf('teams/%s', $unknown), ['name' => 'Écriture interdite'], $this->memberToken),
            'préparer la saison suivante' => $this->apiPost(\sprintf('seasons/%s/transition', $unknown), [], $this->memberToken),
            'désactiver un membre' => $this->apiPost(\sprintf('memberships/%s/deactivate', $unknown), [], $this->memberToken),
            'révoquer une invitation' => $this->apiDelete(\sprintf('invitations/%s', $unknown), $this->memberToken),
            'exporter les données du club' => $this->apiGet('club/export', $this->memberToken),
            'envoyer les conflits aux coachs' => $this->apiPost('fixtures/conflicts/mail-coaches', [], $this->memberToken),
            'lancer une collecte de doléances' => $this->apiPost(\sprintf('coach_wish_campaigns/%s/send-links', $unknown), [], $this->memberToken),
            'régler l\'horloge simulée' => $this->apiPost('club/clock', ['date' => '2027-01-04'], $this->memberToken),
            default => throw new RuntimeException(\sprintf('geste « %s » inconnu du scénario', $gesture)),
        };
    }

    /** Corps VALIDE (catégorie réelle) : c'est le refus de rôle qu'on prouve, pas un 422 de forme. */
    private function memberReadableCategory(): string
    {
        $categories = $this->apiGet('sport_categories', $this->memberToken);
        $category = $this->members($categories['json'])[0]['id'] ?? null;
        if (!\is_string($category) || '' === $category) {
            throw new RuntimeException('aucune catégorie sportive lisible par le membre');
        }

        return $category;
    }

    /**
     * Corps VALIDE sur une plage libre (un membre lit tout) : c'est le refus de rôle qu'on prouve,
     * pas un 422 de forme ni de chevauchement.
     *
     * @return array{status: int, json: array<mixed>}
     */
    private function memberPosesOccupation(): array
    {
        $venue = $this->seasonVenueOfClubA();
        $free = $this->plageLibre($this->memberToken, $venue, 60, [2, 1, 3, 4, 5, 6, 7]);

        return $this->poseOccupation($this->memberToken, $venue, $free['day'], $free['start'], 60, 'Écriture interdite');
    }

    /**
     * Le motif d'un refus, où que la route le range : violations (API Platform), `detail`
     * (exception HTTP) ou `error` (réponse JSON écrite par le contrôleur).
     *
     * @param array<mixed> $json
     */
    private function refusalText(array $json): string
    {
        $text = $this->messageDuRefus($json);
        if ('' !== $text) {
            return $text;
        }

        return \is_string($json['error'] ?? null) ? $json['error'] : '';
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
