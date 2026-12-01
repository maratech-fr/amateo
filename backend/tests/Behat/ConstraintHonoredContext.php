<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * Une contrainte saisie est honorée par le solveur — ou l'impossible est nommé (axe
 * constraint semantics), sur la stack qui tourne (rail asynchrone réel : Messenger → worker →
 * moteur → import).
 *
 * Deux promesses, éprouvées en HTTP contre le VRAI moteur (deux générations, ~30 s chacune) :
 *   - une contrainte d'ÉQUIPE « pas avant 20h30 » (TIME/HARD, `minStartTime`) → génération
 *     COMPLETED et AUCUNE séance de l'équipe placée avant 20h30 ;
 *   - une contrainte IMPOSSIBLE pour la même équipe (fenêtre horaire qu'aucun créneau ne satisfait,
 *     alors que ses séances sont un plancher dur) → génération FAILED avec un diagnostic nommé,
 *     jamais un planning bricolé.
 *
 * Sur le club de démonstration : on ROUVRE le socle le temps du scénario (générer une version de
 * saison l'exige), on ajoute la contrainte, on génère, puis on RETIRE la contrainte et on RESTAURE
 * le pointeur — quoi qu'il arrive.
 *
 * Lot 6, PR 4 (ligne 18 du plan) : sur le petit club de {@see SmallClubFixtureTrait} (palier 60 s), une équipe décochée
 * du planning de saison sort de la demande avec sa passerelle, et la règle obligatoire d'une autre équipe part et reste
 * honorée par le solveur. Lecture : pointage SQL de la version générée et de sa demande figée (`snapshot_data`).
 */
final class ConstraintHonoredContext extends BaseContext
{
    use PlanCheckboxTrait;
    use SmallClubFixtureTrait;

    private const string USER_EMAIL = 'dev-bccl@amateo.local';

    private const string TEAM_NAME = 'SM1';

    private const int POLL_INTERVAL_SECONDS = 1;

    private const int TIMEOUT_SECONDS = 650;

    /** La règle « SM1 pas avant 20:30 » du petit club. */
    private string $smallClubRuleId = '';

    /** La dernière version de saison générée du petit club. */
    private string $smallClubVersionId = '';

    private string $token = '';

    private string $clubId = '';

    private string $teamId = '';

    /** Version que le socle pointait à l'entrée (à restaurer). */
    private string $chosenAtEntry = '';

    private string $constraintId = '';

    private string $blockId = '';

    /** @var list<string> Équipes jetables du bloc impossible (à retirer). */
    private array $disposableTeams = [];

    private string $scheduleId = '';

    private string $finalStatus = '';

    /** @var list<string> */
    private array $disposableCoaches = [];

    /** @var list<string> */
    private array $disposableLinks = [];

    /** @var list<string> */
    private array $disposableConstraints = [];

    /** @var array{status?: int, json?: array<mixed>} */
    private array $refusal = [];

    #[Given('le club de démonstration, connecté, dont le planning de saison est rouvert')]
    public function leClubRouvert(): void
    {
        $this->token = $this->mintToken(self::USER_EMAIL);

        $me = $this->apiGet('me', $this->token);
        $club = $me['json']['club'] ?? null;
        $clubId = \is_array($club) ? ($club['id'] ?? null) : null;
        if (!\is_string($clubId) || '' === $clubId) {
            throw new RuntimeException('aucun club pour le gestionnaire de démonstration — la base est-elle seedée ?');
        }
        $this->clubId = $clubId;

        $this->teamId = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM team WHERE club_id=\'%s\' AND name=\'%s\' LIMIT 1', $this->clubId, self::TEAM_NAME),
            admin: true,
        );
        if (1 !== preg_match('/^[0-9a-f-]{36}$/i', $this->teamId)) {
            throw new RuntimeException(\sprintf('équipe « %s » introuvable — la base est-elle seedée ?', self::TEAM_NAME));
        }

        // Générer une version de saison exige que le socle NE soit PAS en vigueur (on rouvre l'espace
        // de travail). On dépointe le temps du scénario, restauré en fin (comme SeasonGenerationContext).
        $this->chosenAtEntry = $this->dbalScalar(
            \sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->clubId),
            admin: true,
        );
        if ('' !== $this->chosenAtEntry) {
            $this->pointSocleTo('');
        }
    }

    #[Given('un entraînement mutualisé qu\'aucun créneau ne peut accueillir')]
    public function unEntrainementMutualiseImpossible(): void
    {
        // Une séance d'ÉQUIPE seule est un plancher que le solveur peut rabaisser (cap de palier) ;
        // une séance de BLOC de mutualisation, elle, est un placement DUR — le moteur sort INFEASIBLE
        // si le bloc ne tient nulle part (engine/tests/semantic/test_shared_block_semantics.py). On
        // forge donc un entraînement mutualisé JETABLE (deux équipes neuves, sans réservation, pour
        // ne rien changer aux équipes réelles du club), puis on ferme sa fenêtre : aucun créneau
        // n'ouvre après 23h30 → le bloc ne tient nulle part → génération vouée à l'échec.
        $categories = $this->apiGet('sport_categories', $this->token);
        $category = $this->members($categories['json'])[0]['id'] ?? null;
        if (!\is_string($category) || '' === $category) {
            throw new RuntimeException('aucune catégorie sportive pour bâtir une équipe jetable');
        }

        foreach (['Bloc Impossible A', 'Bloc Impossible B'] as $name) {
            $team = $this->apiPost('teams', ['name' => $name, 'sportCategoryId' => $category, 'priorityTierId' => 1, 'sessionsPerWeek' => 1], $this->token);
            if (!\in_array($team['status'], [200, 201], true)) {
                throw new RuntimeException(\sprintf('création d\'une équipe jetable refusée (HTTP %d)', $team['status']));
            }
            $this->disposableTeams[] = $this->stringField($team['json'], 'id');
        }

        $block = $this->apiPost('shared_training_blocks', [
            'teamIds' => $this->disposableTeams,
            'commonSessions' => 1,
            'schedulePlanId' => $this->seasonPlanIdFor($this->token),
        ], $this->token);
        if (!\in_array($block['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création de l\'entraînement mutualisé refusée (HTTP %d)', $block['status']));
        }
        $this->blockId = $this->stringField($block['json'], 'id');

        // Fenêtre impossible sur un membre du bloc : le bloc co-place ce membre, donc sa case commune
        // devrait ouvrir après 23h30 — or aucun créneau du club ne le fait.
        $this->createTeamTimeConstraint('Bloc impossible après 23h30 (fonctionnel)', ['minStartTime' => '23:30'], $this->disposableTeams[0]);
    }

    #[When('je génère le planning de saison')]
    public function jeGenereLePlanning(): void
    {
        $created = $this->apiPost('schedules', ['name' => 'Planning contrainte ' . date('Y-m-d_H:i:s'), 'status' => 'DRAFT'], $this->token);
        if (!\in_array($created['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création du planning refusée (HTTP %d)', $created['status']));
        }
        $this->scheduleId = $this->stringField($created['json'], 'id');

        $launched = $this->apiPost(\sprintf('schedules/%s/generate', $this->scheduleId), [], $this->token);
        if (!\in_array($launched['status'], [200, 202], true)) {
            throw new RuntimeException(\sprintf('déclenchement de la génération refusé (HTTP %d)', $launched['status']));
        }

        $this->finalStatus = $this->pollUntilTerminal($this->scheduleId);
    }

    #[Then('la génération échoue avec un diagnostic nommé, sans planning produit')]
    public function laGenerationEchoue(): void
    {
        if ('FAILED' !== $this->finalStatus) {
            throw new RuntimeException(\sprintf('la génération aurait dû échouer (FAILED), obtenu « %s »', $this->finalStatus));
        }

        // Un diagnostic NOMMÉ (type non vide) accompagne l'échec.
        $namedDiagnostics = (int) $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM schedule_diagnostic WHERE schedule_id=\'%s\' AND type <> \'\'', $this->scheduleId),
            admin: true,
        );
        if ($namedDiagnostics < 1) {
            throw new RuntimeException('la génération échouée n\'a produit aucun diagnostic nommé');
        }

        // Aucun planning bricolé : la version échouée n'est pas devenue le socle.
        $chosen = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' AND chosen_schedule_id=\'%s\'', $this->clubId, $this->scheduleId),
            admin: true,
        );
        if ('0' !== $chosen) {
            throw new RuntimeException('une génération échouée ne doit jamais devenir le planning de saison');
        }
    }

    #[Given('un entraînement mutualisé dont aucun coach n\'est jamais disponible')]
    public function unEntrainementMutualiseSansCoach(): void
    {
        $category = $this->members($this->apiGet('sport_categories', $this->token)['json'])[0]['id'] ?? null;
        if (!\is_string($category) || '' === $category) {
            throw new RuntimeException('aucune catégorie sportive pour bâtir une équipe jetable');
        }

        foreach (['Bloc Sans Coach A', 'Bloc Sans Coach B'] as $name) {
            $team = $this->apiPost('teams', ['name' => $name, 'sportCategoryId' => $category, 'priorityTierId' => 1, 'sessionsPerWeek' => 1], $this->token);
            $teamId = $this->stringField($team['json'], 'id');
            $this->disposableTeams[] = $teamId;

            $coach = $this->apiPost('coaches', ['firstName' => $name, 'lastName' => 'Jetable'], $this->token);
            $coachId = $this->stringField($coach['json'], 'id');
            $this->disposableCoaches[] = $coachId;
            $link = $this->apiPost('team_coaches', ['teamId' => $teamId, 'coachId' => $coachId, 'role' => 'MAIN'], $this->token);
            $this->disposableLinks[] = $this->stringField($link['json'], 'id');

            $off = $this->apiPost('constraints', [
                'name' => 'Jamais disponible (fonctionnel)',
                'scope' => 'COACH',
                'scopeTargetId' => $coachId,
                'family' => 'COACH_AVAILABILITY',
                'ruleType' => 'HARD',
                'config' => ['unavailableDays' => [1, 2, 3, 4, 5, 6, 7]],
                'isActive' => true,
            ], $this->token);
            $this->disposableConstraints[] = $this->stringField($off['json'], 'id');
        }

        $block = $this->apiPost('shared_training_blocks', ['teamIds' => $this->disposableTeams, 'commonSessions' => 1, 'schedulePlanId' => $this->seasonPlanIdFor($this->token)], $this->token);
        $this->blockId = $this->stringField($block['json'], 'id');
    }

    #[When('je tente de générer le planning de saison')]
    public function jeTenteDeGenerer(): void
    {
        $created = $this->apiPost('schedules', ['name' => 'Planning refusé ' . date('Y-m-d_H:i:s'), 'status' => 'DRAFT'], $this->token);
        $this->scheduleId = $this->stringField($created['json'], 'id');
        $this->refusal = $this->apiPost(\sprintf('schedules/%s/generate', $this->scheduleId), [], $this->token);
    }

    #[Then('la génération est refusée sans partir au moteur, et le motif nomme le groupe')]
    public function laGenerationEstRefusee(): void
    {
        $status = $this->refusal['status'] ?? 0;
        if (422 !== $status) {
            throw new RuntimeException(\sprintf('le guichet aurait dû refuser (422), obtenu HTTP %d', $status));
        }
        $error = (string) ($this->refusal['json']['error'] ?? '');
        if (true !== ($this->refusal['json']['blocker'] ?? null) || !str_contains($error, 'Bloc Sans Coach A') || !str_contains($error, 'Bloc Sans Coach B')) {
            throw new RuntimeException(\sprintf('le refus doit nommer le groupe : « %s »', $error));
        }

        $status = $this->stringField($this->apiGet(\sprintf('schedules/%s', $this->scheduleId), $this->token)['json'], 'status');
        if ('DRAFT' !== $status) {
            throw new RuntimeException(\sprintf('rien ne devait partir au moteur : statut « %s »', $status));
        }
    }

    /**
     * Retire la contrainte et restaure le pointeur du socle — quoi qu'il arrive (succès, échec,
     * exception). La version générée reste (espace de travail), comme dans SeasonGenerationContext.
     */
    #[Given('un petit club dont le planning de saison est en vigueur')]
    public function unPetitClubDontLePlanningDeSaisonEstEnVigueur(): void
    {
        $this->buildSmallClub();
        $this->generateAndValidateSmallClubSocle();
    }

    #[Given('/^« SM1 pas avant 20:30 », obligatoire, et une passerelle entre « (?P<team>[^»]+) » et « (?P<partner>[^»]+) »$/u')]
    public function uneRegleObligatoireEtUnePasserelle(string $team, string $partner): void
    {
        $this->smallClubRuleId = $this->smallClubStringField($this->apiPost('constraints', [
            'name' => 'SM1 pas avant 20:30', 'scope' => 'TEAM', 'scopeTargetId' => $this->smallClubTeamIds['SM1'],
            'family' => 'TIME', 'ruleType' => 'HARD', 'config' => ['minStartTime' => '20:30'], 'isActive' => true,
        ], $this->smallClubToken)['json'], 'id');
        $this->smallClubStringField($this->apiPost('team_links', [
            'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken), 'teamAId' => $this->smallClubTeamIds[$team], 'teamBId' => $this->smallClubTeamIds[$partner],
            'linkType' => 'NOT_SIMULTANEOUS', 'trainingIntensity' => 'PREFERRED',
        ], $this->smallClubToken)['json'], 'id');
    }

    /** Le geste de la case, dans le Wizard du planning de saison. */
    #[Given('/^je décoche « (?P<team>[^»]+) » du planning de saison$/u')]
    public function jeDecocheLEquipeDuPlanningDeSaison(string $team): void
    {
        $plan = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\'', $this->smallClubId), admin: true);
        $this->checkInPlan($plan, 'team', $this->smallClubTeamIds[$team], false, $this->smallClubToken);
    }

    #[When('je génère le planning de saison du petit club')]
    public function jeGenereLePlanningDeSaisonDuPetitClub(): void
    {
        $this->smallClubVersionId = $this->generateSmallClubSeason();
    }

    /** La règle part avec la demande, et le solveur l'honore : SM1 a des séances, aucune avant 20:30. */
    #[Then('/^aucune séance de « SM1 » ne commence avant 20:30$/u')]
    public function aucuneSeanceDeSm1AvantVingtHeuresTrente(): void
    {
        $sent = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM schedule s, jsonb_array_elements(s.snapshot_data::jsonb->\'constraints\') c WHERE s.id=\'%s\' AND c->>\'id\'=\'%s\'', $this->smallClubVersionId, $this->smallClubRuleId),
            admin: true,
        );
        if ('1' !== $sent) {
            throw new RuntimeException('la règle « SM1 pas avant 20:30 » devrait partir au moteur avec la demande');
        }
        $counts = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) || \'|\' || COUNT(*) FILTER (WHERE start_time < \'20:30\') AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'', $this->smallClubVersionId, $this->smallClubTeamIds['SM1']),
            admin: true,
        );
        [$total, $early] = explode('|', $counts) + [1 => ''];
        if ('0' === $total) {
            throw new RuntimeException('SM1 n\'a aucune séance : « aucune avant 20:30 » ne prouverait rien');
        }
        if ('0' !== $early) {
            throw new RuntimeException(\sprintf('%s séance(s) de SM1 commencent avant 20:30 : la règle n\'est pas honorée', $early));
        }
    }

    #[Then('/^« (?P<team>[^»]+) » ne part pas au moteur, ni sa passerelle$/u')]
    public function lEquipeNePartPasAuMoteur(string $team): void
    {
        $teamId = $this->smallClubTeamIds[$team];
        $traces = $this->dbalScalar(
            \sprintf(
                'SELECT (SELECT COUNT(*) FROM jsonb_array_elements(s.snapshot_data::jsonb->\'teams\') t WHERE t->>\'id\'=\'%s\') || \'|\''
                . ' || (SELECT COUNT(*) FROM jsonb_array_elements(s.snapshot_data::jsonb->\'teamLinks\') l WHERE l->>\'teamAId\'=\'%s\' OR l->>\'teamBId\'=\'%s\') || \'|\''
                . ' || (SELECT COUNT(*) FROM schedule_slot_template WHERE schedule_id=s.id AND team_id=\'%s\') AS behatval FROM schedule s WHERE s.id=\'%s\'',
                $teamId,
                $teamId,
                $teamId,
                $teamId,
                $this->smallClubVersionId,
            ),
            admin: true,
        );
        if ('0|0|0' !== $traces) {
            throw new RuntimeException(\sprintf('décochée, %s ne devrait partir au moteur ni elle, ni sa passerelle, ni recevoir de séance ; équipe|passerelle|séances : %s', $team, $traces));
        }
    }

    #[AfterScenario]
    public function nettoyerLePetitClub(): void
    {
        $this->teardownSmallClub();
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        if ('' === $this->token) {
            return;
        }

        if ('' !== $this->constraintId) {
            $this->apiDelete(\sprintf('constraints/%s', $this->constraintId), $this->token);
        }
        if ('' !== $this->blockId) {
            $this->apiDelete(\sprintf('shared_training_blocks/%s', $this->blockId), $this->token);
        }
        foreach ($this->disposableConstraints as $id) {
            $this->apiDelete(\sprintf('constraints/%s', $id), $this->token);
        }
        foreach ($this->disposableLinks as $id) {
            $this->apiDelete(\sprintf('team_coaches/%s', $id), $this->token);
        }
        foreach ($this->disposableCoaches as $id) {
            $this->apiDeleteConfirmed('coaches', $id, $this->token);
        }
        foreach ($this->disposableTeams as $teamId) {
            $this->apiDeleteConfirmed('teams', $teamId, $this->token);
        }

        if ('' !== $this->clubId && '' !== $this->chosenAtEntry) {
            $target = '1' === $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule WHERE id=\'%s\'', $this->chosenAtEntry), admin: true)
                ? $this->chosenAtEntry
                : $this->dbalScalar(\sprintf('SELECT s.id AS behatval FROM schedule s JOIN schedule_plan p ON p.id=s.schedule_plan_id WHERE s.club_id=\'%s\' AND p.type=\'SEASON\' AND s.status=\'COMPLETED\' ORDER BY s.created_at DESC LIMIT 1', $this->clubId), admin: true);
            if (1 === preg_match('/^[0-9a-f-]{36}$/i', $target)) {
                $this->pointSocleTo($target);
            }
        }
    }

    /**
     * @param array<string, string> $config
     */
    private function createTeamTimeConstraint(string $name, array $config, ?string $targetTeamId = null): void
    {
        $created = $this->apiPost('constraints', [
            'name' => $name,
            'scope' => 'TEAM',
            'scopeTargetId' => $targetTeamId ?? $this->teamId,
            'family' => 'TIME',
            'ruleType' => 'HARD',
            'config' => $config,
            'isActive' => true,
        ], $this->token);
        if (!\in_array($created['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création de la contrainte refusée (HTTP %d)', $created['status']));
        }
        $this->constraintId = $this->stringField($created['json'], 'id');
    }

    private function pointSocleTo(string $scheduleId): void
    {
        $value = '' === $scheduleId ? 'NULL' : \sprintf('\'%s\'', $scheduleId);
        $this->dbalExec(
            \sprintf('UPDATE schedule_plan SET chosen_schedule_id=%s WHERE club_id=\'%s\' AND type=\'SEASON\'', $value, $this->clubId),
            admin: true,
        );
    }

    private function pollUntilTerminal(string $scheduleId): string
    {
        $deadline = time() + self::TIMEOUT_SECONDS;
        $status = '';

        do {
            $response = $this->apiGet(\sprintf('schedules/%s', $scheduleId), $this->token);
            if (200 !== $response['status']) {
                throw new RuntimeException(\sprintf('lecture du planning en échec (HTTP %d)', $response['status']));
            }

            $status = $this->stringField($response['json'], 'status');
            if (\in_array($status, ['COMPLETED', 'FAILED'], true)) {
                return $status;
            }

            sleep(self::POLL_INTERVAL_SECONDS);
        } while (time() < $deadline);

        throw new RuntimeException(\sprintf('la génération n\'a pas abouti dans le délai imparti (dernier statut « %s »)', $status));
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

    /**
     * @param array<mixed> $json
     */
    private function stringField(array $json, string $field): string
    {
        $value = $json[$field] ?? null;
        if (!\is_string($value) || '' === $value) {
            throw new RuntimeException(\sprintf('champ « %s » absent de la réponse de l\'API', $field));
        }

        return $value;
    }
}
