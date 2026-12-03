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
use App\Dto\PlanTeamLinkInput;
use App\Entity\PlanTeamLink;
use App\State\Processor\PlanTeamLinkStateProcessor;
use App\State\Provider\PlanTeamLinkStateProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * La case d'une passerelle dans un planning, planning de saison compris : la passerelle compte-t-elle dans ce planning,
 * et à quelle intensité (préférée ou obligatoire). La passerelle elle-même (ses deux équipes, son type) vit dans la
 * structure de la saison (`/api/team_links`). La liste se lit par planning (`?schedulePlanId=`) ; sans planning nommé,
 * celles du planning de saison. Une case s'écrit en partie (un champ absent garde sa valeur) ; elle naît avec son
 * planning ou sa passerelle et part avec eux, jamais par l'API.
 */
#[ApiResource(shortName: 'PlanTeamLink', operations: [
    new GetCollection,
    new Get(requirements: ['id' => PlanVenueResource::LINE_ID]),
    new Put(requirements: ['id' => PlanVenueResource::LINE_ID]),
], input: PlanTeamLinkInput::class, paginationEnabled: false, provider: PlanTeamLinkStateProvider::class, processor: PlanTeamLinkStateProcessor::class)]
#[ClubResource(module: Module::PLANNING, read: Audience::MEMBER, write: Audience::MANAGER)]
class PlanTeamLinkResource
{
    #[Groups(['read'])]
    public string $id = '';

    #[Groups(['read'])]
    public string $schedulePlanId = '';

    #[Groups(['read'])]
    public string $teamLinkId = '';

    #[Groups(['read'])]
    public bool $participates = true;

    /** PREFERRED (préférée) ou HARD (obligatoire). */
    #[Groups(['read'])]
    public string $trainingIntensity = '';

    public static function fromEntity(PlanTeamLink $entity): self
    {
        $dto = new self;
        $dto->id = $entity->getId();
        $dto->schedulePlanId = $entity->getSchedulePlanId();
        $dto->teamLinkId = $entity->getTeamLinkId();
        $dto->participates = $entity->isParticipating();
        $dto->trainingIntensity = $entity->getTrainingIntensity()->value;

        return $dto;
    }
}
