<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Constraint;
use App\Entity\ImplicitRuleSetting;
use App\Entity\PlanConstraint;
use App\Entity\PlanTeam;
use App\Entity\PlanTeamLink;
use App\Entity\PlanVenue;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\TeamLink;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueOccupancy;
use App\Entity\VenueTrainingSlot;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\ImplicitRuleKey;
use App\Enum\LockLevel;
use App\Enum\LockOrigin;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamLinkType;
use App\Plans\PlanComposition;
use App\Service\OverlayManager;
use App\Service\PeriodPlanSiblingCopier;
use App\Service\SchedulePlanProvisioner;
use App\Structure\FamilyCatalog;
use App\Structure\Level;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\Security\PeriodCopyBirthTest;
use App\Tests\StoresTravelRuleTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * La COPIE SŒUR d'un plan de période (axe §7.1 *planning lifecycle*, fondateur 2026-10-27).
 *
 * Quand une fermeture prolongée enjambe des vacances, l'après-vacances (et chaque fin entamée)
 * n'est PAS une génération neuve : c'est une COPIE VALIDÉE d'office de la version en vigueur du
 * « milieu » source — deux runs ne partagent jamais un plan (inv. 4/C1), donc « même planning » = copie.
 *
 * CONTRAT ATTENDU (pour NEO) — `App\Service\PeriodPlanSiblingCopier` (patron `PeriodPlanTranscriber`) :
 *   copyInto(string $sourcePlanId, string $targetEntryId) : copie la version POINTÉE du plan SOURCE
 *   dans le plan de l'entrée cible, EN DUR (aucun solve), V1 COMPLETED portant un MARQUEUR de
 *   provenance (`Schedule::solverVersion`), slots identiques (verrous à ORIGINE vraie RESERVATION/MANUAL),
 *   pose le pointeur (`choose`) ET la source de verrous (`pointLockSource`), et copie les familles
 *   ancrées-plan de {@see OverlayManager::purgePlanAnchoredSettings} ; la grille servie
 *   est celle du PLAN SOURCE (jamais celle de la saison). Source NON pointée → naissance VIDE annoncée
 *   (aucune version, le gestionnaire régénère).
 *
 * Doublon ASSUMÉ (domaine sensible) : la transcription depuis le SOCLE est gardée bloquante par
 * {@see PeriodCopyBirthTest} ; ici l'angle NOMMÉ est la copie SŒUR entre deux plans
 * de PÉRIODE (source = un plan de fermeture, pas le socle) — contresens que l'autre ne couvre pas.
 */
#[Group('phase1')]
#[Group('integration')]
final class PeriodPlanSiblingCopyTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesPeopleAndPlacesTrait;
    use CreatesReferencedStructureTrait;
    use StoresTravelRuleTrait;
    use TenantGucTrait;

    /**
     * Les familles ancrées-plan (OverlayManager::purgePlanAnchoredSettings), dans leur ordre. Bulle, PR 3b : `PlanConstraint`
     * en sort, inerte jusqu'à la suppression de sa table — la coche d'une période vit sur la copie de la règle.
     *
     * @var list<class-string>
     */
    private const array ANCHORED_FAMILIES = [
        PlanTeam::class,
        Constraint::class,
        PlanTeamLink::class,
        VenueTrainingSlot::class,
        Reservation::class,
        PlanVenue::class,
        SharedTrainingBlock::class,
        SharedTrainingBlockTeam::class,
        ImplicitRuleSetting::class,
        VenueOccupancy::class,
    ];

    private const string TEAM_ID = '88888888-8888-4888-8888-888888888888';

    /** L'équipe cochée du décor des familles ancrées : sa réservation et sa passerelle se copient. */
    private const string CHECKED_TEAM_ID = '99999999-9999-4999-8999-999999999999';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /** La copie sœur reproduit la version pointée + les familles ancrées-plan + la grille DU PLAN source. */
    public function testPointedSourceIsCopiedWholesaleIntoTheSiblingPlan(): void
    {
        [$user, $club, $season] = $this->createClubWithSeason();
        $venue = $this->venue($club, $season);
        // Un créneau SAISONNIER : le geste « Adapter » copie la grille de saison dans le plan (inv. 5).
        $this->seedSeasonGridSlot($club, $season, $venue->getId());

        // SOURCE : un plan de fermeture déjà VALIDÉ (version COMPLETED pointée) avec slots verrouillés,
        // sa grille propre (copiée de la saison à l'adaptation) et les familles ancrées.
        $sourceEntry = $this->adaptedPeriod($user, 'Barros en travaux (milieu)', '2026-03-02', '2026-03-15');
        $sourcePlanId = $this->planIdOf($club, $sourceEntry);
        $sourceVersionId = $this->seedPointedVersionWithLockedSlots($club, $season, $sourcePlanId, $venue->getId());
        $this->seedAnchoredFamilies($club, $season, $sourcePlanId, $venue->getId());
        $sourceGridDays = $this->gridDaysOf($club, $sourcePlanId);
        self::assertNotSame([], $sourceGridDays, 'la grille du plan source doit être non vide (sinon l’assertion serait creuse)');

        // CIBLE : la fenêtre sœur (après-vacances), avec son plan vierge.
        $targetEntry = $this->adaptedPeriod($user, 'Barros en travaux (après vacances)', '2026-03-30', '2026-04-05');
        $targetPlanId = $this->planIdOf($club, $targetEntry);

        self::getContainer()->get(PeriodPlanSiblingCopier::class)->copyInto($sourcePlanId, $targetEntry);

        // ── La V1 née : COMPLETED, pointée, source de verrous posée, marqueur de provenance. ──
        $this->scopeGucToClub($club->getId());
        $this->em->clear();
        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);

        $chosen = $provisioner->chosenScheduleIdOfPlan($targetPlanId);
        self::assertNotNull($chosen, 'la copie sœur est VALIDÉE d’office (le plan cible pointe sa V1)');
        $born = $this->em->getRepository(Schedule::class)->find($chosen);
        self::assertInstanceOf(Schedule::class, $born);
        self::assertSame(ScheduleStatus::COMPLETED, $born->getStatus(), 'la copie est COMPLETED sans solve');
        self::assertNotNull($born->getSolverVersion(), 'la V1 copiée porte un marqueur de provenance');
        self::assertNotSame('', (string) $born->getSolverVersion());
        self::assertSame($chosen, $provisioner->lockSourceScheduleIdOfPlan($targetPlanId), 'la source de verrous pointe la V1 née');

        // ── Les slots : identiques à la source, verrou à ORIGINE vraie (jamais UNKNOWN). ──
        $sourceSlots = $this->slotSignature($club, $sourceVersionId);
        $copiedSlots = $this->slotSignature($club, $chosen);
        self::assertSame($sourceSlots, $copiedSlots, 'les placements copiés == ceux de la version source');
        self::assertContains(LockOrigin::MANUAL->value, $this->distinctLockOrigins($club, $chosen), 'les verrous MANUAL de la source sont conservés');
        self::assertContains(LockOrigin::RESERVATION->value, $this->distinctLockOrigins($club, $chosen), 'les verrous RESERVATION de la source sont conservés');

        // ── Les familles ancrées-plan sont copiées sur le plan cible (grain par grain). ──
        foreach (self::ANCHORED_FAMILIES as $family) {
            self::assertSame(
                $this->countAnchored($club, $family, $sourcePlanId),
                $this->countAnchored($club, $family, $targetPlanId),
                \sprintf('la famille %s est copiée sur le plan sœur', $family),
            );
        }

        // ── La grille servie au plan cible est celle du PLAN SOURCE (jamais celle de la saison). ──
        self::assertSame($sourceGridDays, $this->gridDaysOf($club, $targetPlanId), 'la copie reprend la grille du PLAN source');
    }

    /**
     * Lot 4, PR 5 (ligne 38 du plan) — copier un plan de période vers un autre donne les mêmes réglages : pour CHAQUE
     * famille de niveau plan que déclare le catalogue (versions exceptées, copiées à part), les lignes du plan sœur
     * égalent celles de la source, valeur par valeur (identifiants, horodatage et plan mis à part ; un membre de groupe
     * se compare par le groupe qu'il désigne). Une famille de plan ajoutée et oubliée par la copie rougit ici, sans
     * liste à tenir. Le compte par famille reste gardé par {@see testPointedSourceIsCopiedWholesaleIntoTheSiblingPlan}.
     */
    public function testTheSiblingPlanCarriesTheSourceSettingsInEveryPlanFamily(): void
    {
        [$user, $club, $season] = $this->createClubWithSeason();
        $venue = $this->venue($club, $season);
        $this->seedSeasonGridSlot($club, $season, $venue->getId());
        $sourceEntry = $this->adaptedPeriod($user, 'Barros (réglages)', '2026-03-02', '2026-03-15');
        $sourcePlanId = $this->planIdOf($club, $sourceEntry);
        $this->seedPointedVersionWithLockedSlots($club, $season, $sourcePlanId, $venue->getId());
        $this->seedAnchoredFamilies($club, $season, $sourcePlanId, $venue->getId());
        // Lot 9, PR 3 (ligne 19 du plan) : la règle de trajet réglée pour la source, rangée sur son plan.
        $this->storeTravelRule($this->em->getConnection(), $club->getId(), $season->getId(), $sourcePlanId, 'HARD', 10, 15);
        $targetEntry = $this->adaptedPeriod($user, 'Barros (réglages, après)', '2026-03-30', '2026-04-05');
        $targetPlanId = $this->planIdOf($club, $targetEntry);

        self::getContainer()->get(PeriodPlanSiblingCopier::class)->copyInto($sourcePlanId, $targetEntry);

        $this->scopeGucToClub($club->getId());
        self::assertSame(['intensity' => 'HARD', 'toleranceMinutes' => 10, 'defaultMinutes' => 15], $this->storedTravelRule($this->em->getConnection(), $targetPlanId), 'le plan sœur reprend la règle de trajet de la source');
        $source = $this->settingsOf($club, $sourcePlanId);
        foreach ($source as $table => $rows) {
            self::assertNotSame([], $rows, \sprintf('témoin : le plan source porte des lignes de %s (sinon l\'égalité serait creuse)', $table));
        }
        self::assertSame($source, $this->settingsOf($club, $targetPlanId), 'le plan sœur porte les mêmes réglages que la source, famille par famille');
    }

    /**
     * Bulle, PR 3b (ligne 25) : la copie sœur garde l'identifiant de la source d'origine — une copie venue du planning de
     * saison reste rattachée à la règle (ou passerelle) de saison, une règle propre à la période source à elle-même —,
     * reprend le contenu et la coche de la période source, et ne double pas la copie que le plan sœur reçoit à sa naissance.
     * Lot 11 : la passerelle n'a plus de copie ; le plan sœur reprend sa case et son intensité de la période source.
     */
    public function testTheSiblingCopyKeepsTheOriginalSourceOfEachCopiedRuleAndLink(): void
    {
        [$user, $club, $season] = $this->createClubWithSeason();
        $venue = $this->venue($club, $season);
        $this->seedSeasonGridSlot($club, $season, $venue->getId());
        $this->scopeGucToClub($club->getId());
        $seasonPlanId = SeasonPlanOf::id(self::getContainer(), $season->getId());
        $seasonRule = (new Constraint)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId($seasonPlanId)->setName('Pas le dimanche')
            ->setScope(ConstraintScope::CLUB)->setFamily(ConstraintFamily::DAY)->setRuleType(RuleIntensity::HARD)->setConfig(['forbiddenDays' => [7]])->setIsActive(true);
        $seasonLink = (new TeamLink)->setClubId($club->getId())->setSeasonId($season->getId())->setTeamAId(self::TEAM_ID)
            ->setTeamBId('99999999-9999-4999-8999-999999999999')->setLinkType(TeamLinkType::NOT_SIMULTANEOUS);
        $this->ensureReferencedStructureOf($seasonRule);
        $this->em->persist($seasonRule);
        $this->ensureReferencedStructureOf($seasonLink);
        $this->em->persist($seasonLink);
        $this->em->flush();
        $sourceEntry = $this->adaptedPeriod($user, 'Barros (origine des copies)', '2026-03-02', '2026-03-15');
        $sourcePlanId = $this->planIdOf($club, $sourceEntry);
        $this->seedPointedVersionWithLockedSlots($club, $season, $sourcePlanId, $venue->getId());
        $connection = $this->em->getConnection();
        $this->scopeGucToClub($club->getId());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM "constraint" WHERE schedule_plan_id = ? AND copied_from_id = ?', [$sourcePlanId, $seasonRule->getId()]), 'témoin : la période source, née après la règle de saison, en porte la copie');
        $connection->executeStatement('UPDATE "constraint" SET is_active = false, config = ? WHERE schedule_plan_id = ? AND copied_from_id = ?', ['{"forbiddenDays":[6,7]}', $sourcePlanId, $seasonRule->getId()]);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM plan_team_link WHERE schedule_plan_id = ? AND team_link_id = ?', [$sourcePlanId, $seasonLink->getId()]), 'témoin : la période source porte la case de la passerelle');
        $connection->executeStatement('UPDATE plan_team_link SET participates = false, training_intensity = ? WHERE schedule_plan_id = ? AND team_link_id = ?', [RuleIntensity::HARD->value, $sourcePlanId, $seasonLink->getId()]);
        $ownRule = (new Constraint)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId($sourcePlanId)->setName('Pas le lundi')
            ->setScope(ConstraintScope::CLUB)->setFamily(ConstraintFamily::DAY)->setRuleType(RuleIntensity::HARD)->setConfig(['forbiddenDays' => [1]])->setIsActive(true);
        $this->ensureReferencedStructureOf($ownRule);
        $this->em->persist($ownRule);
        $this->em->flush();
        $targetEntry = $this->adaptedPeriod($user, 'Barros (origine des copies, après)', '2026-03-30', '2026-04-05');
        $targetPlanId = $this->planIdOf($club, $targetEntry);

        self::getContainer()->get(PeriodPlanSiblingCopier::class)->copyInto($sourcePlanId, $targetEntry);

        $this->scopeGucToClub($club->getId());
        self::assertSame(
            [$seasonRule->getId() . ' false {"forbiddenDays": [6, 7]}', $ownRule->getId() . ' true {"forbiddenDays": [1]}'],
            array_map('strval', $connection->fetchFirstColumn('SELECT copied_from_id || \' \' || is_active || \' \' || config::jsonb::text FROM "constraint" WHERE schedule_plan_id = ? ORDER BY name', [$targetPlanId])),
            'le plan sœur porte une copie par règle de la source, rattachée à sa source d\'origine, au contenu et à la coche de la période source',
        );
        // Lot 11 (T3, copie sœur ; ligne d'Exemples de C1) : la case née avec le plan sœur (cochée, intensité de la
        // structure) est remplacée par celle de la source.
        self::assertSame(
            ['false HARD'],
            array_map('strval', $connection->fetchFirstColumn('SELECT participates || \' \' || training_intensity FROM plan_team_link WHERE schedule_plan_id = ? AND team_link_id = ?', [$targetPlanId, $seasonLink->getId()])),
            'la semaine ajoutée reprend la case décochée et l\'intensité « obligatoire » de la semaine source',
        );
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM team_link WHERE club_id = ?', [$club->getId()]), 'la copie sœur ne crée aucune passerelle : elle vit dans la structure');
    }

    /**
     * Lot 6, PR 8d (annexe 2, C3) : la copie sœur ne recopie pas la réservation d'une équipe décochée de la source (restée
     * d'avant la PR 8d) ; celle d'une équipe cochée se copie.
     */
    public function testAReservationOfAnUncheckedTeamIsNotCopiedIntoTheSiblingPlan(): void
    {
        [$user, $club, $season] = $this->createClubWithSeason();
        $venue = $this->venue($club, $season);
        $this->seedSeasonGridSlot($club, $season, $venue->getId());
        $sourceEntry = $this->adaptedPeriod($user, 'Barros (réservation décochée)', '2026-03-02', '2026-03-15');
        $sourcePlanId = $this->planIdOf($club, $sourceEntry);
        $this->seedPointedVersionWithLockedSlots($club, $season, $sourcePlanId, $venue->getId());
        $this->seedAnchoredFamilies($club, $season, $sourcePlanId, $venue->getId());
        $this->em->persist((new Reservation)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId($sourcePlanId)->setTeamId(self::TEAM_ID)
            ->setVenueId($venue->getId())->setDayOfWeek(4)->setStartTime(new DateTimeImmutable('19:00'))->setDurationMinutes(90));
        $this->em->flush();
        $targetEntry = $this->adaptedPeriod($user, 'Barros (réservation décochée, après)', '2026-03-30', '2026-04-05');
        $targetPlanId = $this->planIdOf($club, $targetEntry);

        self::getContainer()->get(PeriodPlanSiblingCopier::class)->copyInto($sourcePlanId, $targetEntry);

        $this->scopeGucToClub($club->getId());
        self::assertSame(
            [self::CHECKED_TEAM_ID],
            array_map('strval', $this->em->getConnection()->fetchFirstColumn('SELECT team_id FROM reservation WHERE schedule_plan_id = ? ORDER BY team_id', [$targetPlanId])),
            'le plan sœur porte la réservation de l\'équipe cochée (témoin), pas celle de l\'équipe décochée',
        );
    }

    /** Le plafond de séances par jour réglé pour la période source suit dans le plan sœur : la copie reprend la VALEUR. */
    public function testTheDailyCapOfThePeriodIsCopiedIntoTheSiblingPlan(): void
    {
        [$user, $club, $season] = $this->createClubWithSeason();
        $venue = $this->venue($club, $season);
        $this->seedSeasonGridSlot($club, $season, $venue->getId());
        $sourceEntry = $this->adaptedPeriod($user, 'Barros (plafond)', '2026-03-02', '2026-03-15');
        $sourcePlanId = $this->planIdOf($club, $sourceEntry);
        $this->seedPointedVersionWithLockedSlots($club, $season, $sourcePlanId, $venue->getId());
        $this->scopeGucToClub($club->getId());
        $this->em->persist((new PlanTeam)->setClubId($club->getId())->setSeasonId($season->getId())->setSchedulePlanId($sourcePlanId)
            ->setTeamId(self::TEAM_ID)->setParticipating(true)->setMaxSessionsPerDay(3));
        $this->em->flush();
        $targetEntry = $this->adaptedPeriod($user, 'Barros (plafond, après)', '2026-03-30', '2026-04-05');
        $targetPlanId = $this->planIdOf($club, $targetEntry);

        self::getContainer()->get(PeriodPlanSiblingCopier::class)->copyInto($sourcePlanId, $targetEntry);

        $this->scopeGucToClub($club->getId());
        $this->em->clear();
        $copied = $this->em->getRepository(PlanTeam::class)->findOneBy(['schedulePlanId' => $targetPlanId, 'teamId' => self::TEAM_ID]);
        self::assertInstanceOf(PlanTeam::class, $copied);
        self::assertSame(3, $copied->getMaxSessionsPerDay());
    }

    /** Source NON pointée (espace de travail) → naissance VIDE : le plan cible reste sans version. */
    public function testUnpointedSourceYieldsAnEmptyBirth(): void
    {
        [$user, $club] = $this->createClubWithSeason();

        // SOURCE adaptée mais JAMAIS validée (chosen null).
        $sourceEntry = $this->adaptedPeriod($user, 'Barros (jamais validé)', '2026-03-02', '2026-03-15');
        $sourcePlanId = $this->planIdOf($club, $sourceEntry);

        $targetEntry = $this->adaptedPeriod($user, 'Barros (après)', '2026-03-30', '2026-04-05');
        $targetPlanId = $this->planIdOf($club, $targetEntry);

        self::getContainer()->get(PeriodPlanSiblingCopier::class)->copyInto($sourcePlanId, $targetEntry);

        $this->scopeGucToClub($club->getId());
        self::assertSame(
            0,
            (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM schedule WHERE schedule_plan_id = :pid', ['pid' => $targetPlanId]),
            'une source non pointée ne descend aucune version : naissance VIDE (le gestionnaire régénère)',
        );
        self::assertNull(self::getContainer()->get(SchedulePlanProvisioner::class)->chosenScheduleIdOfPlan($targetPlanId), 'rien n’est pointé sur une naissance vide');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function adaptedPeriod(User $user, string $title, string $start, string $end): string
    {
        $this->client->request('POST', '/api/calendar_entries', [], [], $this->authHeaders($user) + [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['kind' => 'period', 'title' => $title, 'startDate' => $start, 'endDate' => $end, 'periodType' => 'closure'], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $entryId = (string) $payload['id'];

        $this->client->request('POST', '/api/schedule_plans', [], [], $this->authHeaders($user) + [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['calendarEntryId' => $entryId], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        return $entryId;
    }

    private function planIdOf(Club $club, string $entryId): string
    {
        $this->scopeGucToClub($club->getId());
        $id = $this->em->getConnection()->fetchOne('SELECT id FROM schedule_plan WHERE calendar_entry_id = :eid', ['eid' => $entryId]);
        self::assertNotFalse($id, 'la période adaptée doit porter un plan');

        return (string) $id;
    }

    private function seedPointedVersionWithLockedSlots(Club $club, Season $season, string $planId, string $venueId): string
    {
        $this->scopeGucToClub($club->getId());
        $version = (new Schedule)
            ->setClubId($club->getId())
            ->setSeasonId($season->getId())
            ->setSchedulePlanId($planId)
            ->setName('V1')
            ->setStatus(ScheduleStatus::COMPLETED);
        $this->em->persist($version);
        self::getContainer()->get(SchedulePlanProvisioner::class)->linkSchedule($version);

        // Un slot MANUAL et un slot RESERVATION : les deux origines de verrou à préserver.
        foreach ([[1, '18:00', LockOrigin::MANUAL], [3, '19:00', LockOrigin::RESERVATION]] as $slot) {
            $tpl = (new ScheduleSlotTemplate)
                ->setClubId($club->getId())
                ->setSeasonId($season->getId())
                ->setScheduleId($version->getId())
                ->setTeamId(self::TEAM_ID)
                ->setVenueId($venueId)
                ->setDayOfWeek($slot[0])
                ->setStartTime(new DateTimeImmutable($slot[1]))
                ->setDurationMinutes(90)
                ->setLockLevel(LockLevel::HARD)
                ->setLockOrigin($slot[2]);
            $this->ensureReferencedStructureOf($tpl);
            $this->em->persist($tpl);
        }
        $this->em->flush();
        $this->choosePlanVersion($version);

        return $version->getId();
    }

    /**
     * Les familles ancrées que le geste « Adapter » ne crée PAS tout seul (la grille `VenueTrainingSlot`
     * et la copie des 5 `ImplicitRuleSetting` naissent déjà à l'adaptation ; on ne les re-seed pas,
     * sinon collision sur leur index d'unicité). On dévie une déviation spécifique sur une règle
     * bien-être pour prouver que la copie reprend la VALEUR, pas seulement le nombre.
     */
    private function seedAnchoredFamilies(Club $club, Season $season, string $planId, string $venueId): void
    {
        $this->scopeGucToClub($club->getId());
        $clubId = $club->getId();
        $seasonId = $season->getId();

        // L'équipe existe (clé `(team_id, club_id)`) : si la porte lui a déjà posé sa ligne dans ce plan, elle se décoche.
        $this->ensureTeamRowInPlans(self::TEAM_ID, $clubId, $seasonId);
        $this->ensureTeamRowInPlans(self::CHECKED_TEAM_ID, $clubId, $seasonId);
        $line = $this->em->getRepository(PlanTeam::class)->findOneBy(['schedulePlanId' => $planId, 'teamId' => self::TEAM_ID])
            ?? (new PlanTeam)->setClubId($clubId)->setSeasonId($seasonId)->setSchedulePlanId($planId)->setTeamId(self::TEAM_ID);
        $this->em->persist($line->setParticipating(false));
        // Lot 6, PR 8d : la réservation copiée est celle d'une équipe COCHÉE — celle d'une équipe décochée ne se copie
        // pas ({@see testAReservationOfAnUncheckedTeamIsNotCopiedIntoTheSiblingPlan}).
        $this->em->persist((new Reservation)->setClubId($clubId)->setSeasonId($seasonId)->setSchedulePlanId($planId)->setTeamId(self::CHECKED_TEAM_ID)->setVenueId($venueId)->setDayOfWeek(3)->setStartTime(new DateTimeImmutable('19:00'))->setDurationMinutes(90));
        self::getContainer()->get(PlanComposition::class)->ensureLines($seasonId);
        // Créée après la naissance du plan, l'équipe y reçoit une ligne décochée : on la coche, elle est le témoin coché.
        $checked = $this->em->getRepository(PlanTeam::class)->findOneBy(['schedulePlanId' => $planId, 'teamId' => self::CHECKED_TEAM_ID]);
        self::assertInstanceOf(PlanTeam::class, $checked, 'l\'équipe cochée a sa ligne dans le plan source');
        $this->em->persist($checked->setParticipating(true));
        $venueLine = $this->em->getRepository(PlanVenue::class)->findOneBy(['schedulePlanId' => $planId, 'venueId' => $venueId]);
        self::assertInstanceOf(PlanVenue::class, $venueLine, 'le gymnase a sa ligne dans le plan source');
        $this->em->persist($venueLine->setParticipating(false));

        // Un groupe NOMMÉ : la copie sœur reprend son nom (la naissance, elle, ne le copie pas : `Integration/Plans/PlanBirthTest`).
        $block = (new SharedTrainingBlock)->setClubId($clubId)->setSeasonId($seasonId)->setSchedulePlanId($planId)->setCommonSessions(1)->setLabel('Groupe Barros');
        $this->em->persist($block);
        $this->em->flush();
        $this->em->persist((new SharedTrainingBlockTeam)->setClubId($clubId)->setSeasonId($seasonId)->setSchedulePlanId($planId)->setBlockId($block->getId())->setTeamId(self::TEAM_ID));
        $this->em->flush();

        // Bulle, PR 3a : une règle rangée dans le plan source (famille de niveau plan). Lot 11 : la passerelle vit dans la
        // structure de la saison ; le plan source en porte la case, posée par la porte.
        $this->em->persist((new Constraint)->setClubId($clubId)->setSeasonId($seasonId)->setSchedulePlanId($planId)->setName('Pas le vendredi')
            ->setScope(ConstraintScope::CLUB)->setFamily(ConstraintFamily::DAY)->setRuleType(RuleIntensity::HARD)->setConfig(['forbiddenDays' => [5]]));
        $this->em->persist((new TeamLink)->setClubId($clubId)->setSeasonId($seasonId)->setTeamAId(self::TEAM_ID)
            ->setTeamBId(self::CHECKED_TEAM_ID)->setLinkType(TeamLinkType::NOT_SIMULTANEOUS));
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($seasonId);

        // Une occupation propre au plan source, en plus de la copie de saison née avec lui.
        $this->seedOccupancy($club, $season, $venueId, 5, '10:00', 'Mairie', $planId);

        // Déviation d'une règle bien-être DÉJÀ matérialisée par l'adaptation (pas d'insert : UPDATE).
        $rule = $this->em->getRepository(ImplicitRuleSetting::class)->findOneBy(['schedulePlanId' => $planId, 'ruleKey' => ImplicitRuleKey::COACH_REST_DAY]);
        if ($rule instanceof ImplicitRuleSetting) {
            $rule->setIntensity(RuleIntensity::PREFERRED)->setParams(['minRestDays' => 2]);
            $this->em->flush();
        }
    }

    private function seedSeasonGridSlot(Club $club, Season $season, string $venueId): void
    {
        $this->scopeGucToClub($club->getId());
        $slot = (new VenueTrainingSlot)
            ->setClubId($club->getId())
            ->setSeasonId($season->getId())
            ->setVenueId($venueId)
            ->setDayOfWeek(4)
            ->setStartTime(new DateTimeImmutable('17:30'))
            ->setDurationMinutes(90)
            ->setCapacity(1)
            ->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $this->ensureReferencedStructureOf($slot);
        $this->em->persist($slot);
        $this->em->flush();

        // Une occupation de saison, hors du créneau : copiée dans chaque plan à sa naissance. Le plan
        // cible la porte donc AVANT la copie sœur — sans la purge, il porterait les deux jeux.
        $this->seedOccupancy($club, $season, $venueId, 2, '14:00', 'École', null);
    }

    /**
     * Une occupation posée en base (table `venue_occupancy`, colonnes du contrat du plan), dans la
     * grille de saison (`$planId` nul) ou dans celle d'un plan de période.
     */
    private function seedOccupancy(Club $club, Season $season, string $venueId, int $day, string $start, string $label, ?string $planId): void
    {
        $this->scopeGucToClub($club->getId());
        $this->em->getConnection()->executeStatement(
            'INSERT INTO venue_occupancy (id, version, created_at, updated_at, club_id, season_id, venue_id, day_of_week, start_time, duration_minutes, label, schedule_plan_id)'
            . ' VALUES (:id, 1, now(), now(), :club, :season, :venue, :day, :start, 120, :label, :plan)',
            ['id' => Uuid::v4()->toRfc4122(), 'club' => $club->getId(), 'season' => $season->getId(), 'venue' => $venueId, 'day' => $day, 'start' => $start, 'label' => $label, 'plan' => $planId ?? SeasonPlanOf::id(self::getContainer(), $season->getId())],
        );
    }

    /**
     * Les lignes de chaque famille de niveau plan (catalogue, versions exceptées) portées par un plan, par table, triées
     * et sans ce qui change à la copie (identifiant, version, horodatage, plan). Une colonne qui désigne une ligne du
     * même plan (le groupe d'un membre) est remplacée par la ligne désignée.
     *
     * @return array<string, list<string>>
     */
    private function settingsOf(Club $club, string $planId): array
    {
        $this->scopeGucToClub($club->getId());
        $this->em->clear();
        $catalog = self::getContainer()->get(FamilyCatalog::class);
        $rowsByTable = [];
        foreach ($catalog->all() as $class) {
            // `PlanConstraint` : inerte depuis la bulle (PR 3b), jamais copiée ni écrite.
            if (Level::PLAN !== $catalog->of($class)->level || Schedule::class === $class || PlanConstraint::class === $class) {
                continue;
            }
            $table = $this->em->getClassMetadata($class)->getTableName();
            $rowsByTable[$table] = $this->em->getConnection()->fetchAllAssociative(
                \sprintf('SELECT * FROM %s WHERE schedule_plan_id = :pid', $this->em->getConnection()->quoteIdentifier($table)),
                ['pid' => $planId],
            );
        }
        ksort($rowsByTable);

        // `copied_from_id` change à la copie (la source d'une copie sœur est la source d'origine) : gardé à part par
        // {@see testTheSiblingCopyKeepsTheOriginalSourceOfEachCopiedRuleAndLink}.
        $own = static fn (array $row): array => array_diff_key($row, array_flip(['id', 'version', 'created_at', 'updated_at', 'schedule_plan_id', 'copied_from_id']));
        $byId = [];
        foreach ($rowsByTable as $table => $rows) {
            foreach ($rows as $row) {
                $byId[(string) $row['id']] = $table . json_encode($own($row), \JSON_THROW_ON_ERROR);
            }
        }

        $settings = [];
        foreach ($rowsByTable as $table => $rows) {
            $lines = array_map(
                static fn (array $row): string => json_encode(array_map(
                    static fn (mixed $value): mixed => \is_string($value) && isset($byId[$value]) ? $byId[$value] : $value,
                    $own($row),
                ), \JSON_THROW_ON_ERROR),
                $rows,
            );
            sort($lines);
            $settings[$table] = $lines;
        }

        return $settings;
    }

    /** @param class-string $family */
    private function countAnchored(Club $club, string $family, string $planId): int
    {
        $this->scopeGucToClub($club->getId());
        $this->em->clear();

        return \count($this->em->getRepository($family)->findBy(['schedulePlanId' => $planId]));
    }

    /** @return list<int> les jours de la grille (VenueTrainingSlot) d'un plan, triés */
    private function gridDaysOf(Club $club, string $planId): array
    {
        $this->scopeGucToClub($club->getId());
        $rows = $this->em->getConnection()->fetchFirstColumn('SELECT day_of_week FROM venue_training_slot WHERE schedule_plan_id = :pid', ['pid' => $planId]);
        $days = array_map(static fn (mixed $v): int => (int) $v, $rows);
        sort($days);

        return $days;
    }

    /** @return list<string> la signature triée des placements d'une version (team:venue:jour:HH:MM:lock) */
    private function slotSignature(Club $club, string $scheduleId): array
    {
        $this->scopeGucToClub($club->getId());
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT team_id, venue_id, day_of_week, start_time, lock_level FROM schedule_slot_template WHERE schedule_id = :sid',
            ['sid' => $scheduleId],
        );
        $sig = array_map(
            static fn (array $r): string => \sprintf('%s:%s:%s:%s:%s', $r['team_id'], $r['venue_id'], $r['day_of_week'], mb_substr((string) $r['start_time'], 0, 5), $r['lock_level']),
            $rows,
        );
        sort($sig);

        return $sig;
    }

    /** @return list<string> les origines de verrou distinctes */
    private function distinctLockOrigins(Club $club, string $scheduleId): array
    {
        $this->scopeGucToClub($club->getId());
        $rows = $this->em->getConnection()->fetchFirstColumn('SELECT DISTINCT lock_origin FROM schedule_slot_template WHERE schedule_id = :sid AND lock_origin IS NOT NULL', ['sid' => $scheduleId]);

        return array_map(static fn (mixed $v): string => (string) $v, $rows);
    }

    /**
     * @return array{0: User, 1: Club, 2: Season}
     */
    private function createClubWithSeason(): array
    {
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('Club copie sœur');
        $club->setSlug('club-sib-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('SIB' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('sib' . $uid . '@test.com');
        $user->setFirstName('Si');
        $user->setLastName('Bling');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());

        $membership = new ClubUser;
        $membership->setClubId($club->getId());
        $membership->setUserId($user->getId());
        $membership->setRole('admin');
        $membership->setIsActive(true);
        $this->em->persist($membership);

        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName('2025-2026');
        $season->setStartDate(new DateTimeImmutable('2025-08-01'));
        $season->setEndDate(new DateTimeImmutable('2026-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();

        self::getContainer()->get(SchedulePlanProvisioner::class)->ensureSeasonPlan($season);
        $this->em->flush();

        return [$user, $club, $season];
    }

    private function venue(Club $club, Season $season): Venue
    {
        $this->scopeGucToClub($club->getId());
        $venue = $this->newVenue($club->getId(), $season->getId(), 'Gymnase de la copie');
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    /**
     * @return array{HTTP_AUTHORIZATION: string}
     */
    private function authHeaders(User $user): array
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }
}
