<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SchedulePlanType;
use App\Service\SchedulePlanProvisioner;
use App\Structure\Family;
use App\Structure\Level;
use App\Structure\OnDelete;
use App\Structure\RefersTo;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A SchedulePlan (ADR-0002) — the first-order, named container the manager
 * thinks in ("le planning"). Its Schedules are its VERSIONS
 * (Schedule.schedulePlanId + Schedule.versionNumber).
 *
 * - SEASON: the base plan of the whole season, exactly one per season
 *   (calendarEntryId null). Its name is the season plan's public name.
 * - CLOSURE / HOLIDAY: a bounded secondary plan bound to a CalendarEntry period
 *   (calendarEntryId set), created with the manager's gesture — "ajuster cette
 *   période" IS the creation of the CalendarEntry, and of this plan with it
 *   (lot C; it used to appear lazily at the period's first version, which was too
 *   late for the settings that hang off the plan).
 *
 * chosenScheduleId points at the version the manager validated ("le pointeur");
 * null = espace de travail (no version chosen yet).
 *
 * Named SchedulePlan (not Plan) so the domain concept never collides with the
 * billing catalogue (App\Entity\SubscriptionPlan).
 *
 * The SEASON plan and the version it points at ARE the season's calendar: every
 * reader (conflict radar, routing, guided mode, match module) derives "settled"
 * from this pointer and from nothing else. The mirrors that used to answer the
 * same question (Season.baselineScheduleId, VALIDATED/ARCHIVED statuses) are
 * gone — two truths is what made them diverge.
 */
#[Family(Level::SEASON, cold: [], copiedToNextSeason: false)]
#[ORM\Entity]
#[ORM\Table(name: 'schedule_plan')]
#[ORM\Index(name: 'idx_schedule_plan_club_season', columns: ['club_id', 'season_id'])]
#[ORM\Index(name: 'idx_schedule_plan_lock_source', columns: ['lock_source_schedule_id'])]
// Cible des clés composées (plan, club) des tables du plan à venir : un plan ne se désigne que dans son club.
#[ORM\UniqueConstraint(name: 'uniq_schedule_plan_id_club', columns: ['id', 'club_id'])]
// At most one SEASON plan per season (the base plan is unique).
#[ORM\UniqueConstraint(name: 'uniq_schedule_plan_season_base', columns: ['season_id'], options: ['where' => '(type = \'SEASON\')'])]
// At most one plan per period entry (a period has one plan, many versions).
#[ORM\UniqueConstraint(name: 'uniq_schedule_plan_calendar_entry', columns: ['calendar_entry_id'], options: ['where' => '(calendar_entry_id IS NOT NULL)'])]
#[ORM\HasLifecycleCallbacks]
class SchedulePlan implements TenantOwnedInterface
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Version]
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $version = 1;

    #[ORM\Column(type: 'datetimetz_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetimetz_immutable')]
    private DateTimeImmutable $updatedAt;

    #[ORM\Column(type: 'guid')]
    private string $clubId;

    #[ORM\Column(type: 'guid')]
    private string $seasonId;

    #[ORM\Column(length: 20, enumType: SchedulePlanType::class)]
    private SchedulePlanType $type;

    #[ORM\Column(type: 'string', length: 180)]
    private string $name;

    #[ORM\Column(type: 'datetimetz_immutable')]
    private DateTimeImmutable $startDate;

    #[ORM\Column(type: 'datetimetz_immutable')]
    private DateTimeImmutable $endDate;

    /** Set on CLOSURE/HOLIDAY plans — the period this plan adjusts. null on SEASON. */
    #[ORM\Column(type: 'guid', nullable: true)]
    #[RefersTo(CalendarEntry::class, OnDelete::DELETE)]
    private ?string $calendarEntryId = null;

    /** The validated version ("le pointeur"). null = espace de travail. */
    #[ORM\Column(type: 'guid', nullable: true)]
    #[RefersTo(Schedule::class, OnDelete::CLEAR)]
    private ?string $chosenScheduleId = null;

    /**
     * V1bis — le POINTEUR de la version dont les verrous HARD sont la SOURCE des données
     * « en cours » du plan (ce dont « Régénérer » repart). Posé par « Charger » (`POST
     * /api/schedules/{id}/load`, tout plan) et re-pointé à chaque nouvelle
     * version COMPLETED (générer devient la source). Seul pointeur de version chargée depuis le
     * lot 4 : socle comme période (l'étoile). null = aucun pointeur → repli sur la dernière version COMPLETED. Lu UNIQUEMENT
     * par la maison unique {@see SchedulePlanProvisioner::lockSourceScheduleIdOfPlan}
     * (SEASON comme PÉRIODE). FK ON DELETE SET NULL : supprimer la version pointée relâche le
     * pointeur, le repli reprend la main.
     */
    #[ORM\Column(type: 'guid', nullable: true)]
    #[RefersTo(Schedule::class, OnDelete::CLEAR)]
    private ?string $lockSourceScheduleId = null;

    /**
     * Instant de la PREMIÈRE validation du plan (stat superadmin « temps de
     * clôture » : création → 1re validation, décision fondateur 2026-07-18).
     * Posé UNE fois par choose() (COALESCE en SQL), jamais effacé — une
     * réouverture/revalidation ne le touche pas. null = jamais validé.
     */
    #[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
    private ?DateTimeImmutable $firstChosenAt = null;

    /**
     * Jour du club où le plan de période a été validé AUTOMATIQUEMENT (7 jours après le début de
     * sa période). Posé une fois, en SQL, par {@see SchedulePlanProvisioner::chooseAutomatically},
     * jamais effacé : « déjà auto-validé » (jamais revalidé, même rouvert) et marque « Validé
     * automatiquement » tant qu'aucune validation humaine (`firstChosenAt`) ne l'a suivie.
     */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?DateTimeImmutable $autoValidatedDate = null;

    /** « J'ai vu » du club sur l'alerte du radar : jour du club de la vue, et le type d'alerte vu. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?DateTimeImmutable $alertSeenDate = null;

    #[ORM\Column(type: 'string', length: 32, nullable: true)]
    private ?string $alertSeenKind = null;

    /**
     * Lot 5 — l'instant de la dernière validation du planning de saison qui a changé du froid (une version au froid
     * différent, ou « Valider ces modifications »). Posé en SQL par la validation ; une doléance reçue avant porte la
     * mention « réponse donnée avant la modification ». null = aucun froid changé depuis la première validation.
     */
    #[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
    private ?DateTimeImmutable $coldChangedAt = null;

    /**
     * Chantier « bulle », PR 2 (ADR-0008) — l'instant où la structure du club a changé pour ce planning : « La structure
     * du club a changé : ce planning est à revoir. ». Posé et éteint en SQL par {@see SchedulePlanProvisioner}
     * (suppression, ligne posée décochée, validation ; « J'ai vu », version réussie née après). null = rien à revoir.
     */
    #[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
    private ?DateTimeImmutable $structureChangedAt = null;

    /**
     * Monotonic version counter (ADR-0002 lot B1). Never derived from
     * MAX(versionNumber): validating a plan DELETES the non-chosen versions, so a
     * MAX-based number would be reused (a deleted V3 then regenerated as V3
     * again). Incremented in SQL and never decremented.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $lastVersionNumber = 0;

    public function __construct()
    {
        $this->id = $this->newUuid();
        $now = new DateTimeImmutable;
        $this->createdAt = $now;
        $this->updatedAt = $now;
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

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function touchUpdatedAt(): void
    {
        $this->updatedAt = new DateTimeImmutable;
    }

    public function getClubId(): ?string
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

    public function getType(): SchedulePlanType
    {
        return $this->type;
    }

    public function setType(SchedulePlanType $type): self
    {
        $this->type = $type;

        return $this;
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

    public function getStartDate(): DateTimeImmutable
    {
        return $this->startDate;
    }

    public function setStartDate(DateTimeImmutable $startDate): self
    {
        $this->startDate = $startDate;

        return $this;
    }

    public function getEndDate(): DateTimeImmutable
    {
        return $this->endDate;
    }

    public function setEndDate(DateTimeImmutable $endDate): self
    {
        $this->endDate = $endDate;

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

    public function getChosenScheduleId(): ?string
    {
        return $this->chosenScheduleId;
    }

    public function setChosenScheduleId(?string $chosenScheduleId): self
    {
        $this->chosenScheduleId = $chosenScheduleId;

        return $this;
    }

    public function getFirstChosenAt(): ?DateTimeImmutable
    {
        return $this->firstChosenAt;
    }

    public function getColdChangedAt(): ?DateTimeImmutable
    {
        return $this->coldChangedAt;
    }

    public function getStructureChangedAt(): ?DateTimeImmutable
    {
        return $this->structureChangedAt;
    }

    public function getAutoValidatedDate(): ?DateTimeImmutable
    {
        return $this->autoValidatedDate;
    }

    public function getAlertSeenDate(): ?DateTimeImmutable
    {
        return $this->alertSeenDate;
    }

    public function getAlertSeenKind(): ?string
    {
        return $this->alertSeenKind;
    }

    public function getLockSourceScheduleId(): ?string
    {
        return $this->lockSourceScheduleId;
    }

    public function setLockSourceScheduleId(?string $lockSourceScheduleId): self
    {
        $this->lockSourceScheduleId = $lockSourceScheduleId;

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
