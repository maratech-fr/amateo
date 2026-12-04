<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Command\PurgeSeasonsCommand;
use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\Coach;
use App\Entity\CoachWish;
use App\Entity\CoachWishCampaign;
use App\Entity\CoachWishToken;
use App\Entity\Season;
use App\Entity\Team;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Service\SeasonResolver;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * Retention purge NR (transition-de-saison §3): keep current + N-1 + futures,
 * delete N-2 and older (Season row included). Dry-run touches nothing;
 * one bad club never blocks the others.
 */
#[Group('phase1')]
#[Group('integration')]
final class PurgeSeasonsCommandTest extends KernelTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private string $oldWishId;

    private string $oldCampaignId;

    private string $oldTokenId;

    public function testDryRunDeletesNothing(): void
    {
        [$club, $seasons] = $this->createClubWithSeasons();
        [$old] = $seasons;

        $tester = $this->runPurge(['--dry-run' => true, '--club' => $club->getId(), '--date' => $this->purgeDate()]);
        $tester->assertCommandIsSuccessful();

        // The command cleared the GUC in its finally block — re-scope so the
        // RLS-protected season table is readable again for the assertions.
        $this->scopeGucToClub($club->getId());

        // The N-2 season and its team are still there.
        self::assertNotNull($this->em->getRepository(Season::class)->find($old->getId()));
        self::assertCount(1, $this->em->getRepository(Team::class)->findBy(['seasonId' => $old->getId()]));
        self::assertStringContainsString('would be purged', $tester->getDisplay());
    }

    public function testPurgesOnlySeasonsOlderThanPredecessor(): void
    {
        [$club, $seasons] = $this->createClubWithSeasons();
        [$old, $past, $current, $draft] = $seasons;

        $tester = $this->runPurge(['--club' => $club->getId(), '--date' => $this->purgeDate()]);
        $tester->assertCommandIsSuccessful();
        $this->em->clear();
        $this->scopeGucToClub($club->getId());

        // N-2 (old) purged, row and children gone.
        self::assertNull($this->em->getRepository(Season::class)->find($old->getId()));
        self::assertCount(0, $this->em->getRepository(Team::class)->findBy(['seasonId' => $old->getId()]));
        // #10 — la doléance coach de la saison purgée est partie.
        self::assertNull($this->em->getRepository(CoachWish::class)->find($this->oldWishId));
        self::assertNull($this->em->getRepository(CoachWishCampaign::class)->find($this->oldCampaignId), 'la campagne de collecte N-2 est purgée');
        self::assertNull($this->em->getRepository(CoachWishToken::class)->find($this->oldTokenId), 'son token part par la FK CASCADE');
        // Amendement 2026-09-20 : les APPARIEMENTS de gymnase sont club-scoped (sans saison) —
        // une purge de SAISON ne les touche jamais (ils survivent au changement de saison). Le
        // décrément P4-209(b) du compteur partagé a suivi ce grain et vit désormais à
        // l'effacement du club (couvert par AccountErasureTest), plus dans la purge de saison.
        // current, N-1 and the future draft survive.
        self::assertNotNull($this->em->getRepository(Season::class)->find($past->getId()));
        self::assertNotNull($this->em->getRepository(Season::class)->find($current->getId()));
        self::assertNotNull($this->em->getRepository(Season::class)->find($draft->getId()));
    }

    /**
     * Envoi des conflits aux coachs — la mémoire du dernier envoi (destinataires, sautés) est une
     * donnée de SAISON : elle part avec la saison purgée, celle de la saison courante reste.
     */
    public function testTheCoachMailingMemoryDiesWithItsSeason(): void
    {
        [$club, $seasons] = $this->createClubWithSeasons();
        [$old, , $current] = $seasons;
        foreach ([$old, $current] as $season) {
            $this->em->getConnection()->executeStatement(
                'INSERT INTO conflict_mailing (id, club_id, season_id, sent_at, sent_by_user_id, recipient_coach_ids, skipped_coach_ids, mailed_count)
                 VALUES (:id, :club, :season, now(), NULL, :recipients, :skipped, 1)',
                ['id' => Uuid::v4()->toRfc4122(), 'club' => $club->getId(), 'season' => $season->getId(), 'recipients' => '["00000000-0000-4000-8000-0000000000c2"]', 'skipped' => '[]'],
            );
        }

        $this->runPurge(['--club' => $club->getId(), '--date' => $this->purgeDate()])->assertCommandIsSuccessful();
        $this->scopeGucToClub($club->getId());

        $count = fn (Season $season): int => (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM conflict_mailing WHERE season_id = :s', ['s' => $season->getId()]);
        self::assertSame(0, $count($old), 'la mémoire de la saison purgée est partie');
        self::assertSame(1, $count($current), 'celle de la saison courante reste');
    }

    /**
     * Les reçus d'envoi de conflits (quel conflit, à quel coach, quel contenu, quand) sont une donnée
     * de SAISON : ils partent avec la saison purgée, ceux de la saison courante restent.
     */
    public function testTheConflictMailReceiptsDieWithTheirSeason(): void
    {
        [$club, $seasons] = $this->createClubWithSeasons();
        [$old, , $current] = $seasons;
        $coachId = $this->receiptCoachId($club, $current);
        foreach ([$old, $current] as $season) {
            $this->em->getConnection()->executeStatement(
                'INSERT INTO conflict_mail_receipt (id, club_id, season_id, fingerprint, coach_id, content_digest, sent_at)
                 VALUES (:id, :club, :season, :fingerprint, :coach, :digest, now())',
                ['id' => Uuid::v4()->toRfc4122(), 'club' => $club->getId(), 'season' => $season->getId(), 'fingerprint' => 'MATCH_MATCH:c2', 'coach' => $coachId, 'digest' => sha1('c2')],
            );
        }

        $this->runPurge(['--club' => $club->getId(), '--date' => $this->purgeDate()])->assertCommandIsSuccessful();
        $this->scopeGucToClub($club->getId());

        $count = fn (Season $season): int => (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM conflict_mail_receipt WHERE season_id = :s', ['s' => $season->getId()]);
        self::assertSame(0, $count($old), 'les reçus de la saison purgée sont partis');
        self::assertSame(1, $count($current), 'ceux de la saison courante restent');
    }

    /**
     * Lot 6, PR 7a — les lignes de coach de la saison purgée partent avec elle, nom, e-mail et téléphone compris ; la
     * ligne du même coach dans une saison gardée reste, avec son identité (la personne appartient à la saison).
     */
    public function testTheCoachLinesOfThePurgedSeasonGoWithTheirIdentityAndThoseOfAKeptSeasonStay(): void
    {
        [$club, $seasons] = $this->createClubWithSeasons();
        [$old, , $current] = $seasons;
        $leaving = $this->newCoach($club->getId(), $old->getId(), 'Ancien', 'Seulement')->setEmail('ancien@club.fr')->setPhone('0611111111');
        $staying = $this->newCoach($club->getId(), $old->getId(), 'Toujours', 'Là')->setEmail('toujours@club.fr')->setPhone('0622222222');
        $stayingNow = $this->newCoach($club->getId(), $current->getId(), 'Toujours', 'Là')->setEmail('toujours@club.fr')->setPhone('0622222222');
        $this->em->flush();
        [$leavingId, $stayingId, $stayingNowId] = [$leaving->getId(), $staying->getId(), $stayingNow->getId()];

        $this->runPurge(['--club' => $club->getId(), '--date' => $this->purgeDate()])->assertCommandIsSuccessful();
        $this->em->clear();
        $this->scopeGucToClub($club->getId());

        self::assertNull($this->em->find(Coach::class, $leavingId), 'la ligne de la saison purgée part');
        self::assertNull($this->em->find(Coach::class, $stayingId), 'celle d\'un coach encore présent dans une saison gardée aussi');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM coach WHERE club_id = ? AND email = ?', [$club->getId(), 'ancien@club.fr']), 'plus aucune ligne du club ne porte l\'e-mail du coach parti');
        $kept = $this->em->find(Coach::class, $stayingNowId);
        self::assertInstanceOf(Coach::class, $kept, 'la ligne de la saison gardée reste');
        self::assertSame(['Toujours', 'Là', 'toujours@club.fr', '0622222222'], [$kept->getFirstName(), $kept->getLastName(), $kept->getEmail(), $kept->getPhone()], 'avec son nom, son e-mail et son téléphone');
    }

    /**
     * Lot 6, PR 7b — même règle pour le gymnase : sa ligne de la saison purgée part, adresse et temps de trajet
     * compris ; le « Gymnase Nord » de la saison gardée reste, avec son adresse et son temps de trajet.
     */
    public function testTheVenueOfThePurgedSeasonGoesWithItsAddressAndTravelTimesAndTheKeptOneStays(): void
    {
        [$club, $seasons] = $this->createClubWithSeasons();
        [$old, , $current] = $seasons;
        $oldNord = $this->newVenue($club->getId(), $old->getId(), 'Gymnase Nord');
        $oldSud = $this->newVenue($club->getId(), $old->getId(), 'Gymnase Sud');
        $nord = $this->newVenue($club->getId(), $current->getId(), 'Gymnase Nord');
        $sud = $this->newVenue($club->getId(), $current->getId(), 'Gymnase Sud');
        $this->em->flush();
        $connection = $this->em->getConnection();
        foreach ([[$oldNord, $oldSud, $old, '12 rue de l\'Ancien Nord'], [$nord, $sud, $current, '14 rue du Nord']] as [$a, $b, $season, $address]) {
            $connection->executeStatement('UPDATE venue SET address = ? WHERE id = ?', [$address, $a->getId()]);
            [$lo, $hi] = strcmp($a->getId(), $b->getId()) > 0 ? [$b->getId(), $a->getId()] : [$a->getId(), $b->getId()];
            $connection->executeStatement(
                'INSERT INTO venue_travel_time (id, version, created_at, updated_at, club_id, season_id, venue_a_id, venue_b_id, driving_minutes, driving_source) VALUES (?, 1, now(), now(), ?, ?, ?, ?, 12, \'MANUAL\')',
                [Uuid::v4()->toRfc4122(), $club->getId(), $season->getId(), $lo, $hi],
            );
        }

        $this->runPurge(['--club' => $club->getId(), '--date' => $this->purgeDate()])->assertCommandIsSuccessful();
        $this->em->clear();
        $this->scopeGucToClub($club->getId());

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM venue WHERE season_id = ?', [$old->getId()]), 'les gymnases de la saison purgée partent');
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM venue WHERE club_id = ? AND address = ?', [$club->getId(), '12 rue de l\'Ancien Nord']), 'plus aucune ligne du club ne porte l\'adresse de la saison purgée');
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM venue_travel_time WHERE season_id = ?', [$old->getId()]), 'ni son temps de trajet');
        self::assertSame('14 rue du Nord', $connection->fetchOne('SELECT address FROM venue WHERE id = ?', [$nord->getId()]), 'le Gymnase Nord de la saison gardée garde son adresse');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM venue_travel_time WHERE season_id = ?', [$current->getId()]), 'et son temps de trajet');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runPurge(array $options): CommandTester
    {
        $command = self::getContainer()->get(PurgeSeasonsCommand::class);
        $tester = new CommandTester($command);
        $tester->execute($options);

        return $tester;
    }

    /**
     * Seasons: N-2 (old, with a team), N-1, current, N+1 draft.
     *
     * @return array{0: Club, 1: array{0: Season, 1: Season, 2: Season, 3: Season}}
     */
    private function createClubWithSeasons(): array
    {
        $uid = uniqid('', true);

        $club = new Club;
        $club->setName('Club purge');
        $club->setSlug('club-purge-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('PUR' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());

        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $old = $this->season($club, $year - 2);
        $past = $this->season($club, $year - 1);
        $current = $this->season($club, $year);
        $draft = $this->season($club, $year + 1);
        $this->em->flush();

        // A team in the N-2 season, to prove children are purged too.
        $team = new Team;
        $team->setClubId($club->getId());
        $team->setSeasonId($old->getId());
        $team->setSportCategoryId('00000000-0000-4000-8000-0000000000c1');
        $team->setPriorityTierId(1);
        $team->setName('Vieille équipe');
        $team->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        // #10 — une doléance coach dans la saison N-2, ancrée à une entrée vacances : la
        // purge de rétention doit l'emporter (SeasonDataPurger, sous-requête calendarEntryId).
        $entry = new CalendarEntry;
        $entry->setClubId($club->getId());
        $entry->setSeasonId($old->getId());
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setPeriodType(CalendarEntryPeriodType::HOLIDAY);
        $entry->setTitle('Vacances N-2');
        $entry->setStartDate(new DateTimeImmutable(($year - 2) . '-02-16'));
        $entry->setEndDate(new DateTimeImmutable(($year - 2) . '-02-22'));
        $this->em->persist($entry);
        $this->em->flush();

        $wish = new CoachWish;
        $wish->setClubId($club->getId());
        $wish->setSeasonId($old->getId());
        $wish->setCalendarEntryId($entry->getId());
        $wish->setWeekStart(new DateTimeImmutable(($year - 2) . '-02-16'));
        $wish->setTeamId($team->getId());
        $this->em->persist($wish);
        $this->em->flush();
        $this->oldWishId = $wish->getId();

        // #10 C2 — une campagne de collecte (+ son token) ancrée à la même entrée N-2 : la
        // purge la supprime par sous-requête calendarEntryId (le token part par la FK CASCADE).
        $campaign = new CoachWishCampaign;
        $campaign->setClubId($club->getId());
        $campaign->setSeasonId($old->getId());
        $campaign->setCalendarEntryId($entry->getId());
        $campaign->setDeadline(new DateTimeImmutable(($year - 2) . '-02-10'));
        $campaign->setWeeks([($year - 2) . '-02-16']);
        $campaign->setTeamIds([$team->getId()]);
        $this->em->persist($campaign);
        $this->em->flush();
        $this->oldCampaignId = $campaign->getId();

        $coach = $this->newCoach($club->getId(), $old->getId(), 'Vieux', 'Coach');
        $this->em->persist($coach);
        $this->em->flush();

        $token = (new CoachWishToken)
            ->setCampaignId($campaign->getId())
            ->setCoachId($coach->getId())
            ->setClubId($club->getId());
        $this->em->persist($token);
        $this->em->flush();
        $this->oldTokenId = $token->getId();

        return [$club, [$old, $past, $current, $draft]];
    }

    /**
     * Le coach des reçus vit dans la saison COURANTE (il survit à la purge) : sans ça, la FK
     * `ON DELETE CASCADE` vers `coach` emporterait les reçus N-2 avec le coach N-2 et le test ne
     * prouverait plus l'étape de purge de saison elle-même.
     */
    private function receiptCoachId(Club $club, Season $season): string
    {
        $this->scopeGucToClub($club->getId());
        $coach = $this->newCoach($club->getId(), $season->getId(), 'Reçu', 'Coach');
        $this->em->persist($coach);
        $this->em->flush();

        return $coach->getId();
    }

    private function season(Club $club, int $startYear): Season
    {
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName((string) $startYear);
        $season->setStartDate(new DateTimeImmutable($startYear . '-08-01'));
        $season->setEndDate(new DateTimeImmutable(($startYear + 1) . '-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);

        return $season;
    }

    private function purgeDate(): string
    {
        $seasonYear = SeasonResolver::seasonYear(new DateTimeImmutable('today'));

        // The command deliberately grants 30 days after the season starts.
        // Pin the test after that grace window so it tests retention, not grace.
        return $seasonYear . '-09-01';
    }
}
