<?php

declare(strict_types=1);

namespace App\Structure;

use Doctrine\DBAL\Connection;

/**
 * Vide une saison quittée de ses contacts (ADR-0010) : téléphone et e-mail des coachs, adresse et position des
 * gymnases. Les noms, le genre, la référence externe d'un gymnase, les temps de trajet et les affectations restent :
 * l'ancien planning s'affiche encore.
 *
 * Club en clause explicite, en plus de la RLS de la connexion : appelée avec la saison d'un autre club, elle ne touche
 * rien. Seules les lignes qui portent encore un contact sont écrites : rejouée, elle ne réécrit aucune ligne.
 * Appelée par la tâche de nuit `app:seasons:purge`, sous le contexte du club.
 */
final readonly class QuittedSeasonContacts
{
    /** Clé de `season.transition_data` : date du premier vidage réel (la saison est ensuite sautée ; lue par `/api/me`). */
    public const string CLEARED_AT = 'contactsClearedAt';

    private const string COACH_WHERE = 'club_id = :club AND season_id = :season AND (email IS NOT NULL OR phone IS NOT NULL)';

    private const string VENUE_WHERE = 'club_id = :club AND season_id = :season AND (address IS NOT NULL OR latitude IS NOT NULL OR longitude IS NOT NULL)';

    public function __construct(
        private Connection $connection,
    ) {}

    /**
     * @return array{coaches: int, venues: int} lignes vidées (ou à vider, en `dryRun`)
     */
    public function clear(string $clubId, string $seasonId, bool $dryRun = false): array
    {
        $params = ['club' => $clubId, 'season' => $seasonId];

        if ($dryRun) {
            return [
                'coaches' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM coach WHERE ' . self::COACH_WHERE, $params),
                'venues' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM venue WHERE ' . self::VENUE_WHERE, $params),
            ];
        }

        return [
            'coaches' => (int) $this->connection->executeStatement('UPDATE coach SET email = NULL, phone = NULL WHERE ' . self::COACH_WHERE, $params),
            'venues' => (int) $this->connection->executeStatement('UPDATE venue SET address = NULL, latitude = NULL, longitude = NULL WHERE ' . self::VENUE_WHERE, $params),
        ];
    }
}
