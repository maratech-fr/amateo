<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\Reservation;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\LockLevel;
use App\Enum\LockOrigin;
use App\Service\AuditTrail;
use App\Service\ManualEditService;
use App\Service\ReservationGroupOccupancy;
use App\Service\ReservationRemoval;
use App\Service\SchedulePlanProvisioner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Décocher une équipe d'un planning (lot 6, PR 8d, annexe 2 C1-C4) : ce qui la concerne dans CE planning, et seulement
 * lui.
 *
 *  - Retiré au décochage (`removed`) : ses créneaux réservés, sa part d'une réservation de groupe (les autres membres
 *    gardent la leur, C4), ses séances verrouillées de la version chargée (celles que « Régénérer » reprendrait).
 *  - En sommeil (`dormant`, gardé en base, hors de la demande au moteur, revient recochée) : ses règles d'équipe allumées,
 *    ses passerelles, ses groupes — un groupe qui garde au moins deux autres membres cochés continue sans elle
 *    (`plan_team_group_left`), sinon il dort (`plan_team_group`).
 *
 * {@see impact} est l'annonce lue avant la fenêtre ; son jeton est l'empreinte de CETTE annonce, exigé par le décochage
 * dès qu'une ligne retire quelque chose (patron E4 de la suppression forte). {@see apply} retire ce que l'annonce dit
 * retirer — même calcul, dans la transaction du décochage.
 *
 * @phpstan-type UncheckLine array{key: string, count: int, one: string, many: string, effect: 'removed'|'dormant'}
 * @phpstan-type UncheckImpact array{lines: list<UncheckLine>, confirmToken: string}
 */
final readonly class TeamUncheck
{
    /** @var array<string, array{string, string, 'removed'|'dormant'}> */
    private const array LINES = [
        'plan_team_reservation' => ['créneau réservé : retiré, le créneau se libère.', 'créneaux réservés : retirés, les créneaux se libèrent.', 'removed'],
        'plan_team_group_reservation' => ['réservation de groupe : retirée pour elle seule, les autres membres gardent la leur.', 'réservations de groupe : retirées pour elle seule, les autres membres gardent la leur.', 'removed'],
        'plan_team_locked_session' => ['séance verrouillée : elle sera retirée.', 'séances verrouillées : elles seront retirées.', 'removed'],
        'plan_team_rule' => ['règle : en sommeil.', 'règles : en sommeil.', 'dormant'],
        'plan_team_link' => ['passerelle : en sommeil.', 'passerelles : en sommeil.', 'dormant'],
        'plan_team_group' => ['groupe mutualisé : en sommeil.', 'groupes mutualisés : en sommeil.', 'dormant'],
        'plan_team_group_left' => ['groupe mutualisé : elle en sort, le groupe continue.', 'groupes mutualisés : elle en sort, ils continuent.', 'dormant'],
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlanComposition $planComposition,
        private ReservationGroupOccupancy $reservationGroupOccupancy,
        private ReservationRemoval $reservationRemoval,
        private SchedulePlanProvisioner $schedulePlanProvisioner,
        private ManualEditService $manualEditService,
        private AuditTrail $auditTrail,
        private Security $security,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {}

    /**
     * Le décochage retire-t-il quelque chose ? Alors il exige le jeton de l'annonce.
     *
     * @param UncheckImpact $impact
     */
    public static function removesSomething(array $impact): bool
    {
        foreach ($impact['lines'] as $line) {
            if ('removed' === $line['effect']) {
                return true;
            }
        }

        return false;
    }

    /**
     * L'annonce : les lignes à compte non nul, et le jeton de cette annonce.
     *
     * @return UncheckImpact
     */
    public function impact(string $planId, string $teamId): array
    {
        [$own, $group] = $this->reservations($planId, $teamId);
        $connection = $this->entityManager->getConnection();
        $params = ['p' => $planId, 't' => $teamId];
        [$groups, $groupsLeft] = $this->groups($planId, $teamId);
        $lockedSessions = $this->lockedSessions($planId, $teamId);

        $counts = [
            'plan_team_reservation' => \count($own),
            'plan_team_group_reservation' => \count($group),
            'plan_team_locked_session' => \count($lockedSessions),
            'plan_team_rule' => (int) $connection->fetchOne('SELECT COUNT(*) FROM "constraint" WHERE schedule_plan_id = :p AND scope = \'TEAM\' AND scope_target_id = :t AND is_active', $params),
            'plan_team_link' => (int) $connection->fetchOne('SELECT COUNT(*) FROM plan_team_link WHERE schedule_plan_id = :p AND participates AND (team_a_id = :t OR team_b_id = :t)', $params),
            'plan_team_group' => $groups,
            'plan_team_group_left' => $groupsLeft,
        ];

        $lines = [];
        foreach ($counts as $key => $count) {
            if ($count > 0) {
                [$one, $many, $effect] = self::LINES[$key];
                $lines[] = ['key' => $key, 'count' => $count, 'one' => $one, 'many' => $many, 'effect' => $effect];
            }
        }

        // Le jeton engage les objets retirés, pas leur nombre : une réservation remplacée par une autre l'invalide.
        $reservationIds = array_map(static fn (Reservation $reservation): string => $reservation->getId(), array_merge($own, $group));
        $sessionIds = array_map(static fn (ScheduleSlotTemplate $slot): string => $slot->getId(), $lockedSessions);
        sort($reservationIds);
        sort($sessionIds);

        return [
            'lines' => $lines,
            'confirmToken' => hash_hmac('sha256', json_encode(['plan_team_uncheck', $planId, $teamId, $lines, $reservationIds, $sessionIds], \JSON_THROW_ON_ERROR), $this->secret),
        ];
    }

    /** Retire ce que l'annonce dit retirer, dans l'UnitOfWork : l'appelant flushe, dans sa transaction. */
    public function apply(string $planId, string $teamId, ?string $clubId): void
    {
        $details = ['cause' => 'team_unchecked', 'schedulePlanId' => $planId];
        foreach ($this->lockedSessions($planId, $teamId) as $slot) {
            $this->manualEditService->applyLock($slot, LockLevel::NONE, $details, flush: false);
        }

        $actor = $this->security->getUser();
        foreach (array_merge(...$this->reservations($planId, $teamId)) as $reservation) {
            $reservationId = $reservation->getId();
            $this->reservationRemoval->removeAlone($reservation);
            $this->auditTrail->record(AuditAction::ENTITY_DELETED, $actor instanceof User ? $actor->getId() : null, $clubId, 'Reservation', $reservationId, $details);
        }
    }

    /**
     * Ses réservations du plan : les siennes, puis celles posées sur une case qu'un de ses groupes occupe en entier.
     *
     * @return array{list<Reservation>, list<Reservation>}
     */
    private function reservations(string $planId, string $teamId): array
    {
        $own = [];
        $group = [];
        foreach ($this->entityManager->getRepository(Reservation::class)->findBy(['schedulePlanId' => $planId, 'teamId' => $teamId]) as $reservation) {
            if ([] === $this->reservationGroupOccupancy->blockCompleteCaseSiblings($reservation)) {
                $own[] = $reservation;
            } else {
                $group[] = $reservation;
            }
        }

        return [$own, $group];
    }

    /**
     * Ses séances verrouillées de la version qui porte les verrous du plan, hors verrous nés d'une réservation (ceux-là
     * partent avec la réservation).
     *
     * @return list<ScheduleSlotTemplate>
     */
    private function lockedSessions(string $planId, string $teamId): array
    {
        $source = $this->schedulePlanProvisioner->lockSourceScheduleIdOfPlan($planId);
        if (null === $source) {
            return [];
        }
        $locked = $this->entityManager->getRepository(ScheduleSlotTemplate::class)->findBy(['scheduleId' => $source, 'teamId' => $teamId, 'lockLevel' => LockLevel::HARD]);

        return array_values(array_filter($locked, static fn (ScheduleSlotTemplate $slot): bool => LockOrigin::RESERVATION !== $slot->getLockOrigin()));
    }

    /**
     * Ses groupes du plan : `[en sommeil, continuent sans elle]` — un groupe continue s'il garde au moins deux autres
     * membres cochés.
     *
     * @return array{int, int}
     */
    private function groups(string $planId, string $teamId): array
    {
        $unchecked = $this->planComposition->uncheckedOf($planId)['teams'];
        $dormant = 0;
        $left = 0;
        $connection = $this->entityManager->getConnection();
        $blockIds = $connection->fetchFirstColumn(
            'SELECT b.id FROM shared_training_block b JOIN shared_training_block_team m ON m.block_id = b.id WHERE b.schedule_plan_id = :p AND m.team_id = :t',
            ['p' => $planId, 't' => $teamId],
        );
        foreach ($blockIds as $blockId) {
            $others = $connection->fetchFirstColumn('SELECT team_id FROM shared_training_block_team WHERE block_id = :b AND team_id <> :t', ['b' => $blockId, 't' => $teamId]);
            $checked = array_filter($others, static fn (mixed $other): bool => !isset($unchecked[(string) $other]));
            if (\count($checked) >= 2) {
                ++$left;
            } else {
                ++$dormant;
            }
        }

        return [$dormant, $left];
    }
}
