<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\Coach;
use App\Entity\CoachPlayerMembership;
use App\Entity\Schedule;
use App\Entity\TeamCoach;
use App\Enum\TeamCoachRole;
use App\Service\CoachDoubleBookingDetector;
use App\Service\PlanHoldingInputs;
use App\Service\ScheduleConstraintBuilder;
use App\Structure\LiveStructure;
use App\Support\WeeklySlot;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Le coach inscrit sur une séance appartient au planning (lot 12). La RÉFÉRENCE d'une version : les coachs principaux
 * que son planning connaît, lignes `TEAM_COACH` de rôle `MAIN` de son entrée figée.
 *
 * L'alignement ({@see self::align}, aux trois gestes : « Ne pas retravailler », valider, « Retravailler ») confie au
 * successeur une séance dont le coach inscrit était principal de SON équipe dans la référence et ne l'est plus
 * aujourd'hui. Successeur : la maison de la tenue ({@see CoachDoubleBookingDetector::storedCoachFor}) parmi les
 * principaux du jour de l'équipe, par identifiant de lien — le premier libre au début de la séance (indisponibilités du
 * planning de la version), à défaut le premier ; personne seulement si l'équipe n'a plus de principal.
 *
 * Jamais touchées : séance sans coach, séance d'un groupe tenue par le coach d'un autre membre, verrou au titulaire
 * nommé hors de l'équipe, adjoint inscrit, équipe dont les principaux n'ont pas changé, version sans référence. Ni place,
 * ni verrou, ni groupe ne changent.
 */
final readonly class SessionCoaches
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ScheduleConstraintBuilder $constraintBuilder,
        private PlanHoldingInputs $planHoldingInputs,
        private LiveStructure $liveStructure,
        #[Autowire(service: 'cache.schedule')]
        private TagAwareCacheInterface $scheduleCache,
    ) {}

    /**
     * Équipe → coachs principaux connus du planning, dans l'ordre des lignes ; null si l'entrée figée n'a pas de clé
     * `constraints` (version jamais réalignée avant d'être régénérée).
     *
     * @return array<string, list<string>>|null
     */
    public static function referenceOf(Schedule $version): ?array
    {
        $lines = $version->getSnapshotData()['constraints'] ?? null;
        if (!\is_array($lines)) {
            return null;
        }
        $reference = [];
        foreach ($lines as $line) {
            if (self::isCoachLine($line) && TeamCoachRole::MAIN->value === ($line['metadata']['role'] ?? null)
                && \is_string($line['teamId'] ?? null) && \is_string($line['metadata']['coachId'] ?? null)) {
                $reference[$line['teamId']][] = $line['metadata']['coachId'];
            }
        }

        return $reference;
    }

    /**
     * L'entrée figée d'une version née par copie des séances de `$source` (transcription, copie de sœur) : la demande
     * du jour, mais la référence de `$source` — ses séances nomment les coachs que le planning source connaît, pas ceux
     * du jour. L'empreinte se calcule avant, sur la demande du jour (patron inverse du rafraîchissement d'{@see self::align}).
     * Source sans référence : la demande du jour telle quelle.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public static function withReferenceOf(array $payload, Schedule $source): array
    {
        $sourceLines = $source->getSnapshotData()['constraints'] ?? null;
        if (!\is_array($sourceLines)) {
            return $payload;
        }
        $payload['constraints'] = [
            ...array_values(array_filter($sourceLines, self::isCoachLine(...))),
            ...array_values(array_filter((array) ($payload['constraints'] ?? []), static fn (mixed $line): bool => !self::isCoachLine($line))),
        ];

        return $payload;
    }

    /** @phpstan-assert-if-true array<string, mixed> $line */
    private static function isCoachLine(mixed $line): bool
    {
        return \is_array($line) && 'TEAM_COACH' === ($line['type'] ?? null);
    }

    /**
     * Ce qu'{@see self::align} écrirait, sans rien écrire : une ligne par couple (équipe, coach cible), `sessions` = nombre
     * de séances ; `coachId` nul seulement si l'équipe n'a plus de coach principal. Triée par nom d'équipe puis nom de
     * coach, la ligne sans coach en dernier.
     *
     * @return list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string, sessions: int}>
     */
    public function gapOf(Schedule $version): array
    {
        $counts = [];
        foreach ($this->rewrites($version) as ['teamId' => $teamId, 'coachId' => $coachId]) {
            $counts[$teamId][$coachId ?? ''] = ($counts[$teamId][$coachId ?? ''] ?? 0) + 1;
        }
        if ([] === $counts) {
            return [];
        }

        $teamNames = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, name FROM team WHERE club_id = ? AND season_id = ? AND id IN (' . implode(', ', array_fill(0, \count($counts), '?')) . ')',
            [$version->getClubId(), $version->getSeasonId(), ...array_map(strval(...), array_keys($counts))],
        ) as $team) {
            $teamNames[(string) $team['id']] = (string) $team['name'];
        }
        $coachIds = array_values(array_filter(array_unique(array_merge(...array_map(static fn (array $byCoach): array => array_map(strval(...), array_keys($byCoach)), array_values($counts)))), static fn (string $id): bool => '' !== $id));
        $coachNames = [];
        foreach ([] === $coachIds ? [] : $this->entityManager->getRepository(Coach::class)->findBy(['id' => $coachIds]) as $coach) {
            $coachNames[$coach->getId()] = $coach->identity()->fullName();
        }

        $gap = [];
        foreach ($counts as $teamId => $byCoach) {
            foreach ($byCoach as $coachId => $sessions) {
                $coachId = '' === (string) $coachId ? null : (string) $coachId;
                $gap[] = [
                    'teamId' => (string) $teamId,
                    'teamName' => $teamNames[(string) $teamId] ?? '',
                    'coachId' => $coachId,
                    'coachName' => null === $coachId ? null : ($coachNames[$coachId] ?? null),
                    'sessions' => $sessions,
                ];
            }
        }
        usort($gap, static fn (array $a, array $b): int => strcmp($a['teamName'], $b['teamName'])
            ?: strcmp($a['teamId'], $b['teamId'])
            ?: (null === $a['coachName']) <=> (null === $b['coachName'])
            ?: strcmp((string) $a['coachName'], (string) $b['coachName'])
            ?: strcmp((string) $a['coachId'], (string) $b['coachId']));

        return $gap;
    }

    /**
     * Aligne les séances de la version (rend le nombre de séances réécrites). Si `$refreshReference`, la référence devient
     * ensuite celle du jour — les lignes `TEAM_COACH` de l'entrée figée remplacées par celles de la demande du jour, sans
     * toucher l'empreinte — sinon un second changement de coach ne réalignerait plus. Référence nulle : rien.
     */
    public function align(Schedule $version, bool $refreshReference = true): int
    {
        if (null === self::referenceOf($version)) {
            return 0;
        }
        $rewrites = $this->rewrites($version);
        $connection = $this->entityManager->getConnection();
        foreach ($rewrites as ['id' => $id, 'coachId' => $coachId]) {
            $connection->executeStatement('UPDATE schedule_slot_template SET coach_id = ?, updated_at = now() WHERE id = ?', [$coachId, $id]);
        }
        // Le cache des demandes ne voit pas les écritures SQL.
        $this->scheduleCache->invalidateTags([ScheduleConstraintBuilder::cacheTag($version->getClubId())]);

        if ($refreshReference) {
            $snapshot = $version->getSnapshotData();
            $kept = array_values(array_filter((array) $snapshot['constraints'], static fn (mixed $line): bool => !self::isCoachLine($line)));
            $today = array_values(array_filter(
                (array) ($this->constraintBuilder->buildForPlan($version->getSchedulePlanId(), versionId: $version->getId())['constraints'] ?? []),
                self::isCoachLine(...),
            ));
            $snapshot['constraints'] = [...$today, ...$kept];
            $version->setSnapshotData($snapshot);
            $this->entityManager->flush();
        }

        return \count($rewrites);
    }

    /**
     * Les séances qu'aligner réécrit, dans l'ordre des séances, et le coach qu'elles reçoivent : chaque tenue réécrite
     * compte pour les séances suivantes (patron de l'ancienne réécriture à la validation).
     *
     * @return list<array{id: string, teamId: string, coachId: ?string}>
     */
    private function rewrites(Schedule $version): array
    {
        $reference = self::referenceOf($version);
        if (null === $reference) {
            return [];
        }
        $clubId = $version->getClubId();
        $seasonId = $version->getSeasonId();

        // Les principaux du jour, par identifiant de lien (l'ordre du moteur, de l'export et des lignes de référence).
        $links = $this->liveStructure->rows($clubId, $seasonId, TeamCoach::class);
        usort($links, static fn (TeamCoach $a, TeamCoach $b): int => strcmp($a->getId(), $b->getId()));
        $today = [];
        foreach ($links as $link) {
            if (TeamCoachRole::MAIN === $link->getRole()) {
                $today[$link->getTeamId()][] = $link->getCoachId();
            }
        }
        $gone = [];
        foreach ($reference as $teamId => $coachIds) {
            $left = array_values(array_diff($coachIds, $today[$teamId] ?? []));
            if ([] !== $left) {
                $gone[$teamId] = $left;
            }
        }
        if ([] === $gone) {
            return [];
        }

        $sessions = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, team_id, venue_id, coach_id, day_of_week, start_time, duration_minutes FROM schedule_slot_template WHERE schedule_id = ? ORDER BY id',
            [$version->getId()],
        );
        $bookingOf = static fn (array $row): array => [
            'teamId' => (string) $row['team_id'],
            'venueId' => (string) $row['venue_id'],
            'dayOfWeek' => (int) $row['day_of_week'],
            'startMinutes' => WeeklySlot::minutesOf((string) $row['start_time']),
            'durationMinutes' => (int) $row['duration_minutes'],
        ];
        $playing = [];
        foreach ($this->liveStructure->rows($clubId, $seasonId, CoachPlayerMembership::class) as $membership) {
            if ($membership->getIsActive()) {
                foreach ($sessions as $row) {
                    if ((string) $row['team_id'] === $membership->getTeamId()) {
                        $playing[$membership->getCoachId()][] = $bookingOf($row);
                    }
                }
            }
        }
        $blocked = $this->planHoldingInputs->load($clubId, $seasonId, [$version->getId()])[0][$version->getId()] ?? [];
        $holders = [];
        foreach ($sessions as $row) {
            $holders[(string) $row['id']] = null === $row['coach_id'] ? null : (string) $row['coach_id'];
        }

        $rewrites = [];
        foreach ($sessions as $row) {
            $teamId = (string) $row['team_id'];
            $id = (string) $row['id'];
            if (null === $holders[$id] || !\in_array($holders[$id], $gone[$teamId] ?? [], true)) {
                continue;
            }
            $others = [];
            foreach ($sessions as $other) {
                if ((string) $other['id'] !== $id) {
                    $others[] = ['coachId' => $holders[(string) $other['id']] ?? ($today[(string) $other['team_id']][0] ?? null)] + $bookingOf($other);
                }
            }
            $holders[$id] = CoachDoubleBookingDetector::storedCoachFor($bookingOf($row), $today[$teamId] ?? [], $others, $blocked, $playing);
            $rewrites[] = ['id' => $id, 'teamId' => $teamId, 'coachId' => $holders[$id]];
        }

        return $rewrites;
    }
}
