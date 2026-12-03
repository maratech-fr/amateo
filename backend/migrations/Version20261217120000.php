<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Command\ConvertStructureLinksCommand;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 11 : la passerelle quitte les plannings pour la structure de la saison ; chaque planning porte sa case.
 *
 *  1. La table `plan_team_link` : une ligne par (plan, passerelle) — retenue ou non pour les entraînements du plan,
 *     son intensité, le couple de la passerelle. Clé composée (plan, club) vers le plan en cascade ; clé vers la
 *     passerelle en cascade ; clés composées (équipe, club) vers l'équipe, NO ACTION (`ForeignKeyMatchesDeclarationTest`).
 *  2. Les données : la passerelle de structure de chaque couple d'une saison est la ligne du planning de saison ; une
 *     copie de période dont l'origine a été supprimée, ou une création de période, est promue sous son identifiant ; un
 *     couple ne garde qu'une ligne (celle du planning de saison, à défaut le plus petit identifiant, avec son type).
 *     Chaque (planning, passerelle) reçoit sa case, avec le couple de la passerelle : (a) le planning portait une ligne
 *     du couple → cochée, son intensité ; (b) le club n'a jamais eu de copie → cochée ; (c) passerelle du planning de
 *     saison née après le planning → décochée s'il est validé, cochée sinon ; (d) sinon décochée. Hors (a), l'intensité
 *     de la structure. Les copies partent. Aucune passerelle de structure n'est supprimée, aucune marque « à revoir »
 *     n'est posée. Étapes de calcul partagées avec l'aperçu `app:plans:convert-structure-links --preview`.
 *  3. `team_link` perd son plan et son origine de copie ; l'unicité redevient « un couple par saison ».
 *  4. RLS active et forcée (patron Version20261129120000).
 *
 * Les copies de version (`schedule_state`) se convertissent ensuite par `app:plans:convert-structure-links`.
 */
final class Version20261217120000 extends AbstractMigration
{
    private const string TENANT_PREDICATE = 'club_id = NULLIF(current_setting(\'app.club_id\', true), \'\')::uuid';

    public function getDescription(): string
    {
        return 'Les passerelles dans la structure : plan_team_link (la case de chaque planning) ; team_link perd son plan et son origine de copie.';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // 1. La table des cases.
        $this->addSql('CREATE TABLE plan_team_link (id UUID NOT NULL, version INT NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, club_id UUID NOT NULL, season_id UUID NOT NULL, schedule_plan_id UUID NOT NULL, team_link_id UUID NOT NULL, team_a_id UUID NOT NULL, team_b_id UUID NOT NULL, participates BOOLEAN NOT NULL, training_intensity VARCHAR(20) NOT NULL, PRIMARY KEY (id))');
        // Le vocabulaire d'intensité de la passerelle, fermé comme `team_link` (Version20261207120000).
        $this->addSql('ALTER TABLE plan_team_link ADD CONSTRAINT chk_plan_team_link_training_intensity CHECK (training_intensity IN (\'HARD\', \'PREFERRED\'))');
        $this->addSql('CREATE UNIQUE INDEX uniq_plan_team_link ON plan_team_link (schedule_plan_id, team_link_id)');
        $this->addSql('CREATE INDEX idx_plan_team_link_season ON plan_team_link (season_id)');
        $this->addSql('CREATE INDEX idx_plan_team_link_link ON plan_team_link (team_link_id)');
        $this->addSql('CREATE INDEX idx_plan_team_link_team_a ON plan_team_link (team_a_id)');
        $this->addSql('CREATE INDEX idx_plan_team_link_team_b ON plan_team_link (team_b_id)');
        $this->addSql('ALTER TABLE plan_team_link ADD CONSTRAINT fk_plan_team_link_schedule_plan FOREIGN KEY (schedule_plan_id, club_id) REFERENCES schedule_plan (id, club_id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE plan_team_link ADD CONSTRAINT fk_plan_team_link_team_link FOREIGN KEY (team_link_id) REFERENCES team_link (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE plan_team_link ADD CONSTRAINT fk_plan_team_link_team_a_id_club FOREIGN KEY (team_a_id, club_id) REFERENCES team (id, club_id)');
        $this->addSql('ALTER TABLE plan_team_link ADD CONSTRAINT fk_plan_team_link_team_b_id_club FOREIGN KEY (team_b_id, club_id) REFERENCES team (id, club_id)');

        // 2. Les données, avant que l'unicité par couple ne revienne : passerelle de structure de chaque couple (copies
        // orphelines, copies au couple déplacé de leur origine et créations de période promues sous leur identifiant,
        // doublons fusionnés), case de chaque planning par règle (a) à (d), puis les copies partent. Les mêmes étapes de
        // calcul que l'aperçu de la commande.
        foreach (ConvertStructureLinksCommand::PREPARE as $sql) {
            $this->addSql($sql);
        }
        $this->addSql(<<<'SQL'
            INSERT INTO plan_team_link (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, team_link_id, team_a_id, team_b_id, participates, training_intensity)
            SELECT CAST(substr(h, 1, 8) || '-' || substr(h, 9, 4) || '-' || substr(h, 13, 4) || '-' || substr(h, 17, 4) || '-' || substr(h, 21, 12) AS uuid),
                1, now(), now(), club_id, season_id, plan_id, link_id, team_a_id, team_b_id, participates, training_intensity
            FROM (SELECT c.*, md5('plan_team_link|' || c.plan_id::text || '|' || c.link_id::text) AS h FROM lot11_case c) x
            SQL);
        $this->addSql('DELETE FROM team_link WHERE id NOT IN (SELECT id FROM lot11_keeper)');

        // 3. La passerelle hors des plans.
        $this->addSql('DROP INDEX uniq_team_link_plan_copied_from');
        $this->addSql('DROP INDEX uniq_team_link_plan_couple');
        $this->addSql('DROP INDEX idx_team_link_schedule_plan');
        $this->addSql('ALTER TABLE team_link DROP CONSTRAINT fk_team_link_schedule_plan');
        $this->addSql('ALTER TABLE team_link DROP COLUMN schedule_plan_id');
        $this->addSql('ALTER TABLE team_link DROP COLUMN copied_from_id');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_link_couple ON team_link (club_id, season_id, team_a_id, team_b_id)');

        // 4. RLS.
        $this->addSql('ALTER TABLE public.plan_team_link ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE public.plan_team_link FORCE ROW LEVEL SECURITY');
        $appRole = $this->connection->fetchOne('SELECT rolname FROM pg_roles WHERE rolname IN (\'app_user\', \'amateo_app\') ORDER BY (rolname = \'amateo_app\') DESC LIMIT 1');
        if (\is_string($appRole)) {
            $this->addSql('GRANT SELECT, INSERT, UPDATE, DELETE ON plan_team_link TO ' . $appRole);
            $this->addSql(\sprintf(
                'CREATE POLICY tenant_isolation ON public.plan_team_link FOR ALL TO ' . $appRole . ' USING (%s) WITH CHECK (%s)',
                self::TENANT_PREDICATE,
                self::TENANT_PREDICATE,
            ));
        }
        if ((bool) $this->connection->fetchOne('SELECT 1 FROM pg_roles WHERE rolname = \'amateo_owner\'')) {
            $this->addSql('CREATE POLICY admin_all ON public.plan_team_link FOR ALL TO amateo_owner USING (true) WITH CHECK (true)');
        }
        if ((bool) $this->connection->fetchOne('SELECT 1 FROM pg_roles WHERE rolname = \'amateo_read\'')) {
            $this->addSql('GRANT SELECT ON public.plan_team_link TO amateo_read');
            $this->addSql(\sprintf('CREATE POLICY readonly_tenant ON public.plan_team_link FOR SELECT TO amateo_read USING (%s)', self::TENANT_PREDICATE));
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Les passerelles rangées par planning ne se recréent pas depuis la structure. Retour arrière : restaurer la sauvegarde d\'avant migration.',
        );
    }
}
