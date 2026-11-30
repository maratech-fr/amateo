<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, PR 3 : une ligne ne désigne jamais une équipe, un gymnase ou un coach absent, ni celui d'un autre club.
 * Réversible.
 *
 *  1. s'annule si une ligne désigne un objet absent ou d'un autre club : le message nomme la table, la colonne et le
 *     nombre de lignes, rien n'est posé ;
 *  2. `UNIQUE (id, club_id)` sur `team`, `venue`, `coach` et `"constraint"`, la cible des clés composées ;
 *  3. une clé `fk_<table>_<colonne>_club : (colonne, club_id) → cible (id, club_id)` par colonne déclarée
 *     (`#[RefersTo]`, une seule cible, DELETE ou CLEAR) : NO ACTION, non différable — la base refuse, la suppression
 *     (`CascadePlan`) efface ; seules `coach_wish_token.coach_id` et `conflict_mail_receipt.coach_id`, qui partaient déjà avec leur coach, gardent ON DELETE CASCADE, leur clé composée remplaçant leur clé simple (`down` rend les clés simples) ;
 *  4. un index sur chaque colonne qui n'en avait pas.
 *
 * Exclues (écart E2 du plan) : `scope_target_id` de `constraint` et `match_constraint` (une colonne, trois cibles),
 * les colonnes KEEP ou CUSTOM (`fixture.venue_id`, `team_match_habit.venue_id`, `copied_from_id`), `plan_constraint`.
 * La forme de chaque clé est gardée par `ForeignKeyMatchesDeclarationTest`.
 */
final class Version20261213120000 extends AbstractMigration
{
    /** Les cibles et leur unicité. */
    private const array TARGETS = [
        'team' => 'uniq_team_id_club',
        'venue' => 'uniq_venue_id_club',
        'coach' => 'uniq_coach_id_club',
        'constraint' => 'uniq_constraint_id_club',
    ];

    /** @var list<array{0: string, 1: string, 2: string}> table, colonne, cible */
    private const array COLUMNS = [
        ['coach_player_membership', 'team_id', 'team'],
        ['coach_wish', 'team_id', 'team'],
        ['coach_wish_mutualization', 'team_id', 'team'],
        ['engagement', 'team_id', 'team'],
        ['fixture', 'team_id', 'team'],
        ['plan_team', 'team_id', 'team'],
        ['reservation', 'team_id', 'team'],
        ['schedule_diagnostic', 'team_id', 'team'],
        ['schedule_slot_template', 'team_id', 'team'],
        ['shared_training_block_team', 'team_id', 'team'],
        ['team_coach', 'team_id', 'team'],
        ['team_link', 'team_a_id', 'team'],
        ['team_link', 'team_b_id', 'team'],
        ['team_match_habit', 'team_id', 'team'],
        ['match_constraint', 'venue_id', 'venue'],
        ['plan_venue', 'venue_id', 'venue'],
        ['reservation', 'venue_id', 'venue'],
        ['schedule_diagnostic', 'venue_id', 'venue'],
        ['schedule_slot_template', 'venue_id', 'venue'],
        ['venue_match_window', 'venue_id', 'venue'],
        ['venue_occupancy', 'venue_id', 'venue'],
        ['venue_training_slot', 'venue_id', 'venue'],
        ['coach_player_membership', 'coach_id', 'coach'],
        ['coach_wish', 'coach_id', 'coach'],
        ['coach_wish_mutualization', 'coach_id', 'coach'],
        ['coach_wish_token', 'coach_id', 'coach'],
        ['conflict_mail_receipt', 'coach_id', 'coach'],
        ['schedule_diagnostic', 'coach_id', 'coach'],
        ['schedule_slot_template', 'coach_id', 'coach'],
        ['team_coach', 'coach_id', 'coach'],
    ];

    /**
     * Les colonnes qu'aucun index ne sert à la vérification de la clé (suppression de la cible) ; `venue_occupancy` et `venue_training_slot` ont déjà `(club_id, venue_id)`.
     *
     * @var array<string, array{0: string, 1: string}> nom de l'index => table, colonne
     */
    private const array INDEXES = [
        'idx_coach_wish_team' => ['coach_wish', 'team_id'],
        'idx_coach_wish_mutualization_team' => ['coach_wish_mutualization', 'team_id'],
        'idx_shared_training_block_team_team' => ['shared_training_block_team', 'team_id'],
        'idx_match_constraint_venue' => ['match_constraint', 'venue_id'],
        'idx_reservation_venue' => ['reservation', 'venue_id'],
        'idx_coach_wish_coach' => ['coach_wish', 'coach_id'],
        'idx_coach_wish_mutualization_coach' => ['coach_wish_mutualization', 'coach_id'],
        'idx_coach_wish_token_coach' => ['coach_wish_token', 'coach_id'],
        'idx_conflict_mail_receipt_coach_id' => ['conflict_mail_receipt', 'coach_id'],
    ];

    /**
     * Les deux clés simples en cascade vers un coach d'avant le lot : leur clé composée les remplace, en cascade.
     *
     * @var array<string, string> nom de la clé => table
     */
    private const array SIMPLE_COACH_CASCADES = [
        'fk_coach_wish_token_coach' => 'coach_wish_token',
        'fk_conflict_mail_receipt_coach' => 'conflict_mail_receipt',
    ];

    private static function keyName(string $table, string $column): string
    {
        return \sprintf('fk_%s_%s_club', $table, $column);
    }

    public function getDescription(): string
    {
        return 'Clés étrangères composées (colonne, club_id) vers équipe, gymnase et coach, sans effacement ; unicité (id, club_id) sur les quatre cibles ; s\'annule sur une ligne orpheline ou d\'un autre club.';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // 1. Garde : toutes les fautes d'un coup, chacune nommée.
        $values = implode(', ', array_map(static fn (array $c): string => \sprintf('(\'%s\', \'%s\', \'%s\')', $c[0], $c[1], $c[2]), self::COLUMNS));
        $this->addSql(<<<SQL
            DO \$\$
            DECLARE
              r record;
              n bigint;
              faults text := '';
            BEGIN
              FOR r IN SELECT * FROM (VALUES {$values}) AS v(child, col, target) LOOP
                EXECUTE format('SELECT COUNT(*) FROM %I c WHERE c.%I IS NOT NULL AND c.club_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM %I p WHERE p.id = c.%I AND p.club_id = c.club_id)', r.child, r.col, r.target, r.col) INTO n;
                IF n > 0 THEN
                  faults := faults || format(' %s.%s (%s ligne(s) vers %s) ;', r.child, r.col, n, r.target);
                END IF;
              END LOOP;
              IF faults <> '' THEN
                RAISE EXCEPTION 'Clés étrangères : des lignes désignent un objet absent ou d''un autre club, la migration s''annule et rien n''est posé :%', faults;
              END IF;
            END
            \$\$
            SQL);

        // 2. L'unicité que les clés composées désignent.
        foreach (self::TARGETS as $table => $name) {
            $this->addSql(\sprintf('ALTER TABLE "%s" ADD CONSTRAINT %s UNIQUE (id, club_id)', $table, $name));
        }

        // 3. Les clés, sans effacement ; les deux colonnes qui partaient déjà avec leur coach gardent la cascade, portée
        //    par la clé composée qui remplace leur clé simple.
        foreach (self::SIMPLE_COACH_CASCADES as $name => $table) {
            $this->addSql(\sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $table, $name));
        }
        foreach (self::COLUMNS as [$table, $column, $target]) {
            $cascade = 'coach_id' === $column && \in_array($table, self::SIMPLE_COACH_CASCADES, true) ? ' ON DELETE CASCADE' : '';
            $this->addSql(\sprintf('ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s, club_id) REFERENCES "%s" (id, club_id)%s', $table, self::keyName($table, $column), $column, $target, $cascade));
        }

        // 4. Les index manquants.
        foreach (self::INDEXES as $name => [$table, $column]) {
            $this->addSql(\sprintf('CREATE INDEX %s ON %s (%s)', $name, $table, $column));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::INDEXES as $name => $index) {
            $this->addSql(\sprintf('DROP INDEX %s', $name));
        }
        foreach (self::COLUMNS as [$table, $column]) {
            $this->addSql(\sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $table, self::keyName($table, $column)));
        }
        foreach (self::TARGETS as $table => $name) {
            $this->addSql(\sprintf('ALTER TABLE "%s" DROP CONSTRAINT %s', $table, $name));
        }
        foreach (self::SIMPLE_COACH_CASCADES as $name => $table) {
            $this->addSql(\sprintf('ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (coach_id) REFERENCES coach (id) ON DELETE CASCADE', $table, $name));
        }
    }
}
