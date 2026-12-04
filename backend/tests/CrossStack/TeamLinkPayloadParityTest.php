<?php

declare(strict_types=1);

namespace App\Tests\CrossStack;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\PlanTeamLink;
use App\Entity\Schedule;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamLink;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamLinkType;
use App\Plans\PlanComposition;
use App\Plans\SoclePlan;
use App\Service\ScheduleConstraintBuilder;
use App\State\Processor\TeamLinkStateProcessor;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClassConstant;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * NR BLOQUANT — axes backend↔engine contract + pipeline de génération (§7.1).
 *
 * Promesse : la demande d'entraînement d'un planning porte EXACTEMENT les passerelles que CE planning respecte —
 * ses cases cochées, avec l'intensité de la case, sous l'identifiant de la passerelle — et aucune autre.
 *
 * Lot 11 (T1, T2, T3, T8) : la passerelle vit dans la structure de la saison (aucun plan, aucune copie) ; chaque
 * planning porte une case (`PlanTeamLink` : cochée ou non, intensité propre). Une passerelle créée après coup arrive
 * DÉCOCHÉE dans un planning déjà validé, COCHÉE dans un planning en préparation. Le bloc reste FILTRÉ au roster du
 * payload : une équipe hors du planning fait ABANDONNER son lien — jamais un teamId fantôme.
 *
 * Falsifié dans les DEUX sens : une case cochée DOIT apparaître (un builder qui émettrait [] échoue) ET une case
 * décochée, ou un lien dont une équipe est hors roster, NE doit PAS apparaître ; l'égalité exacte fait tomber toute
 * passerelle fantôme et toute intensité lue sur la structure au lieu de la case. Le plafond de 50 par saison et le
 * refus d'une passerelle créée « dans un planning » se prouvent par la route : `Api/PlanRulesApiTest`.
 */
#[Group('phase1')]
#[Group('integration')]
final class TeamLinkPayloadParityTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use ProvisionsPeriodPlanTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private ScheduleConstraintBuilder $builder;

    /**
     * Le cap de saisie backend est un MIROIR MANUEL de `MAX_TEAM_LINKS` (engine,
     * input_schema.py) — même régime que CONTRACT_VERSION : pas de codegen, l'égalité
     * est une discipline, et une discipline non testée dérive (la version l'a prouvé
     * deux fois). Sans cette égalité, la 51ᵉ passerelle passerait la saisie et ferait
     * 422-FAILED la GÉNÉRATION — une panne loin de sa cause.
     */
    public function testWriteCapMirrorsTheEngineEdgeCap(): void
    {
        $schema = file_get_contents(__DIR__ . '/../../../engine/app/schemas/input_schema.py');
        self::assertIsString($schema);
        self::assertSame(1, preg_match('/^MAX_TEAM_LINKS = (\d+)$/m', $schema, $m), 'MAX_TEAM_LINKS introuvable dans input_schema.py — le motif a changé, ce garde est aveugle.');

        $mirrored = new ReflectionClassConstant(TeamLinkStateProcessor::class, 'MAX_TEAM_LINKS');

        self::assertSame((int) $m[1], $mirrored->getValue(), 'Le cap de saisie backend a dérivé du cap au bord engine — recaler les DEUX littéraux ensemble.');
    }

    /**
     * Sens 1 — le planning de saison (jamais validé : la passerelle y naît cochée) émet sa case cochée avec
     * l'intensité DE LA CASE, pas celle de la structure (préférée ici, la case passée en obligatoire). Rangée `HARD`
     * (un seul vocabulaire, lot 9 PR 2), elle part `MANDATORY`, le mot que lit le moteur. Un builder émettant [] échoue,
     * un builder qui lirait l'intensité de la structure aussi.
     */
    public function testACheckedCaseIsEmittedWithTheIntensityOfTheCase(): void
    {
        [$club, $season] = $this->seed();
        $t1 = $this->team($club, $season);
        $t2 = $this->team($club, $season);

        $link = $this->teamLink($club, $season, $t1, $t2, RuleIntensity::PREFERRED);
        $seasonPlanId = $this->seasonPlanId($season);
        $case = $this->caseOf($seasonPlanId, $link);
        self::assertTrue($case->isParticipating(), 'témoin : un planning jamais validé reçoit la passerelle cochée');
        $case->setTrainingIntensity(RuleIntensity::HARD);
        $this->em->flush();

        self::assertSame([$this->row($link, 'MANDATORY')], $this->emitted($seasonPlanId), 'le planning émet sa case cochée, avec l\'intensité de la case');
    }

    /**
     * Sens 2 — une case DÉCOCHÉE n'est pas émise : la passerelle existe dans la structure, ce planning ne la respecte
     * pas. Un builder qui lirait toutes les passerelles de la saison échoue.
     */
    public function testAnUncheckedCaseIsNotEmitted(): void
    {
        [$club, $season] = $this->seed();
        $t1 = $this->team($club, $season);
        $t2 = $this->team($club, $season);

        $link = $this->teamLink($club, $season, $t1, $t2, RuleIntensity::HARD);
        $seasonPlanId = $this->seasonPlanId($season);
        $this->caseOf($seasonPlanId, $link)->setParticipating(false);
        $this->em->flush();

        self::assertSame([], $this->emitted($seasonPlanId), 'une case décochée n\'est pas émise');
    }

    /**
     * T3 : une passerelle créée APRÈS coup arrive décochée dans une période déjà validée (sa demande ne la porte
     * pas), cochée dans une période en préparation (sa demande la porte, sous l'identifiant de la passerelle). Le
     * planning de saison, jamais validé, la porte aussi.
     */
    public function testALinkCreatedLaterReachesOnlyThePlansInPreparation(): void
    {
        [$club, $season] = $this->seed();
        $t1 = $this->team($club, $season);
        $t2 = $this->team($club, $season);
        $validatedEntry = $this->holidayPeriod($club, $season, '2025-10-20', '2025-10-26');
        $validated = $this->planIdOf($validatedEntry);
        $this->validatePeriod($season, $validatedEntry);
        $preparing = $this->planIdOf($this->holidayPeriod($club, $season, '2026-02-16', '2026-02-22'));

        $link = $this->teamLink($club, $season, $t1, $t2, RuleIntensity::PREFERRED);

        self::assertFalse($this->caseOf($validated, $link)->isParticipating(), 'la période validée reçoit la passerelle décochée');
        self::assertSame([], $this->emitted($validated), 'la période validée n\'émet pas la passerelle créée après elle');
        self::assertSame([$this->row($link, 'PREFERRED')], $this->emitted($preparing), 'la période en préparation émet la passerelle, sous son identifiant');
        self::assertSame([$this->row($link, 'PREFERRED')], $this->emitted($this->seasonPlanId($season)), 'le planning de saison jamais validé l\'émet aussi');
    }

    /**
     * Q2 du fondateur : l'intensité se règle PAR PLANNING. La même passerelle part préférée du planning de saison
     * et obligatoire d'une période dont la case a été passée en obligatoire ; aucune des deux ne déteint sur l'autre.
     */
    public function testTheSameLinkCarriesTheIntensityOfEachPlan(): void
    {
        [$club, $season] = $this->seed();
        $t1 = $this->team($club, $season);
        $t2 = $this->team($club, $season);
        $period = $this->planIdOf($this->holidayPeriod($club, $season));

        $link = $this->teamLink($club, $season, $t1, $t2, RuleIntensity::PREFERRED);
        $this->caseOf($period, $link)->setTrainingIntensity(RuleIntensity::HARD);
        $this->em->flush();

        self::assertSame([$this->row($link, 'MANDATORY')], $this->emitted($period), 'la période émet l\'intensité de sa case');
        self::assertSame([$this->row($link, 'PREFERRED')], $this->emitted($this->seasonPlanId($season)), 'le planning de saison garde la sienne');
    }

    /**
     * Roster de période : une équipe DÉSACTIVÉE pour la période sort du payload, donc toute passerelle la nommant
     * est ABANDONNÉE, même cochée ; la passerelle dont les deux équipes restent actives, elle, survit (née avant la
     * période, sa case y vient du planning de saison). Un builder aveugle au roster émettrait le lien fantôme → échoue.
     */
    public function testPeriodPayloadDropsLinkWhenATeamIsDeactivated(): void
    {
        [$club, $season] = $this->seed();
        $t1 = $this->team($club, $season);
        $t2 = $this->team($club, $season);
        $t3 = $this->team($club, $season);
        $this->em->flush();

        // Deux passerelles : {t1,t2} (survit) et {t1,t3} (t3 désactivée pour la période → tombe).
        $kept = $this->teamLink($club, $season, $t1, $t2, RuleIntensity::PREFERRED);
        $dropped = $this->teamLink($club, $season, $t1, $t3, RuleIntensity::HARD);

        $entry = $this->holidayPeriod($club, $season);
        $planId = $this->planIdOf($entry);
        $this->deactivateForPeriod($club, $season, $planId, $t3);
        $this->em->flush();

        $payload = $this->builder->buildForPlan($planId);

        // La passerelle {t1,t2} survit, EXACTEMENT ; {t1,t3} est absente.
        self::assertSame(
            [[
                'id' => $kept->getId(),
                'teamAId' => $kept->getTeamAId(),
                'teamBId' => $kept->getTeamBId(),
                'intensity' => 'PREFERRED',
            ]],
            $payload['teamLinks'],
            'le lien nommant une équipe désactivée est abandonné ; l\'autre survit exactement',
        );

        // Aucun teamId de l'équipe désactivée ne fuit dans le bloc émis.
        $emitted = array_merge(
            array_column($payload['teamLinks'], 'teamAId'),
            array_column($payload['teamLinks'], 'teamBId'),
        );
        self::assertNotContains($t3->getId(), $emitted, 'une équipe hors roster ne doit pas fuir');
        self::assertNotContains($dropped->getId(), array_column($payload['teamLinks'], 'id'), 'le lien abandonné ne doit pas apparaître');
    }

    /**
     * Aucune passerelle stockée ⇒ bloc VIDE : chemin byte-identique côté moteur (default_factory=list).
     */
    public function testNoLinkEmitsEmptyBlock(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season);
        $this->em->flush();

        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        self::assertSame([], $payload['teamLinks']);
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->builder = self::getContainer()->get(ScheduleConstraintBuilder::class);
    }

    private function team(Club $club, Season $season): Team
    {
        $team = new Team;
        $team->setClubId($club->getId());
        $team->setSeasonId($season->getId());
        $team->setSportCategoryId($this->uuid());
        $team->setPriorityTierId(3);
        $team->setName('T' . substr($this->uuid(), 0, 6));
        $team->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);

        return $team;
    }

    /**
     * La passerelle de structure (aucun plan), puis la naissance de ses cases dans chaque planning de la saison : le
     * geste que fait la création par l'API (`ensureLines`, seul lieu où une case naît, T3).
     */
    private function teamLink(Club $club, Season $season, Team $a, Team $b, RuleIntensity $intensity): TeamLink
    {
        // Normalise le couple (teamAId < teamBId) comme le fait le processor.
        $teamAId = $a->getId();
        $teamBId = $b->getId();
        if (strcasecmp($teamAId, $teamBId) > 0) {
            [$teamAId, $teamBId] = [$teamBId, $teamAId];
        }
        $link = new TeamLink;
        $link->setClubId($club->getId());
        $link->setSeasonId($season->getId());
        $link->setTeamAId($teamAId);
        $link->setTeamBId($teamBId);
        $link->setLinkType(TeamLinkType::NOT_SIMULTANEOUS);
        $link->setTrainingIntensity($intensity);
        $this->em->persist($link);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($season->getId());

        return $link;
    }

    /** La case de cette passerelle dans ce planning. */
    private function caseOf(string $planId, TeamLink $link): PlanTeamLink
    {
        $case = $this->em->find(PlanTeamLink::class, PlanTeamLink::lineId($planId, $link->getId()));
        self::assertInstanceOf(PlanTeamLink::class, $case, 'la passerelle a sa case dans ce planning');

        return $case;
    }

    /** Une période validée : une version terminée de son plan, pointée. */
    private function validatePeriod(Season $season, CalendarEntry $entry): void
    {
        $version = (new Schedule)
            ->setClubId($season->getClubId())
            ->setSeasonId($season->getId())
            ->setName('Version validée')
            ->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($version, $entry->getId());
        $this->choosePlanVersion($version);
    }

    private function seasonPlanId(Season $season): string
    {
        return self::getContainer()->get(SoclePlan::class)->idOf($season->getId());
    }

    /** @return list<array<string, mixed>> */
    private function emitted(string $planId): array
    {
        return $this->builder->buildForPlan($planId)['teamLinks'];
    }

    /** @return array{id: string, teamAId: string, teamBId: string, intensity: string} */
    private function row(TeamLink $link, string $intensity): array
    {
        return ['id' => $link->getId(), 'teamAId' => $link->getTeamAId(), 'teamBId' => $link->getTeamBId(), 'intensity' => $intensity];
    }

    private function deactivateForPeriod(Club $club, Season $season, string $planId, Team $team): void
    {
        $override = self::getContainer()->get(PlanComposition::class)->lineOf($planId, $team->getId());
        $override->setParticipating(false);
        $override->setSessionsPerWeek(self::getContainer()->get(PlanComposition::class)->socleLinesOf([$team->getId()])[$team->getId()]->getSessionsPerWeek());
    }

    private function holidayPeriod(Club $club, Season $season, string $start = '2026-05-04', string $end = '2026-05-10'): CalendarEntry
    {
        $entry = new CalendarEntry;
        $entry->setClubId($club->getId());
        $entry->setSeasonId($season->getId());
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setPeriodType(CalendarEntryPeriodType::HOLIDAY);
        $entry->setTitle('Reprise');
        $entry->setStartDate(new DateTimeImmutable($start));
        $entry->setEndDate(new DateTimeImmutable($end));
        $this->em->persist($entry);

        return $entry;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @return array{0: Club, 1: Season}
     */
    private function seed(): array
    {
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('TeamLink Parity Club');
        $club->setSlug('teamlink-parity-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('TLP' . strtoupper(substr(md5($uid), 0, 8)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('teamlink-parity-' . $uid . '@test.com');
        $user->setFirstName('T');
        $user->setLastName('L');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());

        $cu = new ClubUser;
        $cu->setClubId($club->getId());
        $cu->setUserId($user->getId());
        $cu->setRole('admin');
        $cu->setIsActive(true);
        $this->em->persist($cu);

        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName('2025-2026');
        $season->setStartDate(new DateTimeImmutable('2025-09-01'));
        $season->setEndDate(new DateTimeImmutable('2026-06-30'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());

        return [$club, $season];
    }
}
