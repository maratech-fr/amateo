<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, PR 7b : le lieu et les trajets appartiennent à la saison. Réversible.
 *
 *  1. `venue` reprend adresse, latitude et longitude depuis son lieu (jointure `place_id` et club) ; un lieu partagé
 *     par deux saisons donne la même adresse à ses deux gymnases ;
 *  2. `venue_travel_time` naît : un temps par saison, entre deux gymnases (couple rangé `venue_a_id < venue_b_id`,
 *     un temps par couple, par saison et par club) ;
 *  3. chaque temps entre deux lieux devient un temps par saison où les deux lieux ont chacun leur gymnase, entre ces
 *     gymnases, minutes et origines recopiées ; un lieu sans gymnase et ses temps disparaissent ;
 *  4. deux clés étrangères COMPOSÉES `(venue_a_id, club_id)` et `(venue_b_id, club_id)` → `venue (id, club_id)`,
 *     NO ACTION (règle de la PR 3 : la suppression d'un gymnase emporte ses temps par la cascade de l'application) ;
 *  5. RLS au patron de Version20261126120000 (GRANT, ENABLE/FORCE, `tenant_isolation`, `admin_all`, `readonly_tenant`) ;
 *  6. `place_travel_time`, la clé `fk_venue_place_club`, l'unicité `uniq_venue_season_place`, `venue.place_id` et
 *     `place` partent.
 *
 * Les copies de versions ne portent ni adresse ni lieu : rien à réécrire.
 *
 * Le retour rejoue la conversion du lot 3 (`Version20261125120000`, `Version20261126120000`) : un lieu par gymnase,
 * sans fusion (un lieu partagé devient deux), un temps entre lieux par temps de saison, clés composées, RLS au même
 * patron, adresse et position retirées de `venue`. Ne se reconstruit pas : le partage d'un lieu entre deux saisons,
 * un lieu sans gymnase.
 */
final class Version20261216120000 extends AbstractMigration
{
    private const string TENANT_PREDICATE = 'club_id = NULLIF(current_setting(\'app.club_id\', true), \'\')::uuid';

    public function getDescription(): string
    {
        return 'venue reprend adresse et position depuis son lieu ; venue_travel_time (un temps par saison entre deux gymnases, clés composées, RLS) remplace place_travel_time ; place et venue.place_id partent.';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // 1. L'adresse et la position reviennent sur la ligne du gymnase.
        $this->addSql('ALTER TABLE venue ADD address VARCHAR(255) DEFAULT NULL, ADD latitude NUMERIC(10, 7) DEFAULT NULL, ADD longitude NUMERIC(10, 7) DEFAULT NULL');
        $this->addSql('UPDATE venue v SET address = p.address, latitude = p.latitude, longitude = p.longitude FROM place p WHERE p.id = v.place_id AND p.club_id = v.club_id');

        // 2. Le temps de trajet de la saison, entre deux gymnases.
        $this->addSql('CREATE TABLE venue_travel_time (id UUID NOT NULL, version INT DEFAULT 1 NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, club_id UUID NOT NULL, season_id UUID NOT NULL, venue_a_id UUID NOT NULL, venue_b_id UUID NOT NULL, driving_minutes SMALLINT DEFAULT NULL, walking_minutes SMALLINT DEFAULT NULL, driving_source VARCHAR(10) DEFAULT NULL, walking_source VARCHAR(10) DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT chk_venue_travel_time_order CHECK (venue_a_id < venue_b_id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_venue_travel_time_couple ON venue_travel_time (club_id, season_id, venue_a_id, venue_b_id)');
        $this->addSql('CREATE INDEX idx_venue_travel_time_club_season ON venue_travel_time (club_id, season_id)');
        $this->addSql('CREATE INDEX idx_venue_travel_time_venue_a ON venue_travel_time (venue_a_id)');
        $this->addSql('CREATE INDEX idx_venue_travel_time_venue_b ON venue_travel_time (venue_b_id)');

        // 3. Un temps par saison où les deux lieux ont chacun leur gymnase (un lieu a au plus un gymnase par saison).
        $this->addSql(<<<'SQL'
            INSERT INTO venue_travel_time (id, version, created_at, updated_at, club_id, season_id, venue_a_id, venue_b_id, driving_minutes, walking_minutes, driving_source, walking_source)
            SELECT md5(t.id::text || ':' || va.season_id::text)::uuid, 1, t.created_at, t.updated_at, t.club_id, va.season_id,
                   LEAST(va.id, vb.id), GREATEST(va.id, vb.id),
                   t.driving_minutes, t.walking_minutes, t.driving_source, t.walking_source
            FROM place_travel_time t
            JOIN venue va ON va.place_id = t.place_a_id AND va.club_id = t.club_id
            JOIN venue vb ON vb.place_id = t.place_b_id AND vb.club_id = t.club_id AND vb.season_id = va.season_id
            SQL);

        // 4. Les deux clés composées vers les gymnases du couple, dans leur club.
        $this->addSql('ALTER TABLE venue_travel_time ADD CONSTRAINT fk_venue_travel_time_venue_a_id_club FOREIGN KEY (venue_a_id, club_id) REFERENCES venue (id, club_id)');
        $this->addSql('ALTER TABLE venue_travel_time ADD CONSTRAINT fk_venue_travel_time_venue_b_id_club FOREIGN KEY (venue_b_id, club_id) REFERENCES venue (id, club_id)');

        // 5. La sécurité par club.
        $this->enableRowLevelSecurity('venue_travel_time');

        // 6. Le lieu part.
        $this->addSql('DROP TABLE place_travel_time');
        $this->addSql('ALTER TABLE venue DROP CONSTRAINT fk_venue_place_club');
        $this->addSql('DROP INDEX uniq_venue_season_place');
        $this->addSql('ALTER TABLE venue DROP place_id');
        $this->addSql('DROP TABLE place');
    }

    public function down(Schema $schema): void
    {
        // Un lieu par gymnase, jamais regroupé par adresse (patron Version20261125120000).
        $this->addSql('CREATE TABLE place (id UUID NOT NULL, version INT DEFAULT 1 NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, club_id UUID NOT NULL, address VARCHAR(255) DEFAULT NULL, latitude NUMERIC(10, 7) DEFAULT NULL, longitude NUMERIC(10, 7) DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_place_club ON place (club_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_place_id_club ON place (id, club_id)');
        $this->addSql('ALTER TABLE venue ADD place_id UUID DEFAULT NULL');
        $this->addSql('UPDATE venue SET place_id = gen_random_uuid()');
        $this->addSql('INSERT INTO place (id, version, created_at, updated_at, club_id, address, latitude, longitude) SELECT place_id, 1, created_at, updated_at, club_id, address, latitude, longitude FROM venue');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
              IF (SELECT COUNT(*) FROM place) <> (SELECT COUNT(*) FROM venue)
                 OR EXISTS (SELECT 1 FROM venue v WHERE NOT EXISTS (SELECT 1 FROM place p WHERE p.id = v.place_id AND p.club_id = v.club_id)) THEN
                RAISE EXCEPTION 'Retour des gymnases en lieux : % lieux pour % gymnases, la migration s''arrête.',
                  (SELECT COUNT(*) FROM place), (SELECT COUNT(*) FROM venue);
              END IF;
            END
            $$
            SQL);
        $this->addSql('ALTER TABLE venue ALTER place_id SET NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_venue_season_place ON venue (season_id, place_id)');
        $this->addSql('ALTER TABLE venue ADD CONSTRAINT fk_venue_place_club FOREIGN KEY (place_id, club_id) REFERENCES place (id, club_id) ON DELETE RESTRICT');

        // Un temps entre lieux par temps de saison, sans fusion (patron Version20261126120000).
        $this->addSql('CREATE TABLE place_travel_time (id UUID NOT NULL, version INT DEFAULT 1 NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, club_id UUID NOT NULL, place_a_id UUID NOT NULL, place_b_id UUID NOT NULL, driving_minutes SMALLINT DEFAULT NULL, walking_minutes SMALLINT DEFAULT NULL, driving_source VARCHAR(10) DEFAULT NULL, walking_source VARCHAR(10) DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT chk_place_travel_time_order CHECK (place_a_id < place_b_id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_place_travel_time_couple ON place_travel_time (club_id, place_a_id, place_b_id)');
        $this->addSql('CREATE INDEX idx_place_travel_time_place_a ON place_travel_time (place_a_id)');
        $this->addSql('CREATE INDEX idx_place_travel_time_place_b ON place_travel_time (place_b_id)');
        $this->addSql('ALTER TABLE place_travel_time ADD CONSTRAINT fk_place_travel_time_place_a_club FOREIGN KEY (place_a_id, club_id) REFERENCES place (id, club_id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE place_travel_time ADD CONSTRAINT fk_place_travel_time_place_b_club FOREIGN KEY (place_b_id, club_id) REFERENCES place (id, club_id) ON DELETE CASCADE');
        $this->addSql(<<<'SQL'
            INSERT INTO place_travel_time (id, version, created_at, updated_at, club_id, place_a_id, place_b_id, driving_minutes, walking_minutes, driving_source, walking_source)
            SELECT t.id, t.version, t.created_at, t.updated_at, t.club_id,
                   LEAST(va.place_id, vb.place_id), GREATEST(va.place_id, vb.place_id),
                   t.driving_minutes, t.walking_minutes, t.driving_source, t.walking_source
            FROM venue_travel_time t
            JOIN venue va ON va.id = t.venue_a_id AND va.club_id = t.club_id
            JOIN venue vb ON vb.id = t.venue_b_id AND vb.club_id = t.club_id
            SQL);
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
              IF (SELECT COUNT(*) FROM place_travel_time) <> (SELECT COUNT(*) FROM venue_travel_time) THEN
                RAISE EXCEPTION 'Retour des temps de saison en temps entre lieux : % temps entre lieux pour % temps de saison, la migration s''arrête.',
                  (SELECT COUNT(*) FROM place_travel_time), (SELECT COUNT(*) FROM venue_travel_time);
              END IF;
            END
            $$
            SQL);

        $this->addSql('DROP TABLE venue_travel_time');
        $this->addSql('ALTER TABLE venue DROP address, DROP latitude, DROP longitude');

        $this->enableRowLevelSecurity('place');
        $this->enableRowLevelSecurity('place_travel_time');
    }

    private function enableRowLevelSecurity(string $table): void
    {
        $appRole = $this->connection->fetchOne('SELECT rolname FROM pg_roles WHERE rolname IN (\'app_user\', \'amateo_app\') ORDER BY (rolname = \'amateo_app\') DESC LIMIT 1');
        $hasOwner = (bool) $this->connection->fetchOne('SELECT 1 FROM pg_roles WHERE rolname = \'amateo_owner\'');
        $hasRead = (bool) $this->connection->fetchOne('SELECT 1 FROM pg_roles WHERE rolname = \'amateo_read\'');

        if (\is_string($appRole)) {
            $this->addSql(\sprintf('GRANT SELECT, INSERT, UPDATE, DELETE ON %s TO %s', $table, $appRole));
            $this->addSql(\sprintf('ALTER TABLE public.%s ENABLE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE public.%s FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf(
                'CREATE POLICY tenant_isolation ON public.%s FOR ALL TO %s USING (%s) WITH CHECK (%s)',
                $table,
                $appRole,
                self::TENANT_PREDICATE,
                self::TENANT_PREDICATE,
            ));
        }

        if ($hasOwner) {
            $this->addSql(\sprintf('CREATE POLICY admin_all ON public.%s FOR ALL TO amateo_owner USING (true) WITH CHECK (true)', $table));
        }

        if ($hasRead) {
            $this->addSql(\sprintf('GRANT SELECT ON public.%s TO amateo_read', $table));
            $this->addSql(\sprintf(
                'CREATE POLICY readonly_tenant ON public.%s FOR SELECT TO amateo_read USING (%s)',
                $table,
                self::TENANT_PREDICATE,
            ));
        }
    }
}
