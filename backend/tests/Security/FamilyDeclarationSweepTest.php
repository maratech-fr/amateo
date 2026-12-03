<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\CalendarEntry;
use App\Entity\CoachPlayerMembership;
use App\Entity\CoachWish;
use App\Entity\CoachWishCampaign;
use App\Entity\CoachWishMutualization;
use App\Entity\Constraint;
use App\Entity\ConstraintConflict;
use App\Entity\ImplicitRuleSetting;
use App\Entity\PeriodReminderLog;
use App\Entity\PlanTeam;
use App\Entity\PlanTeamLink;
use App\Entity\PlanVenue;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Entity\VenueOccupancy;
use App\Entity\VenueTrainingSlot;
use App\Enum\SchedulePlanType;
use App\Service\SeasonTransitionService;
use App\Structure\Family;
use App\Structure\FamilyCatalog;
use App\Structure\Level;
use App\Structure\OnDelete;
use App\Structure\RefersTo;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionProperty;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * NR BLOQUANT — axe tenant isolation (purges de saison et effacement RGPD) : « ce qui doit suivre un
 * objet se déclare une fois, et une famille non déclarée rougit ».
 *
 * Balayage des métadonnées Doctrine, jamais d'une liste écrite à la main :
 *  1. toute entité porte `#[Family]`, et le catalogue rend exactement l'ensemble des entités ;
 *  2. toute colonne `guid` hors `id`, `clubId`, `seasonId` porte au moins un `#[RefersTo]` ;
 *     `#[RefersTo]` ne se pose que sur une colonne `guid`, jamais sur ces trois-là, vise une famille
 *     déclarée, et porte sa raison quand il dit KEEP ou CUSTOM ; seule exception, nommée avec sa
 *     raison : une colonne qui désigne une table hors Doctrine (`NON_DOCTRINE_TARGETS`) ;
 *  3. aucun cycle entre références « la ligne meurt avec sa cible » (DELETE) — une auto-référence
 *     n'en est pas un : une famille s'efface en une seule requête, elle n'impose aucun ordre entre
 *     familles ; un cycle trouvé ici est un retour au fondateur (plan du lot 1, §12) ;
 *  4. le catalogue rend les références telles que déclarées, et range dans la purge de saison chaque
 *     enfant avant le parent dont il meurt.
 *
 * Angle jumeau, cité : `PurgeCompletenessTest` (toute entité tenant purgée ou exclue avec sa raison,
 * et la purge exécute ce que le catalogue dit) — ici la déclaration, là la couverture de la purge.
 */
#[Group('phase1')]
final class FamilyDeclarationSweepTest extends KernelTestCase
{
    /** Les trois colonnes que le niveau de la famille porte : jamais une référence. */
    private const array LEVEL_COLUMNS = ['id', 'clubId', 'seasonId'];

    /**
     * Colonnes `guid` qui désignent une table HORS Doctrine : aucune famille ne peut être leur cible.
     * Égalité stricte dans les deux sens : une ligne qui ne désigne plus une colonne `guid` sans
     * `#[RefersTo]` rougit.
     *
     * @var array<string, string> Classe::$champ => raison
     */
    private const array NON_DOCTRINE_TARGETS = [
        'App\Entity\ScheduledDeployment::$createdBy' => 'id d\'un super-admin : la table super_admin est tenue en DBAL, SuperAdmin n\'est pas une entité Doctrine',
    ];

    public function testEveryEntityDeclaresItsFamilyAndTheCatalogListsExactlyThem(): void
    {
        $entities = $this->entityClasses();

        $undeclared = array_values(array_filter(
            $entities,
            static fn (string $class): bool => [] === new ReflectionClass($class)->getAttributes(Family::class),
        ));
        self::assertSame([], $undeclared, \sprintf(
            "Ces entités ne déclarent pas leur famille (#[Family]) :\n  - %s\n"
            . 'Une famille non déclarée échappe aux purges qui liront la déclaration.',
            implode("\n  - ", $undeclared),
        ));

        $catalogued = $this->catalog()->all();
        sort($catalogued);
        self::assertSame($entities, $catalogued, 'FamilyCatalog::all() doit rendre exactement les entités Doctrine.');
    }

    public function testEveryReferenceColumnDeclaresWhatItPointsAt(): void
    {
        $entities = $this->entityClasses();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $missing = [];
        $misplaced = [];
        $unknownTarget = [];
        $withoutReason = [];
        $exemptionsInUse = [];
        foreach ($entities as $class) {
            $metadata = $em->getClassMetadata($class);
            foreach (new ReflectionClass($class)->getProperties() as $property) {
                $field = $property->getName();
                $isGuid = $metadata->hasField($field) && Types::GUID === $metadata->getTypeOfField($field);
                $declarations = $this->refersToOf($property);

                if ($isGuid && !\in_array($field, self::LEVEL_COLUMNS, true) && [] === $declarations) {
                    if (isset(self::NON_DOCTRINE_TARGETS[$class . '::$' . $field])) {
                        $exemptionsInUse[] = $class . '::$' . $field;
                    } else {
                        $missing[] = $class . '::$' . $field;
                    }
                }
                if ([] !== $declarations && (!$isGuid || \in_array($field, self::LEVEL_COLUMNS, true))) {
                    $misplaced[] = $class . '::$' . $field;
                }
                foreach ($declarations as $refersTo) {
                    if (!\in_array($refersTo->family, $entities, true)) {
                        $unknownTarget[] = $class . '::$' . $field . ' → ' . $refersTo->family;
                    }
                    if (\in_array($refersTo->onDelete, [OnDelete::KEEP, OnDelete::CUSTOM], true) && '' === trim((string) $refersTo->reason)) {
                        $withoutReason[] = $class . '::$' . $field;
                    }
                }
            }
        }

        self::assertSame([], $missing, \sprintf(
            "Ces colonnes guid désignent un autre objet sans le déclarer (#[RefersTo]) :\n  - %s",
            implode("\n  - ", $missing),
        ));
        $exemptions = array_keys(self::NON_DOCTRINE_TARGETS);
        sort($exemptions);
        sort($exemptionsInUse);
        self::assertSame($exemptions, $exemptionsInUse, 'NON_DOCTRINE_TARGETS ne nomme que des colonnes guid sans #[RefersTo], toutes encore présentes.');
        foreach (self::NON_DOCTRINE_TARGETS as $column => $reason) {
            self::assertNotSame('', trim($reason), 'Exemption sans raison : ' . $column);
        }
        self::assertSame([], $misplaced, \sprintf(
            "#[RefersTo] ne se pose que sur une colonne guid, jamais sur id, clubId ni seasonId :\n  - %s",
            implode("\n  - ", $misplaced),
        ));
        self::assertSame([], $unknownTarget, \sprintf(
            "Ces références visent une classe qui n'est pas une famille déclarée :\n  - %s",
            implode("\n  - ", $unknownTarget),
        ));
        self::assertSame([], $withoutReason, \sprintf(
            "Une référence KEEP ou CUSTOM porte sa raison :\n  - %s",
            implode("\n  - ", $withoutReason),
        ));
    }

    public function testNoCycleBetweenReferencesThatDieWithTheirTarget(): void
    {
        $cycle = $this->findDeleteCycle($this->deleteEdges());

        self::assertNull($cycle, \sprintf(
            "Cycle entre références « meurt avec » (DELETE) : %s\n"
            . 'Aucun ordre de purge n\'existe — retour au fondateur (plan du lot 1, §12).',
            implode(' → ', $cycle ?? []),
        ));
    }

    /** La garde du cycle trouve un cycle quand il y en a un, et ignore l'auto-référence. */
    public function testTheCycleFinderSeesACycleAndIgnoresASelfReference(): void
    {
        self::assertSame(['A', 'B', 'C', 'A'], $this->findDeleteCycle(['A' => ['B'], 'B' => ['C'], 'C' => ['A']]));
        self::assertNull($this->findDeleteCycle(['A' => ['A', 'B'], 'B' => ['C'], 'C' => []]));
    }

    public function testTheCatalogRendersTheDeclaredReferences(): void
    {
        $declared = [];
        foreach ($this->entityClasses() as $class) {
            foreach (new ReflectionClass($class)->getProperties() as $property) {
                foreach ($this->refersToOf($property) as $refersTo) {
                    $declared[$refersTo->family][] = ['class' => $class, 'field' => $property->getName(), 'onDelete' => $refersTo->onDelete];
                }
            }
        }

        $catalog = $this->catalog();
        foreach ($this->entityClasses() as $target) {
            $expected = $this->canonical($declared[$target] ?? []);
            self::assertSame($expected, $this->canonical($catalog->referencesTo($target)), \sprintf(
                'FamilyCatalog::referencesTo(%s) doit rendre exactement les #[RefersTo] qui la visent.',
                $target,
            ));
        }
    }

    public function testTheSeasonPurgeRemovesEachChildBeforeTheParentItDiesWith(): void
    {
        $order = array_flip($this->catalog()->purgedWithSeason());

        $inverted = [];
        foreach ($this->deleteEdges() as $child => $parents) {
            foreach ($parents as $parent) {
                if ($child !== $parent && isset($order[$child], $order[$parent]) && $order[$child] > $order[$parent]) {
                    $inverted[] = $child . ' après ' . $parent;
                }
            }
        }

        self::assertSame([], $inverted, \sprintf(
            "FamilyCatalog::purgedWithSeason() efface un parent avant l'enfant qui meurt avec lui :\n  - %s",
            implode("\n  - ", $inverted),
        ));
    }

    /**
     * `owner: true` décide de la boucle par laquelle une famille quitte la purge de saison (par la
     * saison de son propriétaire, avant lui) : les cinq propriétaires sont figés ici, nommément. En
     * ajouter, en retirer ou en déplacer un change ce qu'une purge efface, et se décide en changeant
     * cette liste. Remplace `FamilyCatalogMatchesPurgeListsTest::testPurgedViaOwnerIsThePurgeByTheParent`
     * (lot conception 1, PR 4b).
     */
    public function testTheFamiliesPurgedThroughTheirOwnerAreTheFiveKnown(): void
    {
        $expected = [
            CoachWish::class => ['calendarEntryId', CalendarEntry::class],
            CoachWishCampaign::class => ['calendarEntryId', CalendarEntry::class],
            CoachWishMutualization::class => ['calendarEntryId', CalendarEntry::class],
            ConstraintConflict::class => ['scheduleId', Schedule::class],
            PeriodReminderLog::class => ['calendarEntryId', CalendarEntry::class],
        ];
        $actual = $this->catalog()->purgedViaOwner();
        ksort($actual);

        self::assertSame($expected, $actual);
    }

    /**
     * Lot 4, PR 5 — « ce qu'un plan reçoit à sa naissance se déclare sur la famille » : toute famille de niveau plan
     * dit si `PlanBirth::copy` la recopie (`copiedAtPlanBirth`), une famille qui ne le dit pas rougit ici, et le
     * catalogue rend exactement les cinq familles copiées, figées nommément (grille, occupations, groupes et leurs
     * membres, règles de bien-être ; jamais les réservations, les lignes de composition posées par
     * `PlanComposition::ensureLines`, ni les versions). En ajouter ou en retirer une change ce que copie la naissance
     * d'un plan, et se décide en changeant cette liste. Angle jumeau, cité : `Integration/Plans/PlanBirthTest` (ce
     * que la copie écrit réellement).
     */
    public function testEveryPlanFamilyDeclaresWhetherItIsCopiedAtPlanBirth(): void
    {
        // Témoin : le contrôle voit une famille de niveau plan qui ne dit rien.
        self::assertSame(['Muette'], $this->planFamiliesSilentOnBirthCopy(['Muette' => new Family(Level::PLAN), 'Saison' => new Family(Level::SEASON)]));

        $declared = [];
        foreach ($this->entityClasses() as $class) {
            $attributes = new ReflectionClass($class)->getAttributes(Family::class);
            if ([] !== $attributes) {
                $declared[$class] = $attributes[0]->newInstance();
            }
        }
        $silent = $this->planFamiliesSilentOnBirthCopy($declared);
        self::assertSame([], $silent, \sprintf(
            "Ces familles de niveau plan ne disent pas si la naissance d'un plan les copie (#[Family(Level::PLAN, copiedAtPlanBirth: …)]) :\n  - %s",
            implode("\n  - ", $silent),
        ));

        $copied = $this->catalog()->copiedAtPlanBirth();
        sort($copied);
        self::assertSame([
            Constraint::class,
            ImplicitRuleSetting::class,
            SharedTrainingBlock::class,
            SharedTrainingBlockTeam::class,
            VenueOccupancy::class,
            VenueTrainingSlot::class,
        ], $copied, 'FamilyCatalog::copiedAtPlanBirth() rend les six familles que la naissance d\'un plan copie (bulle, PR 3b : les règles ; lot 11 : plus les passerelles).');
    }

    /**
     * Lot 5, PR 2 (ligne 5 du plan) — « ce qu'une version copie se déclare sur la famille » : toute famille de niveau
     * saison ou plan dit si elle est froide (`cold: Family::ALL` ou la liste de ses champs froids) ou libre
     * (`cold: []`) ; une famille qui ne dit rien rougit ici. Les familles du plan que le §3.1 du plan du lot 5 range
     * dans le froid (séances et participation, grille, réservations, règles de bien-être, groupes et leurs membres,
     * gymnases et règles d'une période) le sont, figées nommément ; les occupations, elles, sont libres. Angle jumeau,
     * cité : `Integration/Plans/PlanStatesTest` (ce que la copie d'une version porte réellement).
     *
     * Chantier « bulle », PR 3a (ligne 20 du plan) : les règles et les passerelles sont rangées dans leur plan — familles
     * froides de niveau plan, sans `structure` (le drapeau ne dit rien hors du niveau saison), et la naissance d'un plan ne
     * les copie pas encore (la liste de `testEveryPlanFamilyDeclaresWhetherItIsCopiedAtPlanBirth` ne bouge pas).
     */
    public function testEverySeasonAndPlanFamilyDeclaresWhetherItIsColdOrFree(): void
    {
        // Témoin : le contrôle voit une famille de niveau saison ou plan qui ne dit rien, et ignore les autres niveaux.
        self::assertSame(['Muette plan', 'Muette saison'], $this->familiesSilentOn('cold', [
            'Muette plan' => new Family(Level::PLAN),
            'Muette saison' => new Family(Level::SEASON),
            'Version' => new Family(Level::VERSION),
            'Club' => new Family(Level::CLUB),
            'Libre' => new Family(Level::PLAN, cold: []),
        ]));

        $silent = $this->familiesSilentOn('cold', $this->declaredFamilies());
        self::assertSame([], $silent, \sprintf(
            "Ces familles de niveau saison ou plan ne disent pas si elles sont froides ou libres (#[Family(…, cold: …)]) :\n  - %s",
            implode("\n  - ", $silent),
        ));

        $coldPlanFamilies = [];
        foreach ($this->declaredFamilies() as $class => $family) {
            if (Level::PLAN === $family->level && [] !== $family->cold && null !== $family->cold) {
                $coldPlanFamilies[] = $class;
            }
        }
        sort($coldPlanFamilies);
        self::assertSame([
            Constraint::class,
            ImplicitRuleSetting::class,
            PlanTeam::class,
            PlanTeamLink::class,
            PlanVenue::class,
            Reservation::class,
            SharedTrainingBlock::class,
            SharedTrainingBlockTeam::class,
            VenueTrainingSlot::class,
        ], $coldPlanFamilies, 'les familles froides du plan sont celles du §3.1, plus les règles rangées dans leur plan et la case de passerelle de chaque plan (lot 11) ; les occupations et les lignes de règle de l\'ancienne forme (bulle, PR 3b) sont libres, les versions ne se copient pas elles-mêmes');
    }

    /**
     * Lot 12, PR 2 (ligne 16 du plan) — « la copie ne porte plus de structure » : exactement quatre familles déclarent la
     * structure que le solveur lit (`#[Family(structure: …)]`), toutes de niveau saison et libres (`cold: []`) ; aucune
     * n'entre dans le froid d'un plan, de saison ou de période (la copie d'une version ne la porte plus) ; le catalogue
     * rend leurs champs déclarés, et les seules lignes de coach principal pour `TeamCoach` ; une famille qui n'en déclare
     * pas rend `null`. Ce que le listener de la marque lit : `Integration/Plans/StructureChangeMarkTest`.
     */
    public function testExactlyFourSeasonFamiliesDeclareTheStructureAndNoCopyCarriesIt(): void
    {
        $structure = [Team::class, Venue::class, TeamCoach::class, CoachPlayerMembership::class];
        $declaring = [];
        foreach ($this->declaredFamilies() as $class => $family) {
            if (null !== $family->structure) {
                $declaring[] = $class;
                self::assertSame(Level::SEASON, $family->level, $class . ' : la structure se déclare au niveau saison');
                self::assertSame([], $family->cold, $class . ' : une famille de structure est libre, sa copie ne la porte plus');
            }
        }
        sort($declaring);
        $expected = $structure;
        sort($expected);
        self::assertSame($expected, $declaring, 'les familles de structure sont les quatre que le solveur lit');

        $catalog = $this->catalog();
        foreach ([SchedulePlanType::SEASON, SchedulePlanType::CLOSURE, SchedulePlanType::HOLIDAY] as $type) {
            self::assertSame([], array_values(array_intersect($structure, $catalog->coldOf($type))), 'aucune famille de structure dans le froid d\'un plan ' . $type->value);
        }

        self::assertSame(['fields' => ['sportCategoryId', 'priorityTierId', 'level', 'gender'], 'rows' => []], $catalog->structureOf(Team::class), 'l\'équipe : catégorie, rang, niveau, genre');
        self::assertSame(['fields' => ['canSplit'], 'rows' => []], $catalog->structureOf(Venue::class), 'le gymnase : divisible');
        self::assertSame(['fields' => ['teamId', 'coachId', 'role'], 'rows' => ['role' => 'MAIN']], $catalog->structureOf(TeamCoach::class), 'le coach : les seules lignes de coach principal');
        self::assertNotNull($catalog->structureOf(CoachPlayerMembership::class), 'le coach-joueur déclare sa structure');
        self::assertNull($catalog->structureOf(Constraint::class), 'une règle n\'est pas une structure');
    }

    /**
     * Lot 5, PR 2 (ligne 5 du plan) — « ce que la saison suivante reprend se déclare sur la famille » : toute famille de
     * niveau saison ou plan dit si « Préparer la saison suivante » la reprend (`copiedToNextSeason`) ; une famille qui
     * ne le dit pas rougit ici. La reprise elle-même, lue sur ce catalogue, est la PR 7 du lot.
     */
    public function testEverySeasonAndPlanFamilyDeclaresWhetherTheNextSeasonTakesItOver(): void
    {
        // Témoin : le contrôle voit une famille de niveau saison ou plan qui ne dit rien, et ignore les autres niveaux.
        self::assertSame(['Muette'], $this->familiesSilentOn('copiedToNextSeason', [
            'Muette' => new Family(Level::SEASON, cold: []),
            'Dite' => new Family(Level::PLAN, cold: [], copiedToNextSeason: false),
            'Version' => new Family(Level::VERSION),
        ]));

        $silent = $this->familiesSilentOn('copiedToNextSeason', $this->declaredFamilies());
        self::assertSame([], $silent, \sprintf(
            "Ces familles de niveau saison ou plan ne disent pas si la saison suivante les reprend (#[Family(…, copiedToNextSeason: …)]) :\n  - %s",
            implode("\n  - ", $silent),
        ));
    }

    /**
     * Lot 5, PR 7 (ligne 52 du plan) — « une famille que la saison suivante reprend a sa routine de reprise » : chaque
     * famille déclarée `copiedToNextSeason: true` a une routine nommée dans `SeasonTransitionService::ROUTINES` (famille
     * => méthode du service), et aucune routine ne reprend une famille déclarée `false`. Une famille déclarée reprise sans
     * routine rougit ici, au lieu de ne jamais suivre la saison. Angle jumeau, cité :
     * `preparer-la-saison-suivante-reprend-la-structure.feature` (ce que la reprise écrit réellement).
     */
    public function testEveryFamilyTheNextSeasonTakesOverHasItsRoutine(): void
    {
        // Témoin : le contrôle voit une famille reprise sans routine, une routine sans famille reprise, une routine
        // nommée qui n'existe pas.
        self::assertSame(
            ['sans routine : Sans', 'reprise non déclarée : Routine seule', 'routine absente du service : Fantôme::nothing'],
            $this->routineGaps(['Sans', 'Fantôme'], ['Routine seule' => 'catalog', 'Fantôme' => 'nothing'], self::class),
        );

        $routines = \defined(SeasonTransitionService::class . '::ROUTINES') ? \constant(SeasonTransitionService::class . '::ROUTINES') : null;
        self::assertIsArray($routines, 'SeasonTransitionService::ROUTINES nomme la routine de reprise de chaque famille (famille => méthode)');

        $gaps = $this->routineGaps($this->catalog()->copiedToNextSeason(), $routines, SeasonTransitionService::class);
        self::assertSame([], $gaps, \sprintf(
            "La reprise de la saison suivante ne suit pas la déclaration des familles (#[Family(…, copiedToNextSeason: …)]) :\n  - %s",
            implode("\n  - ", $gaps),
        ));
    }

    public function testAnUndeclaredClassIsRefusedLoudly(): void
    {
        // Le catalogue d'abord : une erreur du conteneur est aussi une LogicException.
        $catalog = $this->catalog();
        $this->expectException(LogicException::class);

        $catalog->of(stdClass::class);
    }

    /**
     * Le premier cycle trouvé (chemin fermé), ou null. Les auto-références sont ignorées.
     *
     * @param array<string, list<string>> $edges enfant => parents dont il meurt
     *
     * @return list<string>|null
     */
    private function findDeleteCycle(array $edges): ?array
    {
        $state = [];
        $path = [];

        $visit = static function (string $node) use (&$visit, &$state, &$path, $edges): ?array {
            $state[$node] = 'open';
            $path[] = $node;
            foreach ($edges[$node] ?? [] as $next) {
                if ($next === $node) {
                    continue;
                }
                if ('open' === ($state[$next] ?? null)) {
                    return [...\array_slice($path, (int) array_search($next, $path, true)), $next];
                }
                if (!isset($state[$next])) {
                    $found = $visit($next);
                    if (null !== $found) {
                        return $found;
                    }
                }
            }
            array_pop($path);
            $state[$node] = 'done';

            return null;
        };

        $nodes = array_keys($edges);
        sort($nodes);
        foreach ($nodes as $node) {
            if (!isset($state[$node])) {
                $found = $visit($node);
                if (null !== $found) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Les familles de niveau plan dont la déclaration ne dit pas si la naissance d'un plan les copie.
     *
     * @param array<string, Family> $families
     *
     * @return list<string>
     */
    private function planFamiliesSilentOnBirthCopy(array $families): array
    {
        $silent = [];
        foreach ($families as $class => $family) {
            if (Level::PLAN === $family->level && null === $family->copiedAtPlanBirth) {
                $silent[] = $class;
            }
        }

        return $silent;
    }

    /**
     * Les familles de niveau saison ou plan dont la déclaration laisse le paramètre donné à null.
     *
     * @param 'cold'|'copiedToNextSeason' $parameter
     * @param array<string, Family>       $families
     *
     * @return list<string>
     */
    private function familiesSilentOn(string $parameter, array $families): array
    {
        $silent = [];
        foreach ($families as $class => $family) {
            if (\in_array($family->level, [Level::SEASON, Level::PLAN], true) && null === $family->{$parameter}) {
                $silent[] = $class;
            }
        }
        sort($silent);

        return $silent;
    }

    /**
     * Les écarts entre les familles déclarées reprises et les routines : reprise sans routine, routine d'une famille non
     * déclarée reprise, routine qui ne nomme pas une méthode du service.
     *
     * @param list<string> $takenOver familles déclarées `copiedToNextSeason: true`
     * @param array<mixed> $routines  famille => nom de méthode
     * @param class-string $service   la classe qui porte les routines
     *
     * @return list<string>
     */
    private function routineGaps(array $takenOver, array $routines, string $service): array
    {
        $gaps = [];
        foreach ($takenOver as $family) {
            if (!\array_key_exists($family, $routines)) {
                $gaps[] = 'sans routine : ' . $family;
            }
        }
        foreach (array_keys($routines) as $family) {
            if (!\in_array($family, $takenOver, true)) {
                $gaps[] = 'reprise non déclarée : ' . $family;
            }
        }
        foreach ($routines as $family => $method) {
            if (!\is_string($method) || !method_exists($service, $method)) {
                $gaps[] = \sprintf('routine absente du service : %s::%s', $family, \is_string($method) ? $method : get_debug_type($method));
            }
        }

        return $gaps;
    }

    /** @return array<class-string, Family> la déclaration de chaque entité Doctrine qui en porte une */
    private function declaredFamilies(): array
    {
        $declared = [];
        foreach ($this->entityClasses() as $class) {
            $attributes = new ReflectionClass($class)->getAttributes(Family::class);
            if ([] !== $attributes) {
                $declared[$class] = $attributes[0]->newInstance();
            }
        }

        return $declared;
    }

    /** @return array<string, list<string>> enfant => familles dont il meurt (DELETE) */
    private function deleteEdges(): array
    {
        $edges = [];
        foreach ($this->entityClasses() as $class) {
            $edges[$class] = [];
            foreach (new ReflectionClass($class)->getProperties() as $property) {
                foreach ($this->refersToOf($property) as $refersTo) {
                    if (OnDelete::DELETE === $refersTo->onDelete) {
                        $edges[$class][] = $refersTo->family;
                    }
                }
            }
        }

        return $edges;
    }

    /** @return list<RefersTo> */
    private function refersToOf(ReflectionProperty $property): array
    {
        return array_map(
            static fn (ReflectionAttribute $attribute): RefersTo => $attribute->newInstance(),
            $property->getAttributes(RefersTo::class),
        );
    }

    /**
     * @param list<array{class: string, field: string, onDelete: OnDelete}> $references
     *
     * @return list<string>
     */
    private function canonical(array $references): array
    {
        $lines = array_map(
            static fn (array $reference): string => $reference['class'] . '::$' . $reference['field'] . ' ' . $reference['onDelete']->name,
            $references,
        );
        sort($lines);

        return $lines;
    }

    /** @return list<class-string> les entités Doctrine, triées */
    private function entityClasses(): array
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $classes = [];
        foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if (!$metadata->isMappedSuperclass && !$metadata->isEmbeddedClass) {
                $classes[] = $metadata->getName();
            }
        }
        sort($classes);
        self::assertNotEmpty($classes, 'Aucune entité Doctrine trouvée.');

        return $classes;
    }

    private function catalog(): FamilyCatalog
    {
        self::bootKernel();

        return self::getContainer()->get(FamilyCatalog::class);
    }
}
