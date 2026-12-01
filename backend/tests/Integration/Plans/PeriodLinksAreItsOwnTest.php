<?php

declare(strict_types=1);

namespace App\Tests\Integration\Plans;

use App\Entity\CalendarEntry;
use App\Entity\Team;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Service\SchedulePlanProvisioner;
use App\Tests\SeasonPlanOf;
use App\Tests\StrongDeletionDecorTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 6, PR 8b, ligne 32 du plan ; ADR-0008, décision 6) : les passerelles d'une période sont les siennes. La
 * fenêtre « Liens » d'une période lit et écrit celles du plan (`/api/team_links?schedulePlanId=`), les mêmes que sa
 * génération : une passerelle supprimée depuis dans le planning de saison s'y voit encore ; l'y supprimer ne la retire
 * que de cette période ; une passerelle créée dans une période n'entre ni au planning de saison ni dans une autre
 * période.
 *
 * Trois cas, par la route, comme l'écran. Jumeau côté demande au moteur (ce que la période range est ce qu'elle émet) :
 * `CrossStack/TeamLinkPayloadParityTest::testAPeriodEmitsTheLinksItKeepsAfterOneIsRemovedFromItAlone` (bloquant) ;
 * abus des routes par plan : `Api/PlanRulesApiTest`.
 */
#[Group('integration')]
final class PeriodLinksAreItsOwnTest extends WebTestCase
{
    use StrongDeletionDecorTrait;

    private KernelBrowser $client;

    private string $seasonPlanId;

    private Team $sm1;

    private Team $sm2;

    private Team $u15;

    /** La passerelle SM1 ↔ SM2 du planning de saison, saisie par le gestionnaire avant la naissance des périodes. */
    private string $linkId;

    /** Supprimée en saison après la naissance de février, la passerelle se lit toujours dans la fenêtre « Liens » de février. */
    public function testALinkRemovedFromTheSeasonPlanIsStillReadInAPeriodBornBefore(): void
    {
        $february = $this->holidayPlan('Vacances de février', '-02-15');

        $this->send('DELETE', '/api/team_links/' . $this->linkId);
        self::assertSame(204, $this->httpStatus(), 'la passerelle se supprime du planning de saison');
        self::assertSame([], $this->pairsOf($this->seasonPlanId), 'témoin : le planning de saison n\'a plus de passerelle');

        self::assertSame([$this->pair($this->sm1, $this->sm2)], $this->pairsOf($february), 'février lit toujours sa passerelle SM1 ↔ SM2');
    }

    /** Supprimer la passerelle dans février ne la retire que de février : le planning de saison et Pâques la gardent. */
    public function testRemovingALinkInAPeriodRemovesItFromThatPeriodAlone(): void
    {
        $february = $this->holidayPlan('Vacances de février', '-02-15');
        $easter = $this->holidayPlan('Vacances de Pâques', '-04-12');
        $copy = $this->linkIdIn($february, $this->sm1, $this->sm2);

        $this->send('DELETE', '/api/team_links/' . $copy);
        self::assertSame(204, $this->httpStatus(), 'la passerelle se supprime de février');

        self::assertSame([], $this->pairsOf($february), 'février n\'a plus de passerelle');
        self::assertSame([$this->pair($this->sm1, $this->sm2)], $this->pairsOf($this->seasonPlanId), 'le planning de saison garde la sienne');
        self::assertSame([$this->pair($this->sm1, $this->sm2)], $this->pairsOf($easter), 'Pâques garde la sienne');
    }

    /** Une passerelle créée dans février est rangée dans février seul ; le planning de saison et Pâques ne la reçoivent pas. */
    public function testALinkCreatedInAPeriodStaysInThatPeriod(): void
    {
        $february = $this->holidayPlan('Vacances de février', '-02-15');
        $easter = $this->holidayPlan('Vacances de Pâques', '-04-12');

        $this->send('POST', '/api/team_links', ['teamAId' => $this->sm1->getId(), 'teamBId' => $this->u15->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $february]);
        self::assertSame(201, $this->httpStatus(), 'la passerelle se crée dans février — ' . $this->client->getResponse()->getContent());

        self::assertEqualsCanonicalizing([$this->pair($this->sm1, $this->sm2), $this->pair($this->sm1, $this->u15)], $this->pairsOf($february), 'février lit sa copie et la passerelle créée');
        self::assertSame([$this->pair($this->sm1, $this->sm2)], $this->pairsOf($this->seasonPlanId), 'le planning de saison ne la reçoit pas');
        self::assertSame([$this->pair($this->sm1, $this->sm2)], $this->pairsOf($easter), 'Pâques ne la reçoit pas');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->seedDeletionClub('passerelles-de-periode');
        $this->seasonPlanId = SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $this->sm1 = $this->deletionTeam('SM1');
        $this->sm2 = $this->deletionTeam('SM2');
        $this->u15 = $this->deletionTeam('U15');

        $this->send('POST', '/api/team_links', ['teamAId' => $this->sm1->getId(), 'teamBId' => $this->sm2->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $this->seasonPlanId]);
        self::assertSame(201, $this->httpStatus(), 'décor : la passerelle se saisit au planning de saison — ' . $this->client->getResponse()->getContent());
        $id = $this->responseJson()['id'] ?? null;
        self::assertIsString($id);
        $this->linkId = $id;
    }

    /** Des vacances à venir de la saison du décor (`$monthDay` = « -MM-JJ » de l'année suivant son début), nées par le geste du serveur. */
    private function holidayPlan(string $title, string $monthDay): string
    {
        $this->scopeGucToClub($this->club->getId());
        $start = new DateTimeImmutable(((int) $this->season->getStartDate()->format('Y') + 1) . $monthDay);
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle($title)
            ->setStartDate($start)->setEndDate($start->modify('+6 days'));
        $this->em()->persist($entry);
        $this->em()->flush();
        $planId = self::getContainer()->get(SchedulePlanProvisioner::class)->provisionPeriodPlan($entry->getId());
        self::assertIsString($planId);
        $this->em()->flush();

        return $planId;
    }

    /**
     * Les passerelles d'un plan, lues par la route que lit la fenêtre « Liens », en couples d'équipes triés.
     *
     * @return list<string>
     */
    private function pairsOf(string $planId): array
    {
        $this->client->request('GET', '/api/team_links?schedulePlanId=' . $planId, [], [], $this->deletionHeaders(null, null));
        self::assertSame(200, $this->httpStatus(), 'les passerelles du plan se lisent');
        $json = $this->responseJson();
        $rows = \is_array($json['member'] ?? null) ? $json['member'] : $json;
        $pairs = [];
        foreach ($rows as $row) {
            if (\is_array($row) && \is_string($row['teamAId'] ?? null) && \is_string($row['teamBId'] ?? null)) {
                $ids = [$row['teamAId'], $row['teamBId']];
                sort($ids);
                $pairs[] = implode('↔', $ids);
            }
        }
        sort($pairs);

        return $pairs;
    }

    /** L'identifiant, servi par la route, de la passerelle d'un couple dans un plan. */
    private function linkIdIn(string $planId, Team $a, Team $b): string
    {
        $this->client->request('GET', '/api/team_links?schedulePlanId=' . $planId, [], [], $this->deletionHeaders(null, null));
        $json = $this->responseJson();
        $rows = \is_array($json['member'] ?? null) ? $json['member'] : $json;
        foreach ($rows as $row) {
            if (\is_array($row) && \is_string($row['id'] ?? null) && $this->pair($a, $b) === $this->pairOfRow($row)) {
                return $row['id'];
            }
        }
        self::fail(\sprintf('aucune passerelle %s dans le plan %s (HTTP %d)', $this->pair($a, $b), $planId, $this->httpStatus()));
    }

    /** @param array<mixed> $row */
    private function pairOfRow(array $row): string
    {
        $ids = [(string) ($row['teamAId'] ?? ''), (string) ($row['teamBId'] ?? '')];
        sort($ids);

        return implode('↔', $ids);
    }

    private function pair(Team $a, Team $b): string
    {
        $ids = [$a->getId(), $b->getId()];
        sort($ids);

        return implode('↔', $ids);
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $method, string $url, ?array $body = null): void
    {
        $this->client->request($method, $url, [], [], $this->deletionHeaders(null, null), null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }
}
