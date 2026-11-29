<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 9, PR 6 : le jour de match n'a qu'un porteur, l'habitude de match ; le gymnase imposé n'en a qu'un, la règle
 * « impose ce gymnase ». Irréversible.
 *
 *  1. s'arrête si une équipe porte un jour de match sans habitude de match de même équipe et même saison, ou un
 *     gymnase imposé en colonne : la valeur serait perdue ;
 *  2. `team.match_day`, `team.forced_venue_id` et l'index `idx_team_forced_venue` sont supprimés ;
 *  3. les copies du froid des versions (`schedule_state.data`) perdent la clé `forcedVenueId` de chaque ligne `Team` ;
 *     rien d'autre ne change, une copie sans la clé n'est pas réécrite.
 */
final class Version20261212120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le jour de match et le gymnase imposé quittent l\'équipe (colonnes match_day, forced_venue_id et leur index supprimés) ; forcedVenueId retiré des copies.';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // 1. Garde.
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
              IF EXISTS (SELECT 1 FROM team t
                         WHERE t.forced_venue_id IS NOT NULL
                            OR (t.match_day IS NOT NULL
                                AND NOT EXISTS (SELECT 1 FROM team_match_habit h WHERE h.team_id = t.id AND h.season_id = t.season_id))) THEN
                RAISE EXCEPTION 'Jour de match et gymnase imposé : une équipe porte un jour de match sans habitude, ou un gymnase imposé en colonne, la migration s''arrête.';
              END IF;
            END
            $$
            SQL);

        // 2. Les colonnes et l'index.
        $this->addSql('DROP INDEX idx_team_forced_venue');
        $this->addSql('ALTER TABLE team DROP COLUMN match_day');
        $this->addSql('ALTER TABLE team DROP COLUMN forced_venue_id');

        // 3. Les copies des versions (`jsonb_exists` plutôt que l'opérateur `?`, que DBAL lirait comme un paramètre).
        $this->addSql(<<<'SQL'
            UPDATE schedule_state s
            SET data = jsonb_set(s.data::jsonb, '{Team}', (
                  SELECT jsonb_object_agg(e.key, CASE WHEN jsonb_typeof(e.value) = 'object' THEN e.value - 'forcedVenueId' ELSE e.value END)
                  FROM jsonb_each(s.data::jsonb -> 'Team') AS e
                ))::json
            WHERE jsonb_typeof(s.data::jsonb -> 'Team') = 'object'
              AND EXISTS (SELECT 1 FROM jsonb_each(s.data::jsonb -> 'Team') AS e
                          WHERE jsonb_typeof(e.value) = 'object' AND jsonb_exists(e.value, 'forcedVenueId'))
            SQL);
    }
}
