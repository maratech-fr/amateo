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
use App\Dto\PlanVenueInput;
use App\Entity\PlanVenue;
use App\State\Processor\PlanVenueStateProcessor;
use App\State\Provider\PlanVenueStateProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * La case d'un gymnase dans un planning, planning de saison compris : la ligne du gymnase dans ce plan (participe ; dans
 * une période, la fermeture levée et le masque de jours). La liste se lit par plan (`?schedulePlanId=`, obligatoire) ;
 * une ligne s'écrit en partie (un champ absent garde sa valeur). La fermeture et le masque ne se règlent pas au planning
 * de saison. Une case écrite dans un planning n'écrit aucune autre ligne.
 */
#[ApiResource(shortName: 'PlanVenue', operations: [
    new GetCollection,
    new Get,
    new Put,
], input: PlanVenueInput::class, paginationEnabled: false, provider: PlanVenueStateProvider::class, processor: PlanVenueStateProcessor::class)]
#[ClubResource(module: Module::PLANNING, read: Audience::MEMBER, write: Audience::MANAGER)]
class PlanVenueResource
{
    #[Groups(['read'])]
    public string $id = '';

    #[Groups(['read'])]
    public string $schedulePlanId = '';

    #[Groups(['read'])]
    public string $venueId = '';

    #[Groups(['read'])]
    public bool $participates = true;

    #[Groups(['read'])]
    public bool $closureLifted = false;

    /**
     * Masque de jours d'une période : jour ISO (1..7) → OPEN|CLOSED ; null sans masque.
     *
     * @var array<int|string, string>|null
     */
    #[Groups(['read'])]
    public ?array $dayOverrides = null;

    public static function fromEntity(PlanVenue $entity): self
    {
        $dto = new self;
        $dto->id = $entity->getId();
        $dto->schedulePlanId = $entity->getSchedulePlanId();
        $dto->venueId = $entity->getVenueId();
        $dto->participates = $entity->isParticipating();
        $dto->closureLifted = $entity->isClosureLifted();
        $dto->dayOverrides = $entity->getDayOverrides();

        return $dto;
    }
}
