<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Coach;
use App\Entity\Constraint;
use App\Entity\PlanConstraint;
use App\Entity\Team;
use App\Entity\Venue;
use App\Structure\FamilyCatalog;
use App\Structure\OnDelete;
use App\Tests\Security\StructureReferenceTenantIsolationTest;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Promesse : une ligne ne désigne jamais une équipe, un gymnase, un coach ou une contrainte qui n'existe pas ou qui
 * appartient à un autre club — la base le refuse, sans rien effacer (lot conception 6, PR 3, ligne 11 du plan).
 *
 * Le schéma réel (`pg_constraint`) est comparé aux déclarations `#[RefersTo]` lues par {@see FamilyCatalog}, dans les
 * deux sens, sans liste recopiée à la main :
 *  - toute colonne déclarée vers l'une des quatre cibles, à une seule cible, en DELETE ou CLEAR, a sa clé
 *    `fk_<table>_<colonne>_club` : `(colonne, club_id) → cible (id, club_id)`, NO ACTION, non différable (clé simple
 *    `(colonne) → cible (id)` si la table n'a pas de `club_id`) ;
 *  - toute clé vers l'une des quatre cibles correspond à une telle colonne ; une clé sur une colonne non déclarée,
 *    à plusieurs cibles, KEEP ou CUSTOM rougit ; une clé qui efface (CASCADE, SET NULL) rougit, sauf sur les deux
 *    colonnes vers un coach qui partaient déjà en cascade avant le lot ({@see self::CASCADING_COLUMNS}) : leur clé
 *    composée est en CASCADE et remplace l'ancienne clé simple (décision de l'orchestrateur, 2026-11-30 — une clé
 *    simple en cascade à côté d'une composée NO ACTION fait refuser la suppression du coach) ;
 *  - les quatre cibles portent l'unicité `(id, club_id)` que ces clés désignent.
 *
 * Exclusions, écart E2 du plan : une colonne à plusieurs cibles (`Constraint::$scopeTargetId`,
 * `MatchConstraint::$scopeTargetId`, une colonne, trois cibles), une colonne KEEP ou CUSTOM (le geste n'est pas
 * « la ligne meurt » ni « la colonne se vide »), la table inerte `plan_constraint` ({@see self::EXCLUDED_FAMILIES}).
 *
 * Angle jumeau, cité : {@see StructureReferenceTenantIsolationTest} (la base refuse en vrai une ligne qui désigne
 * l'objet d'un autre club) — ici la forme de chaque clé contre la déclaration, là le refus éprouvé.
 *
 * Bloquant (step `Blocking suite` de `ci.yml`, `docs/testing/blocking-tests.md`).
 */
#[Group('phase1')]
final class ForeignKeyMatchesDeclarationTest extends KernelTestCase
{
    /** Les quatre cibles que les clés de la PR 3 protègent. */
    private const array TARGETS = [Team::class, Venue::class, Coach::class, Constraint::class];

    /**
     * Familles dont aucune colonne ne reçoit de clé, chacune pour une raison de structure.
     *
     * @var array<class-string, string> famille => raison
     */
    private const array EXCLUDED_FAMILIES = [
        PlanConstraint::class => 'table inerte depuis le chantier « bulle » : seule la conversion des règles de période la lit, sa suppression suit le déploiement du lot (plan du lot 6, E2 et annexe 2, réponse 3)',
    ];

    /**
     * Les deux colonnes vers un coach dont la ligne partait déjà avec lui avant le lot (jeton de doléance, reçu du mail
     * des conflits) : leur clé composée est en CASCADE. Égalité stricte : une cascade ailleurs rougit.
     *
     * @var list<string> table.colonne
     */
    private const array CASCADING_COLUMNS = ['coach_wish_token.coach_id', 'conflict_mail_receipt.coach_id'];

    /** Les anciennes clés simples en cascade de ces deux colonnes : retirées, la composée les remplace. */
    private const array RETIRED_SIMPLE_KEYS = ['fk_coach_wish_token_coach', 'fk_conflict_mail_receipt_coach'];

    /** Témoins : trois colonnes que la dérivation doit rendre, une par sorte de cible, sinon elle ne prouverait rien. */
    private const array WITNESS_COLUMNS = ['team_coach.team_id', 'team_coach.coach_id', 'reservation.venue_id'];

    public function testEveryColumnDeclaredTowardATeamVenueCoachOrConstraintHasItsKeyWithTheClubAndWithoutErasure(): void
    {
        $expected = $this->expectedKeys();
        foreach (self::WITNESS_COLUMNS as $witness) {
            self::assertArrayHasKey($witness, $expected, \sprintf('témoin : la dérivation des déclarations rend %s', $witness));
        }

        $keys = $this->realKeysTowardTheTargets();
        $faults = [];
        foreach ($expected as $column => $key) {
            $found = $keys[$key['name']] ?? null;
            if (null === $found) {
                $faults[] = \sprintf('%s → %s : clé %s absente, attendue (%s) → %s (%s), NO ACTION, non différable', $column, $key['target'], $key['name'], implode(', ', $key['columns']), $key['target'], implode(', ', $key['targetColumns']));

                continue;
            }
            $onDelete = \in_array($column, self::CASCADING_COLUMNS, true) ? 'c' : 'a';
            $wanted = ['table' => $key['table'], 'columns' => $key['columns'], 'target' => $key['target'], 'targetColumns' => $key['targetColumns'], 'onDelete' => $onDelete, 'deferrable' => false];
            $actual = ['table' => $found['table'], 'columns' => $found['columns'], 'target' => $found['target'], 'targetColumns' => $found['targetColumns'], 'onDelete' => $found['onDelete'], 'deferrable' => $found['deferrable']];
            if ($wanted !== $actual) {
                $faults[] = \sprintf('%s → %s : clé %s de forme %s, attendue %s', $column, $key['target'], $key['name'], json_encode($actual, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), json_encode($wanted, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
            }
        }

        self::assertSame([], $faults, \sprintf(
            "Une colonne déclarée vers une équipe, un gymnase, un coach ou une contrainte n'a pas sa clé, ou sa clé n'a pas la forme du plan :\n  - %s\n"
            . 'Sans elle, la base accepte une ligne qui désigne un objet disparu ou l\'objet d\'un autre club.',
            implode("\n  - ", $faults),
        ));
    }

    public function testEveryKeyTowardATeamVenueCoachOrConstraintIsDeclaredAndErasesNothing(): void
    {
        $expected = [];
        $cascading = [];
        foreach ($this->expectedKeys() as $column => $key) {
            $expected[$key['name']] = true;
            if (\in_array($column, self::CASCADING_COLUMNS, true)) {
                $cascading[$key['name']] = true;
            }
        }
        self::assertCount(\count(self::CASCADING_COLUMNS), $cascading, 'témoin : les deux colonnes en cascade sont déclarées vers un coach');

        $keys = $this->realKeysTowardTheTargets();
        self::assertNotSame([], $keys, 'témoin : le lecteur des clés voit des clés vers les quatre cibles');
        foreach (self::RETIRED_SIMPLE_KEYS as $name) {
            self::assertArrayNotHasKey($name, $keys, \sprintf('l\'ancienne clé simple %s est retirée : la clé composée en cascade la remplace', $name));
        }

        $undeclared = [];
        $erasing = [];
        foreach ($keys as $name => $key) {
            if (isset($cascading[$name])) {
                continue;
            }
            if (!isset($expected[$name])) {
                $undeclared[] = \sprintf('%s : (%s) de %s → %s', $name, implode(', ', $key['columns']), $key['table'], $key['target']);
            }
            if ('a' !== $key['onDelete']) {
                $erasing[] = \sprintf('%s : règle de suppression « %s » (NO ACTION attendu)', $name, $key['onDelete']);
            }
        }

        self::assertSame([], $undeclared, \sprintf(
            "Une clé vers une équipe, un gymnase, un coach ou une contrainte ne répond à aucune colonne déclarée à une seule cible, en DELETE ou CLEAR :\n  - %s\n"
            . 'Déclarez la colonne (#[RefersTo]) ou retirez la clé : la déclaration et la base disent la même chose.',
            implode("\n  - ", $undeclared),
        ));
        self::assertSame([], $erasing, \sprintf(
            "Une clé vers une équipe, un gymnase, un coach ou une contrainte efface ou vide en silence :\n  - %s\n"
            . 'Les clés refusent ; c\'est la suppression (CascadePlan) qui efface, et l\'annonce le dit.',
            implode("\n  - ", $erasing),
        ));
    }

    public function testTheFourTargetsAreUniqueOnIdAndClub(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $missing = [];
        foreach (self::TARGETS as $target) {
            $table = $this->tableOf($target);
            $unique = (int) $em->getConnection()->fetchOne(
                <<<'SQL'
                    SELECT COUNT(*)
                      FROM pg_index i
                     WHERE i.indrelid = to_regclass(:table)
                       AND i.indisunique
                       AND i.indnkeyatts = 2
                       AND (SELECT array_agg(a.attname::text ORDER BY k.ord)
                              FROM unnest(i.indkey) WITH ORDINALITY k(attnum, ord)
                              JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum) = ARRAY['id', 'club_id']
                    SQL,
                ['table' => 'public."' . $table . '"'],
            );
            if (0 === $unique) {
                $missing[] = $table;
            }
        }

        self::assertSame([], $missing, \sprintf('Ces cibles n\'ont pas l\'unicité (id, club_id) que leurs clés composées désignent : %s', implode(', ', $missing)));
    }

    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * Les clés que les déclarations exigent, par `table.colonne`.
     *
     * @return array<string, array{name: string, table: string, columns: list<string>, target: string, targetColumns: list<string>}>
     */
    private function expectedKeys(): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $catalog = self::getContainer()->get(FamilyCatalog::class);
        $connection = $em->getConnection();

        $expected = [];
        foreach (self::TARGETS as $target) {
            foreach ($catalog->referencesTo($target) as $reference) {
                if (isset(self::EXCLUDED_FAMILIES[$reference['class']])) {
                    continue;
                }
                if (!\in_array($reference['onDelete'], [OnDelete::DELETE, OnDelete::CLEAR], true)) {
                    continue;
                }
                $targetsOfTheColumn = array_filter($catalog->referencesFrom($reference['class']), static fn (array $from): bool => $from['field'] === $reference['field']);
                if (1 !== \count($targetsOfTheColumn)) {
                    continue;
                }
                $metadata = $em->getClassMetadata($reference['class']);
                $table = $this->tableOf($reference['class']);
                $column = $metadata->getColumnName($reference['field']);
                $withClub = 1 === (int) $connection->fetchOne(
                    'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = \'public\' AND table_name = ? AND column_name = \'club_id\'',
                    [$table],
                );
                $expected[$table . '.' . $column] = [
                    'name' => \sprintf('fk_%s_%s_club', $table, $column),
                    'table' => $table,
                    'columns' => $withClub ? [$column, 'club_id'] : [$column],
                    'target' => $this->tableOf($target),
                    'targetColumns' => $withClub ? ['id', 'club_id'] : ['id'],
                ];
            }
        }
        ksort($expected);

        return $expected;
    }

    /**
     * Les clés étrangères réelles vers les quatre cibles, par nom.
     *
     * @return array<string, array{table: string, columns: list<string>, target: string, targetColumns: list<string>, onDelete: string, deferrable: bool}>
     */
    private function realKeysTowardTheTargets(): array
    {
        $targets = array_map($this->tableOf(...), self::TARGETS);
        $rows = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchAllAssociative(<<<'SQL'
            SELECT c.conname AS name,
                   c.conrelid::regclass::text AS child,
                   c.confrelid::regclass::text AS parent,
                   (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(c.conkey) WITH ORDINALITY k(attnum, ord) JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.attnum) AS local_columns,
                   (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(c.confkey) WITH ORDINALITY k(attnum, ord) JOIN pg_attribute a ON a.attrelid = c.confrelid AND a.attnum = k.attnum) AS referenced_columns,
                   c.confdeltype::text AS on_delete,
                   c.condeferrable AS deferrable
              FROM pg_constraint c
             WHERE c.contype = 'f'
             ORDER BY c.conname
            SQL);

        $keys = [];
        foreach ($rows as $row) {
            $parent = trim((string) $row['parent'], '"');
            if (!\in_array($parent, $targets, true)) {
                continue;
            }
            $keys[(string) $row['name']] = [
                'table' => trim((string) $row['child'], '"'),
                'columns' => explode(',', (string) $row['local_columns']),
                'target' => $parent,
                'targetColumns' => explode(',', (string) $row['referenced_columns']),
                'onDelete' => (string) $row['on_delete'],
                'deferrable' => (bool) $row['deferrable'],
            ];
        }

        return $keys;
    }

    /** @param class-string $class */
    private function tableOf(string $class): string
    {
        return trim(self::getContainer()->get(EntityManagerInterface::class)->getClassMetadata($class)->getTableName(), '`"');
    }
}
