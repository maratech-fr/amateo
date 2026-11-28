<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 9, PR 3 : la règle de trajet entre gymnases rejoint les réglages de règles, propre à chaque plan. Irréversible.
 *
 *  1. s'arrête si un plan de période ne porte aucune ligne de bien-être, ou si une ligne `travelTime` existe déjà ;
 *  2. la ligne de trajet d'une saison devient la ligne `travelTime` de son plan de saison, même identifiant, cran,
 *     battement et temps par défaut (`params` : `{toleranceMinutes, defaultMinutes}`) ; une saison sans réglage n'en
 *     donne aucune à son plan de saison (ses défauts) ;
 *  3. chaque plan de période reçoit une ligne aux valeurs de sa saison (souhaitée, 20 et 20 minutes sans réglage) ;
 *  4. s'arrête si, pour une saison, le compte des lignes diffère : une par plan de période, plus celle de la saison
 *     réglée ;
 *  5. les copies du froid des versions (`schedule_state.data`) perdent la famille `VenueTravelRuleSetting` : sa ligne
 *     passe dans `ImplicitRuleSetting` (`ruleKey: travelTime`), à l'identifiant de la ligne vivante du plan de la
 *     version (celle de la saison pour une version du planning de saison, celle née au point 3 pour une version de
 *     période) et aux valeurs que la copie portait ; une version de période dont la copie ne portait aucune ligne
 *     reçoit les défauts, comme son plan ;
 *  6. la table `venue_travel_rule_setting` est supprimée.
 *
 * Aucun `ON CONFLICT` : une ligne `travelTime` déjà là fait échouer l'insertion, la conversion s'annule.
 */
final class Version20261208120000 extends AbstractMigration
{
    /** La ligne de trajet d'une copie, aux valeurs de `r.value` (clé absente = défaut). */
    private const string COPY_ROW = 'jsonb_build_object(\'intensity\', COALESCE(r.value ->> \'intensity\', \'PREFERRED\'), \'params\', jsonb_build_object(\'toleranceMinutes\', COALESCE((r.value ->> \'toleranceMinutes\')::int, 20), \'defaultMinutes\', COALESCE((r.value ->> \'defaultMinutes\')::int, 20)), \'ruleKey\', \'travelTime\')';

    public function getDescription(): string
    {
        return 'La règle de trajet devient la ligne travelTime des réglages de règles de chaque plan ; copies converties ; table venue_travel_rule_setting supprimée.';
    }

    public function up(Schema $schema): void
    {
        // 1. Gardes.
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
              IF EXISTS (SELECT 1 FROM schedule_plan p WHERE p.type <> 'SEASON'
                         AND NOT EXISTS (SELECT 1 FROM implicit_rule_setting i WHERE i.schedule_plan_id = p.id)) THEN
                RAISE EXCEPTION 'Règle de trajet : un plan de période ne porte aucune ligne de bien-être, la migration s''arrête.';
              END IF;
              IF EXISTS (SELECT 1 FROM implicit_rule_setting WHERE rule_key = 'travelTime') THEN
                RAISE EXCEPTION 'Règle de trajet : une ligne travelTime existe déjà, la migration s''arrête.';
              END IF;
            END
            $$
            SQL);

        // 2. La ligne de la saison, sur son plan de saison, même identifiant.
        $this->addSql(<<<'SQL'
            INSERT INTO implicit_rule_setting (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, rule_key, intensity, params)
            SELECT v.id, 1, v.created_at, v.updated_at, v.club_id, v.season_id, p.id, 'travelTime', v.intensity,
                   json_build_object('toleranceMinutes', v.tolerance_minutes, 'defaultMinutes', v.default_minutes)
            FROM venue_travel_rule_setting v
            JOIN schedule_plan p ON p.season_id = v.season_id AND p.type = 'SEASON'
            SQL);

        // 3. Une ligne par plan de période, aux valeurs de sa saison.
        $this->addSql(<<<'SQL'
            INSERT INTO implicit_rule_setting (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, rule_key, intensity, params)
            SELECT gen_random_uuid(), 1, now(), now(), p.club_id, p.season_id, p.id, 'travelTime', COALESCE(v.intensity, 'PREFERRED'),
                   json_build_object('toleranceMinutes', COALESCE(v.tolerance_minutes, 20), 'defaultMinutes', COALESCE(v.default_minutes, 20))
            FROM schedule_plan p
            LEFT JOIN venue_travel_rule_setting v ON v.season_id = p.season_id
            WHERE p.type <> 'SEASON'
            SQL);

        // 4. Les comptes, saison par saison.
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
              IF EXISTS (
                SELECT 1 FROM season s
                WHERE (SELECT COUNT(*) FROM implicit_rule_setting i JOIN schedule_plan p ON p.id = i.schedule_plan_id
                       WHERE i.rule_key = 'travelTime' AND p.season_id = s.id AND p.type <> 'SEASON')
                      <> (SELECT COUNT(*) FROM schedule_plan p WHERE p.season_id = s.id AND p.type <> 'SEASON')
                   OR (SELECT COUNT(*) FROM implicit_rule_setting i JOIN schedule_plan p ON p.id = i.schedule_plan_id
                       WHERE i.rule_key = 'travelTime' AND p.season_id = s.id AND p.type = 'SEASON')
                      <> (SELECT COUNT(*) FROM venue_travel_rule_setting v WHERE v.season_id = s.id)
                   OR (SELECT COUNT(*) FROM implicit_rule_setting i WHERE i.rule_key = 'travelTime' AND i.season_id = s.id)
                      <> (SELECT COUNT(*) FROM schedule_plan p WHERE p.season_id = s.id AND p.type <> 'SEASON')
                         + (SELECT COUNT(*) FROM venue_travel_rule_setting v WHERE v.season_id = s.id)
              ) THEN
                RAISE EXCEPTION 'Règle de trajet : une saison n''a pas une ligne par plan de période et celle de son réglage, la migration s''arrête.';
              END IF;
            END
            $$
            SQL);

        // 5. Les copies des versions.
        $this->addSql(\sprintf(
            <<<'SQL'
                UPDATE schedule_state s
                SET data = ((s.data::jsonb - 'VenueTravelRuleSetting')
                            || jsonb_build_object('ImplicitRuleSetting',
                                 CASE WHEN jsonb_typeof(s.data::jsonb -> 'ImplicitRuleSetting') = 'object' THEN s.data::jsonb -> 'ImplicitRuleSetting' ELSE '{}'::jsonb END
                                 || COALESCE(t.travel, '{}'::jsonb)))::json
                FROM (
                  SELECT st.id AS state_id,
                         CASE
                           WHEN p.type = 'SEASON' THEN
                             CASE WHEN r.key IS NULL THEN NULL ELSE jsonb_build_object(COALESCE(live.id::text, r.key), %1$s) END
                           ELSE jsonb_build_object(live.id::text, %1$s)
                         END AS travel
                  FROM schedule_state st
                  JOIN schedule sc ON sc.id = st.schedule_id
                  JOIN schedule_plan p ON p.id = sc.schedule_plan_id
                  LEFT JOIN LATERAL (
                    SELECT e.key, e.value
                    FROM jsonb_each(CASE WHEN jsonb_typeof(st.data::jsonb -> 'VenueTravelRuleSetting') = 'object' THEN st.data::jsonb -> 'VenueTravelRuleSetting' ELSE '{}'::jsonb END) AS e
                    ORDER BY e.key
                    LIMIT 1
                  ) r ON true
                  LEFT JOIN implicit_rule_setting live ON live.schedule_plan_id = p.id AND live.rule_key = 'travelTime'
                  WHERE (st.data::jsonb -> 'VenueTravelRuleSetting') IS NOT NULL
                ) t
                WHERE t.state_id = s.id
                SQL,
            self::COPY_ROW,
        ));

        // 6. La table du réglage par saison.
        $this->addSql('DROP TABLE venue_travel_rule_setting');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'La règle de trajet propre à chaque plan ne se replie pas sur une ligne par saison. Retour arrière : restaurer la sauvegarde d\'avant migration.',
        );
    }
}
