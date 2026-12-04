<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\VenueTravelTimeSource;
use App\Repository\VenueTravelTimeRepository;
use App\Structure\Family;
use App\Structure\Level;
use App\Structure\OnDelete;
use App\Structure\RefersTo;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Le temps de trajet entre deux GYMNASES d'une saison. Deux minutes par couple : le temps ACCEPTABLE en
 * voiture (`drivingMinutes`) et en mode non véhiculé (`walkingMinutes` — vélo ou trottinette, le nom
 * technique reste), appliqués par le solveur selon que le coach est véhiculé ou non.
 *
 * Il vit dans sa saison : « Préparer la saison suivante » le recopie entre les gymnases copiés, puis chaque
 * saison corrige le sien sans toucher l'autre. Il nourrit tous les plans de la saison (pas de plan).
 *
 * Couple non ordonné, rangé « plus petit identifiant de gymnase d'abord » (`venueAId < venueBId`, contrôle
 * en base) : A–B ≡ B–A, une ligne par couple, par saison et par club. Deux clés étrangères COMPOSÉES
 * `(venue_a_id, club_id)` et `(venue_b_id, club_id)` → `venue (id, club_id)`, posées à la main en
 * migration (invisibles de Doctrine) : un temps ne relie jamais les gymnases de deux clubs. Il part avec
 * l'un de ses gymnases (cascade de suppression, annoncée).
 *
 * Minutes NULLABLES : null = mode jamais renseigné. `drivingSource`/`walkingSource` (AUTO|MANUAL) ne
 * portent une valeur que quand la minute correspondante est renseignée. Une valeur MANUAL n'est JAMAIS
 * écrasée par le calcul automatique.
 */
#[Family(Level::SEASON, cold: [], copiedToNextSeason: true)]
#[ORM\Entity(repositoryClass: VenueTravelTimeRepository::class)]
#[ORM\Table(name: 'venue_travel_time')]
#[ORM\UniqueConstraint(name: 'uniq_venue_travel_time_couple', columns: ['club_id', 'season_id', 'venue_a_id', 'venue_b_id'])]
#[ORM\Index(name: 'idx_venue_travel_time_club_season', columns: ['club_id', 'season_id'])]
#[ORM\Index(name: 'idx_venue_travel_time_venue_a', columns: ['venue_a_id'])]
#[ORM\Index(name: 'idx_venue_travel_time_venue_b', columns: ['venue_b_id'])]
#[ORM\HasLifecycleCallbacks]
class VenueTravelTime implements TenantOwnedInterface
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

    /**
     * Invariant : venueAId < venueBId ({@see setVenues}). Noms de colonne explicites : la stratégie
     * underscore de Doctrine rendrait `venue_aid`.
     */
    #[ORM\Column(name: 'venue_a_id', type: 'guid')]
    #[RefersTo(Venue::class, OnDelete::DELETE)]
    private string $venueAId;

    #[ORM\Column(name: 'venue_b_id', type: 'guid')]
    #[RefersTo(Venue::class, OnDelete::DELETE)]
    private string $venueBId;

    #[ORM\Column(name: 'driving_minutes', type: 'smallint', nullable: true)]
    private ?int $drivingMinutes = null;

    #[ORM\Column(name: 'walking_minutes', type: 'smallint', nullable: true)]
    private ?int $walkingMinutes = null;

    #[ORM\Column(name: 'driving_source', length: 10, nullable: true, enumType: VenueTravelTimeSource::class)]
    private ?VenueTravelTimeSource $drivingSource = null;

    #[ORM\Column(name: 'walking_source', length: 10, nullable: true, enumType: VenueTravelTimeSource::class)]
    private ?VenueTravelTimeSource $walkingSource = null;

    public function __construct()
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);
        $this->id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        $now = new DateTimeImmutable;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /** Le couple de deux gymnases d'une saison, rangé plus petit identifiant d'abord. */
    public static function between(string $clubId, string $seasonId, string $venueX, string $venueY): self
    {
        return (new self)->setClubId($clubId)->setSeasonId($seasonId)->setVenues($venueX, $venueY);
    }

    public function getId(): string
    {
        return $this->id;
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

    public function getVenueAId(): string
    {
        return $this->venueAId;
    }

    public function getVenueBId(): string
    {
        return $this->venueBId;
    }

    /** Pose le couple, rangé plus petit identifiant de gymnase d'abord (A–B ≡ B–A). */
    public function setVenues(string $venueX, string $venueY): self
    {
        [$this->venueAId, $this->venueBId] = strcmp($venueX, $venueY) > 0 ? [$venueY, $venueX] : [$venueX, $venueY];

        return $this;
    }

    public function getDrivingMinutes(): ?int
    {
        return $this->drivingMinutes;
    }

    public function setDrivingMinutes(?int $drivingMinutes): self
    {
        $this->drivingMinutes = $drivingMinutes;

        return $this;
    }

    public function getWalkingMinutes(): ?int
    {
        return $this->walkingMinutes;
    }

    public function setWalkingMinutes(?int $walkingMinutes): self
    {
        $this->walkingMinutes = $walkingMinutes;

        return $this;
    }

    public function getDrivingSource(): ?VenueTravelTimeSource
    {
        return $this->drivingSource;
    }

    public function setDrivingSource(?VenueTravelTimeSource $drivingSource): self
    {
        $this->drivingSource = $drivingSource;

        return $this;
    }

    public function getWalkingSource(): ?VenueTravelTimeSource
    {
        return $this->walkingSource;
    }

    public function setWalkingSource(?VenueTravelTimeSource $walkingSource): self
    {
        $this->walkingSource = $walkingSource;

        return $this;
    }
}
