<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\PlanTeamLink;
use App\Entity\TeamLink;
use App\Enum\RuleIntensity;
use App\Enum\TeamLinkType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * La porte des cases de passerelle (lot 11, `PlanRulesDoorTest`) : ce qu'un planning retient des passerelles de la
 * structure pour ses entraînements.
 */
final readonly class PlanLinks
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    /**
     * Les passerelles cochées dans le plan nommé, par identifiant de passerelle : chacune détachée (jamais persistée),
     * portant l'intensité de sa case ({@see PlanTeamLink}), pas celle de la structure.
     *
     * @return list<TeamLink>
     */
    public function ofPlan(string $planId): array
    {
        /** @var list<array{id: string, club_id: string, season_id: string, team_a_id: string, team_b_id: string, link_type: string, training_intensity: string}> $rows */
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT l.id, l.club_id, l.season_id, l.team_a_id, l.team_b_id, l.link_type, c.training_intensity'
            . ' FROM plan_team_link c JOIN team_link l ON l.id = c.team_link_id'
            . ' WHERE c.schedule_plan_id = :planId AND c.participates ORDER BY l.id',
            ['planId' => $planId],
        );

        return array_map(static fn (array $row): TeamLink => (new TeamLink)
            ->setId($row['id'])
            ->setClubId($row['club_id'])
            ->setSeasonId($row['season_id'])
            ->setTeamAId($row['team_a_id'])
            ->setTeamBId($row['team_b_id'])
            ->setLinkType(TeamLinkType::from($row['link_type']))
            ->setTrainingIntensity(RuleIntensity::from($row['training_intensity'])), $rows);
    }
}
