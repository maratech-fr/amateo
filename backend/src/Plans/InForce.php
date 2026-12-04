<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\Constraint;
use App\Entity\PlanTeam;
use App\Entity\PlanVenue;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Structure\FamilyCatalog;
use App\Structure\Level;
use BackedEnum;
use Closure;
use DateTimeInterface;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use LogicException;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * La porte de l'en vigueur du socle (lot 5) : la version en vigueur du plan de saison et les lignes d'une famille
 * froide, pour les lecteurs que le plan du lot nomme (balayage `InForceDoorTest`). Elle couvre le socle seul : le
 * pointeur d'une période se lit ailleurs.
 *
 * Règles de lecture :
 * - aucun socle validé : les lignes de travail (niveau saison : celles de la saison ; niveau plan : celles du plan
 *   de saison). Une version en vigueur sans copie lève : jamais un repli sur le travail ;
 * - une famille que porte la copie de la version en vigueur ({@see PlanStates}) : les lignes de la copie, moins
 *   celles dont l'équipe, le gymnase ou le coach a été supprimé depuis ({@see PlanStates::withoutDeadReferences}),
 *   leurs champs froids pris dans la copie, le libre lu sur la ligne vivante (une ligne supprimée depuis renaît de la
 *   copie, son libre à ses défauts). Une ligne née depuis la validation ne vaut pas, sauf si elle désigne une équipe
 *   ou un gymnase nés depuis : ceux qu'une ligne vivante du plan de saison ({@see PlanTeam}, {@see PlanVenue})
 *   désigne et qu'aucune ligne de la copie ne désigne (lus en direct, en entier). Un coach, une équipe ou un gymnase
 *   déjà là à la validation ne font pas valoir une ligne née depuis. Une ligne hors du filtre froid de sa
 *   famille (un adjoint, une contrainte datée) est libre : lue en direct ;
 * - une famille que la copie ne porte pas (la structure : équipes, gymnases, leurs coachs et joueurs) : en direct.
 *
 * Les objets rendus sont détachés : des copies que l'EntityManager ne gère pas ; les modifier n'écrit rien.
 *
 * Lecture en SQL natif, saison en clause explicite : hors des filtres Doctrine (le `season_filter` épinglerait la
 * lecture à la saison active de la requête, or la saison visée n'est pas forcément celle-là) ; la RLS borne le club.
 *
 * Ordre : par identifiant ; les liens équipe-coach par date de création puis identifiant, l'ordre qui départage qui
 * tient une séance ou un match.
 */
final readonly class InForce
{
    /** @var array<class-string, list<string>> */
    private const array ORDER = [
        TeamCoach::class => ['createdAt', 'id'],
    ];

    /** La structure du club : lue vivante, ses champs froids pris dans la copie. */
    private const array STRUCTURE = [Team::class, Venue::class];

    /**
     * Le nom d'une règle qui renaît de la copie (supprimée depuis la validation) : la copie ne porte pas le nom
     * (libre), la règle reçoit celui de sa nature.
     */
    private const array RULE_NAMES = [
        'TIME' => 'Règle d\'horaire',
        'DAY' => 'Règle de jours',
        'FACILITY' => 'Règle de gymnase',
        'COACH_AVAILABILITY' => 'Disponibilité de coach',
        'SEASON_SLOTS' => 'Garder ses créneaux de saison',
    ];

    /**
     * @param (Closure(): PlanStates)|null $planStates les copies des versions, résolues à la lecture (elles dépendent
     *                                                 de la porte, par la composition des plans)
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SoclePlan $soclePlan,
        private FamilyCatalog $familyCatalog,
        #[AutowireServiceClosure(PlanStates::class)]
        private ?Closure $planStates = null,
    ) {}

    /** La version en vigueur du socle de la saison ; null sans saison, ou sans version validée. */
    public function socleVersionId(?string $seasonId): ?string
    {
        if (null === $seasonId) {
            return null;
        }

        $chosen = $this->entityManager->getConnection()->fetchOne(
            'SELECT chosen_schedule_id FROM schedule_plan WHERE season_id = :sid AND type = \'SEASON\'',
            ['sid' => $seasonId],
        );

        return \is_string($chosen) ? $chosen : null;
    }

    /**
     * Bulle, PR 2 — parmi les règles en vigueur ({@see self::rows}), celles qui n'existent plus dans le vivant : une
     * règle qui renaît de la copie après avoir été emportée (par la suppression d'une équipe, d'un gymnase ou d'un coach,
     * ses lignes de période avec elle) ou supprimée en attendant la validation. Un lecteur de lignes de période les
     * écarte quand il ne leur trouve pas de ligne, au lieu de lever.
     *
     * @return array<string, true> identifiants
     */
    public function deadRuleIds(string $seasonId): array
    {
        $metadata = $this->entityManager->getClassMetadata(Constraint::class);
        $live = [];
        foreach ($this->liveRows($seasonId, Constraint::class, $metadata) as $row) {
            $live[$row->getId()] = true;
        }
        $dead = [];
        foreach ($this->rows($seasonId, Constraint::class) as $row) {
            if (!isset($live[$row->getId()])) {
                $dead[$row->getId()] = true;
            }
        }

        return $dead;
    }

    /**
     * Les lignes en vigueur d'une famille, pour une saison : des objets détachés, jamais persistés.
     *
     * @template T of object
     *
     * @param class-string<T> $familyClass
     *
     * @return list<T>
     */
    public function rows(string $seasonId, string $familyClass): array
    {
        $metadata = $this->entityManager->getClassMetadata($familyClass);
        /** @var list<T> $live */
        $live = array_map(static fn (object $row): object => clone $row, $this->liveRows($seasonId, $familyClass, $metadata));

        $versionId = $this->socleVersionId($seasonId);
        if (null === $versionId) {
            return $live;
        }
        if (!$this->planStates instanceof Closure) {
            throw new LogicException('La porte de l\'en vigueur lit la copie de la version en vigueur : elle demande les copies des versions.');
        }
        $planStates = ($this->planStates)();
        if (!$planStates->has($versionId)) {
            throw new LogicException(\sprintf('La version en vigueur %s du plan de saison %s n\'a pas de copie de son état : la porte de l\'en vigueur ne la lit pas.', $versionId, $this->soclePlan->idOf($seasonId)));
        }
        $copy = $planStates->withoutDeadReferences($this->soclePlan->idOf($seasonId), $planStates->of($versionId))->toArray();
        $key = $this->familyKey($familyClass);
        if (!\array_key_exists($key, $copy)) {
            return $live;
        }
        $copied = $copy[$key];
        $family = $this->familyCatalog->of($familyClass);
        $structure = \in_array($familyClass, self::STRUCTURE, true);

        $rows = [];
        $seen = [];
        $born = null;
        foreach ($live as $row) {
            $id = (string) $metadata->getFieldValue($row, 'id');
            if (isset($copied[$id])) {
                $this->apply($metadata, $row, [...$copied[$id], ...$family->coldRows]);
                $rows[] = $row;
                $seen[$id] = true;

                continue;
            }
            if ($structure || !$this->matchesColdRows($metadata, $row, $family->coldRows)) {
                $rows[] = $row;

                continue;
            }
            $born ??= $this->structureBornSince($seasonId, $copy);
            if ($this->designatesStructureBornSince($familyClass, $metadata, $row, $born)) {
                $rows[] = $row;
            }
        }
        if (!$structure) {
            foreach ($copied as $id => $fields) {
                if (!isset($seen[(string) $id])) {
                    /** @var T $reborn */
                    $reborn = $this->reborn($metadata, (string) $id, $seasonId, $family->level, [...$fields, ...$family->coldRows]);
                    $rows[] = $reborn;
                }
            }
        }

        return $this->sorted($familyClass, $metadata, $rows);
    }

    /**
     * Les lignes de travail de la famille, telles que l'EntityManager les gère.
     *
     * @template T of object
     *
     * @param class-string<T>  $familyClass
     * @param ClassMetadata<T> $metadata
     *
     * @return list<T>
     */
    private function liveRows(string $seasonId, string $familyClass, ClassMetadata $metadata): array
    {
        $level = $this->familyCatalog->of($familyClass)->level;

        $where = ['f.' . $metadata->getColumnName('seasonId') . ' = :season'];
        $parameters = ['season' => $seasonId];
        if (Level::PLAN === $level) {
            $where[] = 'f.' . $metadata->getColumnName('schedulePlanId') . ' = :plan';
            $parameters['plan'] = $this->soclePlan->idOf($seasonId);
        } elseif (Level::SEASON !== $level) {
            throw new LogicException(\sprintf('%s n\'est ni de niveau saison ni de niveau plan : la porte de l\'en vigueur ne la lit pas.', $familyClass));
        }

        $order = array_map(
            static fn (string $field): string => 'f.' . $metadata->getColumnName($field),
            self::ORDER[$familyClass] ?? ['id'],
        );

        $mapping = new ResultSetMappingBuilder($this->entityManager);
        $mapping->addRootEntityFromClassMetadata($familyClass, 'f');
        $table = $this->entityManager->getConfiguration()->getQuoteStrategy()->getTableName($metadata, $this->entityManager->getConnection()->getDatabasePlatform());
        $sql = \sprintf('SELECT %s FROM %s f WHERE %s ORDER BY %s', $mapping->generateSelectClause(), $table, implode(' AND ', $where), implode(', ', $order));

        /** @var list<T> $rows */
        $rows = array_values($this->entityManager->createNativeQuery($sql, $mapping)->setParameters($parameters)->getResult());

        return $rows;
    }

    /**
     * La ligne est-elle dans le filtre froid de sa famille (le coach principal, une contrainte permanente) ?
     *
     * @param ClassMetadata<object> $metadata
     * @param array<string, mixed>  $coldRows
     */
    private function matchesColdRows(ClassMetadata $metadata, object $row, array $coldRows): bool
    {
        foreach ($coldRows as $field => $value) {
            $current = $metadata->getFieldValue($row, $field);
            if (($current instanceof BackedEnum ? $current->value : $current) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Les équipes et gymnases nés depuis la validation : ceux qu'une ligne vivante du plan de saison désigne et
     * qu'aucune ligne de la copie en vigueur ne désigne.
     *
     * @param array<string, array<string, array<string, mixed>>> $copy
     *
     * @return array<class-string, array<string, true>> identifiants, par famille de structure
     */
    private function structureBornSince(string $seasonId, array $copy): array
    {
        $born = [Team::class => [], Venue::class => []];
        foreach ([PlanTeam::class => ['teamId', Team::class], PlanVenue::class => ['venueId', Venue::class]] as $lineClass => [$field, $structureClass]) {
            $designated = [];
            foreach ($copy[$this->familyKey($lineClass)] ?? [] as $line) {
                $designated[(string) ($line[$field] ?? '')] = true;
            }
            $lineMetadata = $this->entityManager->getClassMetadata($lineClass);
            foreach ($this->liveRows($seasonId, $lineClass, $lineMetadata) as $line) {
                $id = (string) $lineMetadata->getFieldValue($line, $field);
                if (!isset($designated[$id])) {
                    $born[$structureClass][$id] = true;
                }
            }
        }

        return $born;
    }

    /**
     * La ligne, née depuis la validation, désigne-t-elle une équipe ou un gymnase eux aussi nés depuis ? Elle se lit
     * alors en direct, avec eux. Une ligne d'équipe ou de gymnase du plan vaut pour sa propre cible ; une autre ligne
     * ne vaut que par la valeur qu'elle porte vers cette structure (un coach, une équipe existante ne comptent pas).
     *
     * @param class-string                             $familyClass
     * @param ClassMetadata<object>                    $metadata
     * @param array<class-string, array<string, true>> $born
     */
    private function designatesStructureBornSince(string $familyClass, ClassMetadata $metadata, object $row, array $born): bool
    {
        if (PlanTeam::class === $familyClass) {
            return isset($born[Team::class][(string) $metadata->getFieldValue($row, 'teamId')]);
        }
        if (PlanVenue::class === $familyClass) {
            return isset($born[Venue::class][(string) $metadata->getFieldValue($row, 'venueId')]);
        }
        foreach ($this->familyCatalog->referencesFrom($familyClass) as $reference) {
            if (!\in_array($reference['family'], self::STRUCTURE, true)) {
                continue;
            }
            $value = $metadata->getFieldValue($row, $reference['field']);
            if (\is_string($value) && isset($born[$reference['family']][$value])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pose sur l'objet les champs froids de la copie.
     *
     * @param ClassMetadata<object> $metadata
     * @param array<string, mixed>  $fields
     */
    private function apply(ClassMetadata $metadata, object $row, array $fields): void
    {
        foreach ($fields as $field => $value) {
            if ($metadata->hasField($field)) {
                $metadata->setFieldValue($row, $field, $this->phpValue($metadata, $field, $value));
            }
        }
    }

    /**
     * Une ligne de la copie supprimée depuis la validation : elle renaît, détachée, sous son identifiant, ses champs
     * froids pris dans la copie, le reste à ses défauts.
     *
     * @param ClassMetadata<object> $metadata
     * @param array<string, mixed>  $fields
     */
    private function reborn(ClassMetadata $metadata, string $id, string $seasonId, Level $level, array $fields): object
    {
        $class = $metadata->getName();
        $row = new $class;
        $identity = ['id' => $id, 'seasonId' => $seasonId];
        if ($metadata->hasField('clubId')) {
            $identity['clubId'] = (string) $this->entityManager->getConnection()->fetchOne('SELECT club_id FROM season WHERE id = ?', [$seasonId]);
        }
        if (Level::PLAN === $level) {
            $identity['schedulePlanId'] = $this->soclePlan->idOf($seasonId);
        }
        foreach ($identity as $field => $value) {
            if ($metadata->hasField($field)) {
                $metadata->setFieldValue($row, $field, $value);
            }
        }
        $this->apply($metadata, $row, $fields);

        foreach ($metadata->getFieldNames() as $field) {
            if (new ReflectionProperty($class, $field)->isInitialized($row)) {
                continue;
            }
            $metadata->setFieldValue($row, $field, match (true) {
                Constraint::class === $class && 'name' === $field => self::RULE_NAMES[\is_string($fields['family'] ?? null) ? $fields['family'] : ''] ?? 'Règle',
                $metadata->isNullable($field) => null,
                default => $this->blankOf((string) $metadata->getTypeOfField($field)),
            });
        }

        return $row;
    }

    private function blankOf(string $type): mixed
    {
        return match (true) {
            str_contains($type, 'int') => 0,
            'boolean' === $type => false,
            str_contains($type, 'json') => [],
            default => '',
        };
    }

    /**
     * La valeur PHP d'un champ de la copie : énumération par sa valeur, heure, date et instant relus, tableau tel quel.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function phpValue(ClassMetadata $metadata, string $field, mixed $value): mixed
    {
        if (null === $value || \is_array($value)) {
            return $value;
        }
        $mapping = $metadata->getFieldMapping($field);
        if (null !== $mapping->enumType && (\is_string($value) || \is_int($value))) {
            return $mapping->enumType::from($value);
        }

        return Type::getType($mapping->type)->convertToPHPValue($value, $this->entityManager->getConnection()->getDatabasePlatform());
    }

    /**
     * @template T of object
     *
     * @param class-string          $familyClass
     * @param ClassMetadata<object> $metadata
     * @param list<T>               $rows
     *
     * @return list<T>
     */
    private function sorted(string $familyClass, ClassMetadata $metadata, array $rows): array
    {
        $fields = self::ORDER[$familyClass] ?? ['id'];
        $text = static function (mixed $value): string {
            if ($value instanceof DateTimeInterface) {
                return $value->format('Y-m-d H:i:s.u');
            }

            return \is_scalar($value) ? (string) $value : '';
        };
        usort($rows, static function (object $a, object $b) use ($fields, $metadata, $text): int {
            foreach ($fields as $field) {
                $order = strcmp($text($metadata->getFieldValue($a, $field)), $text($metadata->getFieldValue($b, $field)));
                if (0 !== $order) {
                    return $order;
                }
            }

            return 0;
        });

        return $rows;
    }

    /** @param class-string $class */
    private function familyKey(string $class): string
    {
        $position = strrpos($class, '\\');

        return false === $position ? $class : substr($class, $position + 1);
    }
}
