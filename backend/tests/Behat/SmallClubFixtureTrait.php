<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use RuntimeException;

/**
 * La MAISON UNIQUE du décor des parcours de bout en bout : un PETIT CLUB RÉALISTE,
 * bâti PAR L'API (le geste réel du gestionnaire), jetable, nettoyé en fin de scénario.
 *
 * « Travailler avec une équipe n'a aucun sens — un petit club, c'est 10-12 équipes. »
 * Le décor : **11 équipes** (catégories/rangs variés, dont un rang S), **3 gymnases**
 * avec assez de créneaux, des coachs (dont un sur DEUX équipes). Complexité solveur =
 * équipes × gymnases = 11 × 3 = 33 ≤ 50 → **palier 60 s** (`engine/app/main.py::_adaptive_timeout`),
 * là où le club de démonstration complet (BCCL, ~50 équipes) tient le palier 600 s : c'est
 * précisément cette lenteur qu'on retire des parcours.
 *
 * Préparation PAR L'API (register → verify → approve → saisie → génération → validation), une
 * fois par lancement : le club est alors sauvegardé comme état de référence ({@see ReferenceState})
 * et repris de là par chaque scénario ; la fin de scénario restaure la base sans petit club. Le
 * SQL direct n'est utilisé que pour le POINTAGE (lecture des tables pour les assertions).
 * Un context qui `use` ce trait DOIT étendre {@see BaseContext}
 * (pour `apiPost`/`publicPost`/`httpGet`/`mintToken`/`dbalExec`/`runConsole`) et appeler
 * `teardownSmallClub()` depuis son propre `#[AfterScenario]`.
 *
 * @phpstan-require-extends BaseContext
 */
trait SmallClubFixtureTrait
{
    private string $smallClubToken = '';

    private string $smallClubId = '';

    private string $smallClubUserId = '';

    private string $smallClubAra = '';

    /** Vrai dès qu'un petit club est bâti ou repris dans ce scénario : la fin de scénario rend la base. */
    private bool $smallClubPresent = false;

    /** @var array<string, string> nom d'équipe → id (pour cibler SM1, U13M1… dans les enchaînements) */
    private array $smallClubTeamIds = [];

    /** @var array<string, string> nom de gymnase → id */
    private array $smallClubVenueIds = [];

    /** @var array<string, string> prénom de coach → id */
    private array $smallClubCoachIds = [];

    /** Durée (s) du dernier solve de saison, mesurée autour du poll generate→terminal. */
    private float $smallClubLastSolveSeconds = 0.0;

    /**
     * Le décor des 11 équipes : nom → [rang (priorityTierId), index de catégorie].
     * Rang S = priorityTierId 1 (label « S », Elite) ; deux équipes séniors le portent
     * (SM1/SF1) pour les parcours qui exigent « le rang S garde son jour ».
     *
     * @return array<string, array{tier: int, categoryIndex: int, sessionsPerWeek: int}>
     */
    private function smallClubTeamPlan(): array
    {
        return [
            'SM1' => ['tier' => 1, 'categoryIndex' => 0, 'sessionsPerWeek' => 2],
            'SF1' => ['tier' => 1, 'categoryIndex' => 1, 'sessionsPerWeek' => 2],
            'U20M1' => ['tier' => 2, 'categoryIndex' => 2, 'sessionsPerWeek' => 2],
            'U17M1' => ['tier' => 2, 'categoryIndex' => 3, 'sessionsPerWeek' => 2],
            'U17F1' => ['tier' => 3, 'categoryIndex' => 4, 'sessionsPerWeek' => 2],
            'U15M1' => ['tier' => 3, 'categoryIndex' => 5, 'sessionsPerWeek' => 2],
            'U15F1' => ['tier' => 3, 'categoryIndex' => 6, 'sessionsPerWeek' => 2],
            'U13M1' => ['tier' => 4, 'categoryIndex' => 7, 'sessionsPerWeek' => 2],
            'U13F1' => ['tier' => 4, 'categoryIndex' => 8, 'sessionsPerWeek' => 1],
            'U11M1' => ['tier' => 4, 'categoryIndex' => 9, 'sessionsPerWeek' => 1],
            'Loisir' => ['tier' => 5, 'categoryIndex' => 10, 'sessionsPerWeek' => 1],
        ];
    }

    /**
     * Le petit club complet, prêt à générer, PREMIÈRE écriture de son scénario : repris de l'état
     * de référence `nu` (mêmes identifiants tout le lancement). Sans état `nu`, il le fabrique.
     */
    private function buildSmallClub(): void
    {
        $state = ReferenceState::shared();
        if (!$state->has(ReferenceStateName::Nu)) {
            $this->fabricateSmallClubReference();

            return;
        }

        $this->smallClubPresent = true;
        $facts = $state->recalled(ReferenceStateName::Nu);
        $state->restore(ReferenceStateName::Nu, $facts['clubId']);
        $this->smallClubId = $facts['clubId'];
        $this->smallClubUserId = $facts['userId'];
        $this->smallClubAra = $facts['ara'];
        $this->smallClubTeamIds = $facts['teamIds'];
        $this->smallClubVenueIds = $facts['venueIds'];
        $this->smallClubCoachIds = $facts['coachIds'];
        $this->purgeAfterSmallClubRestore();
        $this->smallClubToken = $this->mintToken($facts['email']);
        fwrite(\STDERR, "\n[SmallClubFixture] état nu restauré\n");
        $state->anchor();
    }

    /**
     * Ce que la restauration de Postgres ne rend pas, le club repris gardant ses identifiants et ses
     * adresses : payloads solveur et quotas en cache, causes d'échec de trajets dans Redis, webmail.
     * Le vidage du webmail est porteur (sans lui, un scénario lit le mail du précédent, envoyé à la
     * même adresse) : un échec lève une erreur.
     */
    private function purgeAfterSmallClubRestore(): void
    {
        $this->runConsole(['php', 'bin/console', 'cache:pool:clear', 'cache.schedule', 'cache.rate_limiter']);
        ReferenceState::shared()->forgetTravelFailures($this->smallClubId);

        $mailpitBase = rtrim((string) (getenv('BEHAT_MAILPIT_BASE') ?: 'http://mailpit:8025'), '/');
        $status = $this->client->request('DELETE', $mailpitBase . '/api/v1/messages')->getStatusCode();
        if (200 !== $status) {
            throw new RuntimeException(\sprintf('vidage du webmail refusé (HTTP %d) : un scénario lirait les mails du précédent', $status));
        }
    }

    /**
     * Fabrique l'état `nu` : base rendue sans petit club (jamais les restes des suites
     * précédentes), club bâti par l'API, file attendue vide, sauvegarde, mémoire sans jeton.
     */
    private function fabricateSmallClubReference(): void
    {
        $start = microtime(true);
        $state = ReferenceState::shared();
        $state->restore(ReferenceStateName::SansClub, '' === $this->smallClubId ? null : $this->smallClubId);
        $this->buildSmallClubThroughApi();
        $state->save(ReferenceStateName::Nu, $this->smallClubId);
        $state->remember(ReferenceStateName::Nu, [
            // L'adresse telle que l'application l'a enregistrée (normalisée), pour reforger le jeton.
            'email' => $this->dbalScalar(\sprintf('SELECT email AS behatval FROM app_user WHERE id=\'%s\'', $this->smallClubUserId), admin: true),
            'clubId' => $this->smallClubId,
            'userId' => $this->smallClubUserId,
            'ara' => $this->smallClubAra,
            'teamIds' => $this->smallClubTeamIds,
            'venueIds' => $this->smallClubVenueIds,
            'coachIds' => $this->smallClubCoachIds,
        ]);
        fwrite(\STDERR, \sprintf("\n[SmallClubFixture] état nu fabriqué en %.1f s\n", microtime(true) - $start));
        $state->anchor();
    }

    /**
     * Fabrique l'état `valide` depuis le club en base (repris de `nu` ou tout juste fabriqué) :
     * génération réelle, validation, sauvegarde, mémoire de `nu` complétée du planning et de
     * l'horloge de dev. Rend l'id du planning.
     */
    private function fabricateSmallClubSocleReference(): string
    {
        $start = microtime(true);
        $state = ReferenceState::shared();
        $scheduleId = $this->generateSmallClubSeason();
        $this->validateSmallClubSchedule($scheduleId);
        $state->save(ReferenceStateName::Valide, $this->smallClubId);
        $state->remember(ReferenceStateName::Valide, [
            ...$state->recalled(ReferenceStateName::Nu),
            'scheduleId' => $scheduleId,
            'devClock' => $this->smallClubDevClock(),
        ]);
        fwrite(\STDERR, \sprintf("\n[SmallClubFixture] état valide fabriqué en %.1f s\n", microtime(true) - $start));
        $state->anchor();

        return $scheduleId;
    }

    /** L'instant épinglé de l'horloge de dev (`GET /api/dev/clock`), nul en temps réel. */
    private function smallClubDevClock(): ?string
    {
        $clock = $this->apiGet('dev/clock', $this->smallClubToken);
        if (200 !== $clock['status']) {
            throw new RuntimeException(\sprintf('lecture de l\'horloge de dev refusée (HTTP %d)', $clock['status']));
        }
        $now = $clock['json']['now'] ?? null;

        return true === ($clock['json']['pinned'] ?? false) && \is_string($now) ? $now : null;
    }

    /**
     * Bâtit le petit club complet PAR L'API, prêt à générer : club + saison (register/verify/approve),
     * 11 équipes, 3 gymnases avec créneaux, coachs (un sur deux équipes). Ne génère PAS encore.
     */
    private function buildSmallClubThroughApi(): void
    {
        $this->smallClubPresent = true;
        // Un club bâti par l'API ne sort d'aucun état de référence.
        ReferenceState::shared()->dropAnchor();
        $this->registerSmallClub();
        $this->seedSmallClubCategoriesTeamsVenuesCoaches();
    }

    private function registerSmallClub(): void
    {
        $ara = 'SMC' . time() . random_int(100, 999);
        $this->smallClubAra = $ara;
        $email = 'small-' . $ara . '@smoke.fr';

        $registered = $this->publicPost('register', [
            'email' => $email,
            'password' => 'Password123!',
            'firstName' => 'Petit',
            'lastName' => 'Club',
            'ara' => $ara,
            'club_name' => 'Petit club réaliste ' . $ara,
            'consent' => true,
        ]);
        if (202 !== $registered['status']) {
            throw new RuntimeException(\sprintf('inscription du petit club refusée (HTTP %d)', $registered['status']));
        }

        $rawToken = $this->pullSmallClubVerificationToken($email);
        $verified = $this->publicPost('register/verify', ['token' => $rawToken]);
        $this->smallClubToken = $this->extractSmallClubBearerCookie($verified['headers']);

        $approved = $this->apiPost('dev/approve-club-request', [], $this->smallClubToken);
        if (200 !== $approved['status']) {
            throw new RuntimeException(\sprintf('approbation du petit club refusée (HTTP %d)', $approved['status']));
        }

        $me = $this->apiGet('me', $this->smallClubToken);
        $club = $me['json']['club'] ?? null;
        $this->smallClubId = \is_array($club) && \is_string($club['id'] ?? null) ? $club['id'] : '';
        $this->smallClubUserId = \is_string($me['json']['id'] ?? null) ? (string) $me['json']['id'] : '';
        if ('' === $this->smallClubId) {
            throw new RuntimeException('le petit club n\'a pas d\'id sur /api/me après approbation');
        }
    }

    private function seedSmallClubCategoriesTeamsVenuesCoaches(): void
    {
        $categoriesResponse = $this->apiGet('sport_categories', $this->smallClubToken);
        $categories = array_values(array_filter(
            \is_array($categoriesResponse['json']['member'] ?? $categoriesResponse['json']) ? ($categoriesResponse['json']['member'] ?? $categoriesResponse['json']) : [],
            'is_array',
        ));
        $categoryIds = [];
        foreach ($categories as $category) {
            if (\is_string($category['id'] ?? null) && '' !== $category['id']) {
                $categoryIds[] = $category['id'];
            }
        }
        if ([] === $categoryIds) {
            throw new RuntimeException('un club neuf devrait porter des catégories sportives seedées — aucune trouvée');
        }

        // 11 équipes, rangs variés dont un rang S (tier 1). Catégorie prise dans la liste
        // seedée (cyclée si moins de 11 catégories) — le NOM porte l'intention métier.
        foreach ($this->smallClubTeamPlan() as $name => $plan) {
            $categoryId = $categoryIds[$plan['categoryIndex'] % \count($categoryIds)];
            $created = $this->apiPost('teams', [
                'name' => $name,
                'sportCategoryId' => $categoryId,
                'priorityTierId' => $plan['tier'],
                'sessionsPerWeek' => $plan['sessionsPerWeek'],
            ], $this->smallClubToken);
            if (!\in_array($created['status'], [200, 201], true)) {
                throw new RuntimeException(\sprintf('création de l\'équipe « %s » refusée (HTTP %d)', $name, $created['status']));
            }
            $this->smallClubTeamIds[$name] = $this->smallClubStringField($created['json'], 'id');
        }

        // 3 gymnases, chacun ouvert lun→jeu à 18:00 / 19:30 / 21:00 (12 créneaux/gymnase,
        // 36 au total) : large de quoi placer ~20 séances en laissant respirer le solveur.
        foreach (['Gymnase Centre', 'Gymnase Nord', 'Gymnase Sud'] as $venueName) {
            $venue = $this->apiPost('venues', ['name' => $venueName, 'source' => 'manual'], $this->smallClubToken);
            if (!\in_array($venue['status'], [200, 201], true)) {
                throw new RuntimeException(\sprintf('création du gymnase « %s » refusée (HTTP %d)', $venueName, $venue['status']));
            }
            $venueId = $this->smallClubStringField($venue['json'], 'id');
            $this->smallClubVenueIds[$venueName] = $venueId;

            foreach ([1, 2, 3, 4] as $dayOfWeek) {
                foreach (['18:00', '19:30', '21:00'] as $startTime) {
                    $slot = $this->apiPost('venue_training_slots', [
                        'venueId' => $venueId,
                        'dayOfWeek' => $dayOfWeek,
                        'startTime' => $startTime,
                        'durationMinutes' => 90,
                        'capacity' => 1,
                    ], $this->smallClubToken);
                    if (!\in_array($slot['status'], [200, 201], true)) {
                        throw new RuntimeException(\sprintf('création d\'un créneau de « %s » refusée (HTTP %d)', $venueName, $slot['status']));
                    }
                }
            }
        }

        // 4 coachs ; Camille coache DEUX équipes (SM1 + U13M1) — « un coach sur 2 équipes = OK »
        // (même club, mutualisation possible). Les autres coachent une équipe chacun.
        foreach (['Camille', 'Dominique', 'Sacha', 'Alex'] as $firstName) {
            $coach = $this->apiPost('coaches', ['firstName' => $firstName], $this->smallClubToken);
            if (!\in_array($coach['status'], [200, 201], true)) {
                throw new RuntimeException(\sprintf('création du coach « %s » refusée (HTTP %d)', $firstName, $coach['status']));
            }
            $this->smallClubCoachIds[$firstName] = $this->smallClubStringField($coach['json'], 'id');
        }
        $this->assignSmallClubCoach('Camille', 'SM1');
        $this->assignSmallClubCoach('Camille', 'U13M1');
        $this->assignSmallClubCoach('Dominique', 'SF1');
        $this->assignSmallClubCoach('Sacha', 'U17M1');
        $this->assignSmallClubCoach('Alex', 'U15M1');
    }

    private function assignSmallClubCoach(string $coachFirstName, string $teamName): void
    {
        $assigned = $this->apiPost('team_coaches', [
            'teamId' => $this->smallClubTeamIds[$teamName],
            'coachId' => $this->smallClubCoachIds[$coachFirstName],
            'role' => 'MAIN',
        ], $this->smallClubToken);
        if (!\in_array($assigned['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('affectation de « %s » à « %s » refusée (HTTP %d)', $coachFirstName, $teamName, $assigned['status']));
        }
    }

    /**
     * Le planning de saison validé (socle en vigueur) ; rend l'id de la version. Repris de l'état
     * `valide` (fabriqué au premier passage) si le club est celui de `nu`, restauré dans ce
     * scénario et intact depuis ; sinon génération réelle et validation, cause au journal.
     */
    private function generateAndValidateSmallClubSocle(): string
    {
        $state = ReferenceState::shared();
        $cause = null;
        if (!$state->anchored()) {
            $cause = 'club bâti par l\'API, sans état de référence';
        } else {
            // La file vide d'abord : une tâche de fond qui écrit encore ferait avancer l'ancre après lecture.
            $state->awaitQuiescence($this->smallClubId);
            if (!$state->untouchedSinceRestore()) {
                $cause = 'club modifié';
            } elseif ($state->has(ReferenceStateName::Valide)
                && ($state->recalled(ReferenceStateName::Valide)['devClock'] ?? null) !== $this->smallClubDevClock()) {
                $cause = 'horloge de dev différente';
            }
        }

        if (null !== $cause) {
            fwrite(\STDERR, \sprintf("\n[SmallClubFixture] génération réelle (%s)\n", $cause));
            $scheduleId = $this->generateSmallClubSeason();
            $this->validateSmallClubSchedule($scheduleId);

            return $scheduleId;
        }

        if (!$state->has(ReferenceStateName::Valide)) {
            return $this->fabricateSmallClubSocleReference();
        }

        $facts = $state->recalled(ReferenceStateName::Valide);
        $state->restore(ReferenceStateName::Valide, $this->smallClubId);
        $this->purgeAfterSmallClubRestore();
        $this->smallClubToken = $this->mintToken($facts['email']);
        fwrite(\STDERR, "\n[SmallClubFixture] état valide restauré\n");
        $state->anchor();

        return $facts['scheduleId'] ?? throw new RuntimeException('état de référence « valide » sans planning en mémoire');
    }

    /** Génère une version de saison et rend son id ; `$this->smallClubLastSolveSeconds` est posé. */
    private function generateSmallClubSeason(): string
    {
        $created = $this->apiPost('schedules', ['name' => 'Socle ' . date('H:i:s'), 'status' => 'DRAFT'], $this->smallClubToken);
        if (!\in_array($created['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création du planning refusée (HTTP %d)', $created['status']));
        }
        $scheduleId = $this->smallClubStringField($created['json'], 'id');

        $launched = $this->apiPost(\sprintf('schedules/%s/generate', $scheduleId), [], $this->smallClubToken);
        if (!\in_array($launched['status'], [200, 202], true)) {
            throw new RuntimeException(\sprintf('déclenchement de la génération refusé (HTTP %d)', $launched['status']));
        }

        $start = microtime(true);
        $status = $this->pollSmallClubUntilTerminal($scheduleId);
        $this->smallClubLastSolveSeconds = microtime(true) - $start;
        fwrite(\STDERR, \sprintf("\n[SmallClubFixture] solve %s en %.1fs\n", $status, $this->smallClubLastSolveSeconds));

        if ('COMPLETED' !== $status) {
            throw new RuntimeException(\sprintf('la génération du socle aurait dû aboutir (COMPLETED), obtenu « %s »', $status));
        }

        return $scheduleId;
    }

    private function validateSmallClubSchedule(string $scheduleId): void
    {
        $validated = $this->apiPost(\sprintf('schedules/%s/validate', $scheduleId), [], $this->smallClubToken);
        if (!\in_array($validated['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('validation du socle refusée (HTTP %d)', $validated['status']));
        }
    }

    /**
     * Rouvre le socle : on DÉPOINTE la version en vigueur (pointage SQL — une version choisie est
     * en lecture seule et non régénérable). C'est le geste « je rouvre mon planning pour y
     * retravailler » ; le socle sera repointé à la version régénérée par le parcours lui-même.
     */
    private function reopenSmallClubSocle(): void
    {
        $this->dbalExec(
            \sprintf('UPDATE schedule_plan SET chosen_schedule_id=NULL WHERE club_id=\'%s\' AND type=\'SEASON\'', $this->smallClubId),
            admin: true,
        );
    }

    /** Vrai si le socle de saison pointe bien la version donnée (socle en vigueur). */
    private function smallClubSocleIsChosen(string $scheduleId): bool
    {
        $count = $this->dbalScalar(
            \sprintf(
                'SELECT COUNT(*) AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' AND chosen_schedule_id=\'%s\'',
                $this->smallClubId,
                $scheduleId,
            ),
            admin: true,
        );

        return '1' === $count;
    }

    /**
     * Le lundi (Y-m-d) d'une fenêtre de `$spanDays` jours sans vacances scolaires de la zone du
     * club, à partir de « next monday +$offsetDays », en glissant de semaine en semaine. Un décor
     * relatif à aujourd'hui traverserait sinon les vacances au fil de l'année (patron des contexts
     * BCCL) ; un club sans zone scolaire n'intersecte aucune période → la première fenêtre convient.
     */
    private function smallClubFutureMonday(int $offsetDays, int $spanDays = 4): string
    {
        $monday = (int) strtotime(\sprintf('next monday +%d days', $offsetDays));
        for ($attempt = 0; $attempt < 30; ++$attempt) {
            $start = date('Y-m-d', $monday);
            $end = date('Y-m-d', (int) strtotime(\sprintf('+%d days', $spanDays), $monday));
            $hits = $this->dbalScalar(\sprintf(
                'SELECT count(*) AS behatval FROM school_holiday_period h JOIN club c ON c.school_zone = h.zone WHERE c.id=\'%s\' AND h.start_date <= \'%s\' AND h.end_date >= \'%s\'',
                $this->smallClubId,
                $end,
                $start,
            ), admin: true);
            if ('0' === $hits) {
                return $start;
            }
            $monday = (int) strtotime('+7 days', $monday);
        }

        throw new RuntimeException(\sprintf('aucune fenêtre de %d jours sans vacances scolaires pour le petit club', $spanDays));
    }

    /**
     * Déclare une période de fermeture (le vrai geste « Adapter » : POST /calendar_entries closure)
     * et rend l'identifiant de l'entrée de calendrier.
     */
    private function createSmallClubClosureEntry(string $start, string $end, string $title): string
    {
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period',
            'periodType' => 'closure',
            'title' => $title,
            'startDate' => $start,
            'endDate' => $end,
        ], $this->smallClubToken);
        if (!\in_array($entry['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('déclaration de la fermeture refusée (HTTP %d)', $entry['status']));
        }

        return $this->smallClubStringField($entry['json'], 'id');
    }

    /** Ouvre le plan de période (POST /schedule_plans, geste « Adapter ») et rend son identifiant. */
    private function openSmallClubPeriodPlan(string $entryId): string
    {
        $plan = $this->apiPost('schedule_plans', ['calendarEntryId' => $entryId], $this->smallClubToken);
        if (!\in_array($plan['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('ouverture du plan de période refusée (HTTP %d) — %s', $plan['status'], json_encode($plan['json'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)));
        }

        return $this->smallClubStringField($plan['json'], 'id');
    }

    /**
     * Crée une version overlay DRAFT sous le plan de période, la génère et attend le verdict
     * (rail `useRegenerateOverlay` : créer + generate). La version repart des DONNÉES EN COURS du
     * plan et en réépingle les verrous HARD. `$this->smallClubLastSolveSeconds` est posé.
     *
     * @return array{id: string, status: string}
     */
    private function generateSmallClubPeriodVersion(string $planId): array
    {
        $created = $this->apiPost('schedules', ['schedulePlanId' => $planId, 'status' => 'DRAFT'], $this->smallClubToken);
        if (!\in_array($created['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création de la version de période refusée (HTTP %d)', $created['status']));
        }
        $id = $this->smallClubStringField($created['json'], 'id');

        $launched = $this->apiPost(\sprintf('schedules/%s/generate', $id), [], $this->smallClubToken);
        if (!\in_array($launched['status'], [200, 202], true)) {
            throw new RuntimeException(\sprintf('déclenchement de la génération de période refusé (HTTP %d)', $launched['status']));
        }

        $start = microtime(true);
        $status = $this->pollSmallClubUntilTerminal($id);
        $this->smallClubLastSolveSeconds = microtime(true) - $start;

        return ['id' => $id, 'status' => $status];
    }

    /**
     * Transcrit le socle en vigueur dans le plan de période (POST /transcribe-from-socle) : chaque
     * séance recopiée est verrouillée HARD, sans solve. Rend l'identifiant de la version V1
     * (attendue COMPLETED).
     */
    private function transcribeSmallClubSocleToPlan(string $planId): string
    {
        $transcribed = $this->apiPost(\sprintf('schedule_plans/%s/transcribe-from-socle', $planId), [], $this->smallClubToken);
        if (!\in_array($transcribed['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('transcription du socle refusée (HTTP %d)', $transcribed['status']));
        }
        $id = $this->smallClubStringField($transcribed['json'], 'id');
        $status = $this->pollSmallClubUntilTerminal($id);
        if ('COMPLETED' !== $status) {
            throw new RuntimeException(\sprintf('la transcription du socle aurait dû aboutir (COMPLETED), obtenu « %s »', $status));
        }

        return $id;
    }

    /**
     * Verrouille (HARD, via l'API manual-edit/lock) les `$count` premières séances LIBRES (lock_level
     * NONE) de la version donnée, triées par id (déterministe). Rend la liste de leurs cases.
     *
     * @return list<array{teamId: string, venueId: string, day: int, start: string}>
     */
    private function lockFreeSmallClubSessions(string $scheduleId, int $count): array
    {
        $raw = $this->dbalScalar(
            \sprintf(
                'SELECT string_agg(row, \';\') AS behatval FROM ('
                . ' SELECT id || \'|\' || team_id || \'|\' || venue_id || \'|\' || day_of_week || \'|\' || to_char(start_time, \'HH24:MI\') AS row'
                . ' FROM schedule_slot_template WHERE schedule_id=\'%s\' AND lock_level=\'NONE\' ORDER BY id LIMIT %d'
                . ') q',
                $scheduleId,
                $count,
            ),
            admin: true,
        );
        $rows = '' === $raw ? [] : explode(';', $raw);
        if ($count !== \count($rows)) {
            throw new RuntimeException(\sprintf('la version devait porter %d séances libres à verrouiller (trouvées : %d)', $count, \count($rows)));
        }

        $cells = [];
        foreach ($rows as $encoded) {
            $cols = explode('|', $encoded);
            if (5 !== \count($cols)) {
                throw new RuntimeException('format de séance inattendu au verrouillage');
            }
            [$slotId, $teamId, $venueId, $day, $start] = $cols;
            $locked = $this->apiPost(\sprintf('schedule-slots/%s/manual-edit/lock', $slotId), ['lockLevel' => 'HARD'], $this->smallClubToken);
            if (200 !== $locked['status']) {
                throw new RuntimeException(\sprintf('le verrouillage d\'une séance a répondu %d (200 attendu)', $locked['status']));
            }
            $cells[] = ['teamId' => $teamId, 'venueId' => $venueId, 'day' => (int) $day, 'start' => $start];
        }

        return $cells;
    }

    /**
     * Vrai si CHAQUE case donnée porte, dans la version donnée, une séance HARD de la même équipe au
     * même gymnase/jour/heure (le verrou est revenu à l'identique).
     *
     * @param list<array{teamId: string, venueId: string, day: int, start: string}> $cells
     */
    private function smallClubSessionsStillLockedAt(string $scheduleId, array $cells): bool
    {
        foreach ($cells as $cell) {
            $count = (int) $this->dbalScalar(
                \sprintf(
                    'SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\' AND venue_id=\'%s\' AND day_of_week=%d AND to_char(start_time, \'HH24:MI\')=\'%s\' AND lock_level=\'HARD\'',
                    $scheduleId,
                    $cell['teamId'],
                    $cell['venueId'],
                    $cell['day'],
                    $cell['start'],
                ),
                admin: true,
            );
            if ($count < 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Fin de scénario : la base est rendue sans petit club (restauration de `sans_club`). Sans
     * effet au second appel. Une tâche de fond encore vivante après 30 s lève une erreur et la
     * base n'est PAS restaurée : forcer tuerait une transaction en vol, que Messenger rejouerait
     * sur le club repris, aux mêmes identifiants ; le scénario suivant repart d'une base non rendue.
     */
    private function teardownSmallClub(): void
    {
        ReferenceState::shared()->dropAnchor();
        if (!$this->smallClubPresent) {
            return;
        }
        $this->smallClubPresent = false;

        ReferenceState::shared()->restore(ReferenceStateName::SansClub, '' === $this->smallClubId ? null : $this->smallClubId);
    }

    private function pullSmallClubVerificationToken(string $email): string
    {
        $mailpitBase = rtrim((string) (getenv('BEHAT_MAILPIT_BASE') ?: 'http://mailpit:8025'), '/');
        for ($attempt = 0; $attempt < 20; ++$attempt) {
            $search = $this->httpGet($mailpitBase . '/api/v1/search?query=' . rawurlencode('to:' . $email));
            $messages = $search['json']['messages'] ?? [];
            $messageId = \is_array($messages) && isset($messages[0]['ID']) && \is_string($messages[0]['ID']) ? $messages[0]['ID'] : '';
            if ('' !== $messageId) {
                $message = $this->httpGet($mailpitBase . '/api/v1/message/' . $messageId);
                $text = $message['json']['Text'] ?? '';
                if (\is_string($text) && 1 === preg_match('#verify-email/([a-f0-9]{64})#', $text, $m)) {
                    return $m[1];
                }
            }
            sleep(1);
        }

        throw new RuntimeException('aucun e-mail de vérification du petit club trouvé dans le webmail — la file est-elle consommée ?');
    }

    /**
     * @param array<string, list<string>> $headers
     */
    private function extractSmallClubBearerCookie(array $headers): string
    {
        foreach ($headers['set-cookie'] ?? [] as $cookie) {
            if (1 === preg_match('/^BEARER=([^;]+)/', $cookie, $m)) {
                return $m[1];
            }
        }

        throw new RuntimeException('la vérification du petit club n\'a pas posé le cookie de session');
    }

    private function pollSmallClubUntilTerminal(string $scheduleId): string
    {
        $deadline = time() + 300;
        $status = '';
        do {
            $response = $this->apiGet(\sprintf('schedules/%s', $scheduleId), $this->smallClubToken);
            if (200 !== $response['status']) {
                throw new RuntimeException(\sprintf('lecture du planning en échec (HTTP %d)', $response['status']));
            }
            $status = $this->smallClubStringField($response['json'], 'status');
            if (\in_array($status, ['COMPLETED', 'FAILED'], true)) {
                return $status;
            }
            sleep(1);
        } while (time() < $deadline);

        throw new RuntimeException(\sprintf('la génération du socle n\'a pas abouti dans le délai (dernier statut « %s »)', $status));
    }

    /**
     * @param array<mixed> $json
     */
    private function smallClubStringField(array $json, string $field): string
    {
        $value = $json[$field] ?? null;
        if (!\is_string($value) || '' === $value) {
            throw new RuntimeException(\sprintf('champ « %s » absent de la réponse de l\'API', $field));
        }

        return $value;
    }
}
