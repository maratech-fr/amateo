<?php

declare(strict_types=1);

namespace App\Service;

use App\Controller\GroupReservationController;
use App\Entity\Reservation;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\Team;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Plans\PlanComposition;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * P2-46 PR-2 — MAISON UNIQUE de la règle d'occupation exclusive des créneaux de réservation.
 *
 * Une réservation de GROUPE s'éclate en N verrous HARD sur UNE case ; le moteur lit une case
 * entièrement verrouillée par un bloc déclaré comme UNE séance commune CERTAINE
 * (`add_shared_block_constraints`). Cinq règles gardent cette sémantique à l'ÉCRITURE,
 * là où le gestionnaire peut encore comprendre son geste — plutôt qu'en 422-FAILED du solve, loin
 * de sa cause (`engine/tests/semantic/test_shared_block_semantics.py:170-179`) :
 *
 *  (a) EXCLUSIVITÉ    — une réservation de bloc exige un créneau VIDE de toute autre réservation
 *                       de la même portée ;
 *  (b) RÉCIPROQUE     — une réservation INDIVIDUELLE est refusée si la case porte déjà un bloc
 *                       COMPLET (dérivé : l'ensemble des équipes réservées == les membres d'un
 *                       {@see SharedTrainingBlock} de la même portée — zéro marqueur stocké) ;
 *  (c) PLAFOND        — après écriture, le nombre de cases « bloc-complètes » d'un bloc reste
 *                       ≤ `commonSessions` (au-delà, `Σ b == commonSessions` est contradictoire → INFEASIBLE) ;
 *  (d) PLAFOND MEMBRE — chaque membre reste sous son `sessionsPerWeek` EFFECTIF
 *                       (la ligne de l'équipe dans le plan, {@see PlanComposition}) ;
 *  (e) CAPACITÉ       — une réservation individuelle ne dépasse pas la capacité du créneau, même
 *                       sémantique que le front (`capacity` sur gymnase divisible, sinon 1) — un
 *                       bloc complet compte pour UN occupant (cohérent avec l'exemption moteur) ;
 *  (f) BUDGET SOLO    — (P2-60) une réservation individuelle ne dépasse pas le résidu solo de
 *                       l'équipe R(T) = S(T) − B(T) ({@see SoloReservationBudget}). Réserver une
 *                       équipe dont TOUTES les séances viennent d'un bloc est un geste sans objet
 *                       que le moteur rendrait INFEASIBLE — on l'interdit à la source. Une
 *                       réservation qui COMPLÈTE une case bloc n'est pas individuelle (exemptée).
 *
 * La PORTÉE (le plan : de saison pour le socle, ou de période) borne toutes les lectures : deux mondes distincts,
 * jamais d'union (le filtre tenant Doctrine ajoute le club + la saison courants).
 *
 * P2-51 PR-7 — le {@see SharedTrainingBlock} est la SEULE notion de mutualisation (le modèle groupe
 * K est retiré) : le rail batch et le rail unitaire ne connaissent plus que le bloc.
 */
final class ReservationGroupOccupancy
{
    /**
     * Message HUMAIN de la règle (a) EXCLUSIVITÉ — SOURCE UNIQUE. Partagé avec le foyer aval de
     * {@see GroupReservationController} : quand une course concurrente franchit
     * cette garde amont et bute sur l'index `uniq_reservation_case_team`, le 422 rend le MÊME
     * texte (jamais une copie — la divergence ferait dire deux choses de la même règle).
     */
    public const string SLOT_ALREADY_OCCUPIED = 'Ce créneau est déjà occupé par d\'autres réservations : un entraînement mutualisé demande un créneau entièrement libre. Choisissez un créneau vide, ou retirez d\'abord les réservations en place.';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PlanComposition $planComposition,
        private readonly SoloReservationBudget $soloReservationBudget,
    ) {}

    /**
     * MAISON UNIQUE de la dérivation « case complète » : les réservations posées sur les cases
     * (gymnase, jour, heure HH:MM) dont l'ensemble des équipes réservées est EXACTEMENT le jeu de
     * membres passé. Statique et pure — l'appelant borne d'abord les réservations à UNE portée (le
     * filtre tenant à l'écriture). Sert le plafond (c) du rail batch de bloc.
     *
     * @param list<Reservation>   $reservations réservations d'UNE portée déjà bornée par l'appelant
     * @param array<string, true> $memberSet    le jeu de membres du bloc
     *
     * @return list<Reservation>
     */
    public static function reservationsOnGroupCompleteCases(array $reservations, array $memberSet): array
    {
        if ([] === $memberSet) {
            return [];
        }

        $byCase = [];
        foreach ($reservations as $reservation) {
            // Lot 4bis — un créneau LIBRE (teamId null) n'est pas une équipe : il ne compose pas
            // un jeu de membres et n'entre donc jamais dans la dérivation « case bloc-complète »
            // (reco A : le créneau libre est ignoré de la case bloc-complète).
            if (null === $reservation->getTeamId()) {
                continue;
            }
            $key = $reservation->getVenueId() . '|' . $reservation->getDayOfWeek() . '|' . $reservation->getStartTime()->format('H:i');
            $byCase[$key][] = $reservation;
        }

        $result = [];
        foreach ($byCase as $caseReservations) {
            $teamSet = [];
            foreach ($caseReservations as $reservation) {
                $teamSet[$reservation->getTeamId()] = true;
            }
            if (self::setsEqual($teamSet, $memberSet)) {
                foreach ($caseReservations as $reservation) {
                    $result[] = $reservation;
                }
            }
        }

        return $result;
    }

    /**
     * MAISON UNIQUE de la règle (b) réciproque : l'identité du PREMIER bloc dont les membres sont
     * EXACTEMENT l'ensemble réservé (comparaison d'ENSEMBLES, insensible à l'ordre), sinon `null`. Un
     * ensemble réservé vide ne complète jamais un bloc. Statique et pure — l'appelant borne d'abord
     * les blocs et les réservations à UNE portée. MIROIR MÉCANIQUE du front
     * `wizard/lib/blockOccupancy.ts::completeBlockOnCase` ({@see ReservationBlockOccupancyMirrorParityTest}).
     *
     * @param array<string, true>                $reservedSet équipes réservées sur la case
     * @param array<string, array<string, true>> $blocks      blockId => jeu de membres
     */
    public static function matchingBlock(array $reservedSet, array $blocks): ?string
    {
        if ([] === $reservedSet) {
            return null;
        }
        foreach ($blocks as $blockId => $memberSet) {
            if (self::setsEqual($memberSet, $reservedSet)) {
                return (string) $blockId;
            }
        }

        return null;
    }

    /**
     * Le refus d'un geste qui laisserait un groupe avec moins de séances communes que de cases réservées
     * (décision fondateur 2026-10-30) : la génération suivante sortirait en échec. Une seule phrase,
     * partagée par l'écran, la mutualisation et l'import.
     */
    public static function belowReservedSessionsMessage(int $reservedSessions): string
    {
        return 1 === $reservedSessions
            ? '1 séance commune est réservée pour ce groupe. Retirez d\'abord une réservation à l\'étape Réservations.'
            : \sprintf('%d séances communes sont réservées pour ce groupe. Retirez d\'abord une réservation à l\'étape Réservations.', $reservedSessions);
    }

    /**
     * @param array<string, true> $a
     * @param array<string, true> $b
     */
    private static function setsEqual(array $a, array $b): bool
    {
        return \count($a) === \count($b) && [] === array_diff_key($a, $b) && [] === array_diff_key($b, $a);
    }

    /**
     * P2-51 — rail BATCH de mutualisation par BLOC. Une séance de bloc s'éclate en N verrous d'UNE
     * case et doit rester UNE occupation. Règles (a) exclusivité, (c) plafond `commonSessions`,
     * (d) plafond par membre. Les règles (b)/(e) du rail unitaire comptent en plus un BLOC complet
     * comme UN occupant ({@see occupantCount}, {@see reservedSetMatchesABlock}).
     *
     * ⚠ Le plafond (c) réutilise {@see groupCompleteCaseCount} — pur, indexé sur le JEU DE MEMBRES,
     * pas sur l'identité bloc : « cases dont l'ensemble réservé est EXACTEMENT ces membres ».
     *
     * @param list<string> $memberTeamIds
     */
    public function assertBlockReservationAllowed(
        SharedTrainingBlock $block,
        array $memberTeamIds,
        string $venueId,
        int $dayOfWeek,
        DateTimeImmutable $startTime,
        string $schedulePlanId,
    ): void {
        foreach ($memberTeamIds as $teamId) {
            $this->assertParticipates($teamId, $schedulePlanId);
        }

        // (a) EXCLUSIVITÉ — le créneau visé doit être VIDE de toute autre réservation.
        if ([] !== $this->reservationsOnCase($venueId, $dayOfWeek, $startTime, $schedulePlanId)) {
            throw new UnprocessableEntityHttpException(self::SLOT_ALREADY_OCCUPIED);
        }

        // (c) PLAFOND — la case visée est vide (règle a), elle deviendra « bloc-complète » : les
        // cases déjà complètes + celle-ci ne doivent pas dépasser le nombre de séances communes.
        $memberSet = array_fill_keys($memberTeamIds, true);
        if ($this->groupCompleteCaseCount($memberSet, $schedulePlanId) + 1 > $block->getCommonSessions()) {
            throw new UnprocessableEntityHttpException(\sprintf('Cette mutualisation a déjà ses %d séance(s) commune(s) placée(s) : vous ne pouvez pas en réserver davantage. Retirez une séance mutualisée avant d\'en ajouter une autre.', $block->getCommonSessions()));
        }

        // (d) PLAFOND MEMBRE — la séance ajoute une réservation à CHAQUE membre : aucun ne doit
        // franchir son nombre de séances hebdomadaires effectif.
        $teamRepository = $this->entityManager->getRepository(Team::class);
        foreach ($memberTeamIds as $teamId) {
            $team = $teamRepository->findOneBy(['id' => $teamId]);
            if (!$team instanceof Team) {
                continue; // le contrôleur a résolu les membres sous le tenant ; défense de contrat.
            }
            $ceiling = $this->planComposition->lineOf($schedulePlanId, $teamId)->getSessionsPerWeek();
            if ($this->teamReservationCount($teamId, $schedulePlanId) + 1 > $ceiling) {
                throw new UnprocessableEntityHttpException(\sprintf('L\'équipe « %s » atteint déjà son nombre de séances par semaine (%d) : cette séance mutualisée le dépasserait. Réduisez ses autres réservations, ou augmentez son nombre de séances.', $team->getName(), $ceiling));
            }
        }
    }

    /**
     * Rail UNITAIRE : règles (b) réciproque, (e) capacité, (f) budget solo (P2-60).
     *
     * `$clubId`/`$seasonId` bornent le budget solo (règle f) ; `null` (contexte non-HTTP) la
     * neutralise, faute de portée club+saison à opposer.
     */
    public function assertIndividualReservationAllowed(
        string $teamId,
        string $venueId,
        int $dayOfWeek,
        DateTimeImmutable $startTime,
        string $schedulePlanId,
        ?string $clubId = null,
        ?string $seasonId = null,
        string $actionContext = 'planning',
    ): void {
        $this->assertParticipates($teamId, $schedulePlanId);
        $reserved = $this->reservedTeamSetOnCase($venueId, $dayOfWeek, $startTime, $schedulePlanId);

        // (b) RÉCIPROQUE — la case porte-t-elle DÉJÀ un BLOC complet ? (dérivé, pas stocké :
        // l'ensemble réservé est EXACTEMENT le jeu de membres d'un bloc de la même portée). Un bloc
        // réservé occupe la case en entier.
        if ($this->reservedSetMatchesABlock($reserved, $schedulePlanId)) {
            throw new UnprocessableEntityHttpException('Ce créneau est réservé à un entraînement mutualisé — le bloc l\'occupe en entier : aucune autre équipe ne peut s\'y ajouter. Choisissez un autre créneau.');
        }

        // (e) CAPACITÉ — le nombre d'occupants APRÈS ajout ne dépasse pas la capacité effective du
        // créneau (un bloc complet compte pour UN occupant ; lot 4bis : un créneau LIBRE compte
        // pour UN occupant, comme une place en moins).
        $finalSet = $reserved;
        $finalSet[$teamId] = true;
        $capacity = $this->effectiveSlotCapacity($venueId, $dayOfWeek, $startTime, $schedulePlanId);
        $freeSlots = $this->freeSlotCountOnCase($venueId, $dayOfWeek, $startTime, $schedulePlanId);
        if ($this->occupantCount($finalSet, $schedulePlanId) + $freeSlots > $capacity) {
            throw new UnprocessableEntityHttpException(\sprintf('Ce créneau est déjà plein (capacité %d) : aucune équipe supplémentaire ne peut y être réservée. Choisissez un autre créneau, ou activez le partage de ce gymnase.', $capacity));
        }

        $this->assertSoloBudgetAllows($teamId, $finalSet, $schedulePlanId, $clubId, $seasonId, $actionContext);
    }

    /**
     * Lot 4bis — règle (e) CAPACITÉ pour un créneau LIBRE (sans équipe). Il RETIRE une place à la
     * case : refusé si la case est déjà pleine (occupants d'équipes, blocs ET créneaux libres déjà
     * posés, +1 pour celui-ci, > capacité). Aucune autre règle ne le concerne — ni budget solo, ni
     * bloc, ni coach.
     */
    public function assertFreeSlotReservationAllowed(
        string $venueId,
        int $dayOfWeek,
        DateTimeImmutable $startTime,
        string $schedulePlanId,
    ): void {
        $freeSlots = $this->freeSlotCountOnCase($venueId, $dayOfWeek, $startTime, $schedulePlanId);
        // Décision fondateur « un max par case » : un seul créneau libre par case, quelle que soit
        // la capacité. Garde 422 AMONT ; l'index `uniq_reservation_case_team` (NULLS NOT DISTINCT,
        // team_id NULL == NULL) est le dernier filet sur une course concurrente.
        if ($freeSlots >= 1) {
            throw new UnprocessableEntityHttpException('Ce créneau porte déjà un créneau libre : il n’en accepte qu’un. Retirez-le d’abord, ou choisissez un autre créneau.');
        }

        $reserved = $this->reservedTeamSetOnCase($venueId, $dayOfWeek, $startTime, $schedulePlanId);
        $capacity = $this->effectiveSlotCapacity($venueId, $dayOfWeek, $startTime, $schedulePlanId);
        // Règle (e) — le créneau libre RETIRE une place : refusé si la case est déjà pleine
        // (occupants d'équipes/blocs, +1 pour celui-ci, > capacité).
        if ($this->occupantCount($reserved, $schedulePlanId) + 1 > $capacity) {
            throw new UnprocessableEntityHttpException(\sprintf('Ce créneau est déjà plein (capacité %d) : aucun créneau libre supplémentaire ne peut y être posé. Choisissez un autre créneau, ou activez le partage de ce gymnase.', $capacity));
        }
    }

    /**
     * P2-62 — DÉCISION FONDATEUR « on ne retire pas une équipe d'un groupe, on supprime le groupe ».
     * Les réservations SŒURS à emporter avec `$reservation` : si sa case (gymnase, jour, heure HH:MM)
     * est « bloc-complète » pour un bloc de la portée dont son équipe est membre — l'ensemble réservé
     * y est EXACTEMENT le jeu de membres ({@see reservationsOnGroupCompleteCases}, MAISON UNIQUE) —
     * on rend TOUTES les réservations de cette case (les membres du bloc), `$reservation` comprise ;
     * sinon `[]` : la réservation est INDIVIDUELLE, elle se supprime seule.
     *
     * La portée du plan de `$reservation` (socle ou période) borne toutes les lectures — le
     * filtre tenant Doctrine ajoute le club + la saison courants, comme {@see assertIndividualReservationAllowed}.
     *
     * @return list<Reservation>
     */
    public function blockCompleteCaseSiblings(Reservation $reservation): array
    {
        $schedulePlanId = $reservation->getSchedulePlanId();
        $caseKey = $this->caseKey($reservation);
        $reservationsInScope = $this->reservationsInScope($schedulePlanId);

        foreach ($this->blockMemberSetsInScope($schedulePlanId) as $memberSet) {
            if (!isset($memberSet[$reservation->getTeamId()])) {
                continue;
            }
            $siblings = [];
            foreach (self::reservationsOnGroupCompleteCases($reservationsInScope, $memberSet) as $onComplete) {
                if ($this->caseKey($onComplete) === $caseKey) {
                    $siblings[] = $onComplete;
                }
            }
            if ([] !== $siblings) {
                return $siblings;
            }
        }

        return [];
    }

    /**
     * Combien de cases de cette portée sont « bloc-complètes » pour CE jeu de membres : l'ensemble
     * des équipes réservées sur la case est EXACTEMENT l'ensemble des membres.
     *
     * @param array<string, true> $memberSet
     */
    public function groupCompleteCaseCount(array $memberSet, string $schedulePlanId): int
    {
        $cases = [];
        foreach (self::reservationsOnGroupCompleteCases($this->reservationsInScope($schedulePlanId), $memberSet) as $reservation) {
            $cases[$reservation->getVenueId() . '|' . $reservation->getDayOfWeek() . '|' . $reservation->getStartTime()->format('H:i')] = true;
        }

        return \count($cases);
    }

    /**
     * Lot 6, PR 8d — une équipe décochée d'un planning n'y reçoit aucun créneau : son décochage a retiré les siens, une
     * nouvelle réservation n'y entrerait pas dans la demande au moteur. Même refus sur les deux rails.
     */
    private function assertParticipates(string $teamId, string $schedulePlanId): void
    {
        if (isset($this->planComposition->uncheckedOf($schedulePlanId)['teams'][$teamId])) {
            throw new UnprocessableEntityHttpException('Cette équipe ne participe pas à ce planning : cochez-la avant de lui réserver un créneau.');
        }
    }

    /**
     * Lot 4bis — combien de créneaux LIBRES (réservations sans équipe) occupent déjà la case.
     */
    private function freeSlotCountOnCase(string $venueId, int $dayOfWeek, DateTimeImmutable $startTime, string $schedulePlanId): int
    {
        $count = 0;
        foreach ($this->reservationsOnCase($venueId, $dayOfWeek, $startTime, $schedulePlanId) as $reservation) {
            if (null === $reservation->getTeamId()) {
                ++$count;
            }
        }

        return $count;
    }

    private function caseKey(Reservation $reservation): string
    {
        return $reservation->getVenueId() . '|' . $reservation->getDayOfWeek() . '|' . $reservation->getStartTime()->format('H:i');
    }

    /**
     * (f) BUDGET SOLO (P2-60) — une réservation INDIVIDUELLE ne dépasse pas le résidu solo de
     * l'équipe R(T) = S(T) − B(T) ({@see SoloReservationBudget}, MAISON UNIQUE de R).
     *
     * ⚠ Exception : la réservation posée ne compte comme individuelle que si elle RESTE
     * individuelle APRÈS ajout. Si `$finalSet` (l'ensemble réservé une fois cette équipe ajoutée)
     * égale EXACTEMENT les membres d'un bloc, elle COMPLÈTE une case bloc (SF2 rejoint SF1 déjà
     * posée) — ce n'est pas un créneau individuel, on ne l'oppose pas au résidu.
     *
     * @param array<string, true> $finalSet
     */
    private function assertSoloBudgetAllows(string $teamId, array $finalSet, string $schedulePlanId, ?string $clubId, ?string $seasonId, string $actionContext = 'planning'): void
    {
        if (null === $clubId || null === $seasonId) {
            return; // hors portée club+saison (non-HTTP) : rien à opposer.
        }
        if ($this->reservedSetMatchesABlock($finalSet, $schedulePlanId)) {
            return; // cette réservation COMPLÈTE une case bloc : elle n'est pas individuelle.
        }

        $budget = $this->soloReservationBudget->forTeam($teamId, $clubId, $seasonId, $schedulePlanId);
        if (!$budget instanceof SoloBudget) {
            return; // équipe inconnue de la portée : défense de contrat.
        }

        if (0 === $budget->residual && $budget->inBlock) {
            throw new UnprocessableEntityHttpException($this->soloOnlyBlockMessage($teamId, $schedulePlanId, $budget->effective, $actionContext));
        }
        if ($budget->individualUsed + 1 > $budget->residual) {
            throw new UnprocessableEntityHttpException(\sprintf('L\'équipe « %s » a déjà %d créneau(x) individuel(s) sur %d possible(s) : elle ne peut pas en réserver davantage. Retirez un créneau, ou augmentez son nombre de séances.', $this->teamName($teamId), $budget->individualUsed, $budget->residual));
        }
    }

    /**
     * E7 (essai fondateur 30/10) — le message FACTUEL de la règle (f) quand le résidu individuel est
     * nul et l'équipe membre d'un bloc : il dit le BUDGET de séances, l'OCCUPATION par les groupes
     * (compositions nommées) et une ACTION qui dépend du contexte — à l'IMPORT « Passez l'équipe à N+1
     * séances, ou ignorez cette réservation. », ailleurs « Augmentez son nombre de séances dans sa
     * fiche. ». Plus jamais « s'entraîne uniquement en groupe » ni « réservez le groupe ». Noms, pas d'ids.
     */
    private function soloOnlyBlockMessage(string $teamId, string $schedulePlanId, int $sessions, string $actionContext): string
    {
        $groups = [];
        foreach ($this->blockMemberSetsInScope($schedulePlanId) as $memberSet) {
            if (!isset($memberSet[$teamId])) {
                continue;
            }
            $names = array_values(array_filter(array_map(
                fn (string $id): string => $this->teamName($id),
                array_keys($memberSet),
            )));
            sort($names);
            if ([] !== $names) {
                $groups[] = implode(' + ', $names);
            }
        }

        $action = 'import' === $actionContext
            ? \sprintf('Passez l\'équipe à %d séances, ou ignorez cette réservation.', $sessions + 1)
            : 'Augmentez son nombre de séances dans sa fiche.';

        $occupancy = [] === $groups
            ? 'déjà toutes prises par ses groupes'
            : \sprintf('déjà toutes prises par ses groupes (%s)', implode(', ', $groups));

        return \sprintf(
            'L\'équipe « %s » a %d séance%s par semaine, %s. %s',
            $this->teamName($teamId),
            $sessions,
            $sessions > 1 ? 's' : '',
            $occupancy,
            $action,
        );
    }

    private function teamName(string $teamId): string
    {
        $team = $this->entityManager->getRepository(Team::class)->findOneBy(['id' => $teamId]);

        return $team instanceof Team ? $team->getName() : 'Cette équipe';
    }

    /**
     * Réservations posées sur EXACTEMENT cette case (gymnase, jour, heure HH:MM) et cette portée.
     * L'heure est comparée en HH:MM (patron `slotKey` du front) : réservation et créneau peuvent
     * porter des secondes différentes pour le même créneau.
     *
     * @return list<Reservation>
     */
    private function reservationsOnCase(string $venueId, int $dayOfWeek, DateTimeImmutable $startTime, string $schedulePlanId): array
    {
        $qb = $this->entityManager->getRepository(Reservation::class)->createQueryBuilder('r')
            ->where('r.venueId = :venueId')
            ->andWhere('r.dayOfWeek = :dow')
            ->setParameter('venueId', $venueId)
            ->setParameter('dow', $dayOfWeek);
        $this->scopePlan($qb, 'r', $schedulePlanId);

        $hhmm = $startTime->format('H:i');
        /** @var list<Reservation> $rows */
        $rows = $qb->getQuery()->getResult();

        return array_values(array_filter($rows, static fn (Reservation $r): bool => $r->getStartTime()->format('H:i') === $hhmm));
    }

    /**
     * L'ensemble (teamId => true) des équipes réservées sur la case.
     *
     * @return array<string, true>
     */
    private function reservedTeamSetOnCase(string $venueId, int $dayOfWeek, DateTimeImmutable $startTime, string $schedulePlanId): array
    {
        $set = [];
        foreach ($this->reservationsOnCase($venueId, $dayOfWeek, $startTime, $schedulePlanId) as $reservation) {
            // Lot 4bis — les créneaux LIBRES (teamId null) ne sont pas des équipes : comptés à part
            // dans la capacité ({@see freeSlotCountOnCase}), jamais dans l'ensemble d'équipes.
            if (null !== $reservation->getTeamId()) {
                $set[$reservation->getTeamId()] = true;
            }
        }

        return $set;
    }

    /**
     * Nombre d'OCCUPANTS d'une case : un bloc entièrement présent compte pour UN, chaque équipe
     * hors d'un bloc complet compte pour UNE (cohérent avec l'exemption moteur du bloc).
     *
     * @param array<string, true> $teamSet
     */
    private function occupantCount(array $teamSet, string $schedulePlanId): int
    {
        $accountedFor = [];
        $groupCount = 0;

        // P2-51 — un BLOC entièrement présent compte pour UN occupant. La multi-appartenance est
        // permise : sur un cas de blocs IMBRIQUÉS (un bloc en contient un autre), on élit le bloc
        // MAXIMAL. Tri DÉTERMINISTE — taille décroissante, puis identité de bloc pour départager —
        // MIROIR EXACT du repli moteur `_fold_case_occupant_identity` (`sorted(blocks, key=(-len,
        // key))`). Sans tri, la requête rendait les blocs dans un ordre NON garanti (dépendant de la
        // base) : deux exécutions pouvaient diverger, le backend jugeant LIBRE une case que le moteur
        // juge PLEINE, et se contredisant d'un appel à l'autre. Aucun bloc en portée ⇒ boucle vide ⇒
        // occupants == équipes distinctes.
        $blocks = $this->blockMemberSetsInScope($schedulePlanId);
        $blockIds = array_keys($blocks);
        usort($blockIds, static function (int|string $a, int|string $b) use ($blocks): int {
            $bySize = \count($blocks[$b]) <=> \count($blocks[$a]); // taille décroissante (bloc maximal d'abord)

            return 0 !== $bySize ? $bySize : ((string) $a <=> (string) $b); // puis id croissant
        });

        // Un bloc se fond en UN occupant s'il est ENTIÈREMENT présent ET qu'AUCUN de ses membres n'est
        // déjà attribué à un bloc précédent (recouvrement PAR CASE : un membre appartient à UN seul
        // occupant). MIROIR EXACT du critère moteur `members <= present and not (members & covered)`.
        // L'ancien critère « au moins un membre nouveau » repliait un bloc partiellement chevauchant
        // en le comptant pour UN et absorbait ses membres restants : il SOUS-comptait les occupants,
        // acceptant une case que le moteur (repli maximal, membre couvert = bloc écarté) juge pleine.
        foreach ($blockIds as $blockId) {
            $memberSet = $blocks[$blockId];
            if ([] === $memberSet) {
                continue;
            }
            $foldable = true;
            foreach (array_keys($memberSet) as $teamId) {
                if (!isset($teamSet[$teamId]) || isset($accountedFor[$teamId])) {
                    $foldable = false;
                    break;
                }
            }
            if (!$foldable) {
                continue;
            }
            foreach (array_keys($memberSet) as $teamId) {
                $accountedFor[$teamId] = true;
            }
            ++$groupCount;
        }

        $loners = 0;
        foreach (array_keys($teamSet) as $teamId) {
            if (!isset($accountedFor[$teamId])) {
                ++$loners;
            }
        }

        return $groupCount + $loners;
    }

    /**
     * Capacité EFFECTIVE de la case : `capacity` du créneau sur un gymnase divisible, sinon 1
     * (`effectiveSlotCapacity`, `reservationSlots.ts`). Aucun créneau correspondant → 1 (défaut sûr).
     */
    private function effectiveSlotCapacity(string $venueId, int $dayOfWeek, DateTimeImmutable $startTime, string $schedulePlanId): int
    {
        $venue = $this->entityManager->getRepository(Venue::class)->findOneBy(['id' => $venueId]);
        if (!$venue instanceof Venue || !$venue->getCanSplit()) {
            return 1;
        }
        $slot = $this->slotOnCase($venueId, $dayOfWeek, $startTime, $schedulePlanId);

        return $slot instanceof VenueTrainingSlot ? $slot->getCapacity() : 1;
    }

    private function slotOnCase(string $venueId, int $dayOfWeek, DateTimeImmutable $startTime, string $schedulePlanId): ?VenueTrainingSlot
    {
        $qb = $this->entityManager->getRepository(VenueTrainingSlot::class)->createQueryBuilder('s')
            ->where('s.venueId = :venueId')
            ->andWhere('s.dayOfWeek = :dow')
            ->setParameter('venueId', $venueId)
            ->setParameter('dow', $dayOfWeek);
        $this->scopePlan($qb, 's', $schedulePlanId);

        $hhmm = $startTime->format('H:i');
        /** @var list<VenueTrainingSlot> $slots */
        $slots = $qb->getQuery()->getResult();
        foreach ($slots as $slot) {
            if ($slot->getStartTime()->format('H:i') === $hhmm) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Toutes les réservations de la portée (le filtre tenant borne club + saison).
     *
     * @return list<Reservation>
     */
    private function reservationsInScope(string $schedulePlanId): array
    {
        $qb = $this->entityManager->getRepository(Reservation::class)->createQueryBuilder('r');
        $this->scopePlan($qb, 'r', $schedulePlanId);
        /** @var list<Reservation> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    /**
     * Les jeux de membres des BLOCS de la portée (P2-51), INDEXÉS par identité de bloc. Le filtre
     * tenant borne club + saison ; la multi-appartenance est permise, d'où des jeux qui peuvent se
     * recouvrir — les lecteurs ({@see occupantCount}, {@see reservedSetMatchesABlock}) gèrent le
     * recouvrement par case. L'identité de bloc en clé sert le TRI déterministe du repli d'occupant
     * (miroir de la clé `__shared_block__{id}` côté moteur) ; les autres lecteurs itèrent les valeurs
     * et l'ignorent.
     *
     * @return array<string, array<string, true>> blockId => memberSet
     */
    private function blockMemberSetsInScope(string $schedulePlanId): array
    {
        $qb = $this->entityManager->getRepository(SharedTrainingBlock::class)->createQueryBuilder('b');
        $this->scopePlan($qb, 'b', $schedulePlanId);
        /** @var list<SharedTrainingBlock> $blocks */
        $blocks = $qb->getQuery()->getResult();

        $result = [];
        $memberRepository = $this->entityManager->getRepository(SharedTrainingBlockTeam::class);
        foreach ($blocks as $block) {
            $set = [];
            foreach ($memberRepository->findBy(['blockId' => $block->getId()]) as $member) {
                $set[$member->getTeamId()] = true;
            }
            if ([] !== $set) {
                $result[$block->getId()] = $set;
            }
        }

        return $result;
    }

    /**
     * L'ensemble réservé sur la case est-il EXACTEMENT le jeu de membres d'un bloc de la portée ?
     * (règle b — dérivé, jamais un marqueur stocké).
     *
     * @param array<string, true> $reservedSet
     */
    private function reservedSetMatchesABlock(array $reservedSet, string $schedulePlanId): bool
    {
        return null !== self::matchingBlock($reservedSet, $this->blockMemberSetsInScope($schedulePlanId));
    }

    private function teamReservationCount(string $teamId, string $schedulePlanId): int
    {
        $qb = $this->entityManager->getRepository(Reservation::class)->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.teamId = :teamId')
            ->setParameter('teamId', $teamId);
        $this->scopePlan($qb, 'r', $schedulePlanId);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Borne une requête à la portée du plan : socle (le plan de saison) et période sont deux
     * mondes distincts, jamais d'union (ADR-0002).
     */
    private function scopePlan(QueryBuilder $qb, string $alias, string $schedulePlanId): void
    {
        $qb->andWhere($alias . '.schedulePlanId = :planId')->setParameter('planId', $schedulePlanId);
    }
}
