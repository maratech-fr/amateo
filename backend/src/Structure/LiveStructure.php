<?php

declare(strict_types=1);

namespace App\Structure;

use App\Entity\CoachPlayerMembership;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Plans\InForce;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use LogicException;

/**
 * La structure du club telle qu'elle est aujourd'hui (lot 12) : équipes, gymnases, liens équipe-coach et coachs-joueurs
 * d'une saison, lus en direct, jamais dans la copie figée d'une version. La porte de l'en vigueur
 * ({@see InForce}) ne sert plus que le planning.
 *
 * Mêmes objets et même ordre que la porte : par identifiant ; les liens équipe-coach par date de création puis
 * identifiant, l'ordre qui départage qui tient une séance ou un match. Les liens équipe-coach sont rendus tous rôles
 * confondus (principaux et adjoints), comme la porte les rendait.
 *
 * Lecture en SQL natif, club ET saison en clause explicite : hors des filtres Doctrine (le `season_filter` épinglerait
 * la lecture à la saison active de la requête), et sans s'en remettre à la seule RLS — une connexion restée sur un
 * autre club laisserait passer ses lignes. Les objets rendus sont détachés : les modifier n'écrit rien.
 */
final readonly class LiveStructure
{
    /** @var array<class-string, list<string>> les quatre familles de structure et leur ordre */
    private const array ORDER = [
        Team::class => ['id'],
        Venue::class => ['id'],
        TeamCoach::class => ['createdAt', 'id'],
        CoachPlayerMembership::class => ['id'],
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Les lignes du jour d'une famille de structure, pour un club et une saison.
     *
     * @template T of object
     *
     * @param class-string<T> $familyClass
     *
     * @return list<T>
     */
    public function rows(string $clubId, string $seasonId, string $familyClass): array
    {
        if (!isset(self::ORDER[$familyClass])) {
            throw new LogicException(\sprintf('%s n\'est pas une famille de structure : la structure du jour ne la lit pas.', $familyClass));
        }

        $metadata = $this->entityManager->getClassMetadata($familyClass);
        $order = array_map(
            static fn (string $field): string => 'f.' . $metadata->getColumnName($field),
            self::ORDER[$familyClass],
        );

        $mapping = new ResultSetMappingBuilder($this->entityManager);
        $mapping->addRootEntityFromClassMetadata($familyClass, 'f');
        $table = $this->entityManager->getConfiguration()->getQuoteStrategy()->getTableName($metadata, $this->entityManager->getConnection()->getDatabasePlatform());
        $sql = \sprintf(
            'SELECT %s FROM %s f WHERE f.%s = :club AND f.%s = :season ORDER BY %s',
            $mapping->generateSelectClause(),
            $table,
            $metadata->getColumnName('clubId'),
            $metadata->getColumnName('seasonId'),
            implode(', ', $order),
        );

        /** @var list<T> $rows */
        $rows = array_values($this->entityManager->createNativeQuery($sql, $mapping)->setParameters(['club' => $clubId, 'season' => $seasonId])->getResult());

        $detached = [];
        foreach ($rows as $row) {
            $detached[] = clone $row;
        }

        return $detached;
    }
}
