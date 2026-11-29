<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Api\RuleIntensityTest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

/**
 * Promesse (abus, lot 9, PR 2, lignes 8 et 10 du plan) : la base refuse, en écriture directe, une intensité hors du
 * vocabulaire unique — « éteint » (`OFF`) sur une contrainte, une règle de match, une passerelle ; le mot du moteur
 * (`MANDATORY`) partout. Une écriture qui contourne l'API (graine, script, migration) ne range donc jamais une règle
 * sous un mot que la demande ne sait pas traduire.
 *
 * Chaque cas écrit d'abord une ligne au mot permis (témoin : la ligne est bien formée), puis la même au mot interdit,
 * qui doit tomber sur une contrainte CHECK (SQLSTATE 23514) — pas sur une colonne oubliée ni une clé. Connexion
 * propriétaire, clés étrangères suspendues (`session_replication_role = replica` : les CHECK restent actifs), dans une
 * transaction toujours annulée. Jumeau à l'entrée de l'API : {@see RuleIntensityTest}.
 */
#[Group('integration')]
final class RuleIntensityCheckTest extends KernelTestCase
{
    private Connection $admin;

    #[TestWith(['"constraint"', 'rule_type', 'HARD', 'OFF'])]
    #[TestWith(['match_constraint', 'rule_type', 'PREFERRED', 'OFF'])]
    #[TestWith(['team_link', 'training_intensity', 'HARD', 'OFF'])]
    #[TestWith(['team_link', 'training_intensity', 'HARD', 'MANDATORY'])]
    #[TestWith(['implicit_rule_setting', 'intensity', 'OFF', 'MANDATORY'])]
    // La ligne de trajet (lot 9, PR 3) est fermée par le même CHECK que les règles de bien-être.
    #[TestWith(['implicit_rule_setting', 'intensity', 'HARD', 'MANDATORY', 'travelTime'])]
    public function testTheDatabaseRefusesAWordOutsideTheVocabulary(string $table, string $column, string $allowed, string $forbidden, string $ruleKey = 'maxConsecutiveDays'): void
    {
        $this->admin->beginTransaction();
        try {
            $this->admin->executeStatement('SET LOCAL session_replication_role = replica');
            $this->insert($table, $column, $allowed, $ruleKey);

            $refusal = null;
            try {
                $this->insert($table, $column, $forbidden, $ruleKey);
            } catch (DriverException $exception) {
                $refusal = $exception;
            }

            self::assertInstanceOf(DriverException::class, $refusal, \sprintf('%s.%s accepte « %s » : la base ne ferme pas la colonne', $table, $column, $forbidden));
            self::assertSame('23514', $refusal->getSQLState(), \sprintf('%s.%s : le refus vient d\'une contrainte CHECK, pas d\'autre chose : %s', $table, $column, $refusal->getMessage()));
        } finally {
            try {
                $this->admin->rollBack();
            } catch (Throwable) {
                // la transaction annulée par le refus se clôt ici
            }
        }
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(ManagerRegistry::class)->getConnection('admin');
        self::assertInstanceOf(Connection::class, $connection);
        $this->admin = $connection;
    }

    /** Une ligne minimale de la table, l'intensité à `$word`, club, saison et plan neufs (aucune unicité croisée). */
    private function insert(string $table, string $column, string $word, string $ruleKey): void
    {
        $columns = match ($table) {
            '"constraint"' => ['name' => 'Règle', 'scope' => 'CLUB', 'family' => 'DAY', 'config' => '{"forbiddenDays":[6]}', 'sort_order' => 0, 'schedule_plan_id' => $this->uuid()],
            'match_constraint' => ['scope' => 'CLUB', 'days_of_week' => '[6]'],
            'team_link' => ['team_a_id' => $this->uuid(), 'team_b_id' => $this->uuid(), 'link_type' => 'NOT_SIMULTANEOUS', 'schedule_plan_id' => $this->uuid()],
            'implicit_rule_setting' => ['rule_key' => $ruleKey, 'schedule_plan_id' => $this->uuid()],
            default => self::fail('table inconnue : ' . $table),
        };
        $columns = ['id' => $this->uuid(), 'club_id' => $this->uuid(), 'season_id' => $this->uuid()] + $columns + [$column => $word];

        $this->admin->executeStatement(
            \sprintf('INSERT INTO %s (created_at, updated_at, %s) VALUES (now(), now(), %s)', $table, implode(', ', array_keys($columns)), implode(', ', array_fill(0, \count($columns), '?'))),
            array_values($columns),
        );
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
