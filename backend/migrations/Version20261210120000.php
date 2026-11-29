<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Chantier « Les plannings dans leur bulle », PR 3a : les règles (`constraint`) et les passerelles (`team_link`) sont
 * rangées dans leur plan. Aucun comportement ne change : chaque ligne reçoit le planning de saison de sa saison.
 *
 * Dans l'ordre, en une transaction :
 *  1. Arrêt si une saison porte une règle ou une passerelle sans planning de saison (cas impossible : une saison naît
 *     avec son plan ; la conversion ne devine rien).
 *  2. `schedule_plan_id` sur les deux tables, remplie du planning de saison de la saison (règles datées comprises),
 *     puis obligatoire.
 *  3. Clé composée (plan, club) vers le plan, en cascade : une ligne ne désigne jamais le plan d'un autre club (une
 *     vérification de clé étrangère ignore la RLS). Un index mené par le plan, pour la cascade et les lectures par plan.
 *  4. L'unicité d'une passerelle gagne le plan : (club, saison, plan, couple).
 *
 * Réversible : `down()` retire la colonne et rend l'unicité d'avant (une passerelle par couple et par saison, ce que
 * garantit une base où seul le planning de saison en porte).
 */
final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les règles et les passerelles rangées dans leur plan : constraint.schedule_plan_id et team_link.schedule_plan_id (planning de saison de la saison), clé composée (plan, club), unicité d\'une passerelle par plan.';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // 1. Une saison qui porte une règle ou une passerelle a son planning de saison.
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
              orphans INT;
            BEGIN
              SELECT COUNT(DISTINCT r.season_id) INTO orphans FROM (
                SELECT season_id FROM "constraint"
                UNION ALL
                SELECT season_id FROM team_link
              ) r
              WHERE NOT EXISTS (SELECT 1 FROM schedule_plan p WHERE p.season_id = r.season_id AND p.type = 'SEASON');
              IF orphans > 0 THEN
                RAISE EXCEPTION 'Les règles et les passerelles rangées dans leur plan : % saison(s) portent une règle ou une passerelle sans planning de saison, la conversion s''annule.', orphans;
              END IF;
            END
            $$
            SQL);

        foreach (['"constraint"' => 'constraint', 'team_link' => 'team_link'] as $table => $name) {
            // 2. La colonne, remplie du planning de saison, puis obligatoire.
            $this->addSql(\sprintf('ALTER TABLE %s ADD schedule_plan_id UUID DEFAULT NULL', $table));
            $this->addSql(\sprintf(
                'UPDATE %s r SET schedule_plan_id = p.id FROM schedule_plan p WHERE p.season_id = r.season_id AND p.type = \'SEASON\'',
                $table,
            ));
            $this->addSql(\sprintf('ALTER TABLE %s ALTER COLUMN schedule_plan_id SET NOT NULL', $table));

            // 3. La clé composée (plan, club), en cascade, et l'index mené par le plan.
            $this->addSql(\sprintf(
                'ALTER TABLE %s ADD CONSTRAINT fk_%s_schedule_plan FOREIGN KEY (schedule_plan_id, club_id) REFERENCES schedule_plan (id, club_id) ON DELETE CASCADE',
                $table,
                $name,
            ));
            $this->addSql(\sprintf('CREATE INDEX idx_%s_schedule_plan ON %s (schedule_plan_id)', $name, $table));
        }

        // 4. L'unicité d'une passerelle gagne le plan.
        $this->addSql('DROP INDEX uniq_team_link_couple');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_link_plan_couple ON team_link (club_id, season_id, schedule_plan_id, team_a_id, team_b_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_team_link_plan_couple');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_link_couple ON team_link (club_id, season_id, team_a_id, team_b_id)');
        foreach (['"constraint"' => 'constraint', 'team_link' => 'team_link'] as $table => $name) {
            $this->addSql(\sprintf('DROP INDEX idx_%s_schedule_plan', $name));
            $this->addSql(\sprintf('ALTER TABLE %s DROP CONSTRAINT fk_%s_schedule_plan', $table, $name));
            $this->addSql(\sprintf('ALTER TABLE %s DROP COLUMN schedule_plan_id', $table));
        }
    }
}
