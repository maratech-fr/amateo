<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 9, PR 2 : un seul vocabulaire d'intensité de règle, `HARD` · `PREFERRED` · `OFF` (`App\Enum\RuleIntensity`).
 *  - `MANDATORY` devient `HARD` sur les passerelles (`team_link.training_intensity`) et le trajet
 *    (`venue_travel_rule_setting.intensity`), et dans les copies du froid des versions (`schedule_state.data` :
 *    `TeamLink.*.trainingIntensity`, `VenueTravelRuleSetting.*.intensity`), une ligne que seule la copie porte comprise ;
 *  - cinq CHECK ferment les colonnes : contrainte, règle de match et passerelle à `HARD`/`PREFERRED` ; bien-être et
 *    trajet à `HARD`/`PREFERRED`/`OFF`.
 *
 * Le moteur lit toujours `MANDATORY` : la traduction se fait à l'émission (`RuleIntensity::engineValue()`).
 *
 * Elle s'ARRÊTE (exception PostgreSQL, rien d'écrit) si une colonne porte une valeur hors de sa liste d'avant le lot,
 * par exemple une passerelle à `OFF`.
 */
final class Version20261207120000 extends AbstractMigration
{
    /** Table => [colonne, valeurs acceptées après la conversion]. */
    private const array COLUMNS = [
        '"constraint"' => ['rule_type', ['HARD', 'PREFERRED']],
        'match_constraint' => ['rule_type', ['HARD', 'PREFERRED']],
        'team_link' => ['training_intensity', ['HARD', 'PREFERRED']],
        'implicit_rule_setting' => ['intensity', ['HARD', 'PREFERRED', 'OFF']],
        'venue_travel_rule_setting' => ['intensity', ['HARD', 'PREFERRED', 'OFF']],
    ];

    /** Les colonnes où `MANDATORY` était le mot de « obligatoire ». */
    private const array RENAMED = ['team_link' => 'training_intensity', 'venue_travel_rule_setting' => 'intensity'];

    /** Famille de la copie => champ d'intensité. */
    private const array COPY_FIELDS = ['TeamLink' => 'trainingIntensity', 'VenueTravelRuleSetting' => 'intensity'];

    private static function checkName(string $table, string $column): string
    {
        return \sprintf('chk_%s_%s', trim($table, '"'), $column);
    }

    /** @param list<string> $values */
    private static function sqlList(array $values): string
    {
        return implode(', ', array_map(static fn (string $value): string => '\'' . $value . '\'', $values));
    }

    public function getDescription(): string
    {
        return 'Un seul vocabulaire d\'intensité : MANDATORY devient HARD (passerelles, trajet, copies des versions), cinq colonnes fermées par un CHECK.';
    }

    public function up(Schema $schema): void
    {
        $outside = [];
        foreach (self::COLUMNS as $table => [$column, $accepted]) {
            if (isset(self::RENAMED[$table])) {
                $accepted[] = 'MANDATORY';
            }
            $outside[] = \sprintf('(SELECT COUNT(*) FROM %s WHERE %s NOT IN (%s))', $table, $column, self::sqlList($accepted));
        }
        $this->addSql(\sprintf(<<<'SQL'
            DO $$
            BEGIN
              IF %s > 0 THEN
                RAISE EXCEPTION 'Vocabulaire d''intensité : une règle porte une intensité hors liste, la migration s''arrête.';
              END IF;
            END
            $$
            SQL, implode(' + ', $outside)));

        foreach (self::RENAMED as $table => $column) {
            $this->addSql(\sprintf('UPDATE %s SET %s = \'HARD\' WHERE %s = \'MANDATORY\'', $table, $column, $column));
        }
        $this->convertCopies('MANDATORY', 'HARD');

        foreach (self::COLUMNS as $table => [$column, $accepted]) {
            $this->addSql(\sprintf('ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s IN (%s))', $table, self::checkName($table, $column), $column, self::sqlList($accepted)));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::COLUMNS as $table => [$column]) {
            $this->addSql(\sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $table, self::checkName($table, $column)));
        }
        foreach (self::RENAMED as $table => $column) {
            $this->addSql(\sprintf('UPDATE %s SET %s = \'MANDATORY\' WHERE %s = \'HARD\'', $table, $column, $column));
        }
        $this->convertCopies('HARD', 'MANDATORY');
    }

    /** Dans chaque copie qui le porte, le mot `$from` devient `$to` sur le champ d'intensité des deux familles. */
    private function convertCopies(string $from, string $to): void
    {
        $families = [];
        $matches = [];
        foreach (self::COPY_FIELDS as $family => $field) {
            $families[] = \sprintf(
                'CASE WHEN jsonb_typeof(s.data::jsonb -> \'%1$s\') = \'object\' THEN jsonb_build_object(\'%1$s\', COALESCE((SELECT jsonb_object_agg(e.key, CASE WHEN e.value ->> \'%2$s\' = \'%3$s\' THEN jsonb_set(e.value, \'{%2$s}\', \'"%4$s"\') ELSE e.value END) FROM jsonb_each(s.data::jsonb -> \'%1$s\') AS e), \'{}\'::jsonb)) ELSE \'{}\'::jsonb END',
                $family,
                $field,
                $from,
                $to,
            );
            $matches[] = \sprintf('jsonb_path_exists(s.data::jsonb, \'$.%s.* ? (@.%s == "%s")\')', $family, $field, $from);
        }

        $this->addSql(\sprintf(
            'UPDATE schedule_state s SET data = (s.data::jsonb || %s)::json WHERE %s',
            implode(' || ', $families),
            implode(' OR ', $matches),
        ));
    }
}
