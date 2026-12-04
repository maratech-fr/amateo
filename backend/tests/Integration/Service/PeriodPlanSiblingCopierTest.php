<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\CalendarEntry;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\TeamCoach;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\TeamCoachRole;
use App\Plans\SessionCoaches;
use App\Service\PeriodPlanSiblingCopier;
use App\Service\PeriodPlanTranscriber;
use App\Service\SchedulePlanProvisioner;
use App\Tests\PeriodSessionsDecorTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Promesse (lot 12, PR 2, §5 du plan : `gapOf` « pour tout plan, période comprise » ; non-régression « planning
 * lifecycle ») : une période née d'une COPIE SŒUR après un changement de coach principal annonce, à sa validation, les
 * séances qu'elle a copiées au nom de l'ancien. Les séances copiées sont celles de la version source : la référence
 * de la version copiée nomme donc les coachs de la source, pas ceux du jour de la copie — sinon l'ancien coach n'est
 * dans aucune référence et ses séances ne sont jamais réalignées.
 *
 * Jumeau, cité : `PeriodPlanTranscriberTest::testAPeriodTranscribedAfterAMainCoachChangeAnnouncesTheCopiedSessionsOfTheFormerCoach`
 * prouve la même référence pour la naissance par transcription du socle ; ici, la naissance par copie d'une période
 * sœur ({@see PeriodPlanSiblingCopier::copyInto}). `SessionCoachesTest` prouve la règle d'alignement elle-même.
 */
#[Group('phase1')]
#[Group('integration')]
final class PeriodPlanSiblingCopierTest extends KernelTestCase
{
    use PeriodSessionsDecorTrait;

    public function testAPeriodCopiedFromASiblingAfterAMainCoachChangeAnnouncesTheCopiedSessionsOfTheFormerCoach(): void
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
        // La période source (Noël) naît et se valide quand Alain tient encore SM1.
        $source = $em->find(Schedule::class, self::getContainer()->get(PeriodPlanTranscriber::class)->transcribe($decor['holidayPlan'])->scheduleId);
        self::assertInstanceOf(Schedule::class, $source);
        $this->choosePlanVersion($source);
        // Le coach principal de SM1 change avant la naissance de la période sœur : Alain → Paul.
        $em->remove($link);
        $paul = $this->newCoach($clubId, $seasonId, 'Paul', 'Martin');
        $em->flush();
        $em->persist((new TeamCoach)->setClubId($clubId)->setSeasonId($seasonId)->setTeamId($decor['sm1'])->setCoachId($paul->getId())->setRole(TeamCoachRole::MAIN));
        $target = (new CalendarEntry)->setClubId($clubId)->setSeasonId($seasonId)->setKind(CalendarEntryKind::PERIOD)
            ->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Hiver')->setIsDisruptive(false)
            ->setStartDate(new DateTimeImmutable('2026-02-16'))->setEndDate(new DateTimeImmutable('2026-02-22'));
        $em->persist($target);
        $targetPlan = $this->planIdOf($target);

        self::getContainer()->get(PeriodPlanSiblingCopier::class)->copyInto($decor['holidayPlan'], $target->getId());
        $copiedId = self::getContainer()->get(SchedulePlanProvisioner::class)->chosenScheduleIdOfPlan($targetPlan);
        self::assertNotNull($copiedId, 'la copie sœur est validée d\'office');
        $copied = $em->find(Schedule::class, $copiedId);
        self::assertInstanceOf(Schedule::class, $copied);

        self::assertCount(
            2,
            $em->getRepository(ScheduleSlotTemplate::class)->findBy(['scheduleId' => $copiedId, 'teamId' => $decor['sm1'], 'coachId' => $alain->getId()]),
            'témoin : les deux séances de SM1 sont copiées au nom d\'Alain (sinon l\'annonce attendue serait creuse)',
        );
        self::assertSame(
            [['teamId' => $decor['sm1'], 'teamName' => 'SM1', 'coachId' => $paul->getId(), 'coachName' => 'Paul Martin', 'sessions' => 2]],
            self::getContainer()->get(SessionCoaches::class)->gapOf($copied),
            'les deux séances de SM1 copiées au nom d\'Alain sont annoncées pour Paul',
        );
    }

    protected function setUp(): void
    {
        self::bootKernel();
    }
}
