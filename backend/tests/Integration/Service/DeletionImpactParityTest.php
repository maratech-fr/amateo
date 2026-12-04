<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Deletion\CascadePlan;
use App\Deletion\CascadeStep;
use App\Deletion\ClearFieldStep;
use App\Deletion\DeleteByFieldStep;
use App\Deletion\DeletionImpactCounter;
use App\Deletion\ScopedConstraintStep;
use App\Deletion\SharedTrainingBlockPruneStep;
use App\Deletion\TeamEngagementStep;
use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\Coach;
use App\Entity\CoachWish;
use App\Entity\Constraint;
use App\Entity\Fixture;
use App\Entity\MatchConstraint;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\SchedulePlan;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\TeamLink;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\CompetitionSource;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\FixtureHomeAway;
use App\Enum\FixtureStatus;
use App\Enum\FixtureUnplacedReason;
use App\Enum\LockLevel;
use App\Enum\RuleIntensity;
use App\Enum\SchedulePlanType;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Enum\TeamLinkType;
use App\Matches\CompetitionRegistry;
use App\Plans\PlanBirth;
use App\Plans\PlanComposition;
use App\Service\EntityCascadeDeleter;
use App\Service\FixtureVenueLossMarker;
use App\Service\OrphanedFixtureFinder;
use App\Service\SchedulePlanProvisioner;
use App\Structure\FamilyCatalog;
use App\Structure\OnDelete;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\ComposesPlanTeamsTrait;
use App\Tests\ComposesPlanVenuesTrait;
use App\Tests\CreatesCompetitionsTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\RealForeignKeysTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\StagesFixturesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * NR BLOQUANT — CE QU'ON ANNONCE == CE QU'ON DÉTRUIT (axes §7.1 : planning lifecycle,
 * périmètre engagé).
 *
 * P3-16. Avant ce lot, la modale de suppression comptait **côté front, depuis le cache
 * react-query** : elle annonçait 2 familles quand supprimer un gymnase en emportait 7 et en
 * dépointait 3 — dont les séances de TOUS les plannings (celui en vigueur compris) et la
 * salle de matchs déjà déclarés à la fédération (DOC-2). Le gestionnaire confirmait une
 * destruction qu'on ne lui avait jamais montrée.
 *
 * L'invariant gardé ici est la **maison unique** : `CascadePlan` est la seule liste, exécutée
 * par `EntityCascadeDeleter` et comptée par `DeletionImpactCounter`. Trois verrous :
 *
 *   1. **aucune étape muette par accident** — toute étape sans libellé doit figurer dans la
 *      liste FERMÉE ci-dessous, nommément. Ajouter une destruction sans son annonce rougit ;
 *      donner un libellé à une étape déclarée muette rougit aussi (falsifié dans les deux sens) ;
 *   2. **aucune destruction hors du plan** — les trois purges ne contiennent aucun DQL en
 *      propre : elles délèguent. Sans ce verrou, on pourrait re-glisser un `delete()` dans
 *      `EntityCascadeDeleter` et rouvrir exactement la dérive qu'on vient de fermer ;
 *   3. **l'annoncé se vérifie en base** — sur un gymnase réel, chaque ligne annoncée
 *      correspond à ce qui disparaît vraiment, et ce qui SURVIT (le match, dépointé) survit.
 */
#[Group('phase1')]
#[Group('integration')]
final class DeletionImpactParityTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use ComposesPlanTeamsTrait;
    use ComposesPlanVenuesTrait;
    use CreatesCompetitionsTrait;
    use CreatesPeopleAndPlacesTrait;
    use CreatesReferencedStructureTrait;
    use RealForeignKeysTrait;
    use StagesFixturesTrait;
    use TenantGucTrait;

    /**
     * Les étapes délibérément SILENCIEUSES, par leur classe d'entité et leur champ.
     *
     * Un diagnostic est un constat du solveur sur une génération passée : il ne survit pas à
     * son sujet, et l'annoncer n'aiderait personne à décider — c'est du bruit dans une modale
     * qui doit se lire en trois secondes. Toute autre étape muette est un OUBLI.
     */
    private const SILENT_STEPS = ['ScheduleDiagnostic.teamId', 'ScheduleDiagnostic.venueId', 'ScheduleDiagnostic.coachId', 'CoachWishStaffLineStep.?', 'CoachWishCampaignTeamStep.?', 'TeamFixtureCorrectionStep.?'];

    private EntityManagerInterface $em;

    /**
     * Les plannings annoncés, pour chaque objet de structure : clé du plan → [séances, autres lignes, terminé] ; et la
     * version de février d'où se comptent ses séances (chargée, ou, sans pointeur ni version chargée, la plus récente
     * des versions terminées).
     *
     * @return iterable<string, array{string, array<string, array{int, int, bool}>, string}>
     */
    public static function structureObjects(): iterable
    {
        // Février porte en plus une réservation de l'équipe au gymnase : une ligne de plus pour l'une et l'autre.
        yield 'équipe' => ['team', ['season' => [2, 1, false], 'christmas' => [1, 1, true], 'february' => [1, 2, false]], 'loaded'];
        // Lot 6, PR 4 : le gymnase a désormais sa participation cochée au planning de saison, comptée dans ses lignes comme
        // celle de l'équipe ; seule, elle ne touche toujours aucun planning (Pâques, où il n'est que décoché, n'y est pas).
        yield 'gymnase' => ['venue', ['season' => [2, 1, false], 'christmas' => [1, 1, true], 'february' => [1, 2, false]], 'loaded'];
        yield 'coach' => ['coach', ['season' => [2, 0, false], 'christmas' => [1, 0, true], 'february' => [1, 0, false]], 'loaded'];
        // Février sans version pointée ni chargée : une version terminée ancienne (2 séances), une plus récente (1) — la récente compte.
        yield 'équipe, février sans version chargée' => ['team', ['season' => [2, 1, false], 'christmas' => [1, 1, true], 'february' => [1, 2, false]], 'latest'];
    }

    public function testEveryDestructionIsAnnounced(): void
    {
        $silent = [];
        foreach (['team' => CascadePlan::forTeam(), 'venue' => CascadePlan::forVenue(), 'coach' => CascadePlan::forCoach(), 'slot' => CascadePlan::forSlot()] as $kind => $steps) {
            self::assertNotSame([], $steps, "le plan « {$kind} » ne peut pas être vide");
            foreach ($steps as $step) {
                if (null === $step->label()) {
                    $silent[] = $this->describe($step);
                }
            }
        }

        sort($silent);
        $expected = self::SILENT_STEPS;
        sort($expected);
        // Égalité STRICTE : une étape muette non listée est un oubli d'annonce ; une étape
        // listée qui a gagné un libellé doit sortir de la liste. Les deux sens rougissent.
        self::assertSame($expected, $silent, 'toute étape sans libellé doit être déclarée muette nommément');
    }

    /**
     * Lot conception 1, PR 4b — toute colonne déclarée (`#[RefersTo]`) vers une équipe, un gymnase,
     * un coach ou un créneau est traitée à la suppression de sa cible du geste qu'elle déclare :
     * une étape de `CascadePlan` l'efface (DELETE) ou la vide (CLEAR), ou une clé étrangère réelle
     * `ON DELETE CASCADE` l'efface ; sinon elle se déclare conservée (KEEP) ou traitée ailleurs
     * (CUSTOM), avec sa raison (`FamilyDeclarationSweepTest` exige la raison). Une colonne neuve vers
     * l'une de ces quatre familles sans son étape rougit : elle pendrait sur un objet supprimé.
     */
    public function testEveryColumnPointingAtATeamVenueCoachOrSlotIsHandledByThePlan(): void
    {
        $catalog = self::getContainer()->get(FamilyCatalog::class);
        $cascades = [];
        foreach ($this->realForeignKeys() as $key) {
            if ('c' === $key['onDelete']) {
                $cascades[$key['child'] . '.' . $key['column'] . '→' . $key['parent']] = true;
            }
        }

        $plans = [Team::class => CascadePlan::forTeam(), Venue::class => CascadePlan::forVenue(), Coach::class => CascadePlan::forCoach(), VenueTrainingSlot::class => CascadePlan::forSlot()];
        $checked = [];
        $unhandled = [];
        foreach ($plans as $target => $steps) {
            $handled = [];
            foreach ($steps as $step) {
                $handled += $this->columnsHandledBy($step);
            }
            foreach ($catalog->referencesTo($target) as $reference) {
                if (\in_array($reference['onDelete'], [OnDelete::KEEP, OnDelete::CUSTOM], true)) {
                    continue;
                }
                $column = $this->shortName($reference['class']) . '.' . $reference['field'];
                $checked[$this->shortName($target)][] = $column;
                if (($handled[$column] ?? null) === $reference['onDelete']) {
                    continue;
                }
                $metadata = $this->em->getClassMetadata($reference['class']);
                $foreignKey = $metadata->getTableName() . '.' . $metadata->getColumnName($reference['field']) . '→' . $this->em->getClassMetadata($target)->getTableName();
                if (OnDelete::DELETE === $reference['onDelete'] && isset($cascades[$foreignKey])) {
                    continue;
                }
                $unhandled[] = \sprintf('%s → %s (%s)', $column, $this->shortName($target), $reference['onDelete']->name);
            }
        }

        // Témoins positifs : sans colonne vers ces familles, l'assertion serait vide.
        self::assertNotEmpty($checked['Team'] ?? [], 'aucune colonne ne désigne une équipe : le test ne prouverait rien');
        self::assertNotEmpty($checked['Venue'] ?? [], 'aucune colonne ne désigne un gymnase');
        self::assertNotEmpty($checked['Coach'] ?? [], 'aucune colonne ne désigne un coach');
        self::assertSame([], $unhandled, \sprintf(
            "Ces colonnes désignent un objet supprimable sans que sa suppression les traite comme elles le déclarent :\n  - %s\n"
            . 'Issue : une étape de CascadePlan (annoncée), ou #[RefersTo(…, OnDelete::KEEP|CUSTOM, raison)].',
            implode("\n  - ", $unhandled),
        ));
    }

    public function testNoDestructionEscapesThePlan(): void
    {
        $source = file_get_contents(new ReflectionClass(EntityCascadeDeleter::class)->getFileName() ?: '');
        self::assertIsString($source);

        foreach (['purgeChildrenOfTeam', 'purgeChildrenOfVenue', 'purgeChildrenOfCoach', 'purgeChildrenOfSlot'] as $method) {
            $body = $this->methodBody($source, $method);
            self::assertStringContainsString('CascadePlan::', $body, "{$method} doit déléguer au plan");
            // Le DQL en propre est précisément ce qui rouvrirait la dérive : une destruction
            // que le compteur ne voit pas.
            self::assertStringNotContainsString('createQueryBuilder', $body, "{$method} ne doit contenir aucun DQL propre — tout passe par le plan");
        }
    }

    /**
     * Lot 9, PR 6 (ligne 44 du plan) : le gymnase imposé n'a plus qu'un porteur, la règle « impose ce gymnase » —
     * supprimer un gymnase ne vide plus aucun champ d'équipe et n'annonce plus « équipe qui perdra son gymnase
     * imposé » ; la règle qui le nomme part, annoncée
     * ({@see self::testDeletingAVenueAnnouncesAndDeletesTheConstraintsThatNameIt}).
     */
    public function testDeletingAVenueTouchesNoTeamField(): void
    {
        $teamColumns = [];
        $labels = [];
        foreach (CascadePlan::forVenue() as $step) {
            foreach (array_keys($this->columnsHandledBy($step)) as $column) {
                if (str_starts_with($column, 'Team.')) {
                    $teamColumns[] = $column;
                }
            }
            $labels[] = $step->label()?->key;
        }

        self::assertContains('venue_config_constraint', $labels, 'témoin : la lecture des étapes voit l\'annonce de la règle qui nomme le gymnase');
        self::assertSame([], $teamColumns, 'aucune étape de la suppression d\'un gymnase ne touche un champ d\'équipe');
        self::assertNotContains('venue_forced_team', $labels, 'la suppression d\'un gymnase n\'annonce plus d\'équipe qui perd son gymnase imposé');
    }

    public function testTheAnnouncedImpactMatchesWhatTheDeleteActuallyDoes(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Matéo');
        $other = $this->venue($club, $season, 'Debarros');
        $team = $this->team($club, $season);
        $schedule = $this->schedule($club, $season);

        $this->em->persist((new VenueTrainingSlot)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setVenueId($venue->getId())->setDayOfWeek(1)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)->setCapacity(1));
        $this->em->persist((new Reservation)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek(1)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        $this->em->persist((new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScheduleId($schedule->getId())->setTeamId($team->getId())->setVenueId($venue->getId())
            ->setDayOfWeek(1)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        // PR4 « fermetures à la source » — ce gymnase ne porte AUCUN match : il reste
        // supprimable, et la parité annoncé==détruit se mesure sur ses enfants destructibles.
        // Le cas « gymnase AVEC match » (désormais REFUSÉ, jamais détruit) vit dans
        // {@see self::testAVenueCarryingAMatchIsBlockedAndValidationStaysTheOnlyUnplacer}.
        // Un créneau du même club dans un AUTRE gymnase : il ne doit ni être compté ni partir.
        $this->em->persist((new VenueTrainingSlot)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setVenueId($other->getId())->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('19:00'))->setDurationMinutes(90)->setCapacity(1));
        $this->em->flush();

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forVenue($venue);
        $announced = [];
        foreach ($impact->lines as $line) {
            $announced[$line['key']] = $line['count'];
        }

        self::assertSame(1, $announced['venue_slot'] ?? 0, 'le créneau de disponibilité est annoncé');
        self::assertSame(1, $announced['venue_reservation'] ?? 0, 'la réservation est annoncée');
        self::assertSame(1, $announced['venue_slot_template'] ?? 0, 'la séance placée est annoncée');
        self::assertFalse($impact->blocked, 'un gymnase SANS match ne se refuse pas : sa cascade passe');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfVenue($venue);
        $this->em->flush();
        $this->em->clear();

        // Ce qui était annoncé a bien disparu…
        self::assertSame(0, $this->countBy(VenueTrainingSlot::class, 'venueId', $venue->getId()));
        self::assertSame(0, $this->countBy(Reservation::class, 'venueId', $venue->getId()));
        self::assertSame(0, $this->countBy(ScheduleSlotTemplate::class, 'venueId', $venue->getId()));
        // La frontière du gymnase tient : l'autre salle est intacte.
        self::assertSame(1, $this->countBy(VenueTrainingSlot::class, 'venueId', $other->getId()));
    }

    public function testASlotAnnouncesItsPinsAndNeverCrossesItsOwnLayer(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Matéo');
        $team = $this->team($club, $season);
        $schedule = $this->schedule($club, $season);
        $at = new DateTimeImmutable('18:00');

        $slot = (new VenueTrainingSlot)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setVenueId($venue->getId())->setDayOfWeek(1)->setStartTime($at)->setDurationMinutes(90)->setCapacity(1);
        $this->ensureReferencedStructureOf($slot);
        $this->em->persist($slot);
        // Les DEUX faces d'un même épinglage : la réservation ET le verrou HARD qu'elle a
        // matérialisé. C'est le second que l'écran n'annonçait pas.
        $this->em->persist((new Reservation)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek(1)->setStartTime($at)->setDurationMinutes(90));
        $this->em->persist((new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScheduleId($schedule->getId())->setTeamId($team->getId())->setVenueId($venue->getId())
            ->setDayOfWeek(1)->setStartTime($at)->setDurationMinutes(90)->setLockLevel(LockLevel::HARD));
        // Un placement que le SOLVEUR a choisi à la MÊME case, pour une AUTRE équipe (case
        // mutualisée, état réel) : c'est un RÉSULTAT, il appartient à sa version — ni annoncé,
        // ni détruit. Équipe distincte parce que (schedule, team, venue, jour, heure) est
        // désormais unique : un HARD et un NONE de la MÊME équipe à la MÊME case est un état
        // que l'import ne produit jamais (ScheduleResultImporter identifie un placement par
        // team:venue:jour:heure et préserve le HARD existant sans en créer un second). La
        // cascade raisonne par case + hardOnly (SlotPinStep), donc le NONE survit par son
        // lockLevel, pas par son équipe — la discrimination HARD vs non-HARD reste testée à la
        // case visée.
        $solverPick = (new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScheduleId($schedule->getId())->setTeamId('44444444-4444-4444-8444-444444444444')->setVenueId($venue->getId())
            ->setDayOfWeek(1)->setStartTime($at)->setDurationMinutes(90)->setLockLevel(LockLevel::NONE);
        $this->ensureReferencedStructureOf($solverPick);
        $this->em->persist($solverPick);
        // Une réservation d'une PÉRIODE au même triplet : le socle ne doit JAMAIS l'emporter
        // (invariant fondateur n°1 — une période ne modifie pas le planning principal, et
        // réciproquement).
        $periodPlan = (new SchedulePlan)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setType(SchedulePlanType::CLOSURE)->setName('Reprise')
            ->setStartDate(new DateTimeImmutable('2026-02-16'))->setEndDate(new DateTimeImmutable('2026-02-28'));
        $this->ensureReferencedStructureOf($periodPlan);
        $this->em->persist($periodPlan);
        $this->em->flush();
        $periodReservation = (new Reservation)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek(1)->setStartTime($at)->setDurationMinutes(90)
            ->setSchedulePlanId($periodPlan->getId());
        $this->ensureReferencedStructureOf($periodReservation);
        $this->em->persist($periodReservation);
        $this->em->flush();

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forSlot($slot);
        $announced = [];
        foreach ($impact->lines as $line) {
            $announced[$line['key']] = $line['count'];
        }

        self::assertSame(1, $announced['slot_reservation'] ?? 0, 'la réservation de SA couche est annoncée, pas celle de la période');
        self::assertSame(1, $announced['slot_hard_lock'] ?? 0, 'le verrou HARD est annoncé — c’est ce que l’écran taisait');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfSlot($slot);
        $this->em->flush();
        $this->em->clear();

        // L'annoncé a disparu…
        self::assertSame(0, $this->countBaseReservations($venue->getId()), 'la réservation de SOCLE est partie');
        self::assertSame(0, $this->countHardLocks($venue->getId()));
        // …et rien d'autre : le placement du solveur et la réservation de la PÉRIODE survivent.
        self::assertNotNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($solverPick->getId()), 'un placement SOFT/NONE est un résultat, jamais un épinglage');
        self::assertNotNull($this->em->getRepository(Reservation::class)->find($periodReservation->getId()), 'la réservation d’une PÉRIODE ne part pas avec un créneau de saison');
    }

    /**
     * Lot 6, Restes A3b (A3-5) : un créneau qui porte une séance verrouillée s'annonce fort et nomme cette séance une
     * seule fois (« U13 F1, mardi 18:00 »), même quand elle est posée dans deux versions du plan ; la cascade la retire
     * de TOUTES les versions, celle en vigueur comprise — ce que l'annonce a nommé est exactement ce qui part. Le jeton
     * que la confirmation doit rendre est servi. Jumeau au niveau du scénario : `supprimer-emporte-ce-qui-en-depend.feature`
     * (« Supprimer un créneau qui porte une séance verrouillée se confirme »).
     */
    public function testASlotThatCarriesALockedSessionAnnouncesItOnceAndTheCascadeTakesItFromEveryVersion(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Matéo');
        $team = $this->team($club, $season);
        $inForce = $this->schedule($club, $season);
        $this->choosePlanVersion($inForce);
        $working = $this->schedule($club, $season)->setName('V2');
        $at = new DateTimeImmutable('18:00');

        $slot = (new VenueTrainingSlot)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setVenueId($venue->getId())->setDayOfWeek(2)->setStartTime($at)->setDurationMinutes(90)->setCapacity(1);
        $this->ensureReferencedStructureOf($slot);
        $this->em->persist($slot);
        $this->em->persist((new Reservation)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek(2)->setStartTime($at)->setDurationMinutes(90));
        foreach ([$inForce, $working] as $version) {
            $this->em->persist((new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($season->getId())
                ->setScheduleId($version->getId())->setTeamId($team->getId())->setVenueId($venue->getId())
                ->setDayOfWeek(2)->setStartTime($at)->setDurationMinutes(90)->setLockLevel(LockLevel::HARD));
        }
        $this->em->flush();

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forSlot($slot)->toArray();

        self::assertSame(
            [['teamName' => 'U13 F1', 'dayOfWeek' => 2, 'startTime' => '18:00']],
            $impact['lockedSessions'] ?? null,
            'la séance verrouillée est nommée une seule fois, quel que soit le nombre de versions qui la portent',
        );
        self::assertTrue($impact['strong'] ?? null, 'un créneau qui porte une séance verrouillée se supprime en confirmant');
        self::assertNotSame('', $impact['confirmToken'] ?? '', 'le jeton à rendre est servi avec l\'annonce');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfSlot($slot);
        $this->em->flush();
        $this->em->clear();

        self::assertSame(0, $this->countHardLocks($venue->getId()), 'la séance verrouillée a quitté toutes les versions, celle en vigueur comprise');
        self::assertSame(0, $this->countBaseReservations($venue->getId()), 'la réservation annoncée est partie aussi');
    }

    /**
     * P2-51 — la cascade d'une ÉQUIPE membre de BLOCS, EXÉCUTÉE en base : supprimer une équipe TUE
     * le bloc entier (décision fondateur, D12), pas seulement sa ligne. L'annonce dit TOUT ce qui
     * tombe et RIEN de plus : `team_shared_block` = les blocs où elle FIGURE (pas les autres) →
     * tous détruits, avec toutes leurs lignes (survivants compris) ; un bloc sans elle ne bouge pas.
     */
    /**
     * Lot 4, PR 3a (ligne 22 du plan) : la fenêtre de suppression d'une équipe n'annonce que ses réglages de période qui
     * diffèrent du socle — écartée des vacances, oui ; laissée comme le socle dans la fermeture, non — et la suppression
     * emporte toutes ses lignes, celle du socle comprise, sans toucher celles d'une autre équipe.
     */
    public function testDeletingATeamAnnouncesOnlyThePeriodSettingsThatDifferFromTheSocleAndDeletesEveryLine(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Matéo');
        $doomed = $this->team($club, $season);
        $other = $this->team($club, $season);
        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);
        $plans = [];
        foreach ([[CalendarEntryPeriodType::HOLIDAY, '2025-12-22', '2025-12-28'], [CalendarEntryPeriodType::CLOSURE, '2025-11-03', '2025-11-09']] as [$type, $start, $end]) {
            $entry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($season->getId())->setKind(CalendarEntryKind::PERIOD)
                ->setPeriodType($type)->setTitle($type->value)->setStartDate(new DateTimeImmutable($start))->setEndDate(new DateTimeImmutable($end));
            $this->em->persist($entry);
            $this->em->flush();
            $plans[$type->value] = (string) $provisioner->provisionPeriodPlan($entry->getId());
        }
        $this->setSocleTeam($season->getId(), $doomed->getId(), 2);
        $this->setSocleTeam($season->getId(), $other->getId(), 2);
        $this->teamLine($plans[CalendarEntryPeriodType::HOLIDAY->value], $doomed->getId())->setParticipating(false);
        $this->teamLine($plans[CalendarEntryPeriodType::HOLIDAY->value], $other->getId())->setParticipating(false);
        $this->em->flush();
        self::assertSame(3, $this->lineCountOf($doomed->getId()), 'témoin : socle, vacances et fermeture');

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forTeam($doomed);
        $announced = [];
        foreach ($impact->lines as $line) {
            $announced[$line['key']] = $line['count'];
        }
        self::assertSame(1, $announced['team_period_override'] ?? 0, 'seul le réglage qui diffère du socle est annoncé : « 1 réglage de période »');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfTeam($doomed);
        $this->em->flush();
        $this->em->clear();

        self::assertSame(0, $this->lineCountOf($doomed->getId()), 'toutes ses lignes partent, celle du socle comprise');
        self::assertSame(3, $this->lineCountOf($other->getId()), 'les lignes d\'une autre équipe restent');
    }

    /**
     * Lot 4, PR 3b (ligne 27 du plan) : la fenêtre de suppression d'un gymnase n'annonce que ses réglages de période qui
     * diffèrent du défaut — hors service, fermeture levée, masque de jours, oui ; laissé au défaut dans la quatrième
     * période, non — et la suppression emporte toutes ses lignes, sans toucher celles d'un autre gymnase.
     */
    public function testDeletingAVenueAnnouncesOnlyThePeriodSettingsThatDifferFromTheDefaultAndDeletesEveryLine(): void
    {
        [$club, $season] = $this->seed();
        $doomed = $this->venue($club, $season, 'Matéo');
        $other = $this->venue($club, $season, 'Debarros');
        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);
        $plans = [];
        foreach ([['holiday', CalendarEntryPeriodType::HOLIDAY, '2025-12-22', '2025-12-28'], ['closure', CalendarEntryPeriodType::CLOSURE, '2025-11-03', '2025-11-09'], ['winter', CalendarEntryPeriodType::HOLIDAY, '2026-02-16', '2026-02-22'], ['spring', CalendarEntryPeriodType::HOLIDAY, '2026-04-13', '2026-04-19']] as [$key, $type, $start, $end]) {
            $entry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($season->getId())->setKind(CalendarEntryKind::PERIOD)
                ->setPeriodType($type)->setTitle($key)->setStartDate(new DateTimeImmutable($start))->setEndDate(new DateTimeImmutable($end));
            $this->em->persist($entry);
            $this->em->flush();
            $plans[$key] = (string) $provisioner->provisionPeriodPlan($entry->getId());
        }
        $this->venueLine($plans['holiday'], $doomed->getId())->setParticipating(false);
        $this->venueLine($plans['closure'], $doomed->getId())->setClosureLifted(true);
        $this->venueLine($plans['winter'], $doomed->getId())->setDayOverrides([3 => 'CLOSED']);
        $this->venueLine($plans['holiday'], $other->getId())->setParticipating(false);
        $this->em->flush();
        self::assertSame(5, $this->venueLineCountOf($doomed->getId()), 'témoin : une ligne par période, et (lot 6, PR 4) une au planning de saison, cochée');

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forVenue($doomed);
        $announced = [];
        foreach ($impact->lines as $line) {
            $announced[$line['key']] = $line['count'];
        }
        self::assertSame(3, $announced['venue_period_override'] ?? 0, 'seuls les réglages qui diffèrent du défaut sont annoncés : « 3 réglages de période » — ni la ligne laissée au défaut, ni celle du planning de saison');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfVenue($doomed);
        $this->em->flush();
        $this->em->clear();

        self::assertSame(0, $this->venueLineCountOf($doomed->getId()), 'toutes ses lignes partent, celle laissée au défaut et celle du planning de saison comprises');
        self::assertSame(5, $this->venueLineCountOf($other->getId()), 'les lignes d\'un autre gymnase restent');
    }

    /**
     * Chantier « bulle », PR 2 (ligne 12 du plan, ADR-0008 décision 4) — l'alerte de suppression (`DeletionImpact::$plans`)
     * liste chaque planning où la cascade retire ou vide une ligne de l'objet, terminés compris, et pas celui où il n'a
     * qu'une participation décochée ; dans l'ordre (planning de saison, puis par date de début), avec ses séances (version
     * en vigueur, à défaut chargée, à défaut la plus récente des terminées) et ses autres lignes. La suppression marque
     * « à revoir » exactement les plannings annoncés qui ne sont pas terminés.
     *
     * Décor : jour du club le 18/02/2026 ; l'équipe, le gymnase et le coach principal de l'équipe sur les mêmes séances :
     * deux dans la version en vigueur du planning de saison, une dans celle de Noël (terminé), une dans la version chargée,
     * non validée, de février (en cours) ; Pâques (à venir) ne porte que la participation décochée de l'équipe et du gymnase.
     *
     * @param array<string, array{int, int, bool}> $expected
     */
    #[DataProvider('structureObjects')]
    public function testTheAnnouncedPlansAreTheTouchedOnesAndOnlyTheUnfinishedAreMarked(string $object, array $expected, string $february): void
    {
        $decor = $this->seedThreePeriodsOnTheClubDay('2026-02-18', $february);
        $counter = self::getContainer()->get(DeletionImpactCounter::class);
        $impact = match ($object) {
            'team' => $counter->forTeam($decor['team']),
            'venue' => $counter->forVenue($decor['venue']),
            default => $counter->forCoach($decor['coach']),
        };

        $keyOf = array_flip($decor['plans']);
        $announced = [];
        foreach ($impact->plans as $plan) {
            self::assertArrayHasKey($plan['planId'], $keyOf, 'un plan annoncé appartient au club et à la saison');
            $announced[$keyOf[$plan['planId']]] = [$plan['sessions'], $plan['settings'], $plan['finished']];
            self::assertNotSame('', $plan['name'], 'chaque planning annoncé porte son nom');
        }
        self::assertSame($expected, $announced, 'les plannings touchés, dans l\'ordre, avec leurs séances, leurs autres lignes et « terminé » ; Pâques, où l\'objet n\'est que décoché, n\'y est pas');

        match ($object) {
            'team' => self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfTeam($decor['team']),
            'venue' => self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfVenue($decor['venue']),
            default => self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfCoach($decor['coach']),
        };
        $this->em->flush();
        $this->em->clear();

        $marked = [];
        foreach ($decor['plans'] as $key => $planId) {
            if ((bool) $this->em->getConnection()->fetchOne('SELECT structure_changed_at IS NOT NULL FROM schedule_plan WHERE id = ?', [$planId])) {
                $marked[] = $key;
            }
        }
        $unfinished = array_keys(array_filter($expected, static fn (array $line): bool => !$line[2]));
        self::assertSame($unfinished, $marked, 'la suppression marque « à revoir » les plannings annoncés non terminés, et eux seuls');
    }

    /**
     * Bulle, PR 3b (ligne 26) : supprimer une équipe annonce, planning par planning, sa règle et sa passerelle là où elles
     * vivent — dans le planning de saison et dans la copie que chaque période en porte — et la suppression les emporte
     * toutes, sans toucher la règle de tout le club ni ses copies.
     */
    public function testDeletingATeamCountsAndRemovesItsRulesAndLinksInEveryPlan(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Matéo');
        $doomed = $this->team($club, $season);
        $other = $this->team($club, $season);
        $seasonPlan = SeasonPlanOf::id(self::getContainer(), $season->getId());
        $teamRule = (new Constraint)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId($seasonPlan)->setName('Pas le vendredi')
            ->setScope(ConstraintScope::TEAM)->setScopeTargetId($doomed->getId())->setFamily(ConstraintFamily::DAY)->setRuleType(RuleIntensity::HARD)->setConfig(['forbiddenDays' => [5]])->setIsActive(true);
        $clubRule = (new Constraint)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId($seasonPlan)->setName('Pas le dimanche')
            ->setScope(ConstraintScope::CLUB)->setFamily(ConstraintFamily::DAY)->setRuleType(RuleIntensity::HARD)->setConfig(['forbiddenDays' => [7]])->setIsActive(true);
        $ids = [$doomed->getId(), $other->getId()];
        sort($ids);
        $link = (new TeamLink)->setClubId($club->getId())->setSeasonId($season->getId())->setTeamAId($ids[0])->setTeamBId($ids[1])->setLinkType(TeamLinkType::NOT_SIMULTANEOUS);
        foreach ([$teamRule, $clubRule, $link] as $row) {
            $this->ensureReferencedStructureOf($row);
            $this->em->persist($row);
        }
        $this->em->flush();
        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);
        $plans = ['season' => $seasonPlan];
        foreach (['holiday' => [CalendarEntryPeriodType::HOLIDAY, '2025-12-22', '2025-12-28'], 'closure' => [CalendarEntryPeriodType::CLOSURE, '2026-02-02', '2026-02-08']] as $key => [$type, $start, $end]) {
            $entry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($season->getId())->setKind(CalendarEntryKind::PERIOD)
                ->setPeriodType($type)->setTitle($key)->setStartDate(new DateTimeImmutable($start))->setEndDate(new DateTimeImmutable($end));
            $this->em->persist($entry);
            $this->em->flush();
            $plans[$key] = (string) $provisioner->provisionPeriodPlan($entry->getId());
        }
        $connection = $this->em->getConnection();
        $carried = 'SELECT (SELECT COUNT(*) FROM "constraint" WHERE scope_target_id = :t) || \' \' || (SELECT COUNT(*) FROM plan_team_link WHERE team_a_id = :t OR team_b_id = :t) || \' \' || (SELECT COUNT(*) FROM "constraint" WHERE id = :c OR copied_from_id = :c)';
        self::assertSame('3 3 3', $connection->fetchOne($carried, ['t' => $doomed->getId(), 'c' => $clubRule->getId()]), 'témoin : la règle d\'équipe, la case de la passerelle et la règle de club, au planning de saison et copiées dans les deux périodes');

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forTeam($doomed);

        $keyOf = array_flip($plans);
        $settings = [];
        foreach ($impact->plans as $plan) {
            $settings[$keyOf[$plan['planId']] ?? $plan['planId']] = $plan['settings'];
        }
        // Chaque planning : la ligne de participation, la règle d'équipe (ou sa copie), la passerelle (ou sa copie).
        self::assertSame(['season' => 3, 'holiday' => 3, 'closure' => 3], $settings, 'la règle et la passerelle sont comptées dans chaque planning où elles vivent');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfTeam($doomed);
        $this->em->flush();
        $this->em->clear();

        self::assertSame('0 0 3', $connection->fetchOne($carried, ['t' => $doomed->getId(), 'c' => $clubRule->getId()]), 'la règle d\'équipe et la passerelle partent de chaque plan ; la règle de club et ses copies restent');
    }

    /**
     * Bulle, PR 3b (ligne 26) : un coach sans séance dont l'indisponibilité est copiée dans février — février, en cours,
     * est listé à la suppression avec cette ligne, et la suppression l'emporte et marque février « à revoir ».
     */
    public function testACoachWithoutSessionsWhoseUnavailabilityIsCopiedListsAndMarksThePeriod(): void
    {
        [$club, $season] = $this->seed();
        $club->setIsDemo(true)->setSimulatedToday(new DateTimeImmutable('2026-02-18'));
        $coach = $this->newCoach($club->getId(), $season->getId(), 'Alex', 'Martin');
        $this->em->persist($coach);
        $seasonPlan = SeasonPlanOf::id(self::getContainer(), $season->getId());
        $unavailability = (new Constraint)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId($seasonPlan)->setName('Alex indisponible le vendredi')
            ->setScope(ConstraintScope::COACH)->setScopeTargetId($coach->getId())->setFamily(ConstraintFamily::COACH_AVAILABILITY)
            ->setRuleType(RuleIntensity::HARD)->setConfig(['unavailableDays' => [5]])->setIsActive(true);
        $this->ensureReferencedStructureOf($unavailability);
        $this->em->persist($unavailability);
        $entry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($season->getId())->setKind(CalendarEntryKind::PERIOD)
            ->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Vacances de février')->setStartDate(new DateTimeImmutable('2026-02-14'))->setEndDate(new DateTimeImmutable('2026-03-01'));
        $this->em->persist($entry);
        $this->em->flush();
        $february = (string) self::getContainer()->get(SchedulePlanProvisioner::class)->provisionPeriodPlan($entry->getId());
        $connection = $this->em->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM "constraint" WHERE schedule_plan_id = ? AND copied_from_id = ?', [$february, $unavailability->getId()]), 'témoin : février, né après l\'indisponibilité, en porte la copie');

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forCoach($coach);

        $announced = [];
        foreach ($impact->plans as $plan) {
            $announced[$plan['planId']] = [$plan['sessions'], $plan['settings'], $plan['finished']];
        }
        self::assertSame([$seasonPlan => [0, 1, false], $february => [0, 1, false]], $announced, 'le planning de saison et février sont listés, sans séance, avec l\'indisponibilité ou sa copie');

        // Lot 12, PR 2 (§7 bis) : seule une période déjà générée se marque. Février reçoit une version réussie ; Pâques,
        // née aussi avec la copie de l'indisponibilité, n'est jamais générée.
        $version = (new Schedule)->setClubId($club->getId())->setSeasonId($season->getId())->setName('V février')
            ->setSchedulePlanId($february)->setStatus(ScheduleStatus::COMPLETED);
        $this->em->persist($version);
        self::getContainer()->get(SchedulePlanProvisioner::class)->linkSchedule($version);
        $easterEntry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($season->getId())->setKind(CalendarEntryKind::PERIOD)
            ->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Vacances de Pâques')->setStartDate(new DateTimeImmutable('2026-04-11'))->setEndDate(new DateTimeImmutable('2026-04-26'));
        $this->em->persist($easterEntry);
        $this->em->flush();
        $easter = (string) self::getContainer()->get(SchedulePlanProvisioner::class)->provisionPeriodPlan($easterEntry->getId());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM "constraint" WHERE schedule_plan_id = ? AND copied_from_id = ?', [$easter, $unavailability->getId()]), 'témoin : Pâques porte aussi la copie');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfCoach($coach);
        $this->em->flush();
        $this->em->clear();

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM "constraint" WHERE scope_target_id = ?', [$coach->getId()]), 'l\'indisponibilité et ses copies partent');
        self::assertTrue((bool) $connection->fetchOne('SELECT structure_changed_at IS NOT NULL FROM schedule_plan WHERE id = ?', [$february]), 'février, en cours et généré, est marqué « à revoir »');
        self::assertFalse((bool) $connection->fetchOne('SELECT structure_changed_at IS NOT NULL FROM schedule_plan WHERE id = ?', [$easter]), 'Pâques, jamais générée, n\'est pas marquée');
    }

    public function testDeletingATeamKillsEveryBlockItBelongsToEntirely(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Matéo');
        $doomed = $this->team($club, $season);
        $mate = $this->team($club, $season);
        $third = $this->team($club, $season);
        $stranger = $this->team($club, $season);

        // Un duo et un trio où l'équipe supprimée FIGURE ; un bloc étranger où elle n'est pas.
        $duo = $this->sharedBlock($club, $season, [$doomed, $mate]);
        $trio = $this->sharedBlock($club, $season, [$doomed, $mate, $third]);
        $untouched = $this->sharedBlock($club, $season, [$mate, $stranger]);
        $this->em->flush();

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forTeam($doomed);
        $announced = [];
        foreach ($impact->lines as $line) {
            $announced[$line['key']] = $line['count'];
        }
        // Le compte annoncé == exactement ce qui sera détruit (les 2 blocs où elle figure, pas le 3e).
        self::assertSame(2, $announced['team_shared_block'] ?? 0, 'les 2 blocs où elle figure sont annoncés, pas le 3e');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfTeam($doomed);
        $this->em->flush();
        $this->em->clear();

        // Le duo ET le trio sont partis — bloc ET toutes leurs lignes, survivants compris.
        self::assertNull($this->em->getRepository(SharedTrainingBlock::class)->find($duo), 'un duo amputé meurt entier');
        self::assertSame(0, $this->countBy(SharedTrainingBlockTeam::class, 'blockId', $duo), 'ses lignes partent avec lui, celle du survivant comprise');
        self::assertNull($this->em->getRepository(SharedTrainingBlock::class)->find($trio), 'un trio amputé meurt entier : pas de seuil de survie');
        self::assertSame(0, $this->countBy(SharedTrainingBlockTeam::class, 'blockId', $trio), 'toutes ses lignes partent');

        // Le bloc étranger n'a pas bougé d'un pouce.
        self::assertNotNull($this->em->getRepository(SharedTrainingBlock::class)->find($untouched));
        self::assertSame(2, $this->countBy(SharedTrainingBlockTeam::class, 'blockId', $untouched), 'un bloc sans elle ne perd rien');
        self::assertSame(0, $this->countBy(SharedTrainingBlockTeam::class, 'teamId', $doomed->getId()));
    }

    /**
     * P2-51 PR-7 — la cascade d'une ÉQUIPE membre de BLOCS emporte aussi les RÉSERVATIONS de bloc,
     * EXÉCUTÉE en base. Supprimer une équipe tue le bloc entier (D12), et les réservations de lot
     * des AUTRES membres partent avec — sinon les verrous HARD restants déclencheraient un
     * diagnostic de sur-capacité fantôme à la génération suivante.
     *
     * L'annonce doit dire TOUT ce qui tombe et RIEN de plus (parité) :
     *   - `team_shared_block` = les 2 blocs où elle FIGURE (pas le 3e) → tous deux détruits ;
     *   - `team_shared_reservation` = les réservations des AUTRES membres sur les cases
     *     « bloc-complètes » (celle de l'équipe supprimée est comptée par `team_reservation`) ;
     *   - `team_reservation` = ses propres réservations.
     *
     * Falsifiable dans les deux sens : une réservation INDIVIDUELLE d'un membre survivant (case NON
     * complète, posée à la main) doit SURVIVRE — la détruire serait une destruction non annoncée ;
     * l'annoncer sans la détruire ferait mentir le compte.
     */
    public function testDeletingATeamKillsEveryBlockItBelongsToAndTheBatchReservations(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Matéo');
        $doomed = $this->team($club, $season);
        $mate = $this->team($club, $season);
        $third = $this->team($club, $season);
        $stranger = $this->team($club, $season);

        // Un duo et un trio où l'équipe supprimée FIGURE ; un bloc étranger où elle n'est pas.
        $duo = $this->sharedBlock($club, $season, [$doomed, $mate]);
        $trio = $this->sharedBlock($club, $season, [$doomed, $mate, $third]);
        $untouched = $this->sharedBlock($club, $season, [$mate, $stranger]);

        // Case « bloc-complète » du DUO : {doomed, mate} exactement.
        $this->reservation($club, $season, $doomed, $venue, day: 1, at: '18:00');
        $duoMate = $this->reservation($club, $season, $mate, $venue, day: 1, at: '18:00');
        // Case « bloc-complète » du TRIO : {doomed, mate, third} exactement.
        $this->reservation($club, $season, $doomed, $venue, day: 2, at: '19:00');
        $trioMate = $this->reservation($club, $season, $mate, $venue, day: 2, at: '19:00');
        $trioThird = $this->reservation($club, $season, $third, $venue, day: 2, at: '19:00');
        // Réservations INDIVIDUELLES (cases NON complètes) : elles doivent survivre.
        $mateSolo = $this->reservation($club, $season, $mate, $venue, day: 3, at: '20:00');
        $strangerSolo = $this->reservation($club, $season, $stranger, $venue, day: 4, at: '21:00');
        $this->em->flush();

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forTeam($doomed);
        $announced = [];
        foreach ($impact->lines as $line) {
            $announced[$line['key']] = $line['count'];
        }

        // Le compte annoncé == exactement ce qui sera détruit (la parité se lit d'un trait).
        self::assertSame(2, $announced['team_shared_block'] ?? 0, 'les 2 blocs où elle figure sont annoncés, pas le 3e');
        self::assertSame(3, $announced['team_shared_reservation'] ?? 0, 'les réservations des autres membres sur les cases complètes : mate(duo) + mate(trio) + third(trio)');
        self::assertSame(2, $announced['team_reservation'] ?? 0, 'ses deux réservations propres sont annoncées à part');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfTeam($doomed);
        $this->em->flush();
        $this->em->clear();

        // Le duo ET le trio sont partis — bloc ET toutes leurs lignes, survivants compris.
        self::assertNull($this->em->getRepository(SharedTrainingBlock::class)->find($duo), 'un duo amputé meurt entier');
        self::assertNull($this->em->getRepository(SharedTrainingBlock::class)->find($trio), 'un trio amputé meurt entier : pas de seuil de survie');
        // Le bloc étranger n'a pas bougé d'un pouce.
        self::assertNotNull($this->em->getRepository(SharedTrainingBlock::class)->find($untouched));

        // Les réservations de lot des AUTRES membres ont disparu…
        self::assertNull($this->em->getRepository(Reservation::class)->find($duoMate), 'la réservation de mate sur la case du duo part avec le bloc');
        self::assertNull($this->em->getRepository(Reservation::class)->find($trioMate), 'idem sur la case du trio');
        self::assertNull($this->em->getRepository(Reservation::class)->find($trioThird), 'et celle de third sur la même case');
        // …mais PAS les réservations individuelles (cases non complètes) : elles survivent.
        self::assertNotNull($this->em->getRepository(Reservation::class)->find($mateSolo), 'la réservation individuelle de mate n\'est pas une séance mutualisée : elle reste');
        self::assertNotNull($this->em->getRepository(Reservation::class)->find($strangerSolo), 'la réservation de l\'étrangère reste');
        self::assertSame(1, $this->countBy(Reservation::class, 'teamId', $mate->getId()), 'à mate il ne reste QUE sa réservation individuelle');

        // Et l'équipe supprimée ne figure plus nulle part.
        self::assertSame(0, $this->countBy(SharedTrainingBlockTeam::class, 'teamId', $doomed->getId()));
        self::assertSame(0, $this->countBy(Reservation::class, 'teamId', $doomed->getId()));
    }

    /**
     * AUD-BCK-15 — la cascade d'un COACH, exécutée en base.
     *
     * Son plan mêle deux gestes que la structure seule ne distingue pas : ce qui est
     * SUPPRIMÉ (le lien équipe-coach) et ce qui est DÉTACHÉ (la séance placée garde son
     * créneau, elle perd juste son coach ; la doléance survit à son auteur). Confondre les
     * deux détruirait un planning au lieu d'en retirer un nom.
     */
    public function testDeletingACoachDetachesRatherThanDestroysWhatMustSurvive(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Matéo');
        $team = $this->team($club, $season);
        $schedule = $this->schedule($club, $season);

        $coach = $this->newCoach($club->getId(), $season->getId(), 'Alex', 'Martin')->setIsActive(true);
        $this->em->persist($coach);
        $this->em->flush();

        $this->em->persist((new TeamCoach)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setTeamId($team->getId())->setCoachId($coach->getId())->setRole(TeamCoachRole::MAIN));
        $placed = (new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScheduleId($schedule->getId())->setTeamId($team->getId())->setVenueId($venue->getId())
            ->setDayOfWeek(1)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)
            ->setCoachId($coach->getId());
        $this->ensureReferencedStructureOf($placed);
        $this->em->persist($placed);
        $this->em->flush();

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forCoach($coach);
        $announced = [];
        foreach ($impact->lines as $line) {
            $announced[$line['key']] = $line['count'];
        }
        self::assertSame(1, $announced['coach_team'] ?? 0, 'le lien équipe-coach est annoncé');
        self::assertSame(1, $announced['coach_slot'] ?? 0, 'la séance qui perdra son coach est annoncée');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfCoach($coach);
        $this->em->flush();
        $this->em->clear();

        // SUPPRIMÉ : le lien n'a pas de sens sans son coach.
        self::assertSame(0, $this->countBy(TeamCoach::class, 'coachId', $coach->getId()));

        // DÉTACHÉ : la séance reste EXACTEMENT où elle est, sans son coach. C'est toute la
        // différence — supprimer ici trouerait le planning d'un club pour un départ de coach.
        $reloaded = $this->em->getRepository(ScheduleSlotTemplate::class)->find($placed->getId());
        self::assertNotNull($reloaded, 'une séance placée ne disparaît pas avec son coach');
        self::assertNull($reloaded->getCoachId(), 'elle perd son coach, pas son créneau');
        self::assertSame(1, $reloaded->getDayOfWeek());
        self::assertSame($venue->getId(), $reloaded->getVenueId());
    }

    /**
     * Coach supprimé : sa ligne de staff part des doléances, la doléance et les lignes des autres
     * restent. Étape muette (déclarée dans SILENT_STEPS) : la demande survit, rien à annoncer de plus.
     * Le chemin API + export : CascadeDeleteApiTest, RgpdExportTest.
     */
    public function testDeletingACoachRemovesHisStaffLineAndKeepsTheWish(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Matéo');
        $team = $this->team($club, $season);
        $gone = $this->newCoach($club->getId(), $season->getId(), 'Alex', 'Martin');
        $stays = $this->newCoach($club->getId(), $season->getId(), 'Emma', 'Morel');
        $entry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Pâques')
            ->setStartDate(new DateTimeImmutable('2026-04-06'))->setEndDate(new DateTimeImmutable('2026-04-19'));
        $this->ensureReferencedStructureOf($gone);
        $this->em->persist($gone);
        $this->ensureReferencedStructureOf($stays);
        $this->em->persist($stays);
        $this->em->persist($entry);
        $this->em->flush();
        $wish = (new CoachWish)->setClubId($club->getId())->setSeasonId($season->getId())->setCalendarEntryId($entry->getId())
            ->setWeekStart(new DateTimeImmutable('2026-04-06'))->setTeamId($team->getId())->setSlotsWanted(1)
            ->setStaffUnavailability([['coachId' => $gone->getId(), 'days' => [4]], ['coachId' => $stays->getId(), 'days' => [2]]]);
        $this->ensureReferencedStructureOf($wish);
        $this->em->persist($wish);
        $this->em->flush();

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfCoach($gone);
        $this->em->flush();
        $this->em->clear();

        $fresh = $this->em->getRepository(CoachWish::class)->find($wish->getId());
        self::assertNotNull($fresh, 'la doléance survit');
        self::assertSame([['coachId' => $stays->getId(), 'days' => [2]]], $fresh->getStaffUnavailability());
    }

    /**
     * P4-272 ⑤ — l'INDISPONIBILITÉ d'entraîneur (MatchConstraint scope COACH) est annoncée
     * ET détruite quand le COACH visé (scopeTargetId) est supprimé. Une règle de CLUB (③,
     * scopeTargetId nul) N'est JAMAIS touchée par cette étape — falsifié dans les deux sens.
     */
    public function testDeletingACoachAnnouncesAndDeletesItsUnavailability(): void
    {
        [$club, $season] = $this->seed();
        $coach = $this->newCoach($club->getId(), $season->getId(), 'Alex', 'Martin')->setIsActive(true);
        $this->em->persist($coach);
        $this->em->flush();

        // L'indisponibilité : le coach est indisponible le samedi 14h00-16h00.
        $unavailability = (new MatchConstraint)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScope(ConstraintScope::COACH)->setScopeTargetId($coach->getId())
            ->setRuleType(RuleIntensity::PREFERRED)->setDaysOfWeek([6])
            ->setKickoffMin(new DateTimeImmutable('14:00'))->setKickoffMax(new DateTimeImmutable('16:00'));
        $this->ensureReferencedStructureOf($unavailability);
        $this->em->persist($unavailability);
        // Une règle de CLUB (③) : elle ne doit PAS partir avec un coach.
        $clubRule = (new MatchConstraint)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScope(ConstraintScope::CLUB)->setRuleType(RuleIntensity::HARD)->setDaysOfWeek([6])
            ->setKickoffMax(new DateTimeImmutable('21:00'));
        $this->ensureReferencedStructureOf($clubRule);
        $this->em->persist($clubRule);
        $this->em->flush();

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forCoach($coach);
        $announced = [];
        foreach ($impact->lines as $line) {
            $announced[$line['key']] = $line['count'];
        }
        self::assertSame(1, $announced['coach_unavailability'] ?? 0, 'l\'indisponibilité visant le coach est annoncée');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfCoach($coach);
        $this->em->flush();
        $this->em->clear();

        self::assertNull($this->em->getRepository(MatchConstraint::class)->find($unavailability->getId()), 'l\'indisponibilité part avec le coach');
        self::assertNotNull($this->em->getRepository(MatchConstraint::class)->find($clubRule->getId()), 'la règle de club ne part JAMAIS avec un coach');
    }

    /**
     * P4-272 ④ — l'INTERDICTION de gymnase (MatchConstraint scope TEAM) est annoncée ET
     * détruite par les DEUX portes qui l'orphelineraient : supprimer l'ÉQUIPE visée
     * (scopeTargetId) et supprimer le GYMNASE interdit (venueId). Une règle de CLUB (③,
     * scopeTargetId/venueId nuls) N'est JAMAIS touchée par ces deux étapes — falsifié
     * dans les deux sens.
     */
    public function testDeletingATeamOrVenueAnnouncesAndDeletesItsForbiddenVenueBan(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Coubertin');
        $team = $this->team($club, $season);
        // L'interdiction : l'équipe ne joue jamais dans ce gymnase.
        $ban = (new MatchConstraint)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScope(ConstraintScope::TEAM)->setScopeTargetId($team->getId())->setVenueId($venue->getId())
            ->setRuleType(RuleIntensity::HARD)->setDaysOfWeek([]);
        $this->ensureReferencedStructureOf($ban);
        $this->em->persist($ban);
        // Une règle de CLUB (③) : elle ne doit PARTIR par aucune des deux étapes.
        $clubRule = (new MatchConstraint)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScope(ConstraintScope::CLUB)->setRuleType(RuleIntensity::HARD)->setDaysOfWeek([6])
            ->setKickoffMax(new DateTimeImmutable('21:00'));
        $this->ensureReferencedStructureOf($clubRule);
        $this->em->persist($clubRule);
        $this->em->flush();

        // (1) Suppression de l'ÉQUIPE : annonce team_forbidden_venue = 1, puis détruit l'interdiction.
        $teamImpact = self::getContainer()->get(DeletionImpactCounter::class)->forTeam($team);
        $teamAnnounced = [];
        foreach ($teamImpact->lines as $line) {
            $teamAnnounced[$line['key']] = $line['count'];
        }
        self::assertSame(1, $teamAnnounced['team_forbidden_venue'] ?? 0, 'l\'interdiction de gymnase visant l\'équipe est annoncée');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfTeam($team);
        $this->em->flush();
        $this->em->clear();

        self::assertNull($this->em->getRepository(MatchConstraint::class)->find($ban->getId()), 'l\'interdiction part avec l\'équipe');
        self::assertNotNull($this->em->getRepository(MatchConstraint::class)->find($clubRule->getId()), 'la règle de club ne part JAMAIS avec une équipe');
    }

    public function testDeletingAVenueAnnouncesAndDeletesItsForbiddenVenueBan(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Coubertin');
        $team = $this->team($club, $season);
        $ban = (new MatchConstraint)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScope(ConstraintScope::TEAM)->setScopeTargetId($team->getId())->setVenueId($venue->getId())
            ->setRuleType(RuleIntensity::HARD)->setDaysOfWeek([]);
        $this->ensureReferencedStructureOf($ban);
        $this->em->persist($ban);
        $clubRule = (new MatchConstraint)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setScope(ConstraintScope::CLUB)->setRuleType(RuleIntensity::HARD)->setDaysOfWeek([6])
            ->setKickoffMax(new DateTimeImmutable('21:00'));
        $this->ensureReferencedStructureOf($clubRule);
        $this->em->persist($clubRule);
        $this->em->flush();

        $venueImpact = self::getContainer()->get(DeletionImpactCounter::class)->forVenue($venue);
        $venueAnnounced = [];
        foreach ($venueImpact->lines as $line) {
            $venueAnnounced[$line['key']] = $line['count'];
        }
        self::assertSame(1, $venueAnnounced['venue_forbidden_team'] ?? 0, 'l\'interdiction pointant ce gymnase est annoncée');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfVenue($venue);
        $this->em->flush();
        $this->em->clear();

        self::assertNull($this->em->getRepository(MatchConstraint::class)->find($ban->getId()), 'l\'interdiction part avec le gymnase');
        self::assertNotNull($this->em->getRepository(MatchConstraint::class)->find($clubRule->getId()), 'la règle de club ne part JAMAIS avec un gymnase');
    }

    /**
     * Lot conception 1, PR 5 (décision F1) — une règle dont un réglage NOMME le gymnase (ici « impose
     * ce gymnase » à une équipe) part avec lui, annoncée « contrainte qui nomme ce gymnase », sa
     * copie de période avec elle (bulle, PR 3b) ; une règle qui nomme un AUTRE gymnase reste. Sans cette étape,
     * la règle orpheline sortait l'équipe du planning. Le geste vu par le gestionnaire :
     * `supprimer-emporte-ce-qui-en-depend.feature`.
     */
    public function testDeletingAVenueAnnouncesAndDeletesTheConstraintsThatNameIt(): void
    {
        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Coubertin');
        $other = $this->venue($club, $season, 'Debarros');
        $team = $this->team($club, $season);
        $named = $this->venueRule($club, $season, $team, $venue);
        $elsewhere = $this->venueRule($club, $season, $team, $other);
        // Une règle qui VISE ce gymnase et le nomme aussi dans son réglage : annoncée une seule
        // fois, sous « contrainte visant ce gymnase », jamais deux.
        $aimed = (new Constraint)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setName('Coubertin · au moins une séance')->setScope(ConstraintScope::FACILITY)->setScopeTargetId($venue->getId())
            ->setFamily(ConstraintFamily::FACILITY)->setRuleType(RuleIntensity::PREFERRED)
            ->setConfig(['minAtVenueId' => $venue->getId(), 'minAtVenueCount' => 1])->setIsActive(true);
        $this->ensureReferencedStructureOf($aimed);
        $this->em->persist($aimed);
        $this->em->flush();
        $periodPlan = (new SchedulePlan)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setType(SchedulePlanType::CLOSURE)->setName('Reprise')
            ->setStartDate(new DateTimeImmutable('2026-02-16'))->setEndDate(new DateTimeImmutable('2026-02-28'));
        $this->ensureReferencedStructureOf($periodPlan);
        $this->em->persist($periodPlan);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($season->getId());
        self::getContainer()->get(PlanBirth::class)->copy(SeasonPlanOf::id(self::getContainer(), $season->getId()), $periodPlan->getId());
        $this->em->flush();
        // Bulle, PR 3b : la reprise, née après la règle, en porte la copie, que le gestionnaire décoche.
        $copy = $this->em->getRepository(Constraint::class)->findOneBy(['schedulePlanId' => $periodPlan->getId(), 'copiedFromId' => $named]);
        self::assertInstanceOf(Constraint::class, $copy, 'témoin : la reprise porte la copie de la règle qui nomme le gymnase');
        $copy->setIsActive(false);
        $this->em->flush();

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forVenue($venue);
        $naming = array_values(array_filter($impact->lines, static fn (array $line): bool => 'contrainte qui nomme ce gymnase' === $line['one']));
        self::assertCount(1, $naming, 'la suppression annonce une ligne « contrainte qui nomme ce gymnase »');
        self::assertSame('contraintes qui nomment ce gymnase', $naming[0]['many']);
        self::assertSame(1, $naming[0]['count'], 'seule la règle qui nomme CE gymnase est comptée, pas celle qui le vise déjà');
        $aimedLines = array_values(array_filter($impact->lines, static fn (array $line): bool => 'venue_constraint' === $line['key']));
        self::assertSame(1, $aimedLines[0]['count'] ?? 0, 'la règle qui vise le gymnase reste annoncée par sa propre ligne');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfVenue($venue);
        $this->em->flush();
        $this->em->clear();

        self::assertNull($this->em->getRepository(Constraint::class)->find($named), 'la règle qui nomme le gymnase part avec lui');
        self::assertNull($this->em->getRepository(Constraint::class)->find($copy->getId()), 'sa copie de période part avec elle');
        self::assertNotNull($this->em->getRepository(Constraint::class)->find($elsewhere), 'une règle qui nomme un autre gymnase reste');
        self::assertNull($this->em->getRepository(Constraint::class)->find($aimed->getId()), 'la règle qui vise le gymnase part aussi');
    }

    /**
     * Isolation (abus) — supprimer un gymnase n'annonce ni n'efface une règle d'un AUTRE club, ni
     * d'une AUTRE saison du même club, même si son réglage porte la même valeur d'identifiant : la
     * requête de `VenueConfigConstraintStep` lit le `config` en SQL brut, bornée par club et saison.
     */
    public function testDeletingAVenueNeverReachesARuleOfAnotherClubOrAnotherSeason(): void
    {
        [$other, $otherSeason] = $this->seed();
        $otherTeam = $this->team($other, $otherSeason);

        [$club, $season] = $this->seed();
        $venue = $this->venue($club, $season, 'Coubertin');
        $team = $this->team($club, $season);
        $named = $this->venueRule($club, $season, $team, $venue);
        $nextSeason = (new Season)->setClubId($club->getId())->setName('2026-2027')
            ->setStartDate(new DateTimeImmutable('2026-09-01'))->setEndDate(new DateTimeImmutable('2027-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->ensureReferencedStructureOf($nextSeason);
        $this->em->persist($nextSeason);
        $this->em->flush();
        $nextSeasonRule = $this->venueRule($club, $nextSeason, $team, $venue);

        $this->scopeGucToClub($other->getId());
        $foreignRule = $this->venueRule($other, $otherSeason, $otherTeam, $venue);
        $this->scopeGucToClub($club->getId());

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forVenue($venue);
        $naming = array_values(array_filter($impact->lines, static fn (array $line): bool => 'contrainte qui nomme ce gymnase' === $line['one']));
        self::assertSame(1, $naming[0]['count'] ?? 0, 'seule la règle de CE club et de CETTE saison est annoncée');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfVenue($venue);
        $this->em->flush();
        $this->em->clear();

        self::assertNull($this->em->getRepository(Constraint::class)->find($named), 'la règle de la saison du gymnase part');
        self::assertNotNull($this->em->getRepository(Constraint::class)->find($nextSeasonRule), 'une règle d\'une autre saison du club reste');
        $this->scopeGucToClub($other->getId());
        self::assertNotNull($this->em->getRepository(Constraint::class)->find($foreignRule), 'la règle d\'un autre club reste');
    }

    /**
     * Lot 6, PR 7b (ligne 47 du plan) : le temps de trajet vit dans sa saison, entre deux gymnases ; supprimer un gymnase
     * annonce ses temps de trajet et les emporte (annoncé == détruit), le couple des deux autres gymnases reste. Le
     * gymnase peut tenir l'une ou l'autre colonne du couple : deux pas, une annonce sommée. Témoin : la règle qui vise
     * le gymnase est annoncée par la même réponse.
     */
    public function testDeletingAVenueAnnouncesAndDeletesItsTravelTimes(): void
    {
        [$club, $season] = $this->seed();
        // Identifiants rangés : le gymnase supprimé tient la colonne B du premier couple et la colonne A du second.
        $suffix = substr(bin2hex(random_bytes(6)), 0, 12);
        $other = $this->persisted($this->newVenue($club->getId(), $season->getId(), 'Debarros', '00000000-0000-4000-8000-' . $suffix));
        $venue = $this->persisted($this->newVenue($club->getId(), $season->getId(), 'Coubertin', '80000000-0000-4000-8000-' . $suffix));
        $third = $this->persisted($this->newVenue($club->getId(), $season->getId(), 'Gerland', 'ffffffff-0000-4000-8000-' . $suffix));

        $ofTheVenue = $this->travelTime($club, $venue, $other);
        $alsoOfTheVenue = $this->travelTime($club, $third, $venue);
        $elsewhere = $this->travelTime($club, $other, $third);
        $this->em->persist((new Constraint)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setName('Coubertin · au moins une séance')->setScope(ConstraintScope::FACILITY)->setScopeTargetId($venue->getId())
            ->setFamily(ConstraintFamily::FACILITY)->setRuleType(RuleIntensity::PREFERRED)
            ->setConfig(['minAtVenueCount' => 1])->setIsActive(true));
        $this->em->flush();

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forVenue($venue);
        $aimed = array_values(array_filter($impact->lines, static fn (array $line): bool => 'venue_constraint' === $line['key']));
        self::assertSame(1, $aimed[0]['count'] ?? 0, 'témoin : la règle qui vise le gymnase est annoncée');
        $announced = 0;
        foreach ($impact->lines as $line) {
            if (\in_array($line['key'], ['venue_travel_time_a', 'venue_travel_time_b'], true)) {
                $announced += $line['count'];
            }
        }
        self::assertSame(2, $announced, \sprintf('les deux barèmes de trajet du gymnase sont annoncés (servi : %s)', json_encode($impact->lines, \JSON_UNESCAPED_UNICODE)));

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfVenue($venue);
        $this->em->flush();
        $this->em->clear();

        self::assertSame(
            0,
            (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM venue_travel_time WHERE id IN (?, ?)', [$ofTheVenue, $alsoOfTheVenue]),
            'les deux temps de trajet du gymnase partent avec lui : annoncé == détruit',
        );
        self::assertSame(
            1,
            (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM venue_travel_time WHERE id = ?', [$elsewhere]),
            'le temps des deux autres gymnases reste',
        );
    }

    /**
     * P2-52 (RMM-10) — le VOLET VALIDATION de la parité annoncé==dépointé. Un match DÉCLARÉ posé
     * sur un gymnase DISPARU (pointeur pendouillant, laissé par une exploration) : la route
     * `validate-impact` annonce {1, 1} (MÊME prédicat `OrphanedFixtureFinder`), et la gâchette de
     * validation dépointe EXACTEMENT lui — « à placer », raison venue_lost, HEURE conservée. Un
     * match sur un gymnase RÉEL (témoin) n'est ni annoncé ni touché (falsifié dans les deux sens).
     */
    public function testValidationImpactAnnouncesTheOrphanAndValidationUnplacesExactlyIt(): void
    {
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season);
        $realVenue = $this->venue($club, $season, 'Coubertin');
        // Le pointeur pendouillant : un gymnase qui n'existe pas (aucune ligne venue ne le porte).
        $ghostVenueId = '22222222-2222-4222-8222-222222222222';

        $orphan = (new Fixture)->setClubId($club->getId())->setSeasonId($season->getId())->setTeamId($team->getId())->setCompetitionId($this->fbiCompetitionIdOf($team, $club))
            ->setMatchDate(new DateTimeImmutable('2026-01-10'))->setHomeAway(FixtureHomeAway::HOME)->setOpponentLabel('Adv')
            ->setVenueId($ghostVenueId)->setKickoffTime(new DateTimeImmutable('15:30'));
        $this->stageFixture($orphan, FixtureStatus::SUBMITTED);
        $this->ensureReferencedStructureOf($orphan);
        $this->em->persist($orphan);
        // Témoin : un match posé sur un VRAI gymnase — le prédicat ne doit pas le voir.
        $sound = (new Fixture)->setClubId($club->getId())->setSeasonId($season->getId())->setTeamId($team->getId())->setCompetitionId($this->fbiCompetitionIdOf($team, $club))
            ->setMatchDate(new DateTimeImmutable('2026-01-17'))->setHomeAway(FixtureHomeAway::HOME)->setOpponentLabel('Adv2')
            ->setVenueId($realVenue->getId())->setKickoffTime(new DateTimeImmutable('16:00'));
        $this->stageFixture($sound, FixtureStatus::PLACED);
        $this->ensureReferencedStructureOf($sound);
        $this->em->persist($sound);
        $this->em->flush();

        $finder = self::getContainer()->get(OrphanedFixtureFinder::class);
        $impact = $finder->impact($club->getId(), $season->getId());
        self::assertSame(1, $impact['orphanedFixtures'], 'le match au gymnase disparu est annoncé');
        self::assertSame(1, $impact['declaredOrphanedFixtures'], 'et il est déjà déclaré à la fédération');

        // La gâchette de validation : dépointer EXACTEMENT les orphelins nommés par le prédicat.
        $ids = array_map(static fn (Fixture $f): string => $f->getId(), $finder->orphanedFixtures($club->getId(), $season->getId()));
        self::getContainer()->get(FixtureVenueLossMarker::class)->mark($ids);
        $this->em->clear();

        $reloadedOrphan = $this->em->getRepository(Fixture::class)->find($orphan->getId());
        self::assertNotNull($reloadedOrphan);
        self::assertNull($reloadedOrphan->getVenueId(), 'dépointé');
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($reloadedOrphan));
        self::assertSame(FixtureUnplacedReason::VENUE_LOST, $reloadedOrphan->getUnplacedReason());
        self::assertSame('15:30', $reloadedOrphan->getKickoffTime()?->format('H:i'), 'l\'heure est conservée en repère');

        // Le témoin n'a pas bougé d'un pixel.
        $reloadedSound = $this->em->getRepository(Fixture::class)->find($sound->getId());
        self::assertNotNull($reloadedSound);
        self::assertSame($realVenue->getId(), $reloadedSound->getVenueId(), 'un match au vrai gymnase n\'est pas touché');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($reloadedSound));
        self::assertNull($reloadedSound->getUnplacedReason());
    }

    /**
     * P2-52 — l'AUTRE sens : quand tous les gymnases existent, la route annonce {0, 0} ET la
     * validation ne touche RIEN (byte-identique à hier). C'est la garantie « aucun bruit
     * préventif » (verbatim fondateur) prouvée en base.
     */
    public function testValidationImpactIsZeroWhenEveryVenueExistsAndValidationTouchesNothing(): void
    {
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season);
        $venue = $this->venue($club, $season, 'Coubertin');
        $fixture = (new Fixture)->setClubId($club->getId())->setSeasonId($season->getId())->setTeamId($team->getId())->setCompetitionId($this->fbiCompetitionIdOf($team, $club))
            ->setMatchDate(new DateTimeImmutable('2026-01-10'))->setHomeAway(FixtureHomeAway::HOME)->setOpponentLabel('Adv')
            ->setVenueId($venue->getId())->setKickoffTime(new DateTimeImmutable('15:30'));
        $this->stageFixture($fixture, FixtureStatus::SUBMITTED);
        $this->ensureReferencedStructureOf($fixture);
        $this->em->persist($fixture);
        $this->em->flush();

        $finder = self::getContainer()->get(OrphanedFixtureFinder::class);
        $impact = $finder->impact($club->getId(), $season->getId());
        self::assertSame(0, $impact['orphanedFixtures'], 'aucun gymnase disparu : rien à annoncer');
        self::assertSame(0, $impact['declaredOrphanedFixtures']);

        $ids = array_map(static fn (Fixture $f): string => $f->getId(), $finder->orphanedFixtures($club->getId(), $season->getId()));
        self::assertSame([], $ids);
        self::getContainer()->get(FixtureVenueLossMarker::class)->mark($ids);
        $this->em->clear();

        $reloaded = $this->em->getRepository(Fixture::class)->find($fixture->getId());
        self::assertNotNull($reloaded);
        self::assertSame($venue->getId(), $reloaded->getVenueId(), 'rien dépointé');
        self::assertSame(FixtureStatus::SUBMITTED, $this->stageOfFixture($reloaded), 'byte-identique : le statut ne bouge pas');
        self::assertNull($reloaded->getUnplacedReason());
    }

    /**
     * Lot 6, PR 2 (ligne 9 du plan ; ADR-0008, décision 4 ; annexe de la v4, point 8) — un gymnase qui accueille des
     * matchs se supprime : la suppression n'est plus refusée, elle est FORTE. L'annonce compte TOUT match qui désigne le
     * gymnase — placé à venir, saisi dans FBI, joué et validé par la ligue, importé non placé mais rattaché à la salle —
     * dans la ligne `venue_fixture` comme dans `placedFixtures` (les deux comptes alignés), dit combien sont à re-soumettre
     * (`declaredFixtures`) et combien sont déjà joués au jour du club (`playedFixtures`). La cascade dépointe EXACTEMENT
     * ceux-là, par `FixtureVenueLossMarker` : aucun ne disparaît, tous redeviennent « à placer », salle perdue, date et
     * heure gardées, suivi fédéral « à saisir ». Témoin : le match d'un autre gymnase n'est ni compté ni touché. La
     * validation reste aussi une gâchette du dépointage (B), détaillée par son jumeau
     * {@see self::testValidationImpactAnnouncesTheOrphanAndValidationUnplacesExactlyIt}.
     */
    public function testAVenueCarryingMatchesAnnouncesThemAllAndItsDeletionUnplacesThemAll(): void
    {
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season);
        $venue = $this->venue($club, $season, 'Matéo');
        $other = $this->venue($club, $season, 'Debarros');
        $today = new DateTimeImmutable('today');
        $home = fn (Venue $at, string $date, FixtureStatus $stage): Fixture => $this->stageFixture((new Fixture)->setClubId($club->getId())->setSeasonId($season->getId())->setTeamId($team->getId())->setCompetitionId($this->fbiCompetitionIdOf($team, $club))
            ->setMatchDate($today->modify($date))->setHomeAway(FixtureHomeAway::HOME)->setOpponentLabel('Adv ' . uniqid('', true))
            ->setVenueId($at->getId())->setKickoffTime(new DateTimeImmutable('15:30')), $stage);
        $designating = [
            'placé, à venir' => $home($venue, '+10 days', FixtureStatus::PLACED),
            'saisi dans FBI, à venir' => $home($venue, '+17 days', FixtureStatus::SUBMITTED),
            'joué et validé par la ligue' => $home($venue, '-10 days', FixtureStatus::VALIDATED),
            'importé non placé, rattaché à la salle' => $home($venue, '+24 days', FixtureStatus::UNPLACED),
        ];
        $witness = $home($other, '+10 days', FixtureStatus::PLACED);
        foreach ([...array_values($designating), $witness] as $fixture) {
            $this->ensureReferencedStructureOf($fixture);
            $this->em->persist($fixture);
        }
        $this->em->flush();

        $impact = self::getContainer()->get(DeletionImpactCounter::class)->forVenue($venue);
        $announced = [];
        foreach ($impact->lines as $line) {
            $announced[$line['key']] = $line['count'];
        }
        self::assertSame(4, $announced['venue_fixture'] ?? null, 'la ligne « match » compte tout match qui désigne le gymnase, importé non placé compris');
        self::assertFalse($impact->blocked, 'un gymnase qui accueille des matchs n\'est plus refusé');
        self::assertNull($impact->reason);
        self::assertTrue($impact->strong, 'sa suppression est forte : elle se confirme');
        self::assertSame(4, $impact->placedFixtures, 'les deux comptes sont alignés sur tout match qui désigne le gymnase');
        self::assertSame(2, $impact->declaredFixtures, 'saisi et validé : deux à re-soumettre');
        self::assertSame(1, $impact->playedFixtures, 'un seul est déjà joué au jour du club');

        self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfVenue($venue);
        $this->em->flush();
        $this->em->clear();

        foreach ($designating as $what => $fixture) {
            $reloaded = $this->em->getRepository(Fixture::class)->find($fixture->getId());
            self::assertNotNull($reloaded, $what . ' : aucun match ne disparaît avec son gymnase');
            self::assertNull($reloaded->getVenueId(), $what . ' : il ne garde pas la salle supprimée');
            self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($reloaded), $what . ' : il redevient « à placer », suivi fédéral « à saisir »');
            self::assertSame(FixtureUnplacedReason::VENUE_LOST, $reloaded->getUnplacedReason(), $what . ' : salle perdue');
            self::assertSame('15:30', $reloaded->getKickoffTime()?->format('H:i'), $what . ' : l\'heure reste en repère');
            self::assertSame($fixture->getMatchDate()->format('Y-m-d'), $reloaded->getMatchDate()->format('Y-m-d'), $what . ' : la date aussi');
        }
        $untouched = $this->em->getRepository(Fixture::class)->find($witness->getId());
        self::assertNotNull($untouched);
        self::assertSame($other->getId(), $untouched->getVenueId(), 'le match d\'un autre gymnase garde sa salle');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($untouched));
    }

    /**
     * La VALIDATION d'un planning reste une gâchette du dépointage en venue_lost (pointeur pendouillant laissé par une
     * exploration) : seul l'orphelin est dépointé, jamais le match d'un gymnase réel.
     */
    public function testValidationStillUnplacesTheOrphanOnly(): void
    {
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season);
        $venue = $this->venue($club, $season, 'Matéo');
        $this->em->persist($this->stageFixture((new Fixture)->setClubId($club->getId())->setSeasonId($season->getId())->setTeamId($team->getId())->setCompetitionId($this->fbiCompetitionIdOf($team, $club))
            ->setMatchDate(new DateTimeImmutable('2026-01-10'))->setHomeAway(FixtureHomeAway::HOME)->setOpponentLabel('Adv')
            ->setVenueId($venue->getId())->setKickoffTime(new DateTimeImmutable('15:30')), FixtureStatus::SUBMITTED));
        $this->em->flush();

        // (B) la VALIDATION dépointe un match en venue_lost.
        $orphan = (new Fixture)->setClubId($club->getId())->setSeasonId($season->getId())->setTeamId($team->getId())->setCompetitionId($this->fbiCompetitionIdOf($team, $club))
            ->setMatchDate(new DateTimeImmutable('2026-01-17'))->setHomeAway(FixtureHomeAway::HOME)->setOpponentLabel('Adv2')
            ->setVenueId('33333333-3333-4333-8333-333333333333')->setKickoffTime(new DateTimeImmutable('16:00'));
        $this->stageFixture($orphan, FixtureStatus::SUBMITTED);
        $this->ensureReferencedStructureOf($orphan);
        $this->em->persist($orphan);
        $this->em->flush();

        $finder = self::getContainer()->get(OrphanedFixtureFinder::class);
        $ids = array_map(static fn (Fixture $f): string => $f->getId(), $finder->orphanedFixtures($club->getId(), $season->getId()));
        self::assertSame([$orphan->getId()], $ids, 'seul le pointeur pendouillant est orphelin (le match du vrai gymnase ne l\'est pas)');
        self::getContainer()->get(FixtureVenueLossMarker::class)->mark($ids);
        $this->em->clear();

        $reloaded = $this->em->getRepository(Fixture::class)->find($orphan->getId());
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getVenueId());
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($reloaded));
        self::assertSame(FixtureUnplacedReason::VENUE_LOST, $reloaded->getUnplacedReason());
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * Les colonnes qu'une étape traite, et comment. Les étapes composées qui effacent par une
     * colonne la nomment ici ; celles qui travaillent dans du JSON ou par case n'en traitent aucune.
     *
     * @return array<string, OnDelete> « Entité.champ » => geste
     */
    private function columnsHandledBy(CascadeStep $step): array
    {
        if ($step instanceof ScopedConstraintStep) {
            return ['Constraint.scopeTargetId' => OnDelete::DELETE];
        }
        if ($step instanceof SharedTrainingBlockPruneStep) {
            return ['SharedTrainingBlockTeam.teamId' => OnDelete::DELETE];
        }
        if ($step instanceof TeamEngagementStep) {
            return ['Engagement.teamId' => OnDelete::DELETE];
        }
        if (!$step instanceof DeleteByFieldStep && !$step instanceof ClearFieldStep) {
            return [];
        }

        return [$this->describe($step) => $step instanceof DeleteByFieldStep ? OnDelete::DELETE : OnDelete::CLEAR];
    }

    private function shortName(string $class): string
    {
        return substr((string) strrchr('\\' . $class, '\\'), 1);
    }

    private function describe(object $step): string
    {
        $reflection = new ReflectionClass($step);
        $class = $reflection->hasProperty('entityClass') ? (string) $reflection->getProperty('entityClass')->getValue($step) : $reflection->getShortName();
        $field = $reflection->hasProperty('field') ? (string) $reflection->getProperty('field')->getValue($step) : '?';
        $short = str_contains($class, '\\') ? substr((string) strrchr($class, '\\'), 1) : $class;

        return $short . '.' . $field;
    }

    private function methodBody(string $source, string $method): string
    {
        $start = strpos($source, 'function ' . $method . '(');
        self::assertIsInt($start, "méthode {$method} introuvable");
        $open = strpos($source, '{', $start);
        self::assertIsInt($open);
        $depth = 0;
        for ($i = $open; $i < \strlen($source); ++$i) {
            $depth += '{' === $source[$i] ? 1 : ('}' === $source[$i] ? -1 : 0);
            if (0 === $depth) {
                return substr($source, $open, $i - $open + 1);
            }
        }
        self::fail("corps de {$method} non borné");
    }

    /** Les réservations de SOCLE (hors période) encore posées sur ce gymnase. */
    private function countBaseReservations(string $venueId): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(e.id)')->from(Reservation::class, 'e')
            ->where('e.venueId = :v')->andWhere('e.schedulePlanId IN (SELECT sp.id FROM App\Entity\SchedulePlan sp WHERE sp.type = \'SEASON\')')
            ->setParameter('v', $venueId)
            ->getQuery()->getSingleScalarResult();
    }

    /** Les verrous HARD encore posés sur ce gymnase, toutes versions confondues. */
    private function countHardLocks(string $venueId): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(e.id)')->from(ScheduleSlotTemplate::class, 'e')
            ->where('e.venueId = :v')->andWhere('e.lockLevel = :hard')
            ->setParameter('v', $venueId)->setParameter('hard', LockLevel::HARD)
            ->getQuery()->getSingleScalarResult();
    }

    /** @param class-string $class */
    private function countBy(string $class, string $field, string $value): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(e.id)')->from($class, 'e')
            ->where(\sprintf('e.%s = :v', $field))->setParameter('v', $value)->getQuery()->getSingleScalarResult();
    }

    /** @return array{0: Club, 1: Season} */
    private function seed(): array
    {
        $uid = uniqid('', true);
        $club = (new Club)->setName('C ' . $uid)->setSlug('c-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')
            ->setOnboardingCompleted(true)->setFfbbClubCode('PSI' . strtoupper(substr(md5($uid), 0, 9)));
        $this->em->persist($club);
        $this->em->flush();
        $this->scopeGucToClub($club->getId());

        $season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        $this->em->flush();
        $this->provisionSeasonPlan($season);

        return [$club, $season];
    }

    /**
     * Un club de démonstration au jour `$today` (lu par `ClubDay`), sa saison 2025-2026, une équipe, un gymnase, le coach
     * principal de l'équipe ; trois périodes nées du geste (Noël terminé, février en cours, Pâques à venir, l'équipe et le
     * gymnase décochés dans Pâques) ; des séances qui portent les trois objets : deux dans la version en vigueur du
     * planning de saison, une dans la version en vigueur de Noël, une dans la version chargée de février ; une réservation
     * de l'équipe au gymnase dans février. `$february` = `latest` : février n'a ni version pointée ni version chargée, mais
     * deux versions terminées, une ancienne de deux séances et la plus récente d'une séance.
     *
     * @return array{team: Team, venue: Venue, coach: Coach, plans: array{season: string, christmas: string, february: string, easter: string}}
     */
    private function seedThreePeriodsOnTheClubDay(string $today, string $february = 'loaded'): array
    {
        [$club, $season] = $this->seed();
        $club->setIsDemo(true)->setSimulatedToday(new DateTimeImmutable($today));
        $venue = $this->venue($club, $season, 'Nord');
        $team = (new Team)->setClubId($club->getId())->setSeasonId($season->getId())->setName('U13 F1')
            ->setSportCategoryId('99999999-9999-4999-8999-999999999999')->setPriorityTierId(1);
        $this->em->persist($team);
        $coach = $this->newCoach($club->getId(), $season->getId(), 'Eden', 'Coach');
        $this->em->persist($coach);
        $this->em->flush();
        $this->em->persist((new TeamCoach)->setClubId($club->getId())->setSeasonId($season->getId())->setTeamId($team->getId())->setCoachId($coach->getId())->setRole(TeamCoachRole::MAIN));
        $this->em->flush();
        $this->setSocleTeam($season->getId(), $team->getId(), 2);
        $seasonPlan = SeasonPlanOf::id(self::getContainer(), $season->getId());

        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);
        $plans = ['season' => $seasonPlan];
        foreach (['christmas' => ['Vacances de Noël', '2025-12-20', '2026-01-04'], 'february' => ['Vacances de février', '2026-02-14', '2026-03-01'], 'easter' => ['Vacances de Pâques', '2026-04-11', '2026-04-26']] as $key => [$title, $start, $end]) {
            $entry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($season->getId())->setKind(CalendarEntryKind::PERIOD)
                ->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle($title)->setStartDate(new DateTimeImmutable($start))->setEndDate(new DateTimeImmutable($end));
            $this->em->persist($entry);
            $this->em->flush();
            $plans[$key] = (string) $provisioner->provisionPeriodPlan($entry->getId());
        }
        $this->teamLine($plans['easter'], $team->getId())->setParticipating(false);
        $this->venueLine($plans['easter'], $venue->getId())->setParticipating(false);
        $this->em->persist((new Reservation)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId($plans['february'])
            ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        $this->em->flush();

        $versions = ['season' => [2, 'chosen', null], 'christmas' => [1, 'chosen', null], 'february' => [1, 'loaded', null]];
        if ('latest' === $february) {
            $versions = ['season' => [2, 'chosen', null], 'christmas' => [1, 'chosen', null], 'february-old' => [2, 'none', '-2 days'], 'february' => [1, 'none', null]];
        }
        foreach ($versions as $key => [$sessions, $state, $bornAgo]) {
            $version = (new Schedule)->setClubId($club->getId())->setSeasonId($season->getId())->setName('V ' . $key)
                ->setSchedulePlanId($plans[explode('-', $key)[0]])->setStatus(ScheduleStatus::COMPLETED);
            if (null !== $bornAgo) {
                $version->setCreatedAt(new DateTimeImmutable($bornAgo));
            }
            $this->em->persist($version);
            $provisioner->linkSchedule($version);
            $this->em->flush();
            for ($day = 1; $day <= $sessions; ++$day) {
                $this->em->persist((new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($season->getId())->setScheduleId($version->getId())
                    ->setTeamId($team->getId())->setVenueId($venue->getId())->setCoachId($coach->getId())
                    ->setDayOfWeek($day)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
            }
            $this->em->flush();
            if ('chosen' === $state) {
                $this->choosePlanVersion($version);
            } elseif ('loaded' === $state) {
                $provisioner->pointLockSource($plans[$key], $version->getId());
            }
        }
        $this->em->flush();
        if ('latest' === $february) {
            self::assertSame(
                ['chosen_schedule_id' => null, 'lock_source_schedule_id' => null],
                $this->em->getConnection()->fetchAssociative('SELECT chosen_schedule_id, lock_source_schedule_id FROM schedule_plan WHERE id = ?', [$plans['february']]),
                'témoin : février n\'a ni version pointée ni version chargée',
            );
        }
        self::assertFalse($this->teamLine($plans['easter'], $team->getId())->isParticipating(), 'témoin : l\'équipe est décochée dans Pâques');
        self::assertTrue($this->teamLine($plans['february'], $team->getId())->isParticipating(), 'témoin : l\'équipe est cochée dans février');
        self::assertTrue($this->venueLine($plans['christmas'], $venue->getId())->isParticipating(), 'témoin : le gymnase est coché dans Noël');

        return ['team' => $team, 'venue' => $venue, 'coach' => $coach, 'plans' => $plans];
    }

    private function venue(Club $club, Season $season, string $name): Venue
    {
        $venue = $this->newVenue($club->getId(), $season->getId(), $name);
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    private function persisted(Venue $venue): Venue
    {
        $this->em->flush();

        return $venue;
    }

    /** Un temps de trajet de la saison entre deux gymnases (couple rangé plus petit gymnase d'abord, lot 6 PR 7b), et son id. */
    private function travelTime(Club $club, Venue $x, Venue $y): string
    {
        [$lo, $hi] = strcmp($x->getId(), $y->getId()) > 0 ? [$y->getId(), $x->getId()] : [$x->getId(), $y->getId()];
        $id = Uuid::v4()->toRfc4122();
        $this->em->getConnection()->executeStatement(
            'INSERT INTO venue_travel_time (id, version, created_at, updated_at, club_id, season_id, venue_a_id, venue_b_id, driving_minutes, driving_source) VALUES (?, 1, now(), now(), ?, ?, ?, ?, 12, \'MANUAL\')',
            [$id, $club->getId(), $x->getSeasonId(), $lo, $hi],
        );

        return $id;
    }

    /**
     * Le championnat de la fédération de l'équipe, créé une fois (lot 7, PR 6b : « saisi » n'existe que pour un match
     * suivi, d'une compétition FBI).
     */
    private function fbiCompetitionIdOf(Team $team, Club $club): string
    {
        $this->scopeGucToClub($club->getId());
        foreach (self::getContainer()->get(CompetitionRegistry::class)->competitionsOf($team->getId()) as $competition) {
            if (CompetitionSource::FBI === $competition->getSource()) {
                return $competition->getId();
            }
        }

        return $this->fbiCompetitionFor($team->getId(), 'Championnat ' . $team->getName())->getId();
    }

    private function team(Club $club, Season $season): Team
    {
        // Catégorie littérale : ces entités ne portent AUCUNE clé étrangère (chaque lien est
        // une simple colonne guid — c'est précisément pourquoi la cascade existe), donc rien
        // n'exige qu'elle existe. Même idiome qu'`OrphanPinGuardTest`.
        $team = (new Team)->setClubId($club->getId())->setSeasonId($season->getId())->setName('U13 F1')
            ->setSportCategoryId('99999999-9999-4999-8999-999999999999')->setPriorityTierId(1);
        $this->em->persist($team);
        $this->em->flush();

        return $team;
    }

    /** Une règle « l'équipe s'entraîne à ce gymnase » et son id. */
    private function venueRule(Club $club, Season $season, Team $team, Venue $venue): string
    {
        $rule = (new Constraint)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setName($team->getName() . ' · ' . $venue->getName())->setScope(ConstraintScope::TEAM)->setScopeTargetId($team->getId())
            ->setFamily(ConstraintFamily::FACILITY)->setRuleType(RuleIntensity::HARD)
            ->setConfig(['forcedVenueId' => $venue->getId()])->setIsActive(true);
        $this->ensureReferencedStructureOf($rule);
        $this->em->persist($rule);
        $this->em->flush();

        return $rule->getId();
    }

    /** Une réservation de socle et son id (pour la retrouver après le clear de l'EM). */
    private function reservation(Club $club, Season $season, Team $team, Venue $venue, int $day, string $at): string
    {
        $reservation = (new Reservation)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek($day)
            ->setStartTime(new DateTimeImmutable($at))->setDurationMinutes(90);
        $this->ensureReferencedStructureOf($reservation);
        $this->em->persist($reservation);

        return $reservation->getId();
    }

    /** Un bloc de mutualisation et ses membres. @param list<Team> $teams */
    private function sharedBlock(Club $club, Season $season, array $teams): string
    {
        $block = (new SharedTrainingBlock)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
            ->setCommonSessions(1);
        $this->em->persist($block);
        $this->em->flush();

        foreach ($teams as $team) {
            $this->em->persist((new SharedTrainingBlockTeam)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()))
                ->setBlockId($block->getId())->setTeamId($team->getId()));
        }
        $this->em->flush();

        return $block->getId();
    }

    private function schedule(Club $club, Season $season): Schedule
    {
        // Une version appartient TOUJOURS à un plan (ADR-0002) : on rattache au plan SEASON.
        $plan = $this->em->getRepository(SchedulePlan::class)->findOneBy(['seasonId' => $season->getId(), 'type' => SchedulePlanType::SEASON]);
        self::assertNotNull($plan, 'la saison naît avec son plan SEASON');
        $schedule = (new Schedule)->setClubId($club->getId())->setSeasonId($season->getId())->setName('V1')
            ->setSchedulePlanId($plan->getId())->setStatus(ScheduleStatus::COMPLETED);
        $this->em->persist($schedule);
        $this->em->flush();

        return $schedule;
    }
}
