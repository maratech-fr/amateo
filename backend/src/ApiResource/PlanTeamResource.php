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
use App\Dto\PlanTeamInput;
use App\Entity\PlanTeam;
use App\State\Processor\PlanTeamStateProcessor;
use App\State\Provider\PlanTeamStateProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * La case d'une équipe dans un planning, planning de saison compris : la ligne de l'équipe dans ce plan (participe,
 * séances par semaine, séances par jour). La liste se lit par plan (`?schedulePlanId=`, obligatoire) ; une ligne
 * s'écrit en partie (un champ absent garde sa valeur). Une case écrite dans un planning n'écrit aucune autre ligne.
 */
#[ApiResource(shortName: 'PlanTeam', operations: [
    new GetCollection,
    new Get,
    new Put,
], input: PlanTeamInput::class, paginationEnabled: false, provider: PlanTeamStateProvider::class, processor: PlanTeamStateProcessor::class)]
#[ClubResource(module: Module::PLANNING, read: Audience::MEMBER, write: Audience::MANAGER)]
class PlanTeamResource
{
    #[Groups(['read'])]
    public string $id = '';

    #[Groups(['read'])]
    public string $schedulePlanId = '';

    #[Groups(['read'])]
    public string $teamId = '';

    #[Groups(['read'])]
    public bool $participates = true;

    #[Groups(['read'])]
    public int $sessionsPerWeek = 0;

    #[Groups(['read'])]
    public int $maxSessionsPerDay = 1;

    /** L'origine de la ligne quand un geste nommé l'a posée (« mutualisation ») ; null sinon. Affichée, jamais décisive. */
    #[Groups(['read'])]
    public ?string $source = null;

    public static function fromEntity(PlanTeam $entity): self
    {
        $dto = new self;
        $dto->id = $entity->getId();
        $dto->schedulePlanId = $entity->getSchedulePlanId();
        $dto->teamId = $entity->getTeamId();
        $dto->participates = $entity->isParticipating();
        $dto->sessionsPerWeek = $entity->getSessionsPerWeek();
        $dto->maxSessionsPerDay = $entity->getMaxSessionsPerDay();
        $dto->source = $entity->getSource();

        return $dto;
    }
}
