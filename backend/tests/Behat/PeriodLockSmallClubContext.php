<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * P1/P3 — un verrou HARD de PLAN DE PÉRIODE est souverain à la régénération (axe planning
 * lifecycle, ADR-0002), sur le PETIT CLUB réaliste ({@see SmallClubFixtureTrait}, palier 60 s).
 *
 * Trois promesses distinctes du cycle de vie des plans de période, chacune de bout en bout contre
 * la vraie API et le vrai moteur (rail async Messenger → worker → moteur → import) :
 *   - une version overlay se génère sur la grille PROPRE de la période et ses verrous HARD
 *     survivent à « Régénérer » : la version nouvelle repart des DONNÉES EN COURS et les réépingle ;
 *   - « Régénérer » repart TOUJOURS de la dernière version terminée — même à la deuxième
 *     régénération, les verrous ne se perdent pas d'une génération à l'autre ;
 *   - « Charger » fait des verrous d'une version plus ANCIENNE les données en cours : la
 *     régénération qui suit repart de SES verrous, non de la version la plus récente ;
 *   - ces verrous chargés comptent comme des séances : réduite pour la période sous le nombre de ses séances
 *     verrouillées, une équipe est bloquée au Récap et à la génération, par le même motif ;
 *   - une séance verrouillée ne se dit « réservée » que si une réservation de SON plan occupe sa
 *     case : posée sur une case réservée au planning de saison, elle revient de la régénération de
 *     la période épinglée à la main, pas réservée.
 *
 * Remplace, sur un décor léger (palier 60 s au lieu de ~600 s sur le BCCL complet), les trois
 * scénarios de période de `un-verrou-est-souverain.feature` (régénération d'un plan de période)
 * ET le smoke « une génération overlay aboutit » de `plan-de-periode-en-overlay.feature:9` —
 * l'aboutissement overlay est prouvé par le décor de chaque scénario (la version source COMPLETED).
 *
 * Tout est bâti et jeté PAR L'API : le teardown du petit club ({@see SmallClubFixtureTrait}) purge
 * le workspace entier (plan de période, entrée, versions, verrous compris), aucune restauration de
 * pointeur de seed n'est nécessaire — contrairement aux contexts BCCL qu'il remplace.
 */
final class PeriodLockSmallClubContext extends BaseContext
{
    use SmallClubFixtureTrait;

    /** Équipe à deux séances, toutes deux verrouillées dans la version chargée, réduite à une séance pour la période. */
    private const string REDUCED_TEAM = 'U20M1';

    /** Équipe dont une séance est réservée au planning de SAISON (jamais réservée dans la période). */
    private const string RESERVED_TEAM = 'SM1';

    /** ISO-8601 : 1 = lundi. */
    private const array DAY_NAMES = [1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi', 5 => 'vendredi', 6 => 'samedi', 7 => 'dimanche'];

    private string $periodPlanId = '';

    /** Version dont on verrouille des séances libres (overlay source, ou v1 ancienne pour « Charger »). */
    private string $sourceVersionId = '';

    /** @var list<array{teamId: string, venueId: string, day: int, start: string}> */
    private array $lockedCells = [];

    private string $lastRegeneratedId = '';

    /** @var array{teamId: string, venueId: string, day: int, start: string} case réservée au planning de saison */
    private array $reservedCell = ['teamId' => '', 'venueId' => '', 'day' => 0, 'start' => ''];

    private string $finalStatus = '';

    private string $periodEntryId = '';

    private string $reductionId = '';

    /** Les séances de l'équipe réduite dans la période, avant la réduction (lot 6, PR 8c : « rendre » les reprend). */
    private int $sessionsBeforeReduction = 0;

    private string $periodBlocker = '';

    /** @var array{created: int, generate: int, json: array<mixed>, statusBeforeRemoval: string, removed: int} */
    private array $refusedGeneration = ['created' => 0, 'generate' => 0, 'json' => [], 'statusBeforeRemoval' => '', 'removed' => 0];

    #[Given('un petit club réaliste dont le planning de saison est en vigueur, avec un plan de période portant une version overlay terminée')]
    public function unPetitClubAvecPlanDePeriodeOverlay(): void
    {
        $this->buildSmallClub();
        $this->generateAndValidateSmallClubSocle();

        $start = $this->smallClubFutureMonday(49);
        $end = date('Y-m-d', (int) strtotime($start . ' +4 days'));
        $entryId = $this->createSmallClubClosureEntry($start, $end, 'Fermeture — verrou de période (petit club)');
        $this->periodPlanId = $this->openSmallClubPeriodPlan($entryId);

        // La génération overlay doit aboutir sur la grille PROPRE de la période (remplace
        // `plan-de-periode-en-overlay.feature:9`) : la version source COMPLETED l'atteste.
        $overlay = $this->generateSmallClubPeriodVersion($this->periodPlanId);
        if ('COMPLETED' !== $overlay['status']) {
            throw new RuntimeException(\sprintf('la génération overlay de période aurait dû aboutir (COMPLETED), obtenu « %s »', $overlay['status']));
        }
        $this->sourceVersionId = $overlay['id'];
    }

    #[Given('un petit club réaliste dont le planning de saison, où SM1 a une séance réservée, est en vigueur, avec un plan de période jetable portant une version transcrite plus ancienne que les données en cours')]
    public function unPetitClubAvecPlanDePeriodeJetableAncienne(): void
    {
        $this->buildSmallClub();

        // Réservation du planning de SAISON (schedulePlanId null), posée avant toute version : la case
        // se prend dans la grille. Le socle place SM1 sur cette case ; la période, elle, n'a aucune
        // réservation — la séance transcrite y est un épinglage de gestion (MANUAL).
        $this->reservedCell = ['teamId' => $this->smallClubTeamIds[self::RESERVED_TEAM], 'venueId' => $this->smallClubVenueIds['Gymnase Centre'], 'day' => 2, 'start' => '18:00'];
        $reserved = $this->apiPost('reservations', [
            'teamId' => $this->reservedCell['teamId'],
            'venueId' => $this->reservedCell['venueId'],
            'dayOfWeek' => $this->reservedCell['day'],
            'startTime' => $this->reservedCell['start'],
            'durationMinutes' => 90,
            'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
        ], $this->smallClubToken);
        if (!\in_array($reserved['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('la réservation de %s au planning de saison a répondu %d (201 attendu) : %s', self::RESERVED_TEAM, $reserved['status'], json_encode($reserved['json'], \JSON_UNESCAPED_UNICODE)));
        }

        $socleId = $this->generateAndValidateSmallClubSocle();
        if ('HARD|RESERVATION' !== $this->reservedCellLock($socleId)) {
            throw new RuntimeException(\sprintf('décor : le socle devait placer %s sur sa case réservée, verrouillée RESERVATION (obtenu « %s »)', self::RESERVED_TEAM, $this->reservedCellLock($socleId)));
        }

        $start = $this->smallClubFutureMonday(49);
        $end = date('Y-m-d', (int) strtotime($start . ' +4 days'));
        $this->periodEntryId = $this->createSmallClubClosureEntry($start, $end, 'Fermeture — Charger les verrous (petit club)');
        $this->periodPlanId = $this->openSmallClubPeriodPlan($this->periodEntryId);

        // v1 = transcription du socle (COMPLETED sans solve), la version plus ANCIENNE que « Charger »
        // désignera. On verrouille sur ELLE.
        $this->sourceVersionId = $this->transcribeSmallClubSocleToPlan($this->periodPlanId);
        if ('HARD|MANUAL' !== $this->reservedCellLock($this->sourceVersionId)) {
            throw new RuntimeException(\sprintf('décor : la version transcrite devait porter %s sur la case réservée du socle, épinglée MANUAL (obtenu « %s »)', self::RESERVED_TEAM, $this->reservedCellLock($this->sourceVersionId)));
        }

        // La transcription verrouille HARD (origine MANUAL) TOUTE séance copiée : pour éprouver
        // « verrouiller des séances LIBRES », on en DÉVERROUILLE deux (→ NONE sur v1). Jamais celles
        // de SM1 : sa séance sur la case réservée doit rester épinglée jusqu'à la régénération finale.
        $toFree = $this->dbalScalar(
            \sprintf(
                'SELECT string_agg(id::text, \',\') AS behatval FROM ('
                . ' SELECT id FROM schedule_slot_template WHERE schedule_id=\'%s\' AND lock_level=\'HARD\' AND lock_origin=\'MANUAL\' AND team_id<>\'%s\' ORDER BY id LIMIT 2'
                . ') q',
                $this->sourceVersionId,
                $this->reservedCell['teamId'],
            ),
            admin: true,
        );
        $freeIds = '' === $toFree ? [] : array_values(array_filter(explode(',', $toFree), static fn (string $v): bool => 1 === preg_match('/^[0-9a-f-]{36}$/i', $v)));
        if (2 !== \count($freeIds)) {
            throw new RuntimeException('la transcription du socle aurait dû porter au moins deux séances HARD (MANUAL) à déverrouiller');
        }
        foreach ($freeIds as $slotId) {
            $unlocked = $this->apiPost(\sprintf('schedule-slots/%s/manual-edit/lock', $slotId), ['lockLevel' => 'NONE'], $this->smallClubToken);
            if (200 !== $unlocked['status']) {
                throw new RuntimeException(\sprintf('le déverrouillage d\'une séance transcrite a répondu %d (200 attendu)', $unlocked['status']));
            }
        }

        // Une régénération → v2, qui devient les DONNÉES EN COURS. Sans « Charger », la régénération
        // finale repartirait de v2 et perdrait les verrous de v1 : c'est ce que le scénario éprouve.
        $v2 = $this->generateSmallClubPeriodVersion($this->periodPlanId);
        if ('COMPLETED' !== $v2['status']) {
            throw new RuntimeException(\sprintf('la version « données en cours » aurait dû aboutir (COMPLETED), obtenu « %s »', $v2['status']));
        }
    }

    #[Given('deux séances libres de cette version du petit club verrouillées en dur')]
    public function deuxSeancesLibresVerrouillees(): void
    {
        $this->lockedCells = $this->lockFreeSmallClubSessions($this->sourceVersionId, 2);
    }

    /** « Charger » (lot conception 5, PR 3) : la route unique remet les réglages du plan et fait de ses verrous la source. */
    #[When('je charge cette version du petit club')]
    public function jeChargeLesVerrous(): void
    {
        $loaded = $this->apiPost(\sprintf('schedules/%s/load', $this->sourceVersionId), [], $this->smallClubToken);
        if (200 !== $loaded['status']) {
            throw new RuntimeException(\sprintf('« Charger » la version a répondu %d (200 attendu) — %s', $loaded['status'], json_encode($loaded['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[When('je régénère le plan de période du petit club')]
    #[When('je régénère encore le plan de période du petit club')]
    public function jeRegenereLePlanDePeriode(): void
    {
        $overlay = $this->generateSmallClubPeriodVersion($this->periodPlanId);
        $this->lastRegeneratedId = $overlay['id'];
        $this->finalStatus = $overlay['status'];
    }

    #[Then('la régénération aboutit et les deux séances reviennent verrouillées, aux mêmes cases')]
    public function lesDeuxSeancesReviennentVerrouillees(): void
    {
        if ('COMPLETED' !== $this->finalStatus) {
            throw new RuntimeException(\sprintf('la régénération du plan de période aurait dû aboutir (COMPLETED), obtenu « %s »', $this->finalStatus));
        }
        if ([] === $this->lockedCells) {
            throw new RuntimeException('aucune séance verrouillée à vérifier — le décor a-t-il bien verrouillé ?');
        }
        if (!$this->smallClubSessionsStillLockedAt($this->lastRegeneratedId, $this->lockedCells)) {
            throw new RuntimeException('une séance verrouillée d\'un plan de période aurait dû revenir VERROUILLÉE (HARD) à la même case après régénération');
        }
    }

    /**
     * Une séance ne se dit « réservée » que si une réservation de SON plan occupe sa case : la période
     * n'a pas la réservation du planning de saison, la séance de SM1 y revient donc épinglée à la main
     * (MANUAL, révocable), jamais RESERVATION.
     */
    #[Then('la séance de SM1 posée sur la case réservée du planning de saison revient épinglée à la main, pas réservée')]
    public function laSeanceDeSm1RevientEpingleeALaMain(): void
    {
        $lock = $this->reservedCellLock($this->lastRegeneratedId);
        if ('HARD|MANUAL' !== $lock) {
            throw new RuntimeException(\sprintf('dans la période, la séance de %s sur la case réservée du planning de saison doit revenir épinglée à la main (HARD|MANUAL) — obtenu « %s »', self::RESERVED_TEAM, $lock));
        }
    }

    #[When('je réduis à une séance pour cette période une équipe dont les deux séances sont verrouillées')]
    public function jeReduisUneEquipeVerrouillee(): void
    {
        $locked = (int) $this->dbalScalar(
            \sprintf(
                'SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\' AND lock_level=\'HARD\'',
                $this->sourceVersionId,
                $this->smallClubTeamIds[self::REDUCED_TEAM],
            ),
            admin: true,
        );
        if (2 !== $locked) {
            throw new RuntimeException(\sprintf('décor : %s devrait avoir ses deux séances verrouillées dans la version chargée (trouvées : %d)', self::REDUCED_TEAM, $locked));
        }

        // Lot 6, PR 8c : la réduction s'écrit sur la ligne de l'équipe dans le plan de la période.
        $line = $this->planLine('plan_teams', $this->periodPlanId, $this->smallClubTeamIds[self::REDUCED_TEAM], $this->smallClubToken);
        $this->sessionsBeforeReduction = (int) $line['sessionsPerWeek'];
        $created = $this->apiPut(\sprintf('plan_teams/%s', (string) $line['id']), [
            'participates' => true,
            'sessionsPerWeek' => 1,
        ], $this->smallClubToken);
        if (!\in_array($created['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('la réduction de %s pour la période a répondu %d (201 attendu) : %s', self::REDUCED_TEAM, $created['status'], json_encode($created['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->reductionId = $this->smallClubStringField($created['json'], 'id');
    }

    /** Le motif nomme les deux séances verrouillées de l'équipe dans la version chargée : jour, heures, gymnase. */
    #[Then('le récapitulatif de la période bloque et nomme ses deux séances')]
    public function leRecapDeLaPeriodeBloqueEtNommeSesDeuxSeances(): void
    {
        $this->periodBlocker = $this->reducedTeamBlocker();
        $raw = $this->dbalScalar(
            \sprintf(
                'SELECT string_agg(venue_id || \'|\' || day_of_week || \'|\' || to_char(start_time, \'HH24:MI\'), \';\') AS behatval'
                . ' FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'',
                $this->sourceVersionId,
                $this->smallClubTeamIds[self::REDUCED_TEAM],
            ),
            admin: true,
        );
        foreach ('' === $raw ? [] : explode(';', $raw) as $session) {
            [$venueId, $day, $start] = explode('|', $session);
            $hours = \sprintf('%s-%s', $start, date('H:i', (int) strtotime($start . ' +90 minutes')));
            foreach ([self::DAY_NAMES[(int) $day], $hours, (string) array_search($venueId, $this->smallClubVenueIds, true)] as $expected) {
                if (!str_contains($this->periodBlocker, $expected)) {
                    throw new RuntimeException(\sprintf('le motif doit nommer chaque séance verrouillée de %s (« %s » attendu) — obtenu : « %s »', self::REDUCED_TEAM, $expected, $this->periodBlocker));
                }
            }
        }
    }

    /** Le geste de l'étape Génération : créer la version, la générer ; refusée, l'écran la supprime. */
    #[When('j\'essaie de générer le plan de période du petit club')]
    public function jEssaieDeGenererLePlanDePeriode(): void
    {
        $created = $this->apiPost('schedules', ['schedulePlanId' => $this->periodPlanId, 'status' => 'DRAFT'], $this->smallClubToken);
        $this->refusedGeneration['created'] = $created['status'];
        $id = $this->smallClubStringField($created['json'], 'id');

        $launched = $this->apiPost(\sprintf('schedules/%s/generate', $id), [], $this->smallClubToken);
        $this->refusedGeneration['generate'] = $launched['status'];
        $this->refusedGeneration['json'] = $launched['json'];
        if (422 !== $launched['status']) {
            // Partie en file : on attend son verdict pour ne laisser aucune génération fantôme au créneau suivant.
            $this->pollSmallClubUntilTerminal($id);

            return;
        }
        $this->refusedGeneration['statusBeforeRemoval'] = (string) ($this->apiGet(\sprintf('schedules/%s', $id), $this->smallClubToken)['json']['status'] ?? '');
        $this->refusedGeneration['removed'] = $this->apiDelete(\sprintf('schedules/%s', $id), $this->smallClubToken)['status'];
    }

    #[Then('c\'est refusé par le même motif, et la version créée est retirée sans rien mettre en file')]
    public function cEstRefuseParLeMemeMotifRienEnFile(): void
    {
        $refused = $this->refusedGeneration;
        if (422 !== $refused['generate'] || true !== ($refused['json']['blocker'] ?? null)) {
            throw new RuntimeException(\sprintf('la génération de période devait être refusée comme un blocage (422, blocker) — reçu %d : %s', $refused['generate'], json_encode($refused['json'], \JSON_UNESCAPED_UNICODE)));
        }
        if ($this->periodBlocker !== ($refused['json']['error'] ?? null)) {
            throw new RuntimeException(\sprintf('le guichet doit dire le motif du Récap de la période mot pour mot — Récap : « %s », guichet : %s', $this->periodBlocker, json_encode($refused['json'], \JSON_UNESCAPED_UNICODE)));
        }
        if ('DRAFT' !== $refused['statusBeforeRemoval']) {
            throw new RuntimeException(\sprintf('rien ne part en file : la version refusée devait rester DRAFT, obtenu « %s »', $refused['statusBeforeRemoval']));
        }
        if (!\in_array($refused['removed'], [200, 204], true)) {
            throw new RuntimeException(\sprintf('la version refusée devait se retirer (204), reçu %d', $refused['removed']));
        }
    }

    #[When('je lui rends sa seconde séance pour cette période')]
    public function jeLuiRendsSaSeconde(): void
    {
        $removed = $this->apiPut(\sprintf('plan_teams/%s', $this->reductionId), ['sessionsPerWeek' => $this->sessionsBeforeReduction], $this->smallClubToken);
        if (!\in_array($removed['status'], [200, 204], true)) {
            throw new RuntimeException(\sprintf('le retrait de la réduction a répondu %d (204 attendu)', $removed['status']));
        }
    }

    #[Then('le récapitulatif de la période ne bloque plus')]
    public function leRecapDeLaPeriodeNeBloquePlus(): void
    {
        $blockers = $this->periodRecapBlockers();
        if ([] !== $blockers) {
            throw new RuntimeException(\sprintf('le récapitulatif de la période ne devrait plus rien bloquer — blocages : %s', json_encode($blockers, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        $this->teardownSmallClub();
    }

    /** « niveau|origine » de la séance de l'équipe réservée sur sa case, dans la version donnée ('' si absente). */
    private function reservedCellLock(string $scheduleId): string
    {
        return $this->dbalScalar(
            \sprintf(
                'SELECT string_agg(lock_level || \'|\' || coalesce(lock_origin, \'\'), \';\') AS behatval FROM schedule_slot_template'
                . ' WHERE schedule_id=\'%s\' AND team_id=\'%s\' AND venue_id=\'%s\' AND day_of_week=%d AND to_char(start_time, \'HH24:MI\')=\'%s\'',
                $scheduleId,
                $this->reservedCell['teamId'],
                $this->reservedCell['venueId'],
                $this->reservedCell['day'],
                $this->reservedCell['start'],
            ),
            admin: true,
        );
    }

    /** @return list<string> */
    private function periodRecapBlockers(): array
    {
        $recap = $this->apiPost('constraints/validate', ['calendarEntryId' => $this->periodEntryId], $this->smallClubToken);
        if (!\in_array($recap['status'], [200, 422], true) || !\is_array($recap['json']['blockers'] ?? null)) {
            throw new RuntimeException(\sprintf('le récapitulatif de la période doit répondre 200 ou 422 avec la liste blockers — reçu %d : %s', $recap['status'], json_encode($recap['json'], \JSON_UNESCAPED_UNICODE)));
        }

        return array_values(array_map(strval(...), $recap['json']['blockers']));
    }

    private function reducedTeamBlocker(): string
    {
        $blockers = $this->periodRecapBlockers();
        $mine = array_values(array_filter($blockers, static fn (string $blocker): bool => str_contains($blocker, self::REDUCED_TEAM)));
        if (1 !== \count($mine)) {
            throw new RuntimeException(\sprintf('le récapitulatif de la période devrait bloquer %s par un motif, un seul — blocages : %s', self::REDUCED_TEAM, json_encode($blockers, \JSON_UNESCAPED_UNICODE)));
        }

        return $mine[0];
    }
}
