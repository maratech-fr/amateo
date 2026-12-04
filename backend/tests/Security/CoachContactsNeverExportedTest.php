<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Club;
use App\Entity\Coach;
use App\Entity\Fixture;
use App\Entity\Schedule;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Enum\FixtureHomeAway;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Export\MatchesExportDataProvider;
use App\Export\ScheduleExportDataProvider;
use App\Plans\PlanComposition;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesCompetitionsTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Promesse (lot 6, PR 6, ligne 24b du plan, avenant) : ni l'export du planning ni celui des matchs ne porte le
 * téléphone ou l'e-mail d'un coach. Le gestionnaire et le Membre les lisent à l'écran ; un fichier exporté part au
 * gymnase, aux parents, sur un panneau : il ne nomme que des noms. L'export de portabilité du club
 * (`GET /api/club/export`) reste hors de cette promesse (réponse 1 du fondateur, annexe 2 du plan) : c'est la reprise
 * de ses données par le club, gardée par `RgpdExportCompletenessTest`.
 *
 * Le décor donne à « Paul » un téléphone et un e-mail, le lie en coach principal d'une équipe qui a un match à
 * domicile, puis lit les DONNÉES que les deux exports impriment (`ScheduleExportData`, `MatchesExportData` : les
 * générateurs PDF et tableur ne lisent rien d'autre). Toute chaîne atteignable depuis ces données (tableaux, objets
 * de l'application, propriétés privées comprises) est relevée : un champ ajouté demain qui ferait passer un contact
 * rougit ici sans qu'on ait à le nommer. Témoin positif dans chaque cas : le relevé contient ce que l'export doit
 * porter (le nom court du coach, le nom de l'équipe), sinon l'absence d'un contact ne prouverait rien.
 */
#[Group('integration')]
final class CoachContactsNeverExportedTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesCompetitionsTrait;
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private const string PHONE = '06 12 34 56 78';

    private const string EMAIL = 'paul.contact@exemple.test';

    private EntityManagerInterface $em;

    private Club $club;

    private Season $season;

    private Team $team;

    public function testTheScheduleExportDataCarriesNeitherPhoneNorEmail(): void
    {
        $version = new Schedule;
        $version->setClubId($this->club->getId());
        $version->setSeasonId($this->season->getId());
        $version->setName('Planning');
        $version->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($version);
        $this->em->flush();

        $printed = $this->stringsOf(self::getContainer()->get(ScheduleExportDataProvider::class)->load($version));

        self::assertContains('Paul C.', $printed, 'témoin : l\'export du planning atteint le coach (son nom court)');
        $this->assertNoContact($printed, 'export du planning');
    }

    public function testTheMatchesExportDataCarriesNeitherPhoneNorEmail(): void
    {
        $fixture = new Fixture;
        $fixture->setClubId($this->club->getId());
        $fixture->setSeasonId($this->season->getId());
        $fixture->setTeamId($this->team->getId());
        $fixture->setCompetitionId($this->friendlyCompetitionIdFor($this->team->getId(), $this->club->getId(), $this->season->getId()));
        $fixture->setMatchDate(new DateTimeImmutable('2026-11-14'));
        $fixture->setHomeAway(FixtureHomeAway::HOME);
        $fixture->setOpponentLabel('Les Lions');
        $fixture->setKickoffTime(new DateTimeImmutable('15:30'));
        $this->em->persist($fixture);
        $this->em->flush();

        $printed = $this->stringsOf(self::getContainer()->get(MatchesExportDataProvider::class)->load(
            $this->club->getId(),
            $this->season,
            new DateTimeImmutable('2026-11-09'),
            new DateTimeImmutable('2026-11-15'),
            null,
        ));

        self::assertContains('U13 M1', $printed, 'témoin : l\'export des matchs atteint l\'équipe de « Paul »');
        self::assertContains('Les Lions', $printed, 'témoin : l\'export des matchs atteint le match');
        $this->assertNoContact($printed, 'export des matchs');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $uid = uniqid('', true);
        $this->club = new Club;
        $this->club->setName('Club des contacts ' . $uid);
        $this->club->setSlug('contacts-' . $uid);
        $this->club->setTimezone('Europe/Paris');
        $this->club->setLocale('fr');
        $this->club->setIsDemo(true);
        $this->club->setSimulatedToday(new DateTimeImmutable('2026-11-09'));
        $this->em->persist($this->club);
        $this->em->flush();
        $this->scopeGucToClub($this->club->getId());

        $request = new Request;
        $request->attributes->set('_club_id', $this->club->getId());
        self::getContainer()->get(RequestStack::class)->push($request);

        $this->season = new Season;
        $this->season->setClubId($this->club->getId());
        $this->season->setName('2026-2027');
        $this->season->setStartDate(new DateTimeImmutable('2026-08-01'));
        $this->season->setEndDate(new DateTimeImmutable('2027-07-15'));
        $this->season->setStatus(SeasonStatus::ACTIVE);
        $this->season->setTransitionData([]);
        $this->em->persist($this->season);
        $this->em->flush();

        $this->team = (new Team)
            ->setClubId($this->club->getId())
            ->setSeasonId($this->season->getId())
            ->setSportCategoryId('11111111-1111-4111-8111-111111111111')
            ->setPriorityTierId(1)
            ->setTierOrder(0)
            ->setName('U13 M1')
            ->setIsActive(true);
        $this->em->persist($this->team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($this->season->getId(), [$this->team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        $coach = $this->newCoach($this->club->getId(), $this->season->getId(), 'Paul', 'Contact');
        $this->em->flush();
        $this->managedCoach($coach)->setEmail(self::EMAIL)->setPhone(self::PHONE);
        $this->linkMainCoach($coach);
        $this->em->flush();
    }

    private function linkMainCoach(Coach $coach): void
    {
        $link = new TeamCoach;
        $link->setClubId($this->club->getId());
        $link->setSeasonId($this->season->getId());
        $link->setTeamId($this->team->getId());
        $link->setCoachId($coach->getId());
        $link->setRole(TeamCoachRole::MAIN);
        $this->em->persist($link);
    }

    /** @param list<string> $printed */
    private function assertNoContact(array $printed, string $export): void
    {
        $all = implode("\n", $printed);
        self::assertStringNotContainsString(self::EMAIL, $all, \sprintf('%s : l\'e-mail d\'un coach est dans les données imprimées', $export));
        self::assertStringNotContainsString(self::PHONE, $all, \sprintf('%s : le téléphone d\'un coach est dans les données imprimées', $export));
        self::assertStringNotContainsString(str_replace(' ', '', self::PHONE), $all, \sprintf('%s : le téléphone d\'un coach (sans espaces) est dans les données imprimées', $export));
    }

    /**
     * Toutes les chaînes atteignables depuis les données d'un export : tableaux, objets de l'application (propriétés
     * privées comprises). Une date, ou un objet d'une bibliothèque, n'est pas descendu.
     *
     * @param array<int, true> $seen
     *
     * @return list<string>
     */
    private function stringsOf(mixed $value, array &$seen = []): array
    {
        if (\is_string($value)) {
            return [$value];
        }
        if (\is_array($value)) {
            $strings = [];
            foreach ($value as $key => $item) {
                if (\is_string($key)) {
                    $strings[] = $key;
                }
                array_push($strings, ...$this->stringsOf($item, $seen));
            }

            return $strings;
        }
        if (!\is_object($value) || $value instanceof DateTimeInterface || !str_starts_with($value::class, 'App\\') || isset($seen[spl_object_id($value)])) {
            return [];
        }
        $seen[spl_object_id($value)] = true;

        return $this->stringsOf(array_values((array) $value), $seen);
    }
}
