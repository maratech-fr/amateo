<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\RuleIntensity;
use App\Plans\PlanComposition;
use App\Plans\PlanLinks;
use App\Structure\Family;
use App\Structure\Level;
use App\Structure\OnDelete;
use App\Structure\RefersTo;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * La case d'une passerelle dans un planning (lot 11) : une ligne par (plan, passerelle de la structure). La passerelle
 * vit dans la structure de la saison ({@see TeamLink}) ; chaque planning dit s'il la retient pour ses entraînements
 * (`participates`) et avec quelle intensité (`trainingIntensity`, partie de celle de la structure). Les matchs ne
 * lisent pas la case.
 *
 * Le couple d'équipes est celui de la passerelle, posé à la naissance de la case, jamais changé ensuite (une passerelle
 * ne change pas de couple). L'identifiant est calculé ({@see self::lineId}) : le même dans la ligne vivante et dans la
 * copie de chaque version. Les cases naissent par {@see PlanComposition::ensureLines} ; elles se lisent par
 * {@see PlanLinks} ou en nommant le plan (`PlanRulesDoorTest`).
 */
#[Family(Level::PLAN, copiedAtPlanBirth: false, cold: Family::ALL, copiedToNextSeason: true)]
#[ORM\Entity]
#[ORM\Table(name: 'plan_team_link')]
#[ORM\UniqueConstraint(name: 'uniq_plan_team_link', columns: ['schedule_plan_id', 'team_link_id'])]
#[ORM\Index(name: 'idx_plan_team_link_season', columns: ['season_id'])]
#[ORM\Index(name: 'idx_plan_team_link_link', columns: ['team_link_id'])]
#[ORM\Index(name: 'idx_plan_team_link_team_a', columns: ['team_a_id'])]
#[ORM\Index(name: 'idx_plan_team_link_team_b', columns: ['team_b_id'])]
class PlanTeamLink implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'integer')]
    private int $version = 1;

    #[ORM\Column(type: 'datetimetz_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetimetz_immutable')]
    private DateTimeImmutable $updatedAt;

    #[ORM\Column(type: 'guid')]
    private string $clubId;

    #[ORM\Column(type: 'guid')]
    private string $seasonId;

    #[ORM\Column(type: 'guid')]
    #[RefersTo(SchedulePlan::class, OnDelete::DELETE)]
    private string $schedulePlanId;

    #[ORM\Column(type: 'guid')]
    #[RefersTo(TeamLink::class, OnDelete::DELETE)]
    private string $teamLinkId;

    #[ORM\Column(name: 'team_a_id', type: 'guid')]
    #[RefersTo(Team::class, OnDelete::DELETE)]
    private string $teamAId;

    #[ORM\Column(name: 'team_b_id', type: 'guid')]
    #[RefersTo(Team::class, OnDelete::DELETE)]
    private string $teamBId;

    #[ORM\Column(type: 'boolean')]
    private bool $participates = true;

    #[ORM\Column(name: 'training_intensity', length: 20, enumType: RuleIntensity::class)]
    private RuleIntensity $trainingIntensity = RuleIntensity::PREFERRED;

    public function __construct()
    {
        $this->id = $this->newUuid();
        $now = new DateTimeImmutable;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /** La case d'une passerelle : son couple, posé ici, ne change plus (aucun mutateur). */
    public static function of(string $teamLinkId, string $teamAId, string $teamBId): self
    {
        $line = new self;
        $line->teamLinkId = $teamLinkId;
        $line->teamAId = $teamAId;
        $line->teamBId = $teamBId;

        return $line;
    }

    /** L'identifiant de la case d'une passerelle dans un plan : md5 de « plan_team_link|<plan>|<passerelle> », en forme 8-4-4-4-12. */
    public static function lineId(string $planId, string $teamLinkId): string
    {
        $hash = md5('plan_team_link|' . $planId . '|' . $teamLinkId);

        return \sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
    }

    public function getId(): string
    {
        return $this->id;
    }

    /** L'identifiant calculé ({@see self::lineId}), posé avant la persistance. */
    public function setId(string $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getClubId(): ?string
    {
        return $this->clubId;
    }

    public function setClubId(string $clubId): static
    {
        $this->clubId = $clubId;

        return $this;
    }

    public function getSeasonId(): string
    {
        return $this->seasonId;
    }

    public function setSeasonId(string $seasonId): static
    {
        $this->seasonId = $seasonId;

        return $this;
    }

    public function getSchedulePlanId(): string
    {
        return $this->schedulePlanId;
    }

    public function setSchedulePlanId(string $schedulePlanId): static
    {
        $this->schedulePlanId = $schedulePlanId;

        return $this;
    }

    public function getTeamLinkId(): string
    {
        return $this->teamLinkId;
    }

    public function getTeamAId(): string
    {
        return $this->teamAId;
    }

    public function getTeamBId(): string
    {
        return $this->teamBId;
    }

    public function isParticipating(): bool
    {
        return $this->participates;
    }

    public function setParticipating(bool $participates): static
    {
        $this->participates = $participates;

        return $this;
    }

    public function getTrainingIntensity(): RuleIntensity
    {
        return $this->trainingIntensity;
    }

    public function setTrainingIntensity(RuleIntensity $trainingIntensity): static
    {
        $this->trainingIntensity = $trainingIntensity;

        return $this;
    }

    private function newUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
