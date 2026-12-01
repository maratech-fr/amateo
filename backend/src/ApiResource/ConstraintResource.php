<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\Access\Audience;
use App\Access\ClubResource;
use App\Access\Module;
use App\Dto\ConstraintInput;
use App\Entity\Constraint;
use App\State\Processor\ConstraintStateProcessor;
use App\State\Provider\ConstraintStateProvider;
use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(shortName: 'Constraint', operations: [
    new GetCollection,
    new Get,
    new Post,
    new Put,
    new Delete,
], input: ConstraintInput::class, paginationEnabled: true, paginationItemsPerPage: 30, provider: ConstraintStateProvider::class, processor: ConstraintStateProcessor::class)]
#[ApiFilter(SearchFilter::class, properties: ['scope' => 'exact', 'family' => 'exact', 'ruleType' => 'exact'])]
#[ClubResource(module: Module::PLANNING, read: Audience::MEMBER, write: Audience::MANAGER)]
class ConstraintResource
{
    #[Groups(['read'])]
    public string $id = '';

    #[Groups(['read'])]
    public int $version = 0;

    #[Groups(['read'])]
    public DateTimeImmutable $createdAt;

    #[Groups(['read'])]
    public DateTimeImmutable $updatedAt;

    #[Groups(['read'])]
    public string $name = '';

    #[Groups(['read'])]
    public ?string $description = null;

    #[Groups(['read'])]
    public string $scope = '';

    #[Groups(['read'])]
    public ?string $scopeTargetId = null;

    #[Groups(['read'])]
    public string $family = '';

    #[Groups(['read'])]
    public string $ruleType = '';

    /** @var array<string, mixed> */
    #[Groups(['read'])]
    public array $config = [];

    #[Groups(['read'])]
    public ?string $createdBy = null;

    #[Groups(['read'])]
    public ?string $source = null;

    #[Groups(['read'])]
    public ?string $sourceOccurrenceId = null;

    #[Groups(['read'])]
    public ?string $calendarEntryId = null;

    #[Groups(['read'])]
    public bool $isActive = false;

    #[Groups(['read'])]
    public int $sortOrder = 0;

    /** Le planning qui range la règle : le planning de saison, ou une période pour une copie. */
    #[Groups(['read'])]
    public string $schedulePlanId = '';

    /** La règle du planning de saison dont une copie de période est née ; null hors copie. */
    #[Groups(['read'])]
    public ?string $copiedFromId = null;

    /** Vrai pour une règle datée : elle vit sur son entrée de calendrier et vaut pour chacune de ses semaines. */
    #[Groups(['read'])]
    public bool $dated = false;

    /**
     * Ce que l'enregistrement d'une fermeture de gymnase a retiré des plannings de période (verrous
     * et réservations au gymnase fermé, ces jours-là) ; null hors de ce geste.
     *
     * @var array{locks: int, reservations: int}|null
     */
    #[Groups(['read'])]
    public ?array $removed = null;

    public static function fromEntity(Constraint $entity): self
    {
        $dto = new self;
        $dto->id = $entity->getId();
        $dto->version = $entity->getVersion();
        $dto->createdAt = $entity->getCreatedAt();
        $dto->updatedAt = $entity->getUpdatedAt();
        $dto->name = $entity->getName();
        $dto->description = $entity->getDescription();
        $dto->scope = $entity->getScope()->value;
        $dto->scopeTargetId = $entity->getScopeTargetId();
        $dto->family = $entity->getFamily()->value;
        $dto->ruleType = $entity->getRuleType()->value;
        $dto->config = $entity->getConfig();
        $dto->createdBy = $entity->getCreatedBy();
        $dto->source = $entity->getSource();
        $dto->sourceOccurrenceId = $entity->getSourceOccurrenceId();
        $dto->calendarEntryId = $entity->getCalendarEntryId();
        $dto->isActive = $entity->getIsActive();
        $dto->sortOrder = $entity->getSortOrder();
        $dto->schedulePlanId = $entity->getSchedulePlanId();
        $dto->copiedFromId = $entity->getCopiedFromId();
        $dto->dated = null !== $entity->getCalendarEntryId();

        return $dto;
    }
}
