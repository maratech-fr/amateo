<?php

declare(strict_types=1);

namespace App\Tests\Integration\Plans;

use App\Entity\PlanTeamLink;
use App\Entity\Schedule;
use App\Entity\Team;
use App\Entity\TeamLink;
use App\Entity\User;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\TeamLinkType;
use App\Plans\PendingChanges;
use App\Plans\PlanChanges;
use App\Plans\PlanComposition;
use App\Plans\PlanStates;
use App\Plans\ValidationImpact;
use App\Service\EntityCascadeDeleter;
use App\Tests\EngineRequestDecorTrait;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 11, T6) : le bandeau du planning de saison validé ne parle des passerelles que par la case du
 * planning — il compte une passerelle dont la case ou l'intensité diffère de la version en vigueur (une case absente
 * d'un côté vaut décochée, son intensité ne se compare pas) ; une passerelle supprimée compte « retirée » si sa case
 * était cochée en vigueur et que ses deux équipes existent encore. La même règle, d'une seule maison, sert l'annonce
 * de validation et « Retravailler » ; « Ne pas retravailler » et la validation l'intègrent (compte à 0, date de
 * changement posée).
 *
 * Logique à nombreux cas (nommée par le plan) : le scénario « bandeau » de
 * `les-passerelles-vivent-dans-la-structure.feature` prouve la promesse de bout en bout, ce test prouve les cas.
 *
 * Décor : `EngineRequestDecorTrait` — U13, U15, SM1 ; une passerelle U13-U15 (`11c0…01`) cochée dans le planning de
 * saison ; V1 validée avec la copie de l'état du jour.
 */
#[Group('integration')]
final class PendingLinkChangesTest extends WebTestCase
{
    use EngineRequestDecorTrait;

    private KernelBrowser $client;

    /** @return iterable<string, array{0: string, 1: array<string, int>}> */
    public static function bannerCases(): iterable
    {
        yield 'créée (décochée dans le planning validé)' => ['créée', []];
        yield 'créée puis cochée' => ['créée puis cochée', ['PlanTeamLink' => 1]];
        yield 'créée, décochée, intensité de sa case changée' => ['créée, intensité changée', []];
        yield 'type modifié' => ['type modifié', []];
        yield 'intensité de départ de la structure modifiée' => ['intensité de départ', []];
        yield 'supprimée, cochée en vigueur' => ['supprimée', ['PlanTeamLink' => 1]];
        yield 'supprimée, décochée en vigueur' => ['supprimée, décochée en vigueur', []];
        yield 'équipe supprimée (sa passerelle était cochée)' => ['équipe supprimée', []];
        yield 'case décochée' => ['case décochée', ['PlanTeamLink' => 1]];
        yield 'intensité de la case changée' => ['intensité de la case', ['PlanTeamLink' => 1]];
        yield 'supprimée puis recréée sur le même couple' => ['supprimée puis recréée', ['PlanTeamLink' => 1]];
        yield 'supprimée, recréée, recochée' => ['supprimée, recréée, recochée', ['PlanTeamLink' => 2]];
    }

    /** @return iterable<string, array{0: bool}> */
    public static function versionGeneratedBeforeOrAfter(): iterable
    {
        yield 'version à valider générée avant la suppression' => [true];
        yield 'version à valider générée après la suppression' => [false];
    }

    /** Chaque cas du bandeau : ce que compte la famille des cases, et aucune ligne `TeamLink`. */
    #[DataProvider('bannerCases')]
    public function testTheBannerCountsALinkByItsCase(string $gesture, array $expected): void
    {
        $this->validateSocleNow('supprimée, décochée en vigueur' === $gesture);
        self::assertSame([], $this->linkLines($this->banner()), 'témoin : rien n\'attend juste après la validation');

        $this->play($gesture);

        self::assertSame($expected, $this->linkLines($this->banner()), $gesture . ' : ce que le bandeau compte pour les passerelles');
    }

    /** « Ne pas retravailler » intègre la suppression : le compte retombe à 0 et la date de changement est posée. */
    public function testNotReworkingIntegratesTheRemovalAndStampsTheChangeDate(): void
    {
        $this->validateSocleNow();
        self::assertNull($this->coldChangedAt(), 'témoin : aucune date de changement avant le geste');
        $this->play('supprimée');
        self::assertSame(['PlanTeamLink' => 1], $this->linkLines($this->banner()), 'témoin : la passerelle retirée est comptée');

        self::getContainer()->get(PendingChanges::class)->apply($this->erSeasonPlanId());
        $this->erEm()->clear();

        self::assertSame([], $this->linkLines($this->banner()), 'après « Ne pas retravailler », la suppression est intégrée');
        self::assertNotNull($this->coldChangedAt(), 'la date de changement est posée');
    }

    /** Annonce de validation : une passerelle supprimée que la version en vigueur respectait compte 1, quelle que soit la naissance de la version à valider. */
    #[DataProvider('versionGeneratedBeforeOrAfter')]
    public function testTheValidationAnnouncementCountsALinkRemovedSinceTheVersionInForce(bool $generatedBefore): void
    {
        $this->validateSocleNow();
        if ($generatedBefore) {
            $version = $this->generatedVersion();
            $this->play('supprimée');
        } else {
            $this->play('supprimée');
            $version = $this->generatedVersion();
        }

        self::assertSame(['PlanTeamLink' => 1], $this->linkLines(self::getContainer()->get(ValidationImpact::class)->ofVersion($version)['changes']), 'l\'annonce compte la passerelle retirée');
    }

    /** Annonce de validation : une passerelle créée depuis, décochée dans la version à valider, n'annonce rien. */
    public function testTheValidationAnnouncementIgnoresALinkCreatedSinceAndUnchecked(): void
    {
        $this->validateSocleNow();
        $this->play('créée');
        $version = $this->generatedVersion();

        self::assertSame([], $this->linkLines(self::getContainer()->get(ValidationImpact::class)->ofVersion($version)['changes']), 'une passerelle créée depuis, décochée, n\'annonce rien');
    }

    /** Valider une version intègre la suppression : le bandeau retombe à 0 et la date de changement est posée. */
    public function testValidatingAVersionIntegratesTheRemoval(): void
    {
        $this->validateSocleNow();
        $this->play('supprimée');
        $version = $this->generatedVersion();
        $this->loadSocle($version->getId());
        self::assertNull($this->coldChangedAt(), 'témoin : aucune date de changement avant la validation');

        $this->post('/api/schedules/' . $version->getId() . '/validate');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'la validation passe : ' . $this->client->getResponse()->getContent());
        $this->erEm()->clear();

        self::assertSame([], $this->linkLines($this->banner()), 'après la validation, la suppression est intégrée');
        self::assertNotNull($this->coldChangedAt(), 'la date de changement est posée');
    }

    /** « Retravailler » : une passerelle retirée comptée rend la copie de travail « pas à jour » (elle garde l'empreinte de la version en vigueur). */
    public function testReworkingWithACountedRemovalLeavesTheWorkCopyNotUpToDate(): void
    {
        $this->validateSocleNow();
        $this->erEm()->getConnection()->executeStatement('UPDATE schedule SET snapshot_hash = ? WHERE id = ?', ['empreinte-en-vigueur', self::ER_SOCLE_V1]);
        $this->play('supprimée');

        $this->post('/api/schedules/' . self::ER_SOCLE_V1 . '/rework');
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), 'retravailler passe : ' . $this->client->getResponse()->getContent());
        $workId = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['id'] ?? null;
        self::assertIsString($workId);

        self::assertSame('empreinte-en-vigueur', $this->erEm()->getConnection()->fetchOne('SELECT snapshot_hash FROM schedule WHERE id = ?', [$workId]), 'la copie de travail garde l\'empreinte de la version en vigueur : elle n\'est pas à jour');
    }

    /**
     * Lot 12, PR 2 (ligne 17 du plan) — le bandeau ne parle jamais de structure : une copie en vigueur qui porte encore
     * une clé de structure (équipe, coach, gymnase, coach-joueur — copie d'avant la conversion) dont la valeur diffère
     * du jour n'ajoute aucune ligne de ces familles ; seules les familles froides du plan se comparent.
     */
    public function testAStructureKeyLeftInTheCopyInForceNeverReachesTheBanner(): void
    {
        $this->validateSocleNow();
        $leftOver = [
            'Team' => [self::ER_TEAM_U13 => ['sportCategoryId' => 'categorie-d-avant', 'priorityTierId' => 9, 'level' => 'AUTRE', 'gender' => 'F']],
            'TeamCoach' => ['0000c0ac-0000-4000-8000-0000000000ff' => ['teamId' => self::ER_TEAM_U13, 'coachId' => 'coach-d-avant', 'role' => 'MAIN']],
            'Venue' => [self::ER_VENUE_NORD => ['canSplit' => true]],
            'CoachPlayerMembership' => ['0000c0a1-0000-4000-8000-0000000000ff' => ['coachId' => 'coach-d-avant', 'teamId' => self::ER_TEAM_U13]],
        ];
        $written = $this->erEm()->getConnection()->executeStatement(
            'UPDATE schedule_state SET data = (data::jsonb || ?::jsonb)::json WHERE schedule_id = ?',
            [json_encode($leftOver, \JSON_THROW_ON_ERROR), $this->inForceId()],
        );
        self::assertSame(1, $written, 'témoin : la copie en vigueur porte maintenant des clés de structure qui diffèrent du jour');

        $structureLines = array_values(array_filter(
            $this->banner()->lines(),
            static fn (array $line): bool => \in_array($line['family'], ['Team', 'TeamCoach', 'Venue', 'CoachPlayerMembership'], true),
        ));

        self::assertSame([], $structureLines, 'le bandeau ne compte aucune ligne de structure');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->pinEngineRequestClock();
        $this->seedEngineRequestBase();
    }

    protected function tearDown(): void
    {
        $this->unpinEngineRequestClock();
        parent::tearDown();
    }

    /** La validation du socle : V1 terminée, pointée et chargée, avec la copie de l'état du jour (case U13-U15 cochée, sauf demande). */
    private function validateSocleNow(bool $uncheckedInForce = false): void
    {
        if ($uncheckedInForce) {
            $this->caseOf(self::erId('11c0', 1))->setParticipating(false);
            $this->erEm()->flush();
        }
        $this->seedSocleVersion(self::ER_SOCLE_V1, ScheduleStatus::COMPLETED);
        $this->chooseAndLoadSocle(self::ER_SOCLE_V1);
        $this->erEm()->clear();
    }

    /** Une version terminée du planning de saison, née maintenant (sa copie prise maintenant, comme à la complétion d'une génération). */
    private function generatedVersion(): Schedule
    {
        $version = $this->seedSocleVersion(self::ER_SOCLE_V2, ScheduleStatus::COMPLETED);
        $states = self::getContainer()->get(PlanStates::class);
        $states->store($version, $states->capture($this->erSeasonPlanId()));

        return $version;
    }

    private function play(string $gesture): void
    {
        $em = $this->erEm();
        $linkId = self::erId('11c0', 1);
        switch ($gesture) {
            case 'créée':
                $this->createLink(2, self::ER_TEAM_U15, self::ER_TEAM_SM1);
                break;
            case 'créée puis cochée':
                $this->createLink(2, self::ER_TEAM_U15, self::ER_TEAM_SM1);
                $this->caseOf(self::erId('11c0', 2))->setParticipating(true);
                break;
            case 'créée, intensité changée':
                $this->createLink(2, self::ER_TEAM_U15, self::ER_TEAM_SM1);
                $case = $this->caseOf(self::erId('11c0', 2));
                self::assertFalse($case->isParticipating(), 'témoin : la passerelle créée après la validation est décochée dans le planning validé');
                $case->setTrainingIntensity(RuleIntensity::HARD);
                break;
            case 'type modifié':
                $this->linkOf($linkId)->setLinkType(TeamLinkType::BACK_TO_BACK);
                break;
            case 'intensité de départ':
                $this->linkOf($linkId)->setTrainingIntensity(RuleIntensity::HARD);
                break;
            case 'supprimée':
            case 'supprimée, décochée en vigueur':
                $this->deleteLink($linkId);
                break;
            case 'équipe supprimée':
                $team = $em->find(Team::class, self::ER_TEAM_U15);
                self::assertInstanceOf(Team::class, $team);
                self::getContainer()->get(EntityCascadeDeleter::class)->purgeChildrenOfTeam($team);
                $em->remove($team);
                break;
            case 'case décochée':
                $this->caseOf($linkId)->setParticipating(false);
                break;
            case 'intensité de la case':
                $this->caseOf($linkId)->setTrainingIntensity(RuleIntensity::HARD);
                break;
            case 'supprimée puis recréée':
                $this->deleteLink($linkId);
                $this->createLink(2, self::ER_TEAM_U13, self::ER_TEAM_U15);
                break;
            case 'supprimée, recréée, recochée':
                $this->deleteLink($linkId);
                $this->createLink(2, self::ER_TEAM_U13, self::ER_TEAM_U15);
                $this->caseOf(self::erId('11c0', 2))->setParticipating(true);
                break;
            default:
                self::fail('geste inconnu : ' . $gesture);
        }
        $em->flush();
        $em->clear();
    }

    private function createLink(int $n, string $teamA, string $teamB): void
    {
        $em = $this->erEm();
        $em->persist((new TeamLink)->setId(self::erId('11c0', $n))->setClubId(self::ER_CLUB)->setSeasonId(self::ER_SEASON)
            ->setTeamAId($teamA)->setTeamBId($teamB)->setLinkType(TeamLinkType::NOT_SIMULTANEOUS));
        $em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines(self::ER_SEASON);
        $em->clear();
    }

    private function deleteLink(string $linkId): void
    {
        $this->erEm()->getConnection()->executeStatement('DELETE FROM team_link WHERE id = ?', [$linkId]);
        $this->erEm()->clear();
    }

    private function linkOf(string $linkId): TeamLink
    {
        $link = $this->erEm()->find(TeamLink::class, $linkId);
        self::assertInstanceOf(TeamLink::class, $link);

        return $link;
    }

    /** La case de la passerelle dans le planning de saison. */
    private function caseOf(string $linkId): PlanTeamLink
    {
        $case = $this->erEm()->find(PlanTeamLink::class, PlanTeamLink::lineId($this->erSeasonPlanId(), $linkId));
        self::assertInstanceOf(PlanTeamLink::class, $case, 'témoin : la passerelle a sa case dans le planning de saison');

        return $case;
    }

    /** Le bandeau du planning de saison. */
    private function banner(): PlanChanges
    {
        $this->erEm()->clear();

        return self::getContainer()->get(PendingChanges::class)->changesOf($this->erSeasonPlanId(), $this->inForceId());
    }

    private function inForceId(): string
    {
        $id = $this->erEm()->getConnection()->fetchOne('SELECT chosen_schedule_id FROM schedule_plan WHERE id = ?', [$this->erSeasonPlanId()]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * Les lignes du bandeau qui parlent des passerelles, famille → compte.
     *
     * @return array<string, int>
     */
    private function linkLines(PlanChanges $changes): array
    {
        $lines = [];
        foreach ($changes->lines() as $line) {
            if (\in_array($line['family'], ['TeamLink', 'PlanTeamLink'], true)) {
                $lines[$line['family']] = $line['count'];
            }
        }

        return $lines;
    }

    private function coldChangedAt(): mixed
    {
        $value = $this->erEm()->getConnection()->fetchOne('SELECT cold_changed_at FROM schedule_plan WHERE id = ?', [$this->erSeasonPlanId()]);

        return false === $value ? null : $value;
    }

    private function post(string $url): void
    {
        $user = $this->erEm()->find(User::class, self::ER_USER);
        self::assertInstanceOf(User::class, $user);
        $this->client->request('POST', $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($user),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '{}');
    }
}
