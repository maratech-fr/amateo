<?php

declare(strict_types=1);

namespace App\Tests\Integration\Plans;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\CoachPlayerMembership;
use App\Entity\Schedule;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ScheduleStatus;
use App\Enum\TeamCoachRole;
use App\Message\GenerateScheduleMessage;
use App\MessageHandler\GenerateScheduleHandler;
use App\Plans\StructureMark;
use App\Service\EngineClient;
use App\Service\EntityCascadeDeleter;
use App\Service\PeriodPlanTranscriber;
use App\Service\RequestIdContext;
use App\Service\SchedulePlanProvisioner;
use App\Tests\ComposesPlanTeamsTrait;
use App\Tests\ComposesPlanVenuesTrait;
use App\Tests\LoadsVersionDecorTrait;
use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Promesse (lot 12, PR 2, lignes 7, 9, 12, 30 et 31 du plan) : une écriture de structure — par l'écran, une commande ou
 * un import FFBB, hors requête HTTP comprise — marque « La structure du club a changé : ce planning est à revoir » tout
 * plan de la saison, planning de saison compris, NON TERMINÉ, qui a déjà une version réussie et où l'objet est coché ;
 * jamais une période où il est écarté, terminée ou jamais générée ; jamais un renommage, un adjoint, le destinataire des
 * vœux, l'ordre seul ni un rang réécrit à la même valeur ; jamais un seed (`StructureMark::withoutMarking`). La
 * validation ne marque plus rien : elle éteint la marque du plan validé. Seule une version RÉUSSIE du plan, NÉE APRÈS la
 * marque, l'éteint aussi (une génération lancée avant et finie après, ou en échec, n'éteint rien ; une transcription
 * réussie l'éteint).
 *
 * Décor : `LoadsVersionDecorTrait` — un club de démonstration dont le jour est le 20/02/2027 (`ClubDay`), une saison
 * 2026-2027, l'équipe SM1 tenue par Alix, le gymnase Nord, le planning de saison en vigueur avec sa copie ; puis quatre
 * périodes nées du geste (`provisionPeriodPlan`) : Noël (19/12 → 03/01, terminée), février (13/02 → 28/02, en cours,
 * SM1 et Nord cochés), Pâques (10/04 → 25/04, à venir, SM1 et Nord écartés) — chacune avec une version réussie — et le
 * pont de l'Ascension (06/05 → 09/05, à venir, tout coché, jamais généré). La marque se lit dans sa colonne
 * (`schedule_plan.structure_changed_at`).
 *
 * Les autres écrivains de la marque : la suppression (`Integration/Service/DeletionImpactParityTest`, et le scénario de
 * `supprimer-emporte-ce-qui-en-depend.feature`), la passerelle (`les-passerelles-vivent-dans-la-structure.feature`).
 * Jumeau Behat de la règle (un cas qui marque, un qui ne marque pas) : `chaque-planning-vit-dans-sa-bulle.feature`,
 * scénario « Une écriture de structure marque les plannings générés où l'objet est coché » ; ici, tous les cas
 * (logique à nombreux cas). Le geste de bout en bout (« Ne pas retravailler ») : `valider-des-modifications-sans-regenerer.feature`.
 * Isolation entre clubs : `Security/PlanCompositionTenantIsolationTest`.
 */
#[Group('integration')]
final class StructureChangeMarkTest extends WebTestCase
{
    use ComposesPlanTeamsTrait;
    use ComposesPlanVenuesTrait;
    use LoadsVersionDecorTrait;

    private const string TODAY = '2027-02-20';

    private const string ENGINE_COMPLETED = '{"status":"completed","score":0,"slots":[],"diagnostics":[]}';

    private const string ENGINE_FAILED = '{"status":"failed","score":0,"slots":[],"diagnostics":[]}';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /** Ce que le moteur simulé rend à une génération (`/generate`) ; tout autre appel (contrôle) reçoit un verdict valide. */
    private string $engineGenerateResult = self::ENGINE_COMPLETED;

    private string $teamId = '';

    private string $venueId = '';

    /** @var array{christmas: string, february: string, easter: string, never: string} */
    private array $plans;

    /** @return iterable<string, array{Closure(self): void}> */
    public static function structureChanges(): iterable
    {
        yield 'équipe : son rang change' => [static function (self $test): void {
            $test->changeTheTeamRank();
        }];
        yield 'équipe : sa catégorie change' => [static function (self $test): void {
            $test->changeTheTeamCategory();
        }];
        yield 'gymnase : il devient divisible' => [static function (self $test): void {
            $test->makeTheVenueSplittable();
        }];
        yield 'coach principal : remplacé' => [static function (self $test): void {
            $test->replaceTheMainCoach();
        }];
        yield 'coach joueur : il rejoint l\'équipe comme joueur' => [static function (self $test): void {
            $test->addACoachPlayerMembership();
        }];
    }

    /** @return iterable<string, array{Closure(self): void}> */
    public static function writesThatChangeNoStructure(): iterable
    {
        yield 'équipe : renommée' => [static function (self $test): void {
            $test->scopeGucToClub($test->clubId);
            $test->loadTeamEntity()->setName('SM1 renommée');
            $test->em->flush();
        }];
        yield 'équipe : son ordre seul change' => [static function (self $test): void {
            $test->scopeGucToClub($test->clubId);
            $test->loadTeamEntity()->setTierOrder(5);
            $test->em->flush();
        }];
        yield 'équipe : son rang réécrit à la même valeur' => [static function (self $test): void {
            $test->scopeGucToClub($test->clubId);
            $test->loadTeamEntity()->setPriorityTierId(1);
            $test->em->flush();
        }];
        yield 'coach adjoint : ajouté' => [static function (self $test): void {
            $test->addACoach(TeamCoachRole::ASSISTANT);
        }];
        yield 'coach principal : il devient destinataire des vœux' => [static function (self $test): void {
            $test->scopeGucToClub($test->clubId);
            $test->mainLink()->setWishRecipient(true);
            $test->em->flush();
        }];
    }

    /**
     * Les quatre familles de structure (`Team`, `Venue`, `TeamCoach`, `CoachPlayerMembership`) : l'écriture elle-même,
     * ORM et hors requête HTTP, sans aucune validation, marque le planning de saison et février (non terminés, générés,
     * objet coché) ; ni Pâques (objet écarté), ni Noël (terminée), ni l'Ascension (jamais générée).
     *
     * @param Closure(self): void $change
     */
    #[DataProvider('structureChanges')]
    public function testAStructureWriteMarksTheGeneratedUnfinishedPlansWhereItsObjectIsChecked(Closure $change): void
    {
        $change($this);

        self::assertSame(
            ['season' => true, 'christmas' => false, 'february' => true, 'easter' => false, 'never' => false],
            $this->marks(),
            'saison et février sont « à revoir » ; ni Pâques (écarté), ni Noël (terminée), ni l\'Ascension (jamais générée)',
        );
    }

    /**
     * Ce qui n'est pas une structure que le solveur lit — un nom, un adjoint, le destinataire des vœux, l'ordre seul, un
     * rang réécrit à la même valeur — ne marque aucun planning.
     *
     * @param Closure(self): void $write
     */
    #[DataProvider('writesThatChangeNoStructure')]
    public function testAWriteThatChangesNoStructureMarksNothing(Closure $write): void
    {
        $write($this);

        self::assertSame(['season' => false, 'christmas' => false, 'february' => false, 'easter' => false, 'never' => false], $this->marks(), 'aucun planning n\'est « à revoir »');
    }

    /**
     * « Régénérer puis valider » (`POST /api/schedules/{id}/validate`) : la validation ne marque plus rien, elle éteint la
     * marque du planning de saison validé ; février, marqué par l'écriture, le reste (son propre geste). La version
     * régénérée est née avant le changement : son succès n'éteint rien, seule la validation éteint.
     */
    public function testValidatingClearsTheSeasonMarkAndLeavesThePeriodMarked(): void
    {
        $regenerated = $this->regeneratedSeasonVersionBornAnHourAgo();
        $this->replaceTheMainCoach();
        self::assertSame(['season' => true, 'christmas' => false, 'february' => true, 'easter' => false, 'never' => false], $this->marks(), 'témoin : l\'écriture a marqué saison et février');

        $this->call('POST', '/api/schedules/' . $regenerated . '/validate');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        self::assertSame(['season' => false, 'christmas' => false, 'february' => true, 'easter' => false, 'never' => false], $this->marks(), 'valider éteint la saison, février reste « à revoir »');
    }

    /** Valider ne marque aucun plan : marques effacées après le changement de coach, la validation n'en pose aucune. */
    public function testValidatingMarksNoPlan(): void
    {
        $regenerated = $this->regeneratedSeasonVersionBornAnHourAgo();
        $this->replaceTheMainCoach();
        $this->scopeGucToClub($this->clubId);
        $this->em->getConnection()->executeStatement('UPDATE schedule_plan SET structure_changed_at = NULL WHERE club_id = ?', [$this->clubId]);

        $this->call('POST', '/api/schedules/' . $regenerated . '/validate');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        self::assertSame(['season' => false, 'christmas' => false, 'february' => false, 'easter' => false, 'never' => false], $this->marks(), 'valider ne marque aucune période');
    }

    /**
     * Une équipe créée après la naissance des périodes marque les plans générés non terminés : le planning de saison (où
     * elle naît cochée), février et Pâques (où elle arrive décochée) ; ni Noël (terminée), ni l'Ascension (jamais générée).
     * Angle second, sur un axe §7.1 (cycle des plans), qui seul couvre la période terminée ; jumeau Behat :
     * `chaque-planning-vit-dans-sa-bulle.feature`, scénario « Une équipe ou un gymnase créé après la naissance d'une
     * période y arrive décoché ».
     */
    public function testATeamCreatedAfterTheBirthMarksTheGeneratedUnfinishedPlans(): void
    {
        $this->loadTeam('U15 créée en cours de saison');

        self::assertSame(['season' => true, 'christmas' => false, 'february' => true, 'easter' => true, 'never' => false], $this->marks(), 'les plans générés non terminés sont « à revoir », jamais une période jamais générée');
    }

    /**
     * Un seed rejoué sur un club qui a des versions (ligne 31) : sous `withoutMarking`, changer un coach, créer une équipe
     * et en supprimer une ne marque aucun planning ; la marque est rétablie après — une écriture suivante marque.
     */
    public function testWritesUnderWithoutMarkingMarkNothingAndMarkingResumesAfter(): void
    {
        $mark = self::getContainer()->get(StructureMark::class);
        $result = $mark->withoutMarking(function (): string {
            $this->replaceTheMainCoach();
            $created = $this->loadTeam('U17 du seed');
            $this->scopeGucToClub($this->clubId);
            self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfTeam($created);
            $this->em->remove($created);
            $this->em->flush();

            return 'seedé';
        });

        self::assertSame('seedé', $result, 'withoutMarking rend la valeur du seed');
        self::assertSame(['season' => false, 'christmas' => false, 'february' => false, 'easter' => false, 'never' => false], $this->marks(), 'un seed ne marque aucun planning');

        $this->changeTheTeamRank();
        self::assertTrue($this->marks()['season'], 'après le seed, une écriture marque de nouveau');
    }

    /** Un seed qui échoue en cours de route ne laisse pas la marque éteinte : une écriture suivante marque. */
    public function testMarkingResumesAfterASeedThatThrows(): void
    {
        $mark = self::getContainer()->get(StructureMark::class);
        try {
            $mark->withoutMarking(static function (): never {
                throw new RuntimeException('seed interrompu');
            });
            self::fail('l\'exception du seed remonte');
        } catch (RuntimeException $interrupted) {
            self::assertSame('seed interrompu', $interrupted->getMessage());
        }

        $this->changeTheTeamRank();
        self::assertTrue($this->marks()['season'], 'après un seed interrompu, une écriture marque de nouveau');
    }

    /**
     * Une version de février née AVANT la marque, générée et finie après, n'éteint rien ; une version née après, réussie,
     * l'éteint (témoin positif : sans lui, « n'éteint rien » serait vrai d'une extinction jamais écrite).
     */
    public function testOnlyASuccessfulVersionBornAfterTheMarkClearsIt(): void
    {
        $before = $this->draftVersionOf($this->plans['february'], new DateTimeImmutable('-1 hour'));
        $this->replaceTheMainCoach();
        $this->markDatesFromAMinuteAgo($this->plans['february']);

        $this->generate($before, self::ENGINE_COMPLETED);
        self::assertTrue($this->marks()['february'], 'une version née avant la marque, finie après, ne l\'éteint pas');

        $this->generate($this->draftVersionOf($this->plans['february']), self::ENGINE_COMPLETED);
        self::assertFalse($this->marks()['february'], 'une version née après la marque, réussie, l\'éteint');
    }

    /** Une génération née après la marque, mais en échec, n'éteint rien. */
    public function testAFailedGenerationDoesNotClearTheMark(): void
    {
        $this->replaceTheMainCoach();
        $this->markDatesFromAMinuteAgo($this->plans['february']);

        $this->generate($this->draftVersionOf($this->plans['february']), self::ENGINE_FAILED);

        self::assertTrue($this->marks()['february'], 'une génération en échec n\'éteint pas « à revoir »');
    }

    /**
     * « Partir du planning de saison » (la transcription) fait naître une version réussie après la marque : elle l'éteint.
     * La transcription n'accepte qu'un plan sans version, et seul un plan qui en a une réussie se marque : le chemin réel
     * est février marqué (sa version réussie née avant la marque), puis sa seule version supprimée par le gestionnaire —
     * la suppression n'éteint pas la marque (témoin) —, puis transcrit.
     */
    public function testATranscriptionClearsTheMark(): void
    {
        $this->replaceTheMainCoach();
        $this->markDatesFromAMinuteAgo($this->plans['february']);

        $versionBornBeforeTheMark = $this->loadScalar('SELECT id FROM schedule WHERE schedule_plan_id = ?', [$this->plans['february']]);
        self::assertIsString($versionBornBeforeTheMark, 'témoin : février a sa version réussie née avant la marque');
        $this->call('DELETE', '/api/schedules/' . $versionBornBeforeTheMark);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame(0, (int) $this->loadScalar('SELECT COUNT(*) FROM schedule WHERE schedule_plan_id = ?', [$this->plans['february']]), 'témoin : février n\'a plus de version');
        self::assertTrue($this->marks()['february'], 'témoin : supprimer la version n\'éteint pas « à revoir »');

        $this->scopeGucToClub($this->clubId);
        $result = self::getContainer()->get(PeriodPlanTranscriber::class)->transcribe($this->plans['february']);
        $this->em->clear();
        self::assertSame(ScheduleStatus::COMPLETED->value, $this->loadScalar('SELECT status FROM schedule WHERE id = ?', [$result->scheduleId]), 'témoin : la transcription aboutit');

        self::assertFalse($this->marks()['february'], 'une transcription réussie, née après la marque, l\'éteint');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::getContainer()->set(EngineClient::class, new EngineClient(new MockHttpClient(function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/generate')) {
                return new MockResponse($this->engineGenerateResult, ['http_code' => 200]);
            }

            return new MockResponse('{"valid":true,"violations":[],"metrics":{"solver_version":"cp-sat","nb_variables":0,"nb_constraints":0,"wall_time_ms":0}}', ['http_code' => 200]);
        }), new RequestIdContext));
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seedLoadClub('structure');
        $club = $this->em->find(Club::class, $this->clubId);
        self::assertInstanceOf(Club::class, $club);
        $club->setIsDemo(true)->setSimulatedToday(new DateTimeImmutable(self::TODAY));
        $this->em->flush();

        $team = $this->loadTeam('SM1');
        $this->teamId = $team->getId();
        $this->venueId = $this->loadVenue('Gymnase Nord')->getId();
        $coach = $this->newCoach($this->clubId, $this->seasonId, 'Alix', 'Ancien');
        $this->em->persist($coach);
        $this->em->flush();
        $this->em->persist((new TeamCoach)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setTeamId($this->teamId)->setCoachId($coach->getId())->setRole(TeamCoachRole::MAIN));
        $this->em->flush();
        $inForce = $this->loadVersionOf($this->soclePlanId);
        $this->scopeGucToClub($this->clubId);
        self::assertTrue(self::getContainer()->get(SchedulePlanProvisioner::class)->choose($inForce), 'témoin : le planning de saison est en vigueur');
        $this->makeLoaded($inForce);
        $this->em->flush();

        $this->plans = [
            'christmas' => $this->periodPlan('Vacances de Noël', '2026-12-19', '2027-01-03'),
            'february' => $this->periodPlan('Vacances de février', '2027-02-13', '2027-02-28'),
            'easter' => $this->periodPlan('Vacances de Pâques', '2027-04-10', '2027-04-25'),
            'never' => $this->periodPlan('Pont de l\'Ascension', '2027-05-06', '2027-05-09'),
        ];
        $this->scopeGucToClub($this->clubId);
        $this->teamLine($this->plans['easter'], $this->teamId)->setParticipating(false);
        $this->venueLine($this->plans['easter'], $this->venueId)->setParticipating(false);
        $this->em->flush();
        foreach (['christmas', 'february', 'easter'] as $generated) {
            $this->loadVersionOf($this->plans[$generated]);
        }
        foreach (['christmas', 'february', 'never'] as $period) {
            self::assertTrue($this->teamLine($this->plans[$period], $this->teamId)->isParticipating(), 'témoin : SM1 est cochée dans ' . $period);
            self::assertTrue($this->venueLine($this->plans[$period], $this->venueId)->isParticipating(), 'témoin : Nord est coché dans ' . $period);
        }
        self::assertSame(['season' => false, 'christmas' => false, 'february' => false, 'easter' => false, 'never' => false], $this->marks(), 'témoin : aucun plan n\'est marqué avant le changement');
    }

    /** Une version réussie du planning de saison, chargée, née une heure avant le changement qui suit. */
    private function regeneratedSeasonVersionBornAnHourAgo(): string
    {
        $regenerated = $this->loadVersionOf($this->soclePlanId);
        $this->makeLoaded($regenerated);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE schedule SET created_at = now() - interval \'1 hour\' WHERE id = ?', [$regenerated->getId()]);

        return $regenerated->getId();
    }

    private function changeTheTeamCategory(): void
    {
        $this->scopeGucToClub($this->clubId);
        $this->loadTeamEntity()->setSportCategoryId($this->categoryIds['U15']);
        $this->em->flush();
    }

    private function addACoach(TeamCoachRole $role): void
    {
        $this->scopeGucToClub($this->clubId);
        $coach = $this->newCoach($this->clubId, $this->seasonId, 'Dany', 'Adjoint');
        $this->em->persist($coach);
        $this->em->flush();
        $this->em->persist((new TeamCoach)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setTeamId($this->teamId)->setCoachId($coach->getId())->setRole($role));
        $this->em->flush();
    }

    private function mainLink(): TeamCoach
    {
        $link = $this->em->getRepository(TeamCoach::class)->findOneBy(['teamId' => $this->teamId, 'role' => TeamCoachRole::MAIN]);
        self::assertInstanceOf(TeamCoach::class, $link);

        return $link;
    }

    private function changeTheTeamRank(): void
    {
        $this->scopeGucToClub($this->clubId);
        $this->loadTeamEntity()->setPriorityTierId(2);
        $this->em->flush();
    }

    private function makeTheVenueSplittable(): void
    {
        $this->scopeGucToClub($this->clubId);
        $venue = $this->em->find(Venue::class, $this->venueId);
        self::assertInstanceOf(Venue::class, $venue);
        $venue->setCanSplit(true);
        $this->em->flush();
    }

    private function replaceTheMainCoach(): void
    {
        $this->scopeGucToClub($this->clubId);
        $link = $this->em->getRepository(TeamCoach::class)->findOneBy(['teamId' => $this->teamId, 'role' => TeamCoachRole::MAIN]);
        self::assertInstanceOf(TeamCoach::class, $link);
        $this->em->remove($link);
        $successor = $this->newCoach($this->clubId, $this->seasonId, 'Bao', 'Nouveau');
        $this->em->persist($successor);
        $this->em->flush();
        $this->em->persist((new TeamCoach)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setTeamId($this->teamId)->setCoachId($successor->getId())->setRole(TeamCoachRole::MAIN));
        $this->em->flush();
    }

    private function addACoachPlayerMembership(): void
    {
        $this->scopeGucToClub($this->clubId);
        $player = $this->newCoach($this->clubId, $this->seasonId, 'Cam', 'Joueur');
        $this->em->persist($player);
        $this->em->flush();
        $this->em->persist((new CoachPlayerMembership)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setCoachId($player->getId())->setTeamId($this->teamId));
        $this->em->flush();
    }

    private function loadTeamEntity(): Team
    {
        $team = $this->em->find(Team::class, $this->teamId);
        self::assertInstanceOf(Team::class, $team);

        return $team;
    }

    /** Un plan de période né du geste, pour une entrée de vacances datée. */
    private function periodPlan(string $title, string $start, string $end): string
    {
        $this->scopeGucToClub($this->clubId);
        $entry = (new CalendarEntry)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setKind(CalendarEntryKind::PERIOD)
            ->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle($title)
            ->setStartDate(new DateTimeImmutable($start))->setEndDate(new DateTimeImmutable($end));
        $this->em->persist($entry);
        $this->em->flush();
        $planId = self::getContainer()->get(SchedulePlanProvisioner::class)->provisionPeriodPlan($entry->getId());
        self::assertIsString($planId, 'décor : la période porte son plan');
        $this->em->flush();

        return $planId;
    }

    /** Un brouillon de version du plan, né à `$bornAt` (maintenant par défaut). */
    private function draftVersionOf(string $planId, ?DateTimeImmutable $bornAt = null): string
    {
        $this->scopeGucToClub($this->clubId);
        $version = (new Schedule)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setName('V')->setStatus(ScheduleStatus::DRAFT)->setSchedulePlanId($planId);
        if ($bornAt instanceof DateTimeImmutable) {
            $version->setCreatedAt($bornAt);
        }
        $this->em->persist($version);
        self::getContainer()->get(SchedulePlanProvisioner::class)->linkSchedule($version);
        $this->em->flush();

        return $version->getId();
    }

    /**
     * Lancer la génération (le brouillon passe en attente, comme au geste « Générer »), puis le handler réel sur le moteur
     * simulé ; témoin : la version atteint le statut attendu.
     */
    private function generate(string $versionId, string $engineResult): void
    {
        $this->engineGenerateResult = $engineResult;
        $this->scopeGucToClub($this->clubId);
        $version = $this->em->find(Schedule::class, $versionId);
        self::assertInstanceOf(Schedule::class, $version);
        $version->setStatus(ScheduleStatus::PENDING);
        $this->em->flush();
        $this->em->clear();
        $this->clearGuc();
        $handler = self::getContainer()->get(GenerateScheduleHandler::class);
        $handler(new GenerateScheduleMessage(scheduleId: $versionId, clubId: $this->clubId));
        $expected = self::ENGINE_COMPLETED === $engineResult ? ScheduleStatus::COMPLETED : ScheduleStatus::FAILED;
        self::assertSame($expected->value, $this->loadScalar('SELECT status FROM schedule WHERE id = ?', [$versionId]), 'témoin : la génération atteint son statut');
    }

    /**
     * Pointage : la marque date d'une minute (la naissance d'une version et la marque tombent sinon dans la même seconde,
     * et « née après » ne se distinguerait plus de « née en même temps »).
     */
    private function markDatesFromAMinuteAgo(string $planId): void
    {
        $this->scopeGucToClub($this->clubId);
        $this->em->getConnection()->executeStatement(
            'UPDATE schedule_plan SET structure_changed_at = structure_changed_at - interval \'1 minute\' WHERE id = ?',
            [$planId],
        );
        self::assertTrue($this->marks()['february'], 'témoin : février est marqué après l\'écriture de structure');
    }

    /** @return array{season: bool, christmas: bool, february: bool, easter: bool, never: bool} */
    private function marks(): array
    {
        $marks = [];
        foreach (['season' => $this->soclePlanId] + $this->plans as $key => $planId) {
            $marks[$key] = (bool) $this->loadScalar('SELECT structure_changed_at IS NOT NULL FROM schedule_plan WHERE id = ?', [$planId]);
        }

        return $marks;
    }

    /** @param array<string, mixed> $body */
    private function call(string $method, string $url, array $body = []): void
    {
        $this->client->request($method, $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], 'GET' === $method ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR));
    }
}
