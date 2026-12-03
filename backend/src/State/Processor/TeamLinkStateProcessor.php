<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\ApiResource\TeamLinkResource;
use App\Dto\TeamLinkInput;
use App\Entity\Team;
use App\Entity\TeamLink;
use App\Enum\RuleIntensity;
use App\Enum\TeamLinkType;
use App\Plans\PlanComposition;
use App\Plans\StructureMark;
use App\Service\ManagementAccessGuard;
use App\Service\SeasonAccessGuard;
use App\Service\SeasonResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Wizard-surface structure entity (VenueMatchWindow idiom): not management
 * gated. Normalizes the couple (teamAId < teamBId) so A–B ≡ B–A.
 *
 * Lot 11 : la passerelle vit dans la STRUCTURE de la saison, jamais dans un planning — un plan nommé est refusé 422
 * avant toute recherche (le même refus, qu'il existe ou non, à qui qu'il soit) ; sa naissance pose la case de chaque
 * planning par la seule porte des lignes ; ses deux équipes ne se changent plus (chaque case porte ce couple).
 *
 * @extends AbstractStateProcessor<TeamLink, TeamLinkInput, TeamLinkResource>
 */
class TeamLinkStateProcessor extends AbstractStateProcessor
{
    public const string NOT_IN_A_PLAN = 'Une passerelle se crée dans la structure du club, pas dans un planning.';

    public const string COUPLE_IS_FIXED = 'Les deux équipes d\'une passerelle ne se changent pas : supprimez-la et créez-en une autre.';
    /**
     * Miroir MANUEL de `MAX_TEAM_LINKS` (engine/app/schemas/input_schema.py) — même
     * régime que le contrat : pas de codegen, l'égalité est une discipline. Sans ce
     * plafond à la SAISIE, la 51ᵉ passerelle ne casserait pas ici : elle ferait
     * 422-FAILED la GÉNÉRATION (le bord Pydantic la refuse) — une panne loin de sa
     * cause, le pire des modes. 50 ≈ 10x un gros club FFBB. Compté par saison : tout planning coche au plus celles-ci.
     */
    private const int MAX_TEAM_LINKS = 50;

    private bool $createdByThisWrite = false;

    public function __construct(
        EntityManagerInterface $entityManager,
        RequestStack $requestStack,
        SeasonResolver $seasonResolver,
        SeasonAccessGuard $seasonAccessGuard,
        ManagementAccessGuard $managementAccessGuard,
        private readonly PlanComposition $planComposition,
        private readonly StructureMark $structureMark,
    ) {
        parent::__construct($entityManager, $requestStack, $seasonResolver, $seasonAccessGuard, $managementAccessGuard);
    }

    protected function getEntityClass(): string
    {
        return TeamLink::class;
    }

    /**
     * @param TeamLinkInput $input
     */
    protected function createEntityFromInput(object $input): TeamLink
    {
        $this->refuseAPlan($input);
        // Le count passe sous les filtres Doctrine tenant+saison : il ne voit que les passerelles de cette saison.
        if ($this->entityManager->getRepository(TeamLink::class)->count([]) >= self::MAX_TEAM_LINKS) {
            $this->refuse('Le nombre maximal de passerelles est atteint — supprimez-en une avant d\'en créer une nouvelle.');
        }

        $entity = new TeamLink;
        $this->applyInput($entity, $input, null);
        $this->createdByThisWrite = true;

        return $entity;
    }

    /**
     * @param TeamLink      $entity
     * @param TeamLinkInput $input
     */
    protected function updateEntityFromInput(object $entity, object $input): void
    {
        $this->refuseAPlan($input);
        $this->applyInput($entity, $input, [$entity->getTeamAId(), $entity->getTeamBId()]);
    }

    /**
     * La case de la nouvelle passerelle dans chaque planning de sa saison (rejouable, ne touche aucune case existante).
     *
     * @param TeamLink $entity
     */
    protected function afterPersist(object $entity): void
    {
        if ($this->createdByThisWrite) {
            $this->planComposition->ensureLines($entity->getSeasonId());
        }
        $this->createdByThisWrite = false;
    }

    /**
     * Avant la suppression : les plans générés où sa case est cochée, planning de saison compris, deviennent « à revoir ».
     *
     * @param TeamLink $entity
     */
    protected function cascadeBeforeDelete(object $entity): void
    {
        $this->structureMark->markWhereLinkChecked($entity->getClubId(), $entity->getSeasonId(), $entity->getId());
    }

    /**
     * @param TeamLink $entity
     */
    protected function mapEntityToOutput(object $entity): TeamLinkResource
    {
        return TeamLinkResource::fromEntity($entity);
    }

    private function refuseAPlan(TeamLinkInput $input): void
    {
        if (null !== $input->schedulePlanId) {
            $this->refuse(self::NOT_IN_A_PLAN);
        }
    }

    /**
     * @param array{0: string, 1: string}|null $couple le couple en base d'une passerelle modifiée, null à la création
     */
    private function applyInput(TeamLink $entity, TeamLinkInput $input, ?array $couple): void
    {
        $teamAId = $input->teamAId;
        $teamBId = $input->teamBId;
        if (null === $teamAId || null === $teamBId) {
            $this->refuse('Les deux équipes sont requises.');
        }
        if ($teamAId === $teamBId) {
            $this->refuse('Une équipe ne peut pas être liée à elle-même.');
        }
        // SYMMETRIC couple: normalize so SM1–SM2 and SM2–SM1 are the SAME row
        // (the DB unique then makes the duplicate a clean 422 below).
        if (strcasecmp($teamAId, $teamBId) > 0) {
            [$teamAId, $teamBId] = [$teamBId, $teamAId];
        }
        if (null !== $couple && [$teamAId, $teamBId] !== $couple) {
            $this->refuse(self::COUPLE_IS_FIXED);
        }
        $entity->setTeamAId($teamAId);
        $entity->setTeamBId($teamBId);
        if (null !== $input->linkType) {
            $entity->setLinkType(TeamLinkType::from($input->linkType));
        }
        // Absent ⇒ PREFERRED (rétro-compatible) : le défaut de l'entité tient sur une
        // création ; sur une édition on ne rétrograde pas silencieusement une valeur
        // envoyée. Seule une intensité EXPLICITE écrase.
        if (null !== $input->trainingIntensity) {
            $entity->setTrainingIntensity(RuleIntensity::from($input->trainingIntensity));
        }

        // Foreign/unknown teams resolve to null through the tenant+season
        // filters → 422 (`findOneBy`, never `find()` — leçon PR B).
        $teamRepository = $this->entityManager->getRepository(Team::class);
        foreach ([$teamAId, $teamBId] as $teamId) {
            if (!$teamRepository->findOneBy(['id' => $teamId]) instanceof Team) {
                $this->refuse('Équipe inconnue pour ce club.');
            }
        }
        // One couple per season = one link (readable 422; the DB unique is the backstop), under the tenant+season filters.
        $existing = $this->entityManager->getRepository(TeamLink::class)->findOneBy(['teamAId' => $teamAId, 'teamBId' => $teamBId]);
        if ($existing instanceof TeamLink && $existing->getId() !== $entity->getId()) {
            $this->refuse('Ces deux équipes sont déjà liées — modifiez la passerelle existante.');
        }
    }
}
