<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use App\Service\CoachDoubleBookingDetector;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * P4-269 — « une personne à deux endroits en même temps » sur le planning d'entraînement EN
 * VIGUEUR (axe planning lifecycle), sur la stack qui tourne.
 *
 * Le bug de confiance gardé ici en HTTP : après génération, compléter son modèle sans régénérer
 * (lier un coach adjoint tardif, un joueur) peut mettre une personne sur deux séances DÉJÀ placées
 * qui se chevauchent — et rien ne le signalait ({@see CoachDoubleBookingDetector}
 * n'est consommé que pré-solve). Le radar (`GET /api/training/placed-conflicts`) le DIT désormais,
 * en lecture seule. Gymnases DIFFÉRENTS = conflit ; MÊME gymnase = mutualisation voulue, rien.
 *
 * Décor : le club de démonstration et sa version de saison en vigueur. On crée deux équipes, deux
 * gymnases et un coach JETABLES, on lie le coach aux deux équipes (principal des deux), puis on
 * pose deux séances placées sur la version en vigueur (insertion directe, comme
 * la génération l'aurait fait). Tout est retiré en fin de scénario, quoi qu'il arrive.
 *
 * Le radar juge la version AFFICHÉE (`?scheduleId=`, lot 12 PR 3) : ses séances, ses règles, ses groupes — pour les
 * conflits, les relais et les séances sans aucun coach disponible à leur début. Jumeau plus bas :
 * `Integration/PlacedSessionPersonConflictDetectorTest`.
 */
final class PlacedPersonConflictContext extends BaseContext
{
    private const string USER_EMAIL = 'dev-bccl@amateo.local';

    private string $token = '';

    private string $clubId = '';

    private string $scheduleId = '';

    private string $seasonId = '';

    private string $coachId = '';

    private string $teamAId = '';

    private string $teamBId = '';

    private string $linkAId = '';

    private string $linkBId = '';

    private string $venue1Id = '';

    private string $venue2Id = '';

    /** @var list<string> ids des séances insérées à nettoyer */
    private array $slotIds = [];

    private string $adjointId = '';

    private string $adjointLinkId = '';

    /** @var list<string> ids des lignes de trajet insérées à nettoyer */
    private array $travelRowIds = [];

    private string $workScheduleId = '';

    private string $offConstraintId = '';

    private string $periodEntryId = '';

    private string $periodScheduleId = '';

    #[Given('le club de démonstration, connecté, avec son planning de saison en vigueur')]
    public function leClubAvecSonPlanningEnVigueur(): void
    {
        $this->token = $this->mintToken(self::USER_EMAIL);

        $me = $this->apiGet('me', $this->token);
        $club = $me['json']['club'] ?? null;
        $clubId = \is_array($club) ? ($club['id'] ?? null) : null;
        if (!\is_string($clubId) || '' === $clubId) {
            throw new RuntimeException('aucun club pour le gestionnaire de démonstration — la base est-elle seedée ?');
        }
        $this->clubId = $clubId;

        // La version de saison EN VIGUEUR : celle que le socle pointe.
        $this->scheduleId = $this->dbalScalar(
            \sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' AND chosen_schedule_id IS NOT NULL LIMIT 1', $this->clubId),
            admin: true,
        );
        if (1 !== preg_match('/^[0-9a-f-]{36}$/i', $this->scheduleId)) {
            throw new RuntimeException('aucune version de saison pointée — le socle du bac à sable est-il validé ?');
        }
        $this->seasonId = $this->dbalScalar(
            \sprintf('SELECT season_id AS behatval FROM schedule WHERE id=\'%s\'', $this->scheduleId),
            admin: true,
        );

        // Catégorie sportive existante pour bâtir des équipes jetables.
        $categories = $this->apiGet('sport_categories', $this->token);
        $category = $this->members($categories['json'])[0]['id'] ?? null;
        if (!\is_string($category) || '' === $category) {
            throw new RuntimeException('aucune catégorie sportive pour bâtir une équipe jetable');
        }

        $this->teamAId = $this->createdId($this->apiPost('teams', ['name' => 'U13F jetable (P4-269)', 'sportCategoryId' => $category, 'priorityTierId' => 1], $this->token), 'équipe A');
        $this->teamBId = $this->createdId($this->apiPost('teams', ['name' => 'U11M1 jetable (P4-269)', 'sportCategoryId' => $category, 'priorityTierId' => 1], $this->token), 'équipe B');
        $this->venue1Id = $this->createdId($this->apiPost('venues', ['name' => 'Gymnase Un jetable', 'source' => 'manual'], $this->token), 'gymnase 1');
        $this->venue2Id = $this->createdId($this->apiPost('venues', ['name' => 'Gymnase Deux jetable', 'source' => 'manual'], $this->token), 'gymnase 2');

        $this->coachId = $this->createdId($this->apiPost('coaches', ['firstName' => 'Anna', 'lastName' => 'Jetable'], $this->token), 'coach');
        // Seule coach PRINCIPALE des deux équipes : l'une de ses séances n'a personne pour la tenir.
        // Un adjoint absent n'est plus un conflit (fondateur 2026-10-30).
        $this->linkAId = $this->createdId($this->apiPost('team_coaches', ['teamId' => $this->teamAId, 'coachId' => $this->coachId, 'role' => 'MAIN'], $this->token), 'lien A');
        $this->linkBId = $this->createdId($this->apiPost('team_coaches', ['teamId' => $this->teamBId, 'coachId' => $this->coachId, 'role' => 'MAIN'], $this->token), 'lien B');
    }

    #[When('je place deux séances qui se chevauchent dans deux gymnases différents, coachées par la même personne')]
    public function deuxSeancesDeuxGymnases(): void
    {
        $this->placeSlot($this->teamAId, $this->venue1Id);
        $this->placeSlot($this->teamBId, $this->venue2Id);
    }

    #[When('je place deux séances qui se chevauchent dans le même gymnase, coachées par la même personne')]
    public function deuxSeancesMemeGymnase(): void
    {
        $this->placeSlot($this->teamAId, $this->venue1Id);
        $this->placeSlot($this->teamBId, $this->venue1Id);
    }

    /** Lot 12 PR 3 — témoin : la version en vigueur porte le chevauchement, la version de travail l'a défait. */
    #[When('la version en vigueur les fait se chevaucher et une version de travail déplace la seconde au mercredi')]
    public function uneVersionDeTravailQuiDefaitLeChevauchement(): void
    {
        $this->placeSlot($this->teamAId, $this->venue1Id);
        $this->placeSlot($this->teamBId, $this->venue2Id);
        $this->workScheduleId = $this->siblingVersion($this->scheduleId, 'Travail (fonctionnel)');
        $this->placeSlot($this->teamAId, $this->venue1Id, $this->workScheduleId);
        $this->placeSlot($this->teamBId, $this->venue2Id, $this->workScheduleId, 3);
    }

    /** Lot 12 PR 3 — témoin : la version en vigueur sépare les séances, la version des vacances les fait se chevaucher. */
    #[When('la version en vigueur les tient à des jours différents et une version de la période des vacances les fait se chevaucher')]
    public function uneVersionDePeriodeQuiLesFaitSeChevaucher(): void
    {
        $this->placeSlot($this->teamAId, $this->venue1Id);
        $this->placeSlot($this->teamBId, $this->venue2Id, null, 3);

        // Le vrai geste : une période de vacances à venir, puis « Adapter » ouvre son planning.
        $start = date('Y-m-d', (int) strtotime('next monday +133 days'));
        $this->periodEntryId = $this->createdId($this->apiPost('calendar_entries', [
            'kind' => 'period', 'periodType' => 'holiday', 'title' => 'Vacances (radar fonctionnel)',
            'startDate' => $start, 'endDate' => date('Y-m-d', (int) strtotime($start . ' +11 days')),
        ], $this->token), 'vacances');
        $periodPlanId = $this->createdId($this->apiPost('schedule_plans', ['calendarEntryId' => $this->periodEntryId], $this->token), 'planning des vacances');

        // Une version terminée dans ce planning : rien ne s'y génère, on y pose les séances.
        $this->periodScheduleId = $this->uuid();
        $this->dbalExec(
            \sprintf(
                'INSERT INTO schedule (id, version, created_at, updated_at, club_id, season_id, name, status, solver_seed, snapshot_data, schedule_plan_id, version_number)'
                . ' SELECT \'%s\', 1, now(), now(), club_id, season_id, \'Vacances (fonctionnel)\', \'COMPLETED\', solver_seed, snapshot_data, \'%s\', 1 FROM schedule WHERE id=\'%s\'',
                $this->periodScheduleId,
                $periodPlanId,
                $this->scheduleId,
            ),
            admin: true,
        );
        $this->placeSlot($this->teamAId, $this->venue1Id, $this->periodScheduleId);
        $this->placeSlot($this->teamBId, $this->venue2Id, $this->periodScheduleId);
    }

    /**
     * Lot 12 PR 3 — le radar lu sur une version : celle en vigueur sans paramètre, les autres par `?scheduleId=`.
     * Jumeaux plus bas : `Integration/PlacedSessionPersonConflictDetectorTest` (cas du lot 12).
     */
    #[Then('/^le radar de la version (?P<version>en vigueur|de travail|de période) (?P<verdict>signale que cette personne est à deux endroits en même temps|ne signale aucun conflit pour cette personne)$/u')]
    public function leRadarDeLaVersion(string $version, string $verdict): void
    {
        $path = match ($version) {
            'de travail' => \sprintf('training/placed-conflicts?scheduleId=%s', $this->workScheduleId),
            'de période' => \sprintf('training/placed-conflicts?scheduleId=%s', $this->periodScheduleId),
            default => 'training/placed-conflicts',
        };
        $seen = $this->apiGet($path, $this->token);
        if (200 !== $seen['status']) {
            throw new RuntimeException(\sprintf('le radar de la version %s a répondu HTTP %d', $version, $seen['status']));
        }
        $listed = $this->listsCoach($seen['json']['conflicts'] ?? []);
        $expected = str_starts_with($verdict, 'signale');
        if ($expected && !$listed) {
            throw new RuntimeException(\sprintf('la version %s fait se chevaucher les deux séances dans deux gymnases : la personne aurait dû être signalée', $version));
        }
        if (!$expected && $listed) {
            throw new RuntimeException(\sprintf('la version %s a déplacé la seconde séance au mercredi : le chevauchement de la version en vigueur ne la concerne pas', $version));
        }
    }

    #[Then('le radar ne signale aucun conflit pour cette personne')]
    public function leRadarNeSignalePas(): void
    {
        if ($this->radarListsCoach()) {
            throw new RuntimeException('le radar n\'aurait PAS dû signaler la personne : même gymnase = mutualisation voulue');
        }
    }

    // ── Chantier H : un retard toléré ouvert par un adjoint est un RELAIS, hors du compte de conflits ──

    #[When('je place deux séances qui se chevauchent dans deux gymnases, dont la seconde tolère le retard et a un adjoint disponible')]
    public function deuxSeancesAvecRelais(): void
    {
        // Un adjoint DISPONIBLE de l'équipe rejointe (autre qu'Anna) qui ouvre la séance.
        $this->adjointId = $this->createdId($this->apiPost('coaches', ['firstName' => 'Jules', 'lastName' => 'Jetable'], $this->token), 'adjoint');
        $this->adjointLinkId = $this->createdId($this->apiPost('team_coaches', ['teamId' => $this->teamBId, 'coachId' => $this->adjointId, 'role' => 'ASSISTANT'], $this->token), 'lien adjoint');
        // Barème de trajet gym1↔gym2 = 15 min à pied : Anna finit à 20:15 au gym1, arrive 20:30 au
        // gym2 (séance 20:00) → retard 30, toléré.
        $this->travelRow($this->venue1Id, $this->venue2Id, 15);
        $this->placeSlotAt($this->teamAId, $this->venue1Id, '19:00', 75, 0);
        $this->placeSlotAt($this->teamBId, $this->venue2Id, '20:00', 90, 30);
    }

    #[Then('le radar ne compte aucun conflit pour cette personne, mais inscrit un relais')]
    public function leRadarInscritUnRelais(): void
    {
        $seen = $this->apiGet('training/placed-conflicts', $this->token);
        if (200 !== $seen['status']) {
            throw new RuntimeException(\sprintf('le radar a répondu HTTP %d', $seen['status']));
        }
        if ($this->listsCoach($seen['json']['conflicts'] ?? [])) {
            throw new RuntimeException('un retard toléré + adjoint dispo ne doit PLUS compter comme un conflit');
        }
        if (!$this->listsCoach($seen['json']['relays'] ?? [])) {
            throw new RuntimeException('le radar aurait dû inscrire un RELAIS pour cette personne (hors du compte de conflits)');
        }
    }

    // ── Une séance sans coach au début, sur la version affichée (pas seulement celle en vigueur) ──

    #[When('je consulte une version de travail où une séance tombe quand son seul coach est indisponible')]
    public function uneVersionDeTravailSansCoachAuDebut(): void
    {
        $this->offConstraintId = $this->createdId($this->apiPost('constraints', [
            'name' => 'Anna absente le mardi (fonctionnel)',
            'scope' => 'COACH',
            'scopeTargetId' => $this->coachId,
            'family' => 'COACH_AVAILABILITY',
            'ruleType' => 'HARD',
            'config' => ['unavailableDays' => [2]],
            'isActive' => true,
        ], $this->token), 'indisponibilité');

        $this->workScheduleId = $this->siblingVersion($this->scheduleId, 'Travail (fonctionnel)');
        $this->placeSlot($this->teamAId, $this->venue1Id, $this->workScheduleId);
    }

    #[Then('l\'absence est signalée sur cette version, et la version en vigueur ne dit rien')]
    public function lAbsenceEstSignalee(): void
    {
        $onWork = $this->apiGet(\sprintf('training/placed-conflicts?scheduleId=%s', $this->workScheduleId), $this->token);
        if (200 !== $onWork['status']) {
            throw new RuntimeException(\sprintf('le radar a répondu HTTP %d', $onWork['status']));
        }
        if ([] === $this->absencesNamingTheCoach($onWork['json']['absences'] ?? null)) {
            throw new RuntimeException('la version de travail porte une séance sans coach au début : l\'absence aurait dû être signalée');
        }

        $inForce = $this->apiGet('training/placed-conflicts', $this->token);
        if ([] !== $this->absencesNamingTheCoach($inForce['json']['absences'] ?? null)) {
            throw new RuntimeException('la version en vigueur ne porte pas cette séance : rien à signaler');
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        if ('' === $this->token) {
            return;
        }

        // Les séances insérées d'abord (elles référencent équipes et gymnases).
        foreach ($this->slotIds as $slotId) {
            $this->dbalExec(\sprintf('DELETE FROM schedule_slot_template WHERE id=\'%s\'', $slotId), admin: true);
        }
        foreach ([$this->workScheduleId, $this->periodScheduleId] as $versionId) {
            if ('' !== $versionId) {
                $this->dbalExec(\sprintf('DELETE FROM schedule WHERE id=\'%s\'', $versionId), admin: true);
            }
        }
        // L'entrée de calendrier emporte son planning de période.
        if ('' !== $this->periodEntryId) {
            $this->apiDelete(\sprintf('calendar_entries/%s', $this->periodEntryId), $this->token);
        }
        if ('' !== $this->offConstraintId) {
            $this->apiDelete(\sprintf('constraints/%s', $this->offConstraintId), $this->token);
        }
        foreach ($this->travelRowIds as $travelId) {
            $this->dbalExec(\sprintf('DELETE FROM venue_travel_time WHERE id=\'%s\'', $travelId), admin: true);
        }
        if ('' !== $this->adjointLinkId) {
            $this->apiDelete(\sprintf('team_coaches/%s', $this->adjointLinkId), $this->token);
        }
        if ('' !== $this->adjointId) {
            $this->apiDeleteConfirmed('coaches', $this->adjointId, $this->token);
        }
        foreach ([$this->linkAId, $this->linkBId] as $linkId) {
            if ('' !== $linkId) {
                $this->apiDelete(\sprintf('team_coaches/%s', $linkId), $this->token);
            }
        }
        if ('' !== $this->coachId) {
            $this->apiDeleteConfirmed('coaches', $this->coachId, $this->token);
        }
        foreach ([$this->teamAId, $this->teamBId] as $teamId) {
            if ('' !== $teamId) {
                $this->apiDeleteConfirmed('teams', $teamId, $this->token);
            }
        }
        foreach ([$this->venue1Id, $this->venue2Id] as $venueId) {
            if ('' !== $venueId) {
                $this->apiDeleteConfirmed('venues', $venueId, $this->token);
            }
        }
    }

    /** Une version terminée à côté de `$of`, sur le même plan : rien ne s'y génère, on y pose les séances. */
    private function siblingVersion(string $of, string $name): string
    {
        $id = $this->uuid();
        $this->dbalExec(
            \sprintf(
                'INSERT INTO schedule (id, version, created_at, updated_at, club_id, season_id, name, status, solver_seed, snapshot_data, schedule_plan_id, version_number)'
                . ' SELECT \'%s\', 1, now(), now(), club_id, season_id, \'%s\', \'COMPLETED\', solver_seed, snapshot_data, schedule_plan_id,'
                . ' (SELECT MAX(version_number) + 1 FROM schedule o WHERE o.schedule_plan_id = s.schedule_plan_id) FROM schedule s WHERE id=\'%s\'',
                $id,
                $name,
                $of,
            ),
            admin: true,
        );

        return $id;
    }

    /** @return list<mixed> Les absences qui nomment notre coach jetable. */
    private function absencesNamingTheCoach(mixed $absences): array
    {
        return array_values(array_filter(
            \is_array($absences) ? $absences : [],
            static fn (mixed $entry): bool => \is_array($entry) && \in_array('Anna Jetable', (array) ($entry['coachNames'] ?? []), true),
        ));
    }

    /** Le radar courant liste-t-il notre coach jetable dans ses CONFLITS ? */
    private function radarListsCoach(): bool
    {
        $seen = $this->apiGet('training/placed-conflicts', $this->token);
        if (200 !== $seen['status']) {
            throw new RuntimeException(\sprintf('le radar a répondu HTTP %d', $seen['status']));
        }
        $conflicts = $seen['json']['conflicts'] ?? null;
        if (!\is_array($conflicts)) {
            throw new RuntimeException('la réponse du radar ne porte pas de liste « conflicts »');
        }

        return $this->listsCoach($conflicts);
    }

    /** Une liste du radar (conflicts OU relays) mentionne-t-elle notre coach jetable ? */
    private function listsCoach(mixed $list): bool
    {
        foreach (\is_array($list) ? $list : [] as $entry) {
            if (\is_array($entry) && ($entry['personId'] ?? null) === $this->coachId) {
                return true;
            }
        }

        return false;
    }

    /** Pose une séance PLACÉE à l'heure/durée voulues, porteuse d'une tolérance d'arrivée tardive. */
    private function placeSlotAt(string $teamId, string $venueId, string $start, int $duration, int $tolerance): void
    {
        $id = $this->uuid();
        $this->dbalExec(
            \sprintf(
                'INSERT INTO schedule_slot_template (id, version, created_at, updated_at, club_id, season_id, schedule_id, team_id, venue_id, day_of_week, start_time, duration_minutes, lock_level, coach_late_tolerance_minutes)'
                . ' VALUES (\'%s\', 1, now(), now(), \'%s\', \'%s\', \'%s\', \'%s\', \'%s\', 2, \'%s:00\', %d, \'NONE\', %d)',
                $id,
                $this->clubId,
                $this->seasonId,
                $this->scheduleId,
                $teamId,
                $venueId,
                $start,
                $duration,
                $tolerance,
            ),
            admin: true,
        );
        $this->slotIds[] = $id;
    }

    /** Un temps de trajet à vélo entre deux gymnases, dans leur saison (plus petit gymnase d'abord). */
    private function travelRow(string $venueIdA, string $venueIdB, int $walking): void
    {
        $venues = [$venueIdA, $venueIdB];
        sort($venues, \SORT_STRING);
        $id = $this->uuid();
        $this->dbalExec(
            \sprintf(
                'INSERT INTO venue_travel_time (id, version, created_at, updated_at, club_id, season_id, venue_a_id, venue_b_id, walking_minutes)'
                . ' VALUES (\'%s\', 1, now(), now(), \'%s\', (SELECT season_id FROM venue WHERE id=\'%s\'), \'%s\', \'%s\', %d)',
                $id,
                $this->clubId,
                $venues[0],
                $venues[0],
                $venues[1],
                $walking,
            ),
            admin: true,
        );
        $this->travelRowIds[] = $id;
    }

    /**
     * Pose une séance PLACÉE (le mardi par défaut, à 18h00, 90 min) sur la version en vigueur ou sur
     * `$scheduleId` — telle que la génération l'aurait écrite. Insertion directe : la séance n'a pas
     * d'endpoint de création.
     */
    private function placeSlot(string $teamId, string $venueId, ?string $scheduleId = null, int $day = 2): void
    {
        $id = $this->uuid();
        $this->dbalExec(
            \sprintf(
                'INSERT INTO schedule_slot_template (id, version, created_at, updated_at, club_id, season_id, schedule_id, team_id, venue_id, day_of_week, start_time, duration_minutes, lock_level)'
                . ' VALUES (\'%s\', 1, now(), now(), \'%s\', \'%s\', \'%s\', \'%s\', \'%s\', %d, \'18:00:00\', 90, \'NONE\')',
                $id,
                $this->clubId,
                $this->seasonId,
                $scheduleId ?? $this->scheduleId,
                $teamId,
                $venueId,
                $day,
            ),
            admin: true,
        );
        $this->slotIds[] = $id;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function createdId(array $response, string $what): string
    {
        if (!\in_array($response['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création %s refusée (HTTP %d)', $what, $response['status']));
        }
        $id = $response['json']['id'] ?? null;
        if (!\is_string($id) || '' === $id) {
            throw new RuntimeException(\sprintf('création %s sans identifiant en retour', $what));
        }

        return $id;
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
}
