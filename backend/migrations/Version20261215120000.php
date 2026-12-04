<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, PR 7a : la personne appartient à la saison. Réversible.
 *
 *  1. s'annule si un coach ne trouve pas sa fiche dans son club (`person_id`, `club_id`) : rien n'est posé ;
 *  2. `coach` reprend prénom, nom, e-mail, téléphone et genre depuis sa fiche ; une fiche partagée par deux saisons
 *     donne la même identité à ses deux lignes ;
 *  3. la clé `fk_coach_person_club`, l'unicité `uniq_coach_season_person`, la colonne `person_id` et la table `person`
 *     (ses règles RLS avec elle) partent.
 *
 * L'unicité `(id, club_id)` de `coach` et les clés composées de la PR 3 vers `coach` ne sont pas touchées.
 *
 * Le retour rejoue la conversion du lot 3 (`Version20261122140000`) : une fiche par ligne de coach, sans fusion (une
 * fiche partagée devient deux), clé composée `ON DELETE RESTRICT`, RLS au même patron, colonnes d'identité retirées
 * de `coach`. Ne se reconstruit pas : le partage d'une fiche entre deux saisons, une fiche sans coach.
 */
final class Version20261215120000 extends AbstractMigration
{
    private const string TENANT_PREDICATE = 'club_id = NULLIF(current_setting(\'app.club_id\', true), \'\')::uuid';

    public function getDescription(): string
    {
        return 'coach reprend prénom, nom, e-mail, téléphone et genre depuis sa fiche ; la fiche (table person), sa clé, son unicité et coach.person_id partent ; s\'annule sur un coach sans fiche.';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // 1. Garde : chaque coach a sa fiche, dans son club.
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
              n bigint;
            BEGIN
              SELECT COUNT(*) INTO n FROM coach c
                WHERE NOT EXISTS (SELECT 1 FROM person p WHERE p.id = c.person_id AND p.club_id = c.club_id);
              IF n > 0 THEN
                RAISE EXCEPTION 'Identité des coachs : % coach(s) sans fiche de personne dans leur club, la migration s''annule et rien n''est posé.', n;
              END IF;
            END
            $$
            SQL);

        // 2. L'identité revient sur la ligne du coach.
        $this->addSql('ALTER TABLE coach ADD first_name VARCHAR(120) DEFAULT NULL, ADD last_name VARCHAR(120) DEFAULT NULL, ADD email VARCHAR(180) DEFAULT NULL, ADD phone VARCHAR(40) DEFAULT NULL, ADD gender VARCHAR(12) DEFAULT \'UNSPECIFIED\' NOT NULL');
        $this->addSql('UPDATE coach c SET first_name = p.first_name, last_name = p.last_name, email = p.email, phone = p.phone, gender = p.gender FROM person p WHERE p.id = c.person_id AND p.club_id = c.club_id');
        $this->addSql('ALTER TABLE coach ALTER first_name SET NOT NULL');
        $this->addSql('ALTER TABLE coach ALTER last_name SET NOT NULL');

        // 3. La fiche part.
        $this->addSql('ALTER TABLE coach DROP CONSTRAINT fk_coach_person_club');
        $this->addSql('DROP INDEX uniq_coach_season_person');
        $this->addSql('ALTER TABLE coach DROP person_id');
        $this->addSql('DROP TABLE person');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE person (id UUID NOT NULL, version INT DEFAULT 1 NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, club_id UUID NOT NULL, first_name VARCHAR(120) NOT NULL, last_name VARCHAR(120) NOT NULL, email VARCHAR(180) DEFAULT NULL, phone VARCHAR(40) DEFAULT NULL, gender VARCHAR(12) DEFAULT \'UNSPECIFIED\' NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_person_club ON person (club_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_person_id_club ON person (id, club_id)');

        // Une fiche par ligne de coach, jamais regroupée par nom.
        $this->addSql('ALTER TABLE coach ADD person_id UUID DEFAULT NULL');
        $this->addSql('UPDATE coach SET person_id = gen_random_uuid()');
        $this->addSql('INSERT INTO person (id, version, created_at, updated_at, club_id, first_name, last_name, email, phone, gender) SELECT person_id, 1, created_at, updated_at, club_id, first_name, last_name, email, phone, gender FROM coach');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
              IF (SELECT COUNT(*) FROM person) <> (SELECT COUNT(*) FROM coach)
                 OR EXISTS (SELECT 1 FROM coach c WHERE NOT EXISTS (SELECT 1 FROM person p WHERE p.id = c.person_id AND p.club_id = c.club_id)) THEN
                RAISE EXCEPTION 'Retour des coachs en fiches : % fiches pour % coachs, la migration s''arrête.',
                  (SELECT COUNT(*) FROM person), (SELECT COUNT(*) FROM coach);
              END IF;
            END
            $$
            SQL);

        $this->addSql('ALTER TABLE coach ALTER person_id SET NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_coach_season_person ON coach (season_id, person_id)');
        $this->addSql('ALTER TABLE coach ADD CONSTRAINT fk_coach_person_club FOREIGN KEY (person_id, club_id) REFERENCES person (id, club_id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE coach DROP first_name, DROP last_name, DROP email, DROP phone, DROP gender');

        $appRole = $this->connection->fetchOne('SELECT rolname FROM pg_roles WHERE rolname IN (\'app_user\', \'amateo_app\') ORDER BY (rolname = \'amateo_app\') DESC LIMIT 1');
        $hasOwner = (bool) $this->connection->fetchOne('SELECT 1 FROM pg_roles WHERE rolname = \'amateo_owner\'');
        $hasRead = (bool) $this->connection->fetchOne('SELECT 1 FROM pg_roles WHERE rolname = \'amateo_read\'');

        if (\is_string($appRole)) {
            $this->addSql('GRANT SELECT, INSERT, UPDATE, DELETE ON person TO ' . $appRole);
            $this->addSql('ALTER TABLE public.person ENABLE ROW LEVEL SECURITY');
            $this->addSql('ALTER TABLE public.person FORCE ROW LEVEL SECURITY');
            $this->addSql(\sprintf(
                'CREATE POLICY tenant_isolation ON public.person FOR ALL TO ' . $appRole . ' USING (%s) WITH CHECK (%s)',
                self::TENANT_PREDICATE,
                self::TENANT_PREDICATE,
            ));
        }

        if ($hasOwner) {
            $this->addSql('CREATE POLICY admin_all ON public.person FOR ALL TO amateo_owner USING (true) WITH CHECK (true)');
        }

        if ($hasRead) {
            $this->addSql('GRANT SELECT ON public.person TO amateo_read');
            $this->addSql(\sprintf(
                'CREATE POLICY readonly_tenant ON public.person FOR SELECT TO amateo_read USING (%s)',
                self::TENANT_PREDICATE,
            ));
        }
    }
}
