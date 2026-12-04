<?php

declare(strict_types=1);

namespace App\Tests\Integration\Plans;

use App\Entity\Coach;
use App\Entity\Constraint;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\LockLevel;
use App\Enum\RuleIntensity;
use App\Enum\TeamCoachRole;
use App\Plans\SessionCoaches;
use App\Tests\LoadsVersionDecorTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 12, PR 2, lignes 25 à 29 du plan ; non-régression « planning lifecycle ») : le coach inscrit sur une
 * séance appartient au PLANNING. Aux trois gestes (« Ne pas retravailler », valider, « Retravailler »),
 * {@see SessionCoaches::align} ne confie au successeur QUE les séances que tenait un coach principal de LEUR équipe
 * dans la référence de la version (lignes `TEAM_COACH` de rôle `MAIN` de son entrée figée) et qui ne l'est plus
 * aujourd'hui ; {@see SessionCoaches::gapOf} annonce ce qu'`align` écrirait, séances comptées par coach cible, sans
 * rien écrire.
 *
 * Jamais touchées : séance sans coach, séance d'un groupe tenue par le coach d'un autre membre (décision 2A),
 * verrou au titulaire nommé hors de l'équipe, adjoint inscrit, équipe dont les principaux n'ont pas changé, version
 * sans référence. Le successeur est celui de la maison de la tenue (`CoachDoubleBookingDetector::storedCoachFor`) : le
 * premier principal du jour libre, à défaut le premier ; un indisponible reste inscrit, personne seulement si l'équipe
 * n'a plus de principal.
 *
 * Angle jumeau, cité : `features/valider-des-modifications-sans-regenerer.feature` (« Valider ces modifications
 * applique le nouveau coach principal… ») prouve la promesse par le geste ; ici, les cas de la règle.
 */
#[Group('phase1')]
#[Group('integration')]
final class SessionCoachesTest extends WebTestCase
{
    use LoadsVersionDecorTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Venue $venue;

    /** Aucun coach principal n'a changé, ou l'ancien est remis (nouveau lien) avant le geste : aucune séance n'est réécrite. */
    public function testNoMainCoachChangedRewritesNothing(): void
    {
        $u13m1 = $this->loadTeam('U13M1');
        $alix = $this->coach('Alix', 'Ancien');
        $link = $this->mainOf($u13m1, $alix);
        $version = $this->versionWithReference([$link]);
        $session = $this->session($version, $u13m1, 1, '18:00', $alix);

        self::assertSame(0, $this->sessionCoaches()->align($version), 'rien n\'a changé : zéro séance');
        self::assertSame([], $this->sessionCoaches()->gapOf($version), 'rien n\'a changé : rien n\'est annoncé');

        $this->unlink($link);
        $this->mainOf($u13m1, $alix);

        self::assertSame(0, $this->sessionCoaches()->align($version), 'l\'ancien coach remis par un nouveau lien : zéro séance');
        self::assertSame($alix->getId(), $this->holderOf($session));
    }

    /**
     * Le coach principal des U13M1 passe d'Alix à Carla : seule la séance qu'Alix tenait passe à Carla, verrou gardé.
     * L'adjoint inscrit, la séance sans coach, le titulaire nommé hors de l'équipe sur un verrou et la séance d'une
     * autre équipe gardent leur coach.
     */
    public function testOnlySessionsHeldByTheFormerMainOfTheirTeamPassToTheSuccessor(): void
    {
        $u13m1 = $this->loadTeam('U13M1');
        $u13m2 = $this->loadTeam('U13M2');
        $alix = $this->coach('Alix', 'Ancien');
        $dana = $this->coach('Dana', 'Adjointe');
        $bao = $this->coach('Bao', 'Voisin');
        $felix = $this->coach('Félix', 'Nommé');
        $old = $this->mainOf($u13m1, $alix);
        $version = $this->versionWithReference([$old, $this->link($u13m1, $dana, TeamCoachRole::ASSISTANT), $this->mainOf($u13m2, $bao)]);
        $held = $this->session($version, $u13m1, 1, '18:00', $alix);
        $locked = $this->session($version, $u13m1, 2, '18:00', $alix, LockLevel::HARD);
        $assistant = $this->session($version, $u13m1, 3, '18:00', $dana);
        $noCoach = $this->session($version, $u13m1, 4, '18:00', null);
        $namedOutside = $this->session($version, $u13m1, 5, '18:00', $felix, LockLevel::HARD);
        $otherTeam = $this->session($version, $u13m2, 1, '20:00', $bao);
        $carla = $this->replaceMain($old, 'Carla', 'Nouvelle');

        self::assertSame(2, $this->sessionCoaches()->align($version), 'les deux séances d\'Alix, et elles seules');

        self::assertSame($carla->getId(), $this->holderOf($held), 'la séance d\'Alix passe à Carla');
        self::assertSame($carla->getId(), $this->holderOf($locked), 'la séance réservée d\'Alix passe à Carla');
        self::assertSame(LockLevel::HARD->value, $this->lockOf($locked), 'le verrou est gardé');
        self::assertSame($dana->getId(), $this->holderOf($assistant), 'l\'adjointe inscrite garde sa séance');
        self::assertNull($this->holderOf($noCoach), 'une séance sans coach reste sans coach');
        self::assertSame($felix->getId(), $this->holderOf($namedOutside), 'le titulaire nommé hors de l\'équipe garde le verrou');
        self::assertSame($bao->getId(), $this->holderOf($otherTeam), 'une équipe dont le principal n\'a pas changé n\'est pas touchée');
    }

    /**
     * Groupe mutualisé (décision 2A) : U13M1 et U13M2 s'entraînent ensemble, le moteur a inscrit Bao, coach des U13M2,
     * sur les deux lignes. Bao remplacé par Eve chez les U13M2 : la ligne des U13M2 passe à Eve, celle des U13M1 garde
     * Bao (on ne réécrit que ce que l'équipe tenait elle-même).
     */
    public function testASharedSessionHeldByAnotherMembersCoachKeepsItsName(): void
    {
        $u13m1 = $this->loadTeam('U13M1');
        $u13m2 = $this->loadTeam('U13M2');
        $alix = $this->coach('Alix', 'Ancien');
        $bao = $this->coach('Bao', 'Voisin');
        $baoLink = $this->mainOf($u13m2, $bao);
        $version = $this->versionWithReference([$this->mainOf($u13m1, $alix), $baoLink]);
        $u13m1Line = $this->session($version, $u13m1, 2, '18:00', $bao);
        $u13m2Line = $this->session($version, $u13m2, 2, '18:00', $bao);
        $eve = $this->replaceMain($baoLink, 'Eve', 'Suivante');

        self::assertSame(1, $this->sessionCoaches()->align($version));

        self::assertSame($eve->getId(), $this->holderOf($u13m2Line), 'la ligne des U13M2 passe au successeur');
        self::assertSame($bao->getId(), $this->holderOf($u13m1Line), 'la ligne des U13M1 garde l\'ancien nom');
    }

    /** Le successeur indisponible au début de la séance (règle du planning de la version) reste inscrit : son absence sera signalée, jamais effacée. */
    public function testAnUnavailableSuccessorIsStillInscribed(): void
    {
        $u13m1 = $this->loadTeam('U13M1');
        $alix = $this->coach('Alix', 'Ancien');
        $old = $this->mainOf($u13m1, $alix);
        $version = $this->versionWithReference([$old]);
        $monday = $this->session($version, $u13m1, 1, '18:00', $alix);
        $carla = $this->replaceMain($old, 'Carla', 'Nouvelle');
        $this->unavailable($carla, [1]);

        self::assertSame(1, $this->sessionCoaches()->align($version));
        self::assertSame($carla->getId(), $this->holderOf($monday), 'seule principale : Carla reste inscrite même indisponible');
    }

    /**
     * Une équipe qui n'a plus de coach principal rend à personne les séances de l'ancien, et l'annonce le dit (ligne sans
     * coach). Une équipe qui GAGNE un coach ne l'inscrit pas sur une séance qui n'en avait pas.
     */
    public function testATeamLeftWithoutMainCoachGivesItsSessionsToNobodyAndATeamThatGainsOneInscribesNobody(): void
    {
        $u13m1 = $this->loadTeam('U13M1');
        $u13m2 = $this->loadTeam('U13M2');
        $alix = $this->coach('Alix', 'Ancien');
        $old = $this->mainOf($u13m1, $alix);
        $version = $this->versionWithReference([$old]);
        $monday = $this->session($version, $u13m1, 1, '18:00', $alix);
        $friday = $this->session($version, $u13m1, 5, '18:00', $alix);
        $unheld = $this->session($version, $u13m2, 1, '20:00', null);
        $this->unlink($old);
        $this->mainOf($u13m2, $this->coach('Gaby', 'Arrivée'));

        self::assertSame(
            [['teamId' => $u13m1->getId(), 'teamName' => 'U13M1', 'coachId' => null, 'coachName' => null, 'sessions' => 2]],
            $this->sessionCoaches()->gapOf($version),
            'une ligne sans coach, deux séances ; l\'équipe qui gagne un coach n\'annonce rien',
        );
        self::assertSame(2, $this->sessionCoaches()->align($version));
        self::assertNull($this->holderOf($monday));
        self::assertNull($this->holderOf($friday));
        self::assertNull($this->holderOf($unheld), 'la séance sans coach de l\'équipe qui gagne un coach reste sans coach');
    }

    /**
     * Deux principaux de référence (Alix, Gaby), seul Alix remplacé par Carla ; Gaby est indisponible lundi et vendredi :
     * les deux séances d'Alix passent à Carla, celle de Gaby ne bouge pas. L'annonce : une ligne, deux séances.
     */
    public function testWithTwoReferenceMainsOnlyTheReplacedOnesSessionsAreAnnouncedAndMoved(): void
    {
        $u13m1 = $this->loadTeam('U13M1');
        $alix = $this->coach('Alix', 'Ancien');
        $gaby = $this->coach('Gaby', 'Restée');
        $old = $this->mainOf($u13m1, $alix);
        $version = $this->versionWithReference([$old, $this->mainOf($u13m1, $gaby)]);
        $monday = $this->session($version, $u13m1, 1, '18:00', $alix);
        $wednesday = $this->session($version, $u13m1, 3, '18:00', $gaby);
        $friday = $this->session($version, $u13m1, 5, '18:00', $alix);
        $carla = $this->replaceMain($old, 'Carla', 'Nouvelle');
        $this->unavailable($gaby, [1, 5]);

        self::assertSame(
            [['teamId' => $u13m1->getId(), 'teamName' => 'U13M1', 'coachId' => $carla->getId(), 'coachName' => 'Carla Nouvelle', 'sessions' => 2]],
            $this->sessionCoaches()->gapOf($version),
        );
        self::assertSame([$alix->getId(), $gaby->getId(), $alix->getId()], [$this->holderOf($monday), $this->holderOf($wednesday), $this->holderOf($friday)], 'l\'annonce n\'écrit rien');

        self::assertSame(2, $this->sessionCoaches()->align($version));
        self::assertSame([$carla->getId(), $gaby->getId(), $carla->getId()], [$this->holderOf($monday), $this->holderOf($wednesday), $this->holderOf($friday)]);
    }

    /**
     * Deux coachs cibles : Alix remplacé par Carla et Hugo ; Carla indisponible le lundi, Hugo le vendredi. Lundi → Hugo,
     * vendredi → Carla ; l'annonce porte deux lignes, triées par nom de coach.
     */
    public function testTwoTargetCoachesMakeTwoAnnouncedLines(): void
    {
        $u13m1 = $this->loadTeam('U13M1');
        $alix = $this->coach('Alix', 'Ancien');
        $old = $this->mainOf($u13m1, $alix);
        $version = $this->versionWithReference([$old]);
        $monday = $this->session($version, $u13m1, 1, '18:00', $alix);
        $friday = $this->session($version, $u13m1, 5, '18:00', $alix);
        $carla = $this->replaceMain($old, 'Carla', 'Nouvelle');
        $hugo = $this->coach('Hugo', 'Second');
        $this->mainOf($u13m1, $hugo);
        $this->unavailable($carla, [1]);
        $this->unavailable($hugo, [5]);

        self::assertSame([
            ['teamId' => $u13m1->getId(), 'teamName' => 'U13M1', 'coachId' => $carla->getId(), 'coachName' => 'Carla Nouvelle', 'sessions' => 1],
            ['teamId' => $u13m1->getId(), 'teamName' => 'U13M1', 'coachId' => $hugo->getId(), 'coachName' => 'Hugo Second', 'sessions' => 1],
        ], $this->sessionCoaches()->gapOf($version));

        self::assertSame(2, $this->sessionCoaches()->align($version));
        self::assertSame([$hugo->getId(), $carla->getId()], [$this->holderOf($monday), $this->holderOf($friday)]);
    }

    /**
     * Après l'alignement, la référence devient celle du jour (sinon un second changement ne réalignerait plus), sans
     * toucher l'empreinte ; `align(…, false)` la laisse. Un second changement, après le geste, réaligne.
     */
    public function testAlignRefreshesTheReferenceSoThatASecondChangeRealigns(): void
    {
        $u13m1 = $this->loadTeam('U13M1');
        $alix = $this->coach('Alix', 'Ancien');
        $old = $this->mainOf($u13m1, $alix);
        $version = $this->versionWithReference([$old]);
        $monday = $this->session($version, $u13m1, 1, '18:00', $alix);
        $carlaLink = $this->replaceLink($old, 'Carla', 'Nouvelle');

        self::assertSame(1, $this->sessionCoaches()->align($version, false));
        self::assertSame([$u13m1->getId() => [$alix->getId()]], $this->sessionCoaches()->referenceOf($this->reloaded($version)), 'sans rafraîchir, la référence reste celle d\'avant');

        self::assertSame(0, $this->sessionCoaches()->align($this->reloaded($version)), 'déjà aligné : zéro séance');
        $refreshed = $this->reloaded($version);
        self::assertSame([$u13m1->getId() => [$carlaLink->getCoachId()]], $this->sessionCoaches()->referenceOf($refreshed), 'rafraîchie : la référence est celle du jour');
        self::assertSame('empreinte-de-la-generation', $refreshed->getSnapshotHash(), 'l\'empreinte n\'est pas touchée');

        $ivan = $this->replaceMain($carlaLink, 'Ivan', 'Troisième');
        self::assertSame(1, $this->sessionCoaches()->align($this->reloaded($version)), 'second changement après le geste : réaligné');
        self::assertSame($ivan->getId(), $this->holderOf($monday));
    }

    /** Version sans référence (entrée figée sans clé `constraints`) : `null`, rien annoncé, rien écrit. */
    public function testAVersionWithoutReferenceIsNeverRewritten(): void
    {
        $u13m1 = $this->loadTeam('U13M1');
        $alix = $this->coach('Alix', 'Ancien');
        $old = $this->mainOf($u13m1, $alix);
        $version = $this->loadVersionOf($this->soclePlanId);
        $version->setSnapshotData(['teams' => []]);
        $this->em->flush();
        $monday = $this->session($version, $u13m1, 1, '18:00', $alix);
        $this->replaceMain($old, 'Carla', 'Nouvelle');

        self::assertNull($this->sessionCoaches()->referenceOf($version));
        self::assertSame([], $this->sessionCoaches()->gapOf($version));
        self::assertSame(0, $this->sessionCoaches()->align($version));
        self::assertSame($alix->getId(), $this->holderOf($monday));
    }

    /** La référence lit les seules lignes `TEAM_COACH` de rôle `MAIN`, dans l'ordre des lignes. */
    public function testTheReferenceReadsMainCoachLinesInTheirOrder(): void
    {
        $u13m1 = $this->loadTeam('U13M1');
        $alix = $this->coach('Alix', 'Ancien');
        $gaby = $this->coach('Gaby', 'Restée');
        $dana = $this->coach('Dana', 'Adjointe');
        $version = $this->versionWithReference([$this->mainOf($u13m1, $gaby), $this->link($u13m1, $dana, TeamCoachRole::ASSISTANT), $this->mainOf($u13m1, $alix)]);

        self::assertSame([$u13m1->getId() => [$gaby->getId(), $alix->getId()]], $this->sessionCoaches()->referenceOf($version));
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seedLoadClub('coachs-des-seances');
        $this->venue = $this->loadVenue('Gymnase Nord');
    }

    private function sessionCoaches(): SessionCoaches
    {
        $this->scopeGucToClub($this->clubId);

        return self::getContainer()->get(SessionCoaches::class);
    }

    private function coach(string $firstName, string $lastName): Coach
    {
        $this->scopeGucToClub($this->clubId);
        $coach = $this->newCoach($this->clubId, $this->seasonId, $firstName, $lastName);
        $this->em->persist($coach);
        $this->em->flush();

        return $coach;
    }

    private function mainOf(Team $team, Coach $coach): TeamCoach
    {
        return $this->link($team, $coach, TeamCoachRole::MAIN);
    }

    private function link(Team $team, Coach $coach, TeamCoachRole $role): TeamCoach
    {
        $this->scopeGucToClub($this->clubId);
        $link = (new TeamCoach)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setTeamId($team->getId())->setCoachId($coach->getId())->setRole($role);
        $this->em->persist($link);
        $this->em->flush();

        return $link;
    }

    /** Le coach principal du lien remplacé par un nouveau coach (lien supprimé, lien neuf) ; rend le nouveau coach. */
    private function replaceMain(TeamCoach $link, string $firstName, string $lastName): Coach
    {
        $newLink = $this->replaceLink($link, $firstName, $lastName);
        $coach = $this->em->find(Coach::class, $newLink->getCoachId());
        self::assertInstanceOf(Coach::class, $coach);

        return $coach;
    }

    private function replaceLink(TeamCoach $link, string $firstName, string $lastName): TeamCoach
    {
        $teamId = $link->getTeamId();
        $this->unlink($link);
        $coach = $this->coach($firstName, $lastName);
        $team = $this->em->find(Team::class, $teamId);
        self::assertInstanceOf(Team::class, $team);

        return $this->mainOf($team, $coach);
    }

    private function unlink(TeamCoach $link): void
    {
        $this->scopeGucToClub($this->clubId);
        $managed = $this->em->find(TeamCoach::class, $link->getId());
        self::assertInstanceOf(TeamCoach::class, $managed);
        $this->em->remove($managed);
        $this->em->flush();
    }

    /**
     * Une version terminée du planning de saison dont l'entrée figée porte, comme la génération, une ligne `TEAM_COACH`
     * par lien donné, dans l'ordre donné (forme de `ScheduleConstraintBuilder::serializeTeamCoachConstraints`).
     *
     * @param list<TeamCoach> $links
     */
    private function versionWithReference(array $links): Schedule
    {
        $version = $this->loadVersionOf($this->soclePlanId);
        $this->scopeGucToClub($this->clubId);
        $lines = [['id' => 'team-rule:témoin', 'teamId' => $links[0]->getTeamId(), 'type' => 'TEAM_MIN_START', 'value' => '18:00']];
        foreach ($links as $link) {
            $lines[] = [
                'id' => 'team-coach:' . $link->getId(),
                'teamId' => $link->getTeamId(),
                'type' => 'TEAM_COACH',
                'value' => $link->getCoachId(),
                'metadata' => ['coachId' => $link->getCoachId(), 'role' => $link->getRole()->value],
            ];
        }
        $version->setSnapshotData(['constraints' => $lines])->setSnapshotHash('empreinte-de-la-generation');
        $this->em->flush();

        return $version;
    }

    private function session(Schedule $version, Team $team, int $day, string $start, ?Coach $holder, LockLevel $lock = LockLevel::NONE): ScheduleSlotTemplate
    {
        $this->scopeGucToClub($this->clubId);
        $session = (new ScheduleSlotTemplate)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setScheduleId($version->getId())
            ->setTeamId($team->getId())->setVenueId($this->venue->getId())->setDayOfWeek($day)
            ->setStartTime(new DateTimeImmutable($start))->setDurationMinutes(90)->setCoachId($holder?->getId())->setLockLevel($lock);
        $this->em->persist($session);
        $this->em->flush();

        return $session;
    }

    /** @param list<int> $days */
    private function unavailable(Coach $coach, array $days): void
    {
        $this->scopeGucToClub($this->clubId);
        $this->em->persist((new Constraint)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setSchedulePlanId($this->soclePlanId)
            ->setName('Indisponible')->setScope(ConstraintScope::COACH)->setScopeTargetId($coach->getId())
            ->setFamily(ConstraintFamily::COACH_AVAILABILITY)->setRuleType(RuleIntensity::HARD)->setConfig(['unavailableDays' => $days])->setIsActive(true));
        $this->em->flush();
    }

    private function holderOf(ScheduleSlotTemplate $session): ?string
    {
        $holder = $this->loadScalar('SELECT coach_id FROM schedule_slot_template WHERE id = ?', [$session->getId()]);

        return \is_string($holder) ? $holder : null;
    }

    private function lockOf(ScheduleSlotTemplate $session): string
    {
        return (string) $this->loadScalar('SELECT lock_level FROM schedule_slot_template WHERE id = ?', [$session->getId()]);
    }

    private function reloaded(Schedule $version): Schedule
    {
        $this->scopeGucToClub($this->clubId);
        $this->em->clear();
        $reloaded = $this->em->find(Schedule::class, $version->getId());
        self::assertInstanceOf(Schedule::class, $reloaded);

        return $reloaded;
    }
}
