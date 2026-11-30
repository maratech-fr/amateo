<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * Génération du planning de saison de bout en bout, sur la stack qui tourne.
 *
 * Reproduit ce que faisait le smoke « season solver » : on forge un jeton pour
 * le gestionnaire du club dev, on rouvre le socle en vigueur le temps du
 * scénario, on crée une version puis on lance la génération (rail asynchrone
 * réel : Messenger → worker → moteur → import), et on attend le statut terminal.
 * Le pointeur du socle est TOUJOURS restauré en fin de scénario, succès ou échec.
 *
 * Lot 6, PR 4 (ligne 16 du plan) : sur le petit club de {@see SmallClubFixtureTrait} (palier 60 s), décocher une équipe
 * ou un gymnase du planning de saison (`PUT /api/plan_teams|plan_venues/{id}`, {@see PlanCheckboxTrait}) puis générer :
 * l'équipe n'a aucune séance, garde son match ; le gymnase ne reçoit aucune séance et ne part pas au moteur ; chaque
 * autre équipe a toutes ses séances ; recocher puis régénérer les ramène. Lecture : pointage SQL de la version générée
 * et de sa demande figée (`snapshot_data`).
 */
final class SeasonGenerationContext extends BaseContext
{
    use PlanCheckboxTrait;
    use SmallClubFixtureTrait;

    private const string USER_EMAIL = 'dev-bccl@amateo.local';

    private const int POLL_INTERVAL_SECONDS = 1;

    private const int TIMEOUT_SECONDS = 650;

    /** Le match de l'équipe décochée, à l'extérieur, samedi prochain. */
    private string $fixtureId = '';

    private string $fixtureDate = '';

    /** L'objet décoché du planning de saison : `team|<id>` ou `venue|<id>`. */
    private string $uncheckedObject = '';

    /** La dernière version de saison générée du petit club. */
    private string $lastVersionId = '';

    private string $token = '';

    private string $clubId = '';

    /** Version que le socle pointait à l'entrée du scénario (à restaurer). */
    private string $chosenAtEntry = '';

    private string $finalStatus = '';

    #[Given('le club de démonstration et son gestionnaire connecté')]
    public function leClubEtSonGestionnaireConnecte(): void
    {
        $this->token = $this->mintToken(self::USER_EMAIL);

        $this->clubId = $this->dbalScalar(
            \sprintf(
                'SELECT c.id AS behatval FROM club c JOIN club_user cu ON cu.club_id = c.id JOIN app_user u ON u.id = cu.user_id WHERE u.email = \'%s\' LIMIT 1',
                self::USER_EMAIL,
            ),
            admin: true,
        );

        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $this->clubId)) {
            throw new RuntimeException('aucun club rattaché au gestionnaire de démonstration — la base est-elle seedée ?');
        }
    }

    #[Given('le planning de saison en vigueur est rouvert pour la durée du scénario')]
    public function leSocleEstRouvert(): void
    {
        $this->chosenAtEntry = $this->dbalScalar(
            \sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->clubId),
            admin: true,
        );

        if ('' !== $this->chosenAtEntry) {
            $this->dbalExec(
                \sprintf('UPDATE schedule_plan SET chosen_schedule_id=NULL WHERE club_id=\'%s\' AND type=\'SEASON\'', $this->clubId),
                admin: true,
            );
        }
    }

    #[When('je lance la génération du planning de saison')]
    public function jeLanceLaGeneration(): void
    {
        // Le club vient du JWT (membership) — aucun en-tête de club (AUD-SEC-25).
        $created = $this->apiPost(
            'schedules',
            ['name' => 'Planning fonctionnel ' . date('Y-m-d_H:i:s'), 'status' => 'DRAFT'],
            $this->token,
        );
        if (!\in_array($created['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création du planning refusée (HTTP %d)', $created['status']));
        }
        $scheduleId = $this->stringField($created['json'], 'id');

        $launched = $this->apiPost(\sprintf('schedules/%s/generate', $scheduleId), [], $this->token);
        if (!\in_array($launched['status'], [200, 202], true)) {
            throw new RuntimeException(\sprintf('déclenchement de la génération refusé (HTTP %d)', $launched['status']));
        }

        $this->finalStatus = $this->pollUntilTerminal($scheduleId);
    }

    #[Then('/^la génération aboutit avec le statut « (?P<statut>[A-Z]+) »$/')]
    public function laGenerationAboutitAvecLeStatut(string $statut): void
    {
        if ($statut !== $this->finalStatus) {
            throw new RuntimeException(\sprintf('statut attendu « %s », obtenu « %s »', $statut, $this->finalStatus));
        }
    }

    /**
     * Restaure le pointeur du socle exactement comme le faisait `trap restore_pointer` :
     * on ne repointe qu'une version qui EXISTE encore, sinon on retombe sur la
     * version COMPLETED la plus fraîche du socle. Ce qui compte pour le scénario
     * suivant, c'est « socle en vigueur », pas quelle version précise le porte.
     * Exécuté quoi qu'il arrive (succès, échec, exception).
     */
    #[AfterScenario]
    public function restaurerLePointeurDuSocle(): void
    {
        if ('' === $this->chosenAtEntry || '' === $this->clubId) {
            return;
        }

        $target = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM schedule WHERE id=\'%s\'', $this->chosenAtEntry),
            admin: true,
        );

        if ('' === $target) {
            $target = $this->dbalScalar(
                \sprintf('SELECT s.id AS behatval FROM schedule s JOIN schedule_plan p ON p.id=s.schedule_plan_id WHERE s.club_id=\'%s\' AND p.type=\'SEASON\' AND s.status=\'COMPLETED\' ORDER BY s.created_at DESC LIMIT 1', $this->clubId),
                admin: true,
            );
        }

        if ('' !== $target) {
            $this->dbalExec(
                \sprintf('UPDATE schedule_plan SET chosen_schedule_id=\'%s\' WHERE club_id=\'%s\' AND type=\'SEASON\'', $target, $this->clubId),
                admin: true,
            );
        }
    }

    #[Given('/^un petit club dont le planning de saison est en vigueur, et un match de « (?P<team>[^»]+) » samedi$/u')]
    public function unPetitClubEnVigueurEtUnMatchSamedi(string $team): void
    {
        $this->buildSmallClub();
        $this->generateAndValidateSmallClubSocle();
        $this->fixtureDate = date('Y-m-d', (int) strtotime('next saturday +7 days'));
        $competition = $this->smallClubStringField($this->apiPost('competitions', [
            'teamId' => $this->smallClubTeamIds[$team], 'name' => 'Championnat', 'competitionType' => 'CHAMPIONSHIP',
        ], $this->smallClubToken)['json'], 'id');
        $this->fixtureId = $this->smallClubStringField($this->apiPost('fixtures', [
            'teamId' => $this->smallClubTeamIds[$team], 'matchDate' => $this->fixtureDate, 'homeAway' => 'AWAY',
            'opponentLabel' => 'Adversaire du samedi', 'competitionId' => $competition,
        ], $this->smallClubToken)['json'], 'id');
    }

    /** Le geste de la case, dans le Wizard du planning de saison : la ligne de l'objet passe à « ne participe pas ». */
    #[Given('/^je décoche (?P<kind>l\'équipe|le gymnase) « (?P<name>[^»]+) » du planning de saison$/u')]
    public function jeDecocheDuPlanningDeSaison(string $kind, string $name): void
    {
        $this->uncheckedObject = $this->smallClubObject($kind, $name);
        [$table, $id] = explode('|', $this->uncheckedObject);
        $this->checkInPlan($this->smallClubSeasonPlan(), $table, $id, false, $this->smallClubToken);
    }

    #[When('je génère le planning de saison du petit club')]
    public function jeGenereLePlanningDeSaisonDuPetitClub(): void
    {
        $this->lastVersionId = $this->generateSmallClubSeason();
    }

    #[When('/^je recoche (?P<kind>l\'équipe|le gymnase) « (?P<name>[^»]+) » et régénère$/u')]
    public function jeRecocheEtRegenere(string $kind, string $name): void
    {
        [$table, $id] = explode('|', $this->smallClubObject($kind, $name));
        $this->checkInPlan($this->smallClubSeasonPlan(), $table, $id, true, $this->smallClubToken);
        $this->lastVersionId = $this->generateSmallClubSeason();
    }

    #[Then('/^« (?P<team>[^»]+) » n\'a aucune séance$/u')]
    public function lEquipeNAAucuneSeance(string $team): void
    {
        $this->assertTheVersionIsNotEmpty();
        $own = $this->sessionsOfTeam($this->smallClubTeamIds[$team]);
        if (0 !== $own) {
            throw new RuntimeException(\sprintf('décochée du planning de saison, %s reçoit %d séance(s)', $team, $own));
        }
    }

    #[Then('/^« (?P<team>[^»]+) » a ses (?P<sessions>\d+) séances$/u')]
    public function lEquipeASesSeances(string $team, string $sessions): void
    {
        $own = $this->sessionsOfTeam($this->smallClubTeamIds[$team]);
        if ((int) $sessions !== $own) {
            throw new RuntimeException(\sprintf('recochée, %s devrait avoir ses %s séances ; elle en a %d', $team, $sessions, $own));
        }
    }

    #[Then('/^aucune séance n\'est au « (?P<venue>[^»]+) », qui ne part pas au moteur$/u')]
    public function aucuneSeanceAuGymnase(string $venue): void
    {
        $this->assertTheVersionIsNotEmpty();
        $venueId = $this->smallClubVenueIds[$venue];
        $own = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND venue_id=\'%s\'', $this->lastVersionId, $venueId), admin: true);
        if ('0' !== $own) {
            throw new RuntimeException(\sprintf('décoché du planning de saison, le %s reçoit %s séance(s)', $venue, $own));
        }
        if ($this->venueWasSent($venueId)) {
            throw new RuntimeException(\sprintf('décoché du planning de saison, le %s part au moteur avec la demande', $venue));
        }
    }

    #[Then('/^le « (?P<venue>[^»]+) » repart au moteur$/u')]
    public function leGymnaseRepartAuMoteur(string $venue): void
    {
        if (!$this->venueWasSent($this->smallClubVenueIds[$venue])) {
            throw new RuntimeException(\sprintf('recoché, le %s devrait repartir au moteur avec la demande', $venue));
        }
    }

    /** Chaque équipe cochée (toutes sauf celle décochée) a autant de séances que sa ligne du planning de saison en demande. */
    #[Then('chaque autre équipe a toutes ses séances')]
    public function chaqueAutreEquipeATouteSesSeances(): void
    {
        [$table, $unchecked] = explode('|', $this->uncheckedObject);
        $plan = $this->smallClubSeasonPlan();
        $short = [];
        foreach ($this->smallClubTeamIds as $name => $teamId) {
            if ('team' === $table && $teamId === $unchecked) {
                continue;
            }
            $wanted = (int) $this->dbalScalar(\sprintf('SELECT sessions_per_week AS behatval FROM plan_team WHERE schedule_plan_id=\'%s\' AND team_id=\'%s\'', $plan, $teamId), admin: true);
            $got = $this->sessionsOfTeam($teamId);
            if ($got !== $wanted) {
                $short[] = \sprintf('%s : %d sur %d', $name, $got, $wanted);
            }
        }
        if ([] !== $short) {
            throw new RuntimeException('chaque autre équipe devrait avoir toutes ses séances ; ' . implode(', ', $short));
        }
    }

    #[Then('/^« (?P<team>[^»]+) » garde son match de samedi$/u')]
    public function lEquipeGardeSonMatch(string $team): void
    {
        $kept = $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM fixture WHERE id=\'%s\' AND team_id=\'%s\' AND match_date::date=\'%s\'', $this->fixtureId, $this->smallClubTeamIds[$team], $this->fixtureDate),
            admin: true,
        );
        if ('1' !== $kept) {
            throw new RuntimeException(\sprintf('%s, décochée du planning de saison, devrait garder son match du %s', $team, $this->fixtureDate));
        }
    }

    #[AfterScenario]
    public function nettoyerLePetitClub(): void
    {
        $this->teardownSmallClub();
    }

    /** `team|<id>` ou `venue|<id>` : l'objet du petit club nommé par l'étape. */
    private function smallClubObject(string $kind, string $name): string
    {
        return 'l\'équipe' === $kind ? 'team|' . $this->smallClubTeamIds[$name] : 'venue|' . $this->smallClubVenueIds[$name];
    }

    private function smallClubSeasonPlan(): string
    {
        return $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\'', $this->smallClubId), admin: true);
    }

    private function sessionsOfTeam(string $teamId): int
    {
        return (int) $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'', $this->lastVersionId, $teamId), admin: true);
    }

    /** Le gymnase figure-t-il dans la demande figée de la dernière version (sa liste `venues`) ? */
    private function venueWasSent(string $venueId): bool
    {
        return '1' === $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM schedule s, jsonb_array_elements(s.snapshot_data::jsonb->\'venues\') v WHERE s.id=\'%s\' AND v->>\'id\'=\'%s\'', $this->lastVersionId, $venueId),
            admin: true,
        );
    }

    /** Témoin : la version a des séances — sans lui, « aucune séance » serait vrai d'un planning vide. */
    private function assertTheVersionIsNotEmpty(): void
    {
        if ('0' === $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\'', $this->lastVersionId), admin: true)) {
            throw new RuntimeException('la version générée est vide : le verdict ne prouverait rien');
        }
    }

    private function pollUntilTerminal(string $scheduleId): string
    {
        $deadline = time() + self::TIMEOUT_SECONDS;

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
