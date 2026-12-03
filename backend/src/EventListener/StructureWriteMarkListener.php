<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\CoachPlayerMembership;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Plans\PlanComposition;
use App\Plans\StructureMark;
use App\Service\EntityCascadeDeleter;
use App\Structure\Family;
use App\Structure\FamilyCatalog;
use BackedEnum;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * Une écriture de structure — par l'écran, une commande ou un import, quel que soit l'écrivain — rend « à revoir » les
 * plans générés où l'objet est coché (lot 12). Les champs déclarés se lisent sur la famille
 * ({@see FamilyCatalog::structureOf}) :
 *  - équipe, gymnase : une mise à jour qui écrit un champ déclaré (un nom, l'ordre seul, une valeur réécrite à
 *    l'identique ne marquent rien) ;
 *  - coach principal, coach-joueur : une ligne qui compte (filtre de lignes : `MAIN`) insérée, supprimée, ou mise à
 *    jour sur un champ déclaré ; l'équipe marquée est la sienne (l'ancienne aussi si elle change).
 * La création et la suppression d'une équipe ou d'un gymnase marquent ailleurs ({@see PlanComposition::ensureLines},
 * {@see EntityCascadeDeleter}). Écrit pendant le flush, dans sa transaction ; club et saison de l'objet en clause.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::postRemove)]
final readonly class StructureWriteMarkListener
{
    /** Ce que {@see Family::ALL} ne compte pas : identité et métadonnées. */
    private const array NEVER_DECLARED = ['id', 'version', 'createdAt', 'updatedAt', 'clubId', 'seasonId'];

    public function __construct(
        private StructureMark $structureMark,
        private FamilyCatalog $familyCatalog,
    ) {}

    public function postPersist(PostPersistEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof TeamCoach || $entity instanceof CoachPlayerMembership) {
            $this->markRow($args->getObjectManager(), $entity, null);
        }
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof TeamCoach || $entity instanceof CoachPlayerMembership) {
            $this->markRow($args->getObjectManager(), $entity, null);
        }
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $entity = $args->getObject();
        if (!$entity instanceof Team && !$entity instanceof Venue && !$entity instanceof TeamCoach && !$entity instanceof CoachPlayerMembership) {
            return;
        }
        $entityManager = $args->getObjectManager();
        $changeSet = $entityManager->getUnitOfWork()->getEntityChangeSet($entity);
        if ($entity instanceof TeamCoach || $entity instanceof CoachPlayerMembership) {
            $this->markRow($entityManager, $entity, $changeSet);

            return;
        }
        if (!$this->touchesDeclaredField($entityManager, $entity::class, $changeSet)) {
            return;
        }
        if ($entity instanceof Team) {
            $this->structureMark->markWhereTeamsChecked($entity->getClubId(), $entity->getSeasonId(), [$entity->getId()]);
        } else {
            $this->structureMark->markWhereVenuesChecked($entity->getClubId(), $entity->getSeasonId(), [$entity->getId()]);
        }
    }

    /**
     * Une ligne de coach ou de coach-joueur : insérée ou supprimée (`$changeSet` null), elle compte si elle passe le filtre
     * de lignes ; mise à jour, si un champ déclaré change et qu'elle passait le filtre avant ou le passe après.
     *
     * @param array<string, mixed>|null $changeSet
     */
    private function markRow(EntityManagerInterface $entityManager, TeamCoach|CoachPlayerMembership $row, ?array $changeSet): void
    {
        $structure = $this->familyCatalog->structureOf($row::class);
        if (null === $structure) {
            return;
        }
        $metadata = $entityManager->getClassMetadata($row::class);
        $after = [];
        foreach (array_keys($structure['rows']) as $field) {
            $after[$field] = $metadata->getFieldValue($row, $field);
        }
        $before = $after;
        foreach ($after as $field => $value) {
            if (\is_array($changeSet[$field] ?? null)) {
                $before[$field] = $changeSet[$field][0];
            }
        }
        if (null !== $changeSet && !$this->touchesDeclaredField($entityManager, $row::class, $changeSet)) {
            return;
        }
        if (!$this->passes($after, $structure['rows']) && !$this->passes($before, $structure['rows'])) {
            return;
        }

        $teamIds = [$row->getTeamId()];
        $teamChange = $changeSet['teamId'] ?? null;
        if (\is_array($teamChange) && \is_string($teamChange[0] ?? null)) {
            $teamIds[] = $teamChange[0];
        }
        $this->structureMark->markWhereTeamsChecked($row->getClubId(), $row->getSeasonId(), $teamIds);
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $changeSet
     */
    private function touchesDeclaredField(EntityManagerInterface $entityManager, string $class, array $changeSet): bool
    {
        $structure = $this->familyCatalog->structureOf($class);
        if (null === $structure) {
            return false;
        }
        $fields = Family::ALL === $structure['fields']
            ? array_diff($entityManager->getClassMetadata($class)->getFieldNames(), self::NEVER_DECLARED)
            : $structure['fields'];

        return [] !== array_intersect(array_keys($changeSet), $fields);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $filter
     */
    private function passes(array $values, array $filter): bool
    {
        foreach ($filter as $field => $expected) {
            $value = $values[$field] ?? null;
            if (($value instanceof BackedEnum ? $value->value : $value) !== $expected) {
                return false;
            }
        }

        return true;
    }
}
