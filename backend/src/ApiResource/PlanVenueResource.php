<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\Access\Audience;
use App\Access\ClubResource;
use App\Access\Module;
use App\Controller\VenuePeriodGridActionController;
use App\Dto\PlanVenueInput;
use App\Entity\PlanVenue;
use App\State\Processor\PlanVenueStateProcessor;
use App\State\Provider\PlanVenueStateProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * La case d'un gymnase dans un planning, planning de saison compris : la ligne du gymnase dans ce plan (participe ; dans
 * une période, la fermeture levée et le masque de jours). La liste se lit par plan (`?schedulePlanId=`, obligatoire) ;
 * une ligne s'écrit en partie (un champ absent garde sa valeur). La fermeture et le masque ne se règlent pas au planning
 * de saison, ni les gestes de grille (`reset-grid`, `clear-grid`). Une case écrite dans un planning n'écrit aucune autre
 * ligne ni la grille.
 */
#[ApiResource(shortName: 'PlanVenue', operations: [
    new GetCollection,
    new Get,
    new Put,
    // « Reprendre la grille du planning de saison » et « Vider » pour CE gymnase de CETTE période : des ACTIONS, pas des
    // états (voir le contrôleur). Sur le planning de saison : 422.
    new Post(
        uriTemplate: '/plan_venues/{id}/reset-grid',
        requirements: ['id' => PlanVenueResource::LINE_ID],
        controller: VenuePeriodGridActionController::class,
        input: false,
        read: false,
        name: 'reset_plan_venue_grid',
    ),
    new Post(
        uriTemplate: '/plan_venues/{id}/clear-grid',
        requirements: ['id' => PlanVenueResource::LINE_ID],
        controller: VenuePeriodGridActionController::class,
        input: false,
        read: false,
        name: 'clear_plan_venue_grid',
    ),
], input: PlanVenueInput::class, paginationEnabled: false, provider: PlanVenueStateProvider::class, processor: PlanVenueStateProcessor::class)]
#[ClubResource(module: Module::PLANNING, read: Audience::MEMBER, write: Audience::MANAGER)]
class PlanVenueResource
{
    /** L'identifiant d'une ligne en forme d'uuid (version quelconque : les lignes du planning de saison ont un identifiant calculé). */
    public const string LINE_ID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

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
