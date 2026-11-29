<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Plans\PlanBirth;
use App\Repository\ConstraintRepository;
use App\Structure\Family;
use App\Structure\Level;
use App\Structure\OnDelete;
use App\Structure\RefersTo;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une règle est rangée dans son plan (chantier « bulle », PR 3a) : le planning de saison de sa saison, règle datée
 * comprise. Seules les règles permanentes sont du froid ; une règle datée, jamais copiée, se lit par son entrée de
 * calendrier. Toute lecture passe par {@see ConstraintRepository} ou nomme le plan (`PlanRulesDoorTest`).
 *
 * PR 3b : un plan de période porte sa COPIE de chaque règle permanente en vigueur à sa naissance
 * ({@see PlanBirth}) ; `copiedFromId` nomme l'origine, et la demande au moteur émet {@see self::engineId}.
 */
#[Family(Level::PLAN, copiedAtPlanBirth: true, cold: ['scope', 'scopeTargetId', 'family', 'ruleType', 'config', 'isActive'], coldRows: ['calendarEntryId' => null], copiedToNextSeason: true)]
#[ORM\Entity(repositoryClass: ConstraintRepository::class)]
#[ORM\Table(name: '`constraint`')]
#[ORM\Index(name: 'idx_constraint_club_season', columns: ['club_id', 'season_id'])]
#[ORM\Index(name: 'idx_constraint_scope_family', columns: ['scope', 'family'])]
#[ORM\Index(name: 'idx_constraint_rule_type', columns: ['rule_type'])]
#[ORM\Index(name: 'idx_constraint_calendar_entry', columns: ['calendar_entry_id'])]
#[ORM\Index(name: 'idx_constraint_schedule_plan', columns: ['schedule_plan_id'])]
#[ORM\UniqueConstraint(name: 'uniq_constraint_plan_copied_from', columns: ['schedule_plan_id', 'copied_from_id'])]
#[ORM\HasLifecycleCallbacks]
class Constraint implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Version]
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

    /** L'origine d'une copie de période (la règle du planning de saison, ou la règle propre recopiée) ; null pour une origine. */
    #[ORM\Column(type: 'guid', nullable: true)]
    #[RefersTo(self::class, OnDelete::KEEP, 'une copie de période survit à son origine supprimée dans le planning de saison (ADR-0008)')]
    private ?string $copiedFromId = null;

    #[ORM\Column(type: 'string', length: 180)]
    private string $name;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 20, enumType: ConstraintScope::class)]
    private ConstraintScope $scope;

    #[ORM\Column(type: 'guid', nullable: true)]
    #[RefersTo(Team::class, OnDelete::DELETE)]
    #[RefersTo(Coach::class, OnDelete::DELETE)]
    #[RefersTo(Venue::class, OnDelete::DELETE)]
    private ?string $scopeTargetId = null;

    #[ORM\Column(length: 20, enumType: ConstraintFamily::class)]
    private ConstraintFamily $family;

    #[ORM\Column(length: 20, enumType: RuleIntensity::class)]
    private RuleIntensity $ruleType;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $config = [];

    #[ORM\Column(type: 'string', length: 80, nullable: true)]
    private ?string $createdBy = null;

    #[ORM\Column(type: 'string', length: 80, nullable: true)]
    private ?string $source = null;

    #[ORM\Column(type: 'string', length: 180, nullable: true)]
    private ?string $sourceOccurrenceId = null;

    /**
     * When set, this constraint is DATED — it belongs to a CalendarEntry (period)
     * and is EXCLUDED from base-plan generation (see
     * ConstraintRepository::findPermanentByClubSeason). null = permanent constraint.
     */
    #[ORM\Column(type: 'guid', nullable: true)]
    #[RefersTo(CalendarEntry::class, OnDelete::DELETE)]
    private ?string $calendarEntryId = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(type: 'integer')]
    private int $sortOrder = 0;

    public function __construct()
    {
        $this->id = $this->newUuid();
        $now = new DateTimeImmutable;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /** L'identifiant de la copie d'une origine dans un plan : stable, une seule copie par (plan, origine). */
    public static function copyId(string $planId, string $sourceId): string
    {
        $hash = md5('constraint|' . $planId . '|' . $sourceId);

        return \sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): self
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

    public function setCreatedAt(DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(DateTimeImmutable $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    #[ORM\PreUpdate]
    public function touchUpdatedAt(): void
    {
        $this->updatedAt = new DateTimeImmutable;
    }

    public function getClubId(): string
    {
        return $this->clubId;
    }

    public function setClubId(string $clubId): self
    {
        $this->clubId = $clubId;

        return $this;
    }

    public function getSeasonId(): string
    {
        return $this->seasonId;
    }

    public function setSeasonId(string $seasonId): self
    {
        $this->seasonId = $seasonId;

        return $this;
    }

    public function getSchedulePlanId(): string
    {
        return $this->schedulePlanId;
    }

    public function setSchedulePlanId(string $schedulePlanId): self
    {
        $this->schedulePlanId = $schedulePlanId;

        return $this;
    }

    public function getCopiedFromId(): ?string
    {
        return $this->copiedFromId;
    }

    public function setCopiedFromId(?string $copiedFromId): self
    {
        $this->copiedFromId = $copiedFromId;

        return $this;
    }

    /** L'identifiant que la demande au moteur émet : celui de l'origine pour une copie, le sien sinon. */
    public function engineId(): string
    {
        return $this->copiedFromId ?? $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function getScope(): ConstraintScope
    {
        return $this->scope;
    }

    public function setScope(ConstraintScope $scope): self
    {
        $this->scope = $scope;

        return $this;
    }

    public function getScopeTargetId(): ?string
    {
        return $this->scopeTargetId;
    }

    public function setScopeTargetId(?string $scopeTargetId): self
    {
        $this->scopeTargetId = $scopeTargetId;

        return $this;
    }

    public function getFamily(): ConstraintFamily
    {
        return $this->family;
    }

    public function setFamily(ConstraintFamily $family): self
    {
        $this->family = $family;

        return $this;
    }

    public function getRuleType(): RuleIntensity
    {
        return $this->ruleType;
    }

    public function setRuleType(RuleIntensity $ruleType): self
    {
        $this->ruleType = $ruleType;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }

    /** @param array<string, mixed> $config */
    public function setConfig(array $config): self
    {
        $this->config = $config;

        return $this;
    }

    public function getCreatedBy(): ?string
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?string $createdBy): self
    {
        $this->createdBy = $createdBy;

        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): self
    {
        $this->source = $source;

        return $this;
    }

    public function getSourceOccurrenceId(): ?string
    {
        return $this->sourceOccurrenceId;
    }

    public function setSourceOccurrenceId(?string $sourceOccurrenceId): self
    {
        $this->sourceOccurrenceId = $sourceOccurrenceId;

        return $this;
    }

    public function getCalendarEntryId(): ?string
    {
        return $this->calendarEntryId;
    }

    public function setCalendarEntryId(?string $calendarEntryId): self
    {
        $this->calendarEntryId = $calendarEntryId;

        return $this;
    }

    public function getIsActive(): bool
    {
        return $this->isActive;
    }

    public function isIsActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): self
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $sortOrder): self
    {
        $this->sortOrder = $sortOrder;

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
