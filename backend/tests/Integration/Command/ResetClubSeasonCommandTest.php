<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Command\ResetClubSeasonCommand;
use App\Entity\Club;
use App\Entity\Coach;
use App\Entity\Season;
use App\Enum\SeasonStatus;
use App\Service\SeasonResolver;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Lot 6, PR 7a : la remise à zéro de support (`app:clubs:reset-season`) emporte les lignes de coach de la saison
 * remise à zéro, nom, e-mail et téléphone compris ; la ligne du même coach dans une autre saison reste, avec son
 * identité (la personne appartient à la saison ; avant, lot 3 PR 2b, le geste balayait des fiches au club).
 *
 * Jumeaux cités : `supprimer-emporte-ce-qui-en-depend.feature` (la remise à zéro de l'écran, `ResetSeasonController`)
 * et {@see PurgeSeasonsCommandTest::testTheCoachLinesOfThePurgedSeasonGoWithTheirIdentityAndThoseOfAKeptSeasonStay}
 * (la purge de rétention).
 */
#[Group('integration')]
final class ResetClubSeasonCommandTest extends KernelTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    public function testTheSupportResetTakesTheSeasonCoachLinesWithTheirIdentityAndKeepsThoseOfAnotherSeason(): void
    {
        $uid = uniqid('', true);
        $club = (new Club)->setName('Remise ' . $uid)->setSlug('remise-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($club);
        $this->em->flush();
        $this->scopeGucToClub($club->getId());
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $previous = $this->season($club, $year - 1);
        $current = $this->season($club, $year);
        $this->em->flush();

        $onlyNow = $this->newCoach($club->getId(), $current->getId(), 'Seulement', 'Maintenant')->setEmail('seulement.' . $uid . '@club.fr')->setPhone('0611111111');
        $before = $this->newCoach($club->getId(), $previous->getId(), 'Toujours', 'Là')->setEmail('toujours.' . $uid . '@club.fr')->setPhone('0622222222');
        $now = $this->newCoach($club->getId(), $current->getId(), 'Toujours', 'Là')->setEmail('toujours.' . $uid . '@club.fr')->setPhone('0622222222');
        $this->em->flush();
        [$onlyNowId, $beforeId, $nowId] = [$onlyNow->getId(), $before->getId(), $now->getId()];
        $this->em->clear();

        $tester = new CommandTester(self::getContainer()->get(ResetClubSeasonCommand::class));
        $tester->execute(['--club' => $club->getId()]);
        $tester->assertCommandIsSuccessful();
        $this->scopeGucToClub($club->getId());

        self::assertNull($this->em->find(Coach::class, $onlyNowId), 'la ligne du coach de la seule saison remise à zéro part');
        self::assertNull($this->em->find(Coach::class, $nowId), 'la ligne de la saison remise à zéro d\'un coach présent dans une autre saison part aussi');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM coach WHERE club_id = ? AND email = ?', [$club->getId(), 'seulement.' . $uid . '@club.fr']), 'plus aucune ligne du club ne porte l\'e-mail du coach parti');
        $kept = $this->em->find(Coach::class, $beforeId);
        self::assertInstanceOf(Coach::class, $kept, 'la ligne de l\'autre saison reste');
        self::assertSame(['Toujours', 'Là', 'toujours.' . $uid . '@club.fr', '0622222222'], [$kept->getFirstName(), $kept->getLastName(), $kept->getEmail(), $kept->getPhone()], 'avec son nom, son e-mail et son téléphone');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function season(Club $club, int $startYear): Season
    {
        $season = (new Season)->setClubId($club->getId())->setName((string) $startYear)
            ->setStartDate(new DateTimeImmutable($startYear . '-08-01'))->setEndDate(new DateTimeImmutable(($startYear + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($season);

        return $season;
    }
}
