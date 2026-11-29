<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Put;
use App\Access\Audience;
use App\Access\ClubResource;
use App\Access\Module;
use App\Dto\ConstraintPeriodOverrideInput;
use App\Entity\Constraint;
use App\State\Processor\ConstraintPeriodOverrideStateProcessor;
use App\State\Provider\ConstraintPeriodOverrideStateProvider;
use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\Groups;

// Chantier « bulle », PR 3b (ADR-0008) ; la route garde son nom jusqu'au Wizard unique du lot 6.
/**
 * Les règles d'une période : les copies que son plan porte, prises à sa naissance. La liste, toujours par plan
 * (`?schedulePlanId=`, 400 sans lui), sert une ligne par copie, à sa coche ; `constraintId` est l'identifiant de la règle
 * d'origine. Publier `{isActive}` sur une copie (`PUT`) la coche ou la décoche pour ce plan seul. La route ne crée ni ne
 * supprime rien.
 */
#[ApiResource(shortName: 'ConstraintPeriodOverride', operations: [
    new GetCollection,
    new Get,
    new Put,
], input: ConstraintPeriodOverrideInput::class, paginationEnabled: false, provider: ConstraintPeriodOverrideStateProvider::class, processor: ConstraintPeriodOverrideStateProcessor::class)]
#[ClubResource(module: Module::PLANNING, read: Audience::MEMBER, write: Audience::MANAGER)]
class ConstraintPeriodOverrideResource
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
    public string $schedulePlanId = '';

    #[Groups(['read'])]
    public string $constraintId = '';

    #[Groups(['read'])]
    public bool $isActive = true;

    #[Groups(['read'])]
    public string $name = '';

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

    public static function fromEntity(Constraint $copy): self
    {
        $dto = new self;
        $dto->id = $copy->getId();
        $dto->version = $copy->getVersion();
        $dto->createdAt = $copy->getCreatedAt();
        $dto->updatedAt = $copy->getUpdatedAt();
        $dto->schedulePlanId = $copy->getSchedulePlanId();
        $dto->constraintId = $copy->engineId();
        $dto->isActive = $copy->getIsActive();
        $dto->name = $copy->getName();
        $dto->scope = $copy->getScope()->value;
        $dto->scopeTargetId = $copy->getScopeTargetId();
        $dto->family = $copy->getFamily()->value;
        $dto->ruleType = $copy->getRuleType()->value;
        $dto->config = $copy->getConfig();

        return $dto;
    }
}
