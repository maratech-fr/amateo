<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\ScheduleSlotTemplate;
use App\Enum\FixtureStatus;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\StrongDeletionDecorTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 6, PR 2, ligne 6 du plan) : une suppression qui emporte quelque chose — une ligne annoncée, un planning
 * touché ou un match — est « forte » : elle ne passe qu'avec le jeton de l'annonce que la fenêtre a montrée ; sans lui,
 * ou avec un jeton périmé, 409 `impact_to_confirm` rend l'annonce à jour et rien n'est écrit. Un objet dont rien ne
 * dépend se supprime d'une confirmation simple. Le jeton est l'empreinte de l'annonce : deux lectures sans changement
 * servent le même.
 *
 * Le parcours, de bout en bout : `features/supprimer-emporte-ce-qui-en-depend.feature` ; les abus (jeton d'un autre objet,
 * autre club, Membre, saison archivée) : `Security/StrongDeletionAbuseTest` ; les verrous : `Api/DeletionTakesClubLocksTest`.
 */
#[Group('integration')]
final class StrongDeletionTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use StrongDeletionDecorTrait;

    private KernelBrowser $client;

    /** Un coach qui entraîne une équipe : sans jeton, 409 qui rend l'annonce ; le coach et son lien restent. */
    public function testALinkedCoachIsNotDeletedWithoutTheTokenOfTheAnnouncement(): void
    {
        $coach = $this->deletionCoach('Camille', $this->deletionTeam('U15M1'));
        $impact = $this->impactOf('coaches', $coach->getId());
        self::assertTrue($impact['strong'] ?? null, 'un coach lié à une équipe : sa suppression emporte une ligne, elle est forte');
        self::assertFalse($impact['blocked'] ?? null, 'elle n\'est jamais refusée d\'office');

        self::assertSame(409, $this->deleteObject('coaches', $coach->getId()), 'sans le jeton de l\'annonce, la suppression forte est refusée');
        $refusal = $this->responseJson();
        self::assertSame('impact_to_confirm', $refusal['code'] ?? null, 'le refus se reconnaît à son code');
        self::assertIsString($refusal['error'] ?? null);
        self::assertSame(1, $this->lineCount(\is_array($refusal['impact'] ?? null) ? $refusal['impact'] : [], 'coach_team'), 'le refus rend l\'annonce à relire');
        self::assertTrue($this->rowExists('coach', $coach->getId()), 'rien n\'est écrit : le coach reste');
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM team_coach WHERE coach_id = ?', [$coach->getId()]), 'et son lien d\'équipe aussi');
    }

    /** Le même coach, avec le jeton de l'annonce : 204, il part avec son lien. */
    public function testALinkedCoachIsDeletedWithTheTokenOfTheAnnouncement(): void
    {
        $coach = $this->deletionCoach('Camille', $this->deletionTeam('U15M1'));
        $token = $this->impactOf('coaches', $coach->getId())['confirmToken'] ?? null;
        self::assertIsString($token, 'l\'annonce sert le jeton de sa confirmation');
        self::assertNotSame('', $token);

        self::assertSame(204, $this->deleteObject('coaches', $coach->getId(), $token), 'avec le jeton de l\'annonce, la suppression forte passe');
        self::assertFalse($this->rowExists('coach', $coach->getId()));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM team_coach WHERE coach_id = ?', [$coach->getId()]));
    }

    /** Un coach dont rien ne dépend : l'annonce n'est pas forte, une confirmation simple suffit (aucun jeton). */
    public function testAnObjectNothingDependsOnIsDeletedWithASimpleConfirmation(): void
    {
        $coach = $this->deletionCoach('Lou');
        $impact = $this->impactOf('coaches', $coach->getId());
        self::assertSame([], $impact['lines'] ?? null, 'témoin : rien ne dépend de ce coach');
        self::assertFalse($impact['strong'] ?? null, 'une suppression qui n\'emporte rien n\'est pas forte');

        self::assertSame(204, $this->deleteObject('coaches', $coach->getId()), 'elle passe sans jeton');
        self::assertFalse($this->rowExists('coach', $coach->getId()));
    }

    /**
     * Détail tranché 2 (orchestrateur, 2026-11-30) : la ligne de participation de l'équipe elle-même au planning de saison
     * (`plan_team`), seule, sans séance ni autre ligne, ne rend pas la suppression forte — une équipe créée en double se
     * supprime d'un clic. Témoin : l'équipe a bien sa ligne de participation.
     */
    public function testATeamWithNothingButItsOwnParticipationIsDeletedWithASimpleConfirmation(): void
    {
        $team = $this->deletionTeam('U13 en double');
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM plan_team WHERE team_id = ? AND participates', [$team->getId()]), 'témoin : l\'équipe a sa ligne de participation au planning de saison');
        $impact = $this->impactOf('teams', $team->getId());
        self::assertSame([], $impact['lines'] ?? null, 'témoin : rien n\'en dépend');
        self::assertFalse($impact['strong'] ?? null, 'sa seule ligne de participation ne rend pas la suppression forte ; plans servis : ' . json_encode($impact['plans'] ?? null));

        self::assertSame(204, $this->deleteObject('teams', $team->getId()), 'elle passe sans jeton');
        self::assertFalse($this->rowExists('team', $team->getId()));
    }

    /**
     * Lot 6, PR 4 : tout gymnase a désormais sa ligne de participation au planning de saison ; seule, elle ne touche aucun
     * planning et ne rend pas la suppression forte, comme celle d'une équipe (cas précédent). Témoin : la ligne existe.
     */
    public function testAVenueWithNothingButItsOwnParticipationIsDeletedWithASimpleConfirmation(): void
    {
        $venue = $this->deletionVenue('Gymnase en double');
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM plan_venue WHERE venue_id = ? AND participates', [$venue->getId()]), 'témoin : le gymnase a sa ligne de participation au planning de saison');
        $impact = $this->impactOf('venues', $venue->getId());
        self::assertSame([], $impact['lines'] ?? null, 'témoin : rien n\'en dépend');
        self::assertSame([], $impact['plans'] ?? null, 'sa seule ligne de participation ne touche aucun planning');
        self::assertFalse($impact['strong'] ?? null, 'sa seule ligne de participation ne rend pas la suppression forte');

        self::assertSame(204, $this->deleteObject('venues', $venue->getId()), 'elle passe sans jeton');
        self::assertFalse($this->rowExists('venue', $venue->getId()));
    }

    /** La même équipe avec une séance dans le planning de saison en vigueur : la suppression reste forte. */
    public function testATeamWithASessionInTheSeasonPlanStaysStrong(): void
    {
        $team = $this->deletionTeam('U13 qui s\'entraîne');
        $schedule = $this->settleSeasonPlan($this->season);
        $this->scopeGucToClub($this->club->getId());
        $this->em()->persist((new ScheduleSlotTemplate)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setScheduleId($schedule->getId())->setTeamId($team->getId())->setVenueId($this->deletionVenue('Gymnase Sud')->getId())
            ->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        $this->em()->flush();

        self::assertTrue($this->impactOf('teams', $team->getId())['strong'] ?? null, 'une séance dans le planning de saison rend la suppression forte');
        self::assertSame(409, $this->deleteObject('teams', $team->getId()), 'sans jeton, elle est refusée');
        self::assertTrue($this->rowExists('team', $team->getId()));
    }

    /**
     * Un match arrive au gymnase entre l'annonce et la confirmation (un import, entre deux) : le jeton d'avant est périmé,
     * 409 rend l'annonce à jour (deux matchs, un autre jeton) et rien n'est écrit ; le nouveau jeton confirme.
     */
    public function testTheTokenPerishesWhenAMatchArrivesBetweenTheAnnouncementAndTheConfirmation(): void
    {
        $team = $this->deletionTeam('SM1');
        $venue = $this->deletionVenue('Gymnase Nord');
        $first = $this->deletionFixture($team, $venue, FixtureStatus::PLACED);
        $seen = $this->impactOf('venues', $venue->getId());
        self::assertSame(1, $this->lineCount($seen, 'venue_fixture'), 'l\'annonce vue compte le match du gymnase');
        $staleToken = $seen['confirmToken'] ?? null;
        self::assertIsString($staleToken);

        $second = $this->deletionFixture($team, $venue, FixtureStatus::UNPLACED, 21);

        self::assertSame(409, $this->deleteObject('venues', $venue->getId(), $staleToken), 'un jeton d\'une annonce dépassée ne confirme rien');
        $refusal = $this->responseJson();
        self::assertSame('impact_to_confirm', $refusal['code'] ?? null);
        $fresh = \is_array($refusal['impact'] ?? null) ? $refusal['impact'] : [];
        self::assertSame(2, $this->lineCount($fresh, 'venue_fixture'), 'le refus rend l\'annonce à jour : deux matchs');
        self::assertIsString($fresh['confirmToken'] ?? null);
        self::assertNotSame($staleToken, $fresh['confirmToken'], 'l\'annonce à jour porte un autre jeton');
        self::assertTrue($this->rowExists('venue', $venue->getId()), 'rien n\'est écrit : le gymnase reste');
        self::assertSame(2, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture WHERE venue_id = ?', [$venue->getId()]), 'ses deux matchs gardent leur salle');

        self::assertSame(204, $this->deleteObject('venues', $venue->getId(), $fresh['confirmToken']), 'le jeton de l\'annonce à jour confirme');
        foreach ([$first, $second] as $fixture) {
            self::assertTrue($this->rowExists('fixture', $fixture->getId()), 'aucun match ne disparaît avec son gymnase');
        }
    }

    /** Le jeton est l'empreinte de l'annonce : deux lectures sans changement servent le même, et le premier confirme. */
    public function testTheTokenIsTheFingerprintOfTheAnnouncement(): void
    {
        $team = $this->deletionTeam('SM1');
        $this->deletionFixture($team, null, FixtureStatus::UNPLACED);
        $first = $this->impactOf('teams', $team->getId())['confirmToken'] ?? null;
        $second = $this->impactOf('teams', $team->getId())['confirmToken'] ?? null;
        self::assertIsString($first, 'l\'annonce sert un jeton');
        self::assertSame($first, $second, 'rien n\'a changé : la même annonce, le même jeton');

        self::assertSame(204, $this->deleteObject('teams', $team->getId(), $first), 'le jeton d\'une lecture confirme tant que l\'annonce n\'a pas changé');
        self::assertFalse($this->rowExists('team', $team->getId()));
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->seedDeletionClub('suppression-forte');
    }
}
