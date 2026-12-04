<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ImplicitRuleKey;
use App\Enum\RuleIntensity;
use App\Repository\ImplicitRuleSettingRepository;
use App\Service\ScheduleConstraintBuilder;
use App\Structure\Family;
use App\Structure\Level;
use App\Structure\OnDelete;
use App\Structure\RefersTo;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use LogicException;

/**
 * Le réglage d'UNE règle implicite « bien-être », par PORTÉE.
 *
 * La portée est le couple club+saison PLUS `schedulePlanId` (ADR-0002 inv. 5) : le plan de
 * saison pour la SAISON, un plan de période pour SA COPIE des règles prise à la naissance du plan
 * (`SchedulePlanProvisioner`) ou matérialisée à la conversion du lot 4.
 *
 * ⚠ Portée SAISON (plan de saison) : ABSENCE DE LIGNE = DÉFAUT (HARD, seuils historiques) — aucun
 * seeding, une ligne n'existe que quand le gestionnaire a dévié du défaut. Portée PLAN : les 4
 * lignes sont MATÉRIALISÉES (copie totale, jamais sparse), pour qu'un plan « tout au défaut »
 * reste distinguable d'un plan legacy sans copie. Le payload est RÉSOLU à la lecture
 * (`ImplicitRuleResolver` : `resolve` pour la saison, `resolveForPlan` pour un plan). Unicité
 * (club, saison, plan, règle).
 *
 * La règle de trajet entre gymnases y est rangée aussi (lot 9) : la ligne {@see self::TRAVEL_KEY} d'un plan, hors de
 * {@see ImplicitRuleKey} (les parcours des règles de bien-être ne la voient jamais), cran dans `intensity`, battement
 * et temps par défaut dans `params` (`{toleranceMinutes, defaultMinutes}`, clé absente = 20). Chaque plan a la sienne :
 * un plan de période en porte toujours une (posée à sa naissance), le plan de saison seulement quand le gestionnaire
 * l'a réglée (absence = défauts, pour lui seul).
 */
#[Family(Level::PLAN, copiedAtPlanBirth: true, cold: Family::ALL, copiedToNextSeason: true)]
#[ORM\Entity(repositoryClass: ImplicitRuleSettingRepository::class)]
#[ORM\Table(name: 'implicit_rule_setting')]
#[ORM\UniqueConstraint(name: 'uniq_implicit_rule_club_season_plan_key', columns: ['club_id', 'season_id', 'schedule_plan_id', 'rule_key'])]
#[ORM\Index(name: 'idx_implicit_rule_club_season', columns: ['club_id', 'season_id'])]
#[ORM\Index(name: 'idx_implicit_rule_plan', columns: ['schedule_plan_id'])]
#[ORM\HasLifecycleCallbacks]
class ImplicitRuleSetting implements TenantOwnedInterface
{
    /** La clé de rangement de la règle de trajet entre gymnases : PAS un cas de {@see ImplicitRuleKey}. */
    public const string TRAVEL_KEY = 'travelTime';

    /** Battement et temps par défaut d'une règle de trajet qui ne les porte pas. */
    public const int TRAVEL_DEFAULT_MINUTES = 20;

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

    /**
     * L'ancre de portée (ADR-0002 inv. 5) : le plan de saison pour un réglage de SAISON, un plan
     * de période pour sa copie. Clé étrangère en cascade vers le plan (filet) ; la suppression d'un
     * plan emporte d'abord ses lignes par l'ORM (`FamilyCatalog::purgedWithPlan`).
     */
    #[ORM\Column(type: 'guid')]
    #[RefersTo(SchedulePlan::class, OnDelete::DELETE)]
    private string $schedulePlanId;

    /**
     * La clé de rangement : une règle de bien-être (un cas de {@see ImplicitRuleKey}), ou la règle de trajet
     * ({@see self::TRAVEL_KEY}, hors de l'énumération). Texte en base comme dans l'objet : l'ORM hydrate la ligne de
     * trajet sans lever ; {@see self::getRuleKey} ne rend qu'une règle de bien-être.
     */
    #[ORM\Column(length: 40)]
    private string $ruleKey;

    #[ORM\Column(length: 20, enumType: RuleIntensity::class)]
    private RuleIntensity $intensity = RuleIntensity::HARD;

    /**
     * Porte le seuil réglable de la règle (`minRestDays` pour coachRestDay, `maxConsecutive`
     * pour maxConsecutiveSessions). null pour une règle à intensité seule, ou quand le seuil
     * reste au défaut.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $params = null;

    public function __construct()
    {
        $this->id = $this->newUuid();
        $now = new DateTimeImmutable;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * La règle de trajet d'un cran et de ses `params` rangés (clé absente = 20).
     *
     * @param array<mixed>|null $params
     *
     * @return array{defaultMinutes: int, intensity: string, toleranceMinutes: int}
     */
    public static function travelRuleFrom(string $intensity, ?array $params): array
    {
        $default = $params['defaultMinutes'] ?? null;
        $tolerance = $params['toleranceMinutes'] ?? null;

        return [
            'defaultMinutes' => \is_int($default) ? $default : self::TRAVEL_DEFAULT_MINUTES,
            'intensity' => $intensity,
            'toleranceMinutes' => \is_int($tolerance) ? $tolerance : self::TRAVEL_DEFAULT_MINUTES,
        ];
    }

    /**
     * Les `params` d'une règle de trajet : battement et temps par défaut, toujours écrits.
     *
     * @return array{toleranceMinutes: int, defaultMinutes: int}
     */
    public static function travelParams(int $toleranceMinutes, int $defaultMinutes): array
    {
        return ['toleranceMinutes' => $toleranceMinutes, 'defaultMinutes' => $defaultMinutes];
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

    /** La règle de bien-être de la ligne ; lève sur la ligne de trajet, qui n'en est pas une. */
    public function getRuleKey(): ImplicitRuleKey
    {
        return ImplicitRuleKey::tryFrom($this->ruleKey)
            ?? throw new LogicException(\sprintf('La ligne %s range la clé « %s », qui n\'est pas une règle de bien-être.', $this->id, $this->ruleKey));
    }

    public function setRuleKey(ImplicitRuleKey $ruleKey): self
    {
        $this->ruleKey = $ruleKey->value;

        return $this;
    }

    /** La clé de rangement telle qu'en base : une règle de bien-être ou {@see self::TRAVEL_KEY}. */
    public function ruleKeyValue(): string
    {
        return $this->ruleKey;
    }

    /** Range la clé d'une autre ligne (une copie) ; lève sur une clé qui n'est ni de bien-être ni de trajet. */
    public function setRuleKeyValue(string $ruleKey): self
    {
        if (self::TRAVEL_KEY !== $ruleKey && null === ImplicitRuleKey::tryFrom($ruleKey)) {
            throw new LogicException(\sprintf('« %s » n\'est pas une clé de réglage de règle.', $ruleKey));
        }
        $this->ruleKey = $ruleKey;

        return $this;
    }

    /** La ligne est-elle la règle de trajet du plan ? */
    public function isTravelRule(): bool
    {
        return self::TRAVEL_KEY === $this->ruleKey;
    }

    /**
     * La règle de trajet rangée sur la ligne, dans la forme de {@see ScheduleConstraintBuilder::fingerprint}
     * (clé absente = 20) ; lève sur une ligne de bien-être.
     *
     * @return array{defaultMinutes: int, intensity: string, toleranceMinutes: int}
     */
    public function travelRuleValues(): array
    {
        if (!$this->isTravelRule()) {
            throw new LogicException(\sprintf('La ligne %s n\'est pas la règle de trajet.', $this->id));
        }

        return self::travelRuleFrom($this->intensity->value, $this->params);
    }

    public function getIntensity(): RuleIntensity
    {
        return $this->intensity;
    }

    public function setIntensity(RuleIntensity $intensity): self
    {
        $this->intensity = $intensity;

        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getParams(): ?array
    {
        return $this->params;
    }

    /** @param array<string, mixed>|null $params */
    public function setParams(?array $params): self
    {
        $this->params = $params;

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
