<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Entity\Constraint;
use App\Entity\PlanTeamLink;
use App\Entity\TeamLink;
use App\Plans\PlanLinks;
use App\Repository\ConstraintRepository;
use App\Repository\TeamLinkRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use SplFileInfo;

/**
 * Promesse (chantier « Les plannings dans leur bulle », PR 3a, ligne 18 du plan) : chaque lecture d'une règle
 * (`Constraint`) ou d'une case de passerelle (`PlanTeamLink`, lot 11) dit quel plan elle lit. Rangées dans leur plan,
 * elles ont une copie par période : une lecture par club et saison prendrait les copies de toutes les périodes avec
 * celles du planning de saison, et la demande au moteur changerait sans erreur.
 *
 * Lot 11 (T1) : la passerelle elle-même (`TeamLink`) quitte cette porte — elle vit dans la structure de la saison, aucun
 * planning ne la range ; elle se lit par `TeamLinkRepository::ofSeason`, jamais par l'en vigueur (angle jumeau :
 * `InForceDoorTest::testNoCodeReadsALinkThroughTheDoor`).
 *
 * La porte, c'est le dépôt des règles et `App\Plans\PlanLinks` pour les cases. Hors de la liste nommée
 * {@see self::EXEMPTED}, dans `backend/src`, une lecture passe :
 *  - par une méthode publique déclarée dans `ConstraintRepository` ou `PlanLinks` (jamais une méthode héritée de
 *    Doctrine : `find`, `findBy`, `findOneBy`, `findAll`, `count`, `createQueryBuilder`, `matching`…) ;
 *  - ou par une instruction qui dit elle-même quel plan elle lit (elle nomme `schedulePlanId` / `schedule_plan_id`) ;
 *  - ou par une instruction qui ne lit que des règles datées (elle nomme `calendarEntryId` / `calendar_entry_id` sans
 *    `null` ni `IS NULL`) : une règle datée est toujours rangée au plan de saison, et jamais copiée.
 *
 * Et chaque méthode publique des deux dépôts dit, de même, quel plan elle lit, ou ne lit que des datées.
 *
 * Formes vues (commentaires retirés), la classe désignée résolue sur les `use` du fichier :
 *  - `getRepository(F::class)->m(` ;
 *  - une propriété typée par l'un des deux dépôts, utilisée par `$this->propriété->m(` ;
 *  - `F::class` (ou `$this->getEntityClass()` d'une classe dont `getEntityClass` rend `F::class`) en argument de `from(`,
 *    `find(`, `getReference(`, `getPartialReference(`, `createQuery(` ;
 *  - une chaîne SQL `FROM` / `JOIN` sur `"constraint"` ou `plan_team_link`, une chaîne DQL `App\Entity\Constraint` ou
 *    `App\Entity\PlanTeamLink`.
 *
 * Limites écrites : le balayage ne suit pas une classe passée par une variable (`$f = Constraint::class;
 * getRepository($f)`, les routines génériques par famille de `SeasonTransitionService`, de `PlanStates` ou des purges),
 * ni la lecture d'une ligne par son identifiant héritée des classes abstraites de l'API (`AbstractStateProvider`,
 * `AbstractStateProcessor`, `find($this->getEntityClass(), $id)` : la classe y est abstraite). Une porte qui rend une
 * autre ligne est vue par les références de demande au moteur (`Integration/EngineRequestReferenceTest`) et par la chaîne
 * de migration (`Integration/Migration/Lot4MigrationChainTest`).
 *
 * Angle jumeau, cité : `Architecture/InForceDoorTest` (les lecteurs de l'en vigueur lisent ces deux familles par
 * `App\Plans\InForce`). Les derniers cas prouvent que chaque forme est vue sur un extrait positif et qu'une forme propre
 * passe.
 *
 * Bloquant : step `Blocking suite` de `ci.yml` et `docs/testing/blocking-tests.md`.
 */
#[Group('phase1')]
final class PlanRulesDoorTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../src';

    /** Les deux familles et leur dépôt : famille => [fichier du dépôt sous `src/`, table]. */
    private const array FAMILIES = [
        Constraint::class => ['Repository/ConstraintRepository.php', 'constraint'],
        PlanTeamLink::class => ['Plans/PlanLinks.php', 'plan_team_link'],
    ];

    /** @var array<class-string, class-string> dépôt => famille */
    private const array REPOSITORIES = [
        ConstraintRepository::class => Constraint::class,
        PlanLinks::class => PlanTeamLink::class,
    ];

    /**
     * Ce qui lit les deux familles sans dire de plan, pour une raison de structure : chemin sous `src/` (un dossier se
     * termine par `/`) => raison.
     */
    private const array EXEMPTED = [
        'Repository/ConstraintRepository.php' => 'la porte elle-même',
        'Plans/PlanLinks.php' => 'la porte elle-même',
        'Deletion/' => 'supprimer une équipe, un gymnase ou un coach emporte ses règles et ses cases de passerelle dans tous les plans, et l\'alerte les compte toutes',
        'Structure/PersonEraser.php' => 'effacer une personne retire ses règles de tous les plans',
    ];

    /** Les appels dont un argument `F::class` est une lecture. */
    private const array READ_CALLEES = ['from', 'find', 'getReference', 'getPartialReference', 'createQuery'];

    private const string OUTSIDE = 'lecture hors du dépôt, sans plan';

    /** @var array<class-string, list<string>>|null méthodes publiques déclarées, par famille */
    private static ?array $doorMethods = null;

    /** @return iterable<string, array{0: string, 1: string}> extrait, forme attendue */
    public static function forbiddenForms(): iterable
    {
        yield 'dépôt par l\'EntityManager, méthode héritée' => ['return $this->em->getRepository(Constraint::class)->findBy([\'clubId\' => $c, \'seasonId\' => $s]);', self::OUTSIDE . ' (Constraint)'];
        yield 'compte par l\'EntityManager' => ['return [$this->em->getRepository(PlanTeamLink::class)->count([])];', self::OUTSIDE . ' (PlanTeamLink)'];
        yield 'dépôt injecté, méthode héritée' => ['return $this->constraintRepository->findBy([\'clubId\' => $c]);', self::OUTSIDE . ' (Constraint)'];
        yield 'dépôt injecté, une ligne par son identifiant' => ['return [$this->constraintRepository->find($id)];', self::OUTSIDE . ' (Constraint)'];
        yield 'porte des cases, méthode non déclarée' => ['return [$this->planLinks->find($id)];', self::OUTSIDE . ' (PlanTeamLink)'];
        yield 'EntityManager::find' => ['return [$this->em->find(Constraint::class, $id)];', self::OUTSIDE . ' (Constraint)'];
        yield 'constructeur de requête' => ['return $this->em->createQueryBuilder()->select(\'e\')->from(PlanTeamLink::class, \'e\')->getQuery()->getResult();', self::OUTSIDE . ' (PlanTeamLink)'];
        yield 'classe de l\'API' => ['return $this->em->createQueryBuilder()->select(\'e\')->from($this->getEntityClass(), \'e\')->getQuery()->getResult();', self::OUTSIDE . ' (Constraint)'];
        yield 'DQL par concaténation' => ['return $this->em->createQuery(\'SELECT c FROM \' . Constraint::class . \' c\')->getResult();', self::OUTSIDE . ' (Constraint)'];
        yield 'DQL en chaîne' => ['return $this->em->createQuery(\'SELECT l FROM App\Entity\PlanTeamLink l WHERE l.seasonId = :s\')->getResult();', self::OUTSIDE . ' (PlanTeamLink)'];
        yield 'SQL FROM' => ['return $this->connection->fetchAllAssociative(\'SELECT id FROM "constraint" WHERE season_id = :s\');', self::OUTSIDE . ' (Constraint)'];
        yield 'SQL JOIN' => ['return $this->connection->fetchAllAssociative(\'SELECT t.id FROM team t JOIN plan_team_link l ON l.team_a_id = t.id\');', self::OUTSIDE . ' (PlanTeamLink)'];
        yield 'SQL en heredoc' => ["return \$this->connection->fetchAllAssociative(<<<SQL\n  SELECT id FROM \"constraint\" WHERE season_id = {\$s}\n  SQL);", self::OUTSIDE . ' (Constraint)'];
        yield 'règles permanentes en SQL' => ['return $this->connection->fetchAllAssociative(\'SELECT id FROM "constraint" WHERE calendar_entry_id IS NULL\');', self::OUTSIDE . ' (Constraint)'];
    }

    /** @return iterable<string, array{0: string}> extrait */
    public static function allowedForms(): iterable
    {
        yield 'méthode déclarée du dépôt' => ['return $this->constraintRepository->findPermanentByClubSeason($c, $s);'];
        yield 'méthode déclarée, par l\'EntityManager' => ['return $this->em->getRepository(Constraint::class)->findPermanentByClubSeason($c, $s);'];
        yield 'porte des cases' => ['return $this->planLinks->ofPlan($p);'];
        yield 'la passerelle de structure, hors de cette porte' => ['return $this->em->getRepository(TeamLink::class)->findBy([\'seasonId\' => $s]);'];
        yield 'le plan nommé' => ['return $this->em->getRepository(PlanTeamLink::class)->findBy([\'schedulePlanId\' => $p]);'];
        yield 'le plan nommé en SQL' => ['return $this->connection->fetchAllAssociative(\'SELECT id FROM plan_team_link WHERE schedule_plan_id = :p\');'];
        yield 'les datées' => ['return $this->constraintRepository->findBy([\'calendarEntryId\' => $ids, \'clubId\' => $c]);'];
        yield 'les datées en SQL' => ['return $this->connection->fetchAllAssociative(\'SELECT c.id FROM "constraint" c JOIN calendar_entry e ON e.id = c.calendar_entry_id\');'];
        yield 'une table voisine' => ['return $this->connection->fetchAllAssociative(\'SELECT id FROM constraint_conflict WHERE schedule_id = :v\');'];
        yield 'nommer la classe sans lire' => ['return [Constraint::class === $f, $x instanceof PlanTeamLink];'];
        yield 'écrire' => ['$this->em->persist(new Constraint); return [];'];
        yield 'commentaire' => ["// l'ancienne lecture : getRepository(Constraint::class)->findBy([]), FROM plan_team_link\nreturn [];"];
    }

    public function testTheDoorExistsWithItsContract(): void
    {
        foreach ([Constraint::class, PlanTeamLink::class] as $family) {
            self::assertTrue(method_exists($family, 'getSchedulePlanId'), \sprintf('%s::getSchedulePlanId() existe : la ligne porte son plan (plan, §5, PR 3a)', $family));
            self::assertSame('string', (string) new ReflectionMethod($family, 'getSchedulePlanId')->getReturnType(), \sprintf('%s::getSchedulePlanId(): string, jamais nul', $family));
        }

        $this->assertMethod(ConstraintRepository::class, 'permanentOfPlan', ['string']);
        $this->assertMethod(ConstraintRepository::class, 'findPermanentByClubSeason', ['string', 'string']);
        // Lot 11 (T1) : la passerelle vit dans la structure de la saison, aucun planning ne la range ; la case, si.
        self::assertFalse(method_exists(TeamLink::class, 'getSchedulePlanId'), 'la passerelle ne porte plus de planning');
        $this->assertMethod(TeamLinkRepository::class, 'ofSeason', ['string']);
        self::assertFalse(method_exists(TeamLinkRepository::class, 'ofPlan'), 'TeamLinkRepository::ofPlan est supprimée : la passerelle se lit par saison');
        $this->assertMethod(PlanLinks::class, 'ofPlan', ['string']);
        self::assertFalse(method_exists(ConstraintRepository::class, 'findActiveByClub'), 'ConstraintRepository::findActiveByClub est supprimée (sans appelant, elle lisait tous les plans)');
    }

    public function testEveryMethodOfTheDoorSaysWhichPlanItReads(): void
    {
        $found = [];
        foreach (self::FAMILIES as [$repository]) {
            $tokens = $this->significantTokens($this->sourceOf($repository));
            foreach ($this->publicMethodsOf($tokens) as $method => [$start, $end]) {
                if ('__construct' === $method) {
                    continue;
                }
                if (!$this->saysItsPlan($this->textOf($tokens, $start, $end))) {
                    $found[] = \sprintf('src/%s::%s', $repository, $method);
                }
            }
        }

        self::assertSame([], $found, \sprintf(
            "Ces méthodes de la porte ne disent pas quel plan elles lisent :\n  - %s\n"
            . 'Nommer le plan (schedulePlanId) ou ne lire que des règles datées (calendarEntryId, sans IS NULL) ; une méthode sans'
            . ' appelant se supprime.',
            implode("\n  - ", $found),
        ));
    }

    public function testNoReadOfARuleOrALinkBypassesTheDoor(): void
    {
        $root = realpath(self::SRC);
        self::assertIsString($root);
        $found = [];
        $swept = 0;
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }
            $relative = substr($file->getPathname(), \strlen($root) + 1);
            if ($this->isExempted($relative)) {
                continue;
            }
            ++$swept;
            foreach ($this->violationsIn((string) file_get_contents($file->getPathname())) as [$line, $form]) {
                $found[] = \sprintf('src/%s:%d — %s', $relative, $line, $form);
            }
        }
        self::assertGreaterThan(300, $swept, 'témoin : les fichiers de src/ sont balayés');
        sort($found);

        self::assertSame([], $found, \sprintf(
            "Ces lectures de règles ou de passerelles ne disent pas quel plan elles lisent :\n  - %s\n"
            . 'Lire par une méthode de ConstraintRepository ou de PlanLinks qui nomme le plan (permanentOfPlan, ofPlan,'
            . ' findPermanentByClubSeason pour le planning de saison), ou nommer le plan dans l\'instruction. Sinon, en PR 3b,'
            . ' cette lecture prendrait les copies de toutes les périodes.',
            implode("\n  - ", $found),
        ));
    }

    public function testEveryExemptionStillExists(): void
    {
        foreach (array_keys(self::EXEMPTED) as $path) {
            str_ends_with($path, '/')
                ? self::assertDirectoryExists(self::SRC . '/' . $path, 'l\'exemption nomme un dossier qui existe : ' . $path)
                : self::assertFileExists(self::SRC . '/' . $path, 'l\'exemption nomme un fichier qui existe : ' . $path);
        }
    }

    #[DataProvider('forbiddenForms')]
    public function testTheSweepSeesEveryForbiddenForm(string $body, string $form): void
    {
        self::assertContains($form, array_column($this->violationsIn($this->example($body)), 1), 'la forme interdite est vue');
    }

    #[DataProvider('allowedForms')]
    public function testTheSweepLetsCleanFormsThrough(string $body): void
    {
        self::assertSame([], $this->violationsIn($this->example($body)), 'la forme propre passe');
    }

    public function testAMethodOfTheDoorWithoutItsPlanIsSeen(): void
    {
        $tokens = $this->significantTokens("<?php\nfinal class R { public function all(string \$c): array { return \$this->createQueryBuilder('c')->andWhere('c.clubId = :c')->getQuery()->getResult(); } public function permanent(): array { return \$this->createQueryBuilder('c')->andWhere('c.calendarEntryId IS NULL')->getQuery()->getResult(); } public function dated(): array { return \$this->createQueryBuilder('c')->andWhere('c.calendarEntryId IS NOT NULL')->getQuery()->getResult(); } public function ofPlan(string \$p): array { return \$this->findBy(['schedulePlanId' => \$p]); } }");
        $saying = [];
        foreach ($this->publicMethodsOf($tokens) as $method => [$start, $end]) {
            $saying[$method] = $this->saysItsPlan($this->textOf($tokens, $start, $end));
        }

        self::assertSame(['all' => false, 'permanent' => false, 'dated' => true, 'ofPlan' => true], $saying, 'une méthode par club, ou des permanentes sans plan, est vue ; les datées et le plan nommé passent');
    }

    /**
     * Les violations d'un fichier : [ligne, forme].
     *
     * @return list<array{0: int, 1: string}>
     */
    private function violationsIn(string $code): array
    {
        $tokens = $this->significantTokens($code);
        $uses = $this->useMap($tokens);
        $repositories = $this->repositoryProperties($tokens, $uses);
        $entityClass = $this->entityClassOf($tokens, $uses);

        $violations = [];
        foreach ($tokens as $i => [$id, $text, $line]) {
            $family = null;
            // L'expression lue commence ici : la chaîne, l'appel qui reçoit la classe, ou `$this->dépôt`.
            $from = $i;

            if (\in_array($id, [\T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE], true)) {
                $family = $this->familyReadByString($text);
            }

            $class = $this->classConstantAt($tokens, $i, $uses);
            if (null !== $class && isset(self::FAMILIES[$class])) {
                [$callee, $from] = $this->calleeAround($tokens, $i) ?? [null, $i];
                if (\in_array($callee, self::READ_CALLEES, true)) {
                    $family = $class;
                } elseif ('getRepository' === $callee && !$this->callsADoorMethod($tokens, $i, $class)) {
                    $family = $class;
                }
            }

            if (null !== $entityClass && $this->isEntityClassCall($tokens, $i)) {
                [$callee, $from] = $this->calleeAround($tokens, $i) ?? [null, $i];
                if (\in_array($callee, self::READ_CALLEES, true)) {
                    $family = $entityClass;
                }
            }

            if (\T_VARIABLE === $id && '$this' === $text
                && \in_array($tokens[$i + 1][0] ?? null, [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR], true)
                && isset($tokens[$i + 2], $repositories[$tokens[$i + 2][1]])
                && \in_array($tokens[$i + 3][0] ?? null, [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR], true)
                && !\in_array($tokens[$i + 4][1] ?? '', $this->doorMethods()[$repositories[$tokens[$i + 2][1]]], true)) {
                $family = $repositories[$tokens[$i + 2][1]];
            }

            if (null !== $family && !$this->saysItsPlan($this->expressionFrom($tokens, $from))) {
                $violations[] = [$line, \sprintf('%s (%s)', self::OUTSIDE, substr($family, (int) strrpos($family, '\\') + 1))];
            }
        }

        return $violations;
    }

    /**
     * L'instruction nomme-t-elle le plan, ou ne lit-elle que des règles datées (la clé nommée, sans `null` PHP ni
     * `IS NULL`) ?
     *
     * @param array{text: string, hasNull: bool} $statement
     */
    private function saysItsPlan(array $statement): bool
    {
        if (1 === preg_match('/\b(?:schedulePlanId|schedule_plan_id)\b/', $statement['text'])) {
            return true;
        }

        return !$statement['hasNull'] && 1 === preg_match('/\b(?:calendarEntryId|calendar_entry_id)\b/', $statement['text']);
    }

    /**
     * Le texte de ces jetons, et s'ils portent `null` (le mot PHP) ou `IS NULL` (dans une chaîne).
     *
     * @param list<array{0: int, 1: string, 2: int}> $tokens
     *
     * @return array{text: string, hasNull: bool}
     */
    private function statementOf(array $tokens): array
    {
        $hasNull = false;
        foreach ($tokens as [$id, $text]) {
            if ((\T_STRING === $id && 'null' === strtolower($text))
                || (\in_array($id, [\T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE], true) && 1 === preg_match('/\bIS\s+NULL\b/i', $text))) {
                $hasNull = true;
            }
        }

        return ['text' => implode(' ', array_map(static fn (array $token): string => $token[1], $tokens)), 'hasNull' => $hasNull];
    }

    /** La famille qu'une chaîne SQL ou DQL lit ; null sinon. */
    private function familyReadByString(string $text): ?string
    {
        foreach (self::FAMILIES as $family => [, $table]) {
            if (1 === preg_match('/\b(?:FROM|JOIN)\s+\\\\?["`]?' . preg_quote($table, '/') . '\\\\?["`]?(?![\w])/i', $text)
                || 1 === preg_match('/' . preg_quote($family, '/') . '(?![\w\\\\])/', $text)) {
                return $family;
            }
        }

        return null;
    }

    /**
     * `getRepository(F::class)` en position `$i` est-il suivi de `->m(` où `m` est une méthode déclarée du dépôt ?
     *
     * @param list<array{0: int, 1: string, 2: int}> $tokens
     */
    private function callsADoorMethod(array $tokens, int $i, string $family): bool
    {
        $count = \count($tokens);
        $j = $i;
        while ($j < $count && ')' !== $tokens[$j][1]) {
            ++$j;
        }

        return \in_array($tokens[$j + 1][0] ?? null, [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR], true)
            && \in_array($tokens[$j + 2][1] ?? '', $this->doorMethods()[$family], true);
    }

    /** @return array<class-string, list<string>> les méthodes publiques déclarées de chaque dépôt, par famille */
    private function doorMethods(): array
    {
        if (null !== self::$doorMethods) {
            return self::$doorMethods;
        }
        $methods = [];
        foreach (self::FAMILIES as $family => [$repository]) {
            $methods[$family] = array_values(array_diff(array_keys($this->publicMethodsOf($this->significantTokens($this->sourceOf($repository)))), ['__construct']));
        }

        return self::$doorMethods = $methods;
    }

    /**
     * La famille que rend `getEntityClass()` dans ce fichier (`return F::class;`), null sinon.
     *
     * @param list<array{0: int, 1: string, 2: int}>                   $tokens
     * @param array{namespace: string, aliases: array<string, string>} $uses
     */
    private function entityClassOf(array $tokens, array $uses): ?string
    {
        $methods = $this->methodsOf($tokens);
        if (!isset($methods['getEntityClass'])) {
            return null;
        }
        [$start, $end] = $methods['getEntityClass'];
        for ($i = $start; $i <= $end; ++$i) {
            $class = $this->classConstantAt($tokens, $i, $uses);
            if (null !== $class && isset(self::FAMILIES[$class])) {
                return $class;
            }
        }

        return null;
    }

    /** @param list<array{0: int, 1: string, 2: int}> $tokens */
    private function isEntityClassCall(array $tokens, int $i): bool
    {
        return \T_VARIABLE === $tokens[$i][0] && '$this' === $tokens[$i][1]
            && \T_OBJECT_OPERATOR === ($tokens[$i + 1][0] ?? null)
            && 'getEntityClass' === ($tokens[$i + 2][1] ?? null)
            && '(' === ($tokens[$i + 3][1] ?? null);
    }

    /**
     * Une classe d'exemple : `read` lit, avec les deux dépôts injectés.
     */
    private function example(string $body): string
    {
        return <<<PHP
            <?php
            namespace App\\Service;

            use App\\Entity\\Constraint;
            use App\\Entity\\PlanTeamLink;
            use App\\Entity\\TeamLink;
            use App\\Plans\\PlanLinks;
            use App\\Repository\\ConstraintRepository;

            final class Exemple
            {
                public function __construct(
                    private readonly ConstraintRepository \$constraintRepository,
                    private readonly PlanLinks \$planLinks,
                ) {}

                protected function getEntityClass(): string
                {
                    return Constraint::class;
                }

                public function read(string \$c, string \$s, string \$p, string \$id, string \$f, array \$ids, ?object \$x): array
                {
                    {$body}
                }
            }
            PHP;
    }

    /**
     * Les propriétés typées par l'un des deux dépôts : nom => famille.
     *
     * @param list<array{0: int, 1: string, 2: int}>                   $tokens
     * @param array{namespace: string, aliases: array<string, string>} $uses
     *
     * @return array<string, class-string>
     */
    private function repositoryProperties(array $tokens, array $uses): array
    {
        $properties = [];
        foreach ($tokens as $i => [$id, $text]) {
            if (\T_VARIABLE !== $id || 0 === $i
                || !\in_array($tokens[$i - 1][0], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $family = self::REPOSITORIES[$this->resolve($tokens[$i - 1][1], $uses)] ?? null;
            if (null !== $family) {
                $properties[substr($text, 1)] = $family;
            }
        }

        return $properties;
    }

    /**
     * La classe nommée par `X::class` en position `$i`, résolue sur les `use` du fichier ; null sinon.
     *
     * @param list<array{0: int, 1: string, 2: int}>                   $tokens
     * @param array{namespace: string, aliases: array<string, string>} $uses
     */
    private function classConstantAt(array $tokens, int $i, array $uses): ?string
    {
        if (!\in_array($tokens[$i][0], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)
            || \T_DOUBLE_COLON !== ($tokens[$i + 1][0] ?? null)
            || \T_CLASS !== ($tokens[$i + 2][0] ?? null)) {
            return null;
        }

        return $this->resolve($tokens[$i][1], $uses);
    }

    /**
     * Le nom de la fonction dont la position `$i` est un argument (parenthèse ouvrante la plus proche, les crochets
     * d'un tableau traversés) et la position de ce nom ; null hors de tout appel nommé.
     *
     * @param list<array{0: int, 1: string, 2: int}> $tokens
     *
     * @return array{0: string, 1: int}|null
     */
    private function calleeAround(array $tokens, int $i): ?array
    {
        $depth = 0;
        for ($j = $i - 1; $j >= 0; --$j) {
            $text = $tokens[$j][1];
            if (')' === $text || ']' === $text) {
                ++$depth;
            } elseif ('(' === $text || '[' === $text) {
                if ($depth > 0) {
                    --$depth;
                } elseif ('(' === $text) {
                    return \T_STRING === ($tokens[$j - 1][0] ?? null) ? [$tokens[$j - 1][1], $j - 1] : null;
                }
            } elseif (0 === $depth && (';' === $text || '{' === $text || '}' === $text)) {
                return null;
            }
        }

        return null;
    }

    /**
     * Les méthodes de la première classe du fichier : nom => [premier, dernier jeton du corps].
     *
     * @param list<array{0: int, 1: string, 2: int}> $tokens
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private function methodsOf(array $tokens, bool $publicOnly = false): array
    {
        $methods = [];
        $count = \count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if (\T_FUNCTION !== $tokens[$i][0] || \T_STRING !== ($tokens[$i + 1][0] ?? null)) {
                continue;
            }
            $public = true;
            for ($m = $i - 1; $m >= 0 && \in_array($tokens[$m][0], [\T_PUBLIC, \T_PROTECTED, \T_PRIVATE, \T_STATIC, \T_FINAL, \T_ABSTRACT], true); --$m) {
                if (\in_array($tokens[$m][0], [\T_PROTECTED, \T_PRIVATE], true)) {
                    $public = false;
                }
            }
            $name = $tokens[$i + 1][1];
            $j = $i + 2;
            while ($j < $count && '{' !== $tokens[$j][1] && ';' !== $tokens[$j][1]) {
                ++$j;
            }
            if ($j >= $count || ';' === $tokens[$j][1]) {
                continue;
            }
            $depth = 0;
            for ($k = $j; $k < $count; ++$k) {
                if ('{' === $tokens[$k][1] || \in_array($tokens[$k][0], [\T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    ++$depth;
                } elseif ('}' === $tokens[$k][1] && 0 === --$depth) {
                    break;
                }
            }
            if (!$publicOnly || $public) {
                $methods[$name] ??= [$j, min($k, $count - 1)];
            }
            $i = $k;
        }

        return $methods;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}> $tokens
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private function publicMethodsOf(array $tokens): array
    {
        return $this->methodsOf($tokens, publicOnly: true);
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}> $tokens
     *
     * @return array{text: string, hasNull: bool}
     */
    private function textOf(array $tokens, int $start, int $end): array
    {
        return $this->statementOf(\array_slice($tokens, $start, $end - $start + 1));
    }

    /**
     * L'expression qui part du jeton `$i` : elle court jusqu'à la fin de l'argument ou de l'instruction qui la porte (une
     * virgule ou un `;` à son niveau, ou la parenthèse qui ferme l'appel englobant). Une chaîne `->m(…)->n(…)` y est
     * entière ; un argument voisin d'un grand appel n'y est pas.
     *
     * @param list<array{0: int, 1: string, 2: int}> $tokens
     *
     * @return array{text: string, hasNull: bool}
     */
    private function expressionFrom(array $tokens, int $i): array
    {
        $depth = 0;
        $count = \count($tokens);
        $end = $i;
        for ($j = $i; $j < $count; ++$j) {
            $text = $tokens[$j][1];
            if ('(' === $text || '[' === $text || '{' === $text || \in_array($tokens[$j][0], [\T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                ++$depth;
            } elseif (')' === $text || ']' === $text || '}' === $text) {
                if (0 === $depth) {
                    break;
                }
                --$depth;
            } elseif (0 === $depth && (';' === $text || ',' === $text)) {
                break;
            }
            $end = $j;
        }

        return $this->textOf($tokens, $i, $end);
    }

    /**
     * L'espace de noms et les `use` de premier niveau, lus avant la classe.
     *
     * @param list<array{0: int, 1: string, 2: int}> $tokens
     *
     * @return array{namespace: string, aliases: array<string, string>}
     */
    private function useMap(array $tokens): array
    {
        $namespace = '';
        $aliases = [];
        foreach ($tokens as $i => [$id]) {
            if (\in_array($id, [\T_CLASS, \T_TRAIT, \T_INTERFACE, \T_ENUM], true) && \T_DOUBLE_COLON !== ($tokens[$i - 1][0] ?? null)) {
                break;
            }
            if (\T_NAMESPACE === $id) {
                $namespace = $tokens[$i + 1][1] ?? '';
            }
            if (\T_USE === $id && \in_array($tokens[$i + 1][0] ?? null, [\T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_STRING], true)) {
                $name = ltrim($tokens[$i + 1][1], '\\');
                $alias = \T_AS === ($tokens[$i + 2][0] ?? null) ? $tokens[$i + 3][1] : substr($name, (int) strrpos('\\' . $name, '\\'));
                $aliases[$alias] = $name;
            }
        }

        return ['namespace' => $namespace, 'aliases' => $aliases];
    }

    /** @param array{namespace: string, aliases: array<string, string>} $uses */
    private function resolve(string $name, array $uses): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $first = explode('\\', $name, 2);
        if (isset($uses['aliases'][$first[0]])) {
            return $uses['aliases'][$first[0]] . (isset($first[1]) ? '\\' . $first[1] : '');
        }

        return '' === $uses['namespace'] ? $name : $uses['namespace'] . '\\' . $name;
    }

    /**
     * Les jetons du code, blancs et commentaires retirés : [id (0 pour un caractère), texte, ligne].
     *
     * @return list<array{0: int, 1: string, 2: int}>
     */
    private function significantTokens(string $code): array
    {
        $line = 1;
        $tokens = [];
        foreach (token_get_all($code) as $token) {
            [$id, $text] = \is_array($token) ? [$token[0], $token[1]] : [0, $token];
            if (\is_array($token)) {
                $line = $token[2];
            }
            if (!\in_array($id, [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                $tokens[] = [$id, $text, $line];
            }
            $line += substr_count($text, "\n");
        }

        return $tokens;
    }

    private function isExempted(string $relative): bool
    {
        foreach (array_keys(self::EXEMPTED) as $path) {
            if ($relative === $path || (str_ends_with($path, '/') && str_starts_with($relative, $path))) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $parameters */
    private function assertMethod(string $class, string $method, array $parameters): void
    {
        self::assertTrue(method_exists($class, $method), \sprintf('%s::%s existe (plan, §5, PR 3a)', $class, $method));
        $reflection = new ReflectionMethod($class, $method);
        self::assertTrue($reflection->isPublic(), \sprintf('%s::%s est publique', $class, $method));
        self::assertSame($parameters, array_map(static function (ReflectionParameter $parameter): string {
            $type = $parameter->getType();

            return $type instanceof ReflectionNamedType ? $type->getName() : (string) $type;
        }, $reflection->getParameters()), \sprintf('%s::%s(%s)', $class, $method, implode(', ', $parameters)));
        self::assertSame('array', (string) $reflection->getReturnType(), \sprintf('%s::%s(…): list', $class, $method));
    }

    private function sourceOf(string $relative): string
    {
        $path = self::SRC . '/' . $relative;
        self::assertFileExists($path, 'le fichier nommé existe : ' . $relative);

        return (string) file_get_contents($path);
    }
}
