<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\TeamCoach;
use App\Enum\TeamCoachRole;
use App\Plans\SessionCoaches;
use App\Service\PeriodPlanTranscriber;
use App\Tests\PeriodSessionsDecorTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Promesse (lot 4, PR 3a, ligne 17 du plan) : la transcription d'un plan de vacances depuis le socle ne retire une
 * séance qu'à une équipe dont la ligne de période a moins de séances que la ligne du socle — les dernières de la
 * semaine, « à replacer ». Une équipe dont la ligne égale le socle ne perd rien, même quand la version du socle lui
 * donne plus de séances que son nombre de saison (une séance ajoutée à la main) : toute équipe a désormais une ligne
 * de période, ce n'est pas une raison de réduire.
 *
 * Jumeau, cité : le bilan de la même période, `SocleDeviationCalculatorTest` (`chosenSessions`).
 */
#[Group('phase1')]
#[Group('integration')]
final class PeriodPlanTranscriberTest extends KernelTestCase
{
    use PeriodSessionsDecorTrait;

    public function testOnlyATeamWhosePeriodLineHasFewerSessionsThanTheSocleLosesItsLastSession(): void
    {
        $decor = $this->buildPeriodSessionsDecor();
        $this->teamLine($decor['holidayPlan'], $decor['sm1'])->setSessionsPerWeek(1);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $result = self::getContainer()->get(PeriodPlanTranscriber::class)->transcribe($decor['holidayPlan']);

        self::assertSame(
            [[$decor['sm1'], 3, PeriodPlanTranscriber::SKIP_TEAM_REDUCED]],
            array_map(static fn (array $r): array => [$r['teamId'], $r['dayOfWeek'], $r['reason']], $result->toReplace),
            'SM1 (1 séance pour les vacances, 2 au socle) perd sa dernière séance de la semaine ; rien d\'autre n\'est à replacer',
        );
        self::assertSame(['SM1' => 1, 'U15' => 3], $this->sessionsOf($result->scheduleId, $decor), 'U15, réglée comme le socle, garde ses trois séances');
    }

    public function testATeamWhosePeriodLineEqualsTheSocleLosesNothing(): void
    {
        $decor = $this->buildPeriodSessionsDecor();

        $result = self::getContainer()->get(PeriodPlanTranscriber::class)->transcribe($decor['holidayPlan']);

        self::assertSame([], $result->toReplace, 'aucune séance à replacer : chaque ligne de période égale le socle');
        self::assertSame(['SM1' => 2, 'U15' => 3], $this->sessionsOf($result->scheduleId, $decor), 'la version transcrite reprend toutes les séances du socle, la séance ajoutée à la main de U15 comprise');
    }

    /**
     * Promesse (lot 12, PR 2, §5 du plan : `gapOf` « pour tout plan, période comprise ») : une période transcrite APRÈS un
     * changement de coach principal annonce, à sa validation, les séances qu'elle a copiées au nom de l'ancien. Les
     * séances copiées sont celles du socle : la référence de la version transcrite est donc celle du socle, pas les
     * coachs du jour de la transcription — sinon l'ancien coach n'est dans aucune référence et ses séances ne sont
     * jamais réalignées.
     *
     * Jumeau, cité : `SessionCoachesTest` prouve la règle d'alignement sur une version qui porte sa référence ; ici, la
     * référence que la naissance par transcription donne à la version ; `PeriodPlanSiblingCopierTest`, celle que donne
     * la naissance par copie d'une période sœur.
     */
    public function testAPeriodTranscribedAfterAMainCoachChangeAnnouncesTheCopiedSessionsOfTheFormerCoach(): void
    {
        $decor = $this->buildPeriodSessionsDecor();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $clubId = $decor['club']->getId();
        $seasonId = $decor['season']->getId();
        $alain = $this->newCoach($clubId, $seasonId, 'Alain', 'Durand');
        $em->flush();
        $link = (new TeamCoach)->setClubId($clubId)->setSeasonId($seasonId)->setTeamId($decor['sm1'])->setCoachId($alain->getId())->setRole(TeamCoachRole::MAIN);
        $em->persist($link);
        // Le socle validé quand Alain tenait SM1 : ses séances à son nom, sa référence le nomme principal.
        foreach ($em->getRepository(ScheduleSlotTemplate::class)->findBy(['scheduleId' => $decor['socle']->getId(), 'teamId' => $decor['sm1']]) as $session) {
            $session->setCoachId($alain->getId());
        }
        $decor['socle']->setSnapshotData(['constraints' => [[
            'id' => 'team-coach:' . $link->getId(), 'teamId' => $decor['sm1'], 'type' => 'TEAM_COACH', 'value' => $alain->getId(),
            'metadata' => ['coachId' => $alain->getId(), 'role' => TeamCoachRole::MAIN->value],
        ]]]);
        $em->flush();
        // Le coach principal de SM1 change avant la naissance de la période : Alain → Paul.
        $em->remove($link);
        $paul = $this->newCoach($clubId, $seasonId, 'Paul', 'Martin');
        $em->flush();
        $em->persist((new TeamCoach)->setClubId($clubId)->setSeasonId($seasonId)->setTeamId($decor['sm1'])->setCoachId($paul->getId())->setRole(TeamCoachRole::MAIN));
        $em->flush();

        $result = self::getContainer()->get(PeriodPlanTranscriber::class)->transcribe($decor['holidayPlan']);
        $version = $em->find(Schedule::class, $result->scheduleId);
        self::assertInstanceOf(Schedule::class, $version);

        self::assertSame(
            [['teamId' => $decor['sm1'], 'teamName' => 'SM1', 'coachId' => $paul->getId(), 'coachName' => 'Paul Martin', 'sessions' => 2]],
            self::getContainer()->get(SessionCoaches::class)->gapOf($version),
            'les deux séances de SM1 copiées au nom d\'Alain sont annoncées pour Paul',
        );
    }

    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * @param array{sm1: string, u15: string} $decor
     *
     * @return array<string, int> séances de la version transcrite, par équipe
     */
    private function sessionsOf(string $scheduleId, array $decor): array
    {
        $repository = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ScheduleSlotTemplate::class);

        return [
            'SM1' => \count($repository->findBy(['scheduleId' => $scheduleId, 'teamId' => $decor['sm1']])),
            'U15' => \count($repository->findBy(['scheduleId' => $scheduleId, 'teamId' => $decor['u15']])),
        ];
    }
}
