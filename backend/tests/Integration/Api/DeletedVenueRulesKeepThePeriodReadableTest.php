<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\CalendarEntry;
use App\Entity\Constraint;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Service\SchedulePlanProvisioner;
use App\Tests\ConfirmsStrongDeletionTrait;
use App\Tests\LoadsVersionDecorTrait;
use App\Tests\SeasonPlanOf;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (chantier « bulle », PR 2, ADR-0008 décision 4) : supprimer un gymnase emporte les règles qui le nomment et
 * leurs lignes de période, et la période déjà née reste lisible. Le planning de saison en vigueur porte encore ces
 * règles dans sa copie ; la lecture des règles de la période (le contrôle « Valider les contraintes » de son Wizard)
 * les écarte au lieu de lever.
 *
 * Décor : `LoadsVersionDecorTrait` — le planning de saison validé, avec sa copie ; deux règles qui nomment le Gymnase Nord
 * (l'une par sa portée, l'autre par son réglage « gymnase imposé ») ; des vacances nées ensuite, qui reçoivent leurs lignes ;
 * puis la suppression du gymnase par l'API. Les règles et les lignes qui partent avec lui :
 * `Integration/Service/DeletionImpactParityTest::testDeletingAVenueAnnouncesAndDeletesTheConstraintsThatNameIt`.
 */
#[Group('integration')]
final class DeletedVenueRulesKeepThePeriodReadableTest extends WebTestCase
{
    use ConfirmsStrongDeletionTrait;
    use LoadsVersionDecorTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    public function testThePeriodStillValidatesItsRulesAfterTheVenueTheyNamedIsDeleted(): void
    {
        $team = $this->loadTeam('SM1');
        $venue = $this->loadVenue('Gymnase Nord');
        $this->scopeGucToClub($this->clubId);
        $named = [
            (new Constraint)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->seasonId))->setName('Nord · pas avant 18:00')
                ->setScope(ConstraintScope::FACILITY)->setScopeTargetId($venue->getId())->setFamily(ConstraintFamily::TIME)
                ->setRuleType(RuleIntensity::PREFERRED)->setConfig(['minStartTime' => '18:00'])->setIsActive(true),
            (new Constraint)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->seasonId))->setName('SM1 · au Gymnase Nord')
                ->setScope(ConstraintScope::TEAM)->setScopeTargetId($team->getId())->setFamily(ConstraintFamily::FACILITY)
                ->setRuleType(RuleIntensity::HARD)->setConfig(['forcedVenueId' => $venue->getId()])->setIsActive(true),
        ];
        foreach ($named as $rule) {
            $this->em->persist($rule);
        }
        $this->em->flush();
        $inForce = $this->loadVersionOf($this->soclePlanId);
        $this->scopeGucToClub($this->clubId);
        self::assertTrue(self::getContainer()->get(SchedulePlanProvisioner::class)->choose($inForce), 'témoin : le planning de saison est en vigueur, ses deux règles dans sa copie');
        $this->makeLoaded($inForce);
        $entry = $this->holiday('Vacances de février', '2027-02-13', '2027-02-28');
        $this->assertValidateAnswers200($entry, 'témoin : avant la suppression, la période valide ses règles');

        $this->call('DELETE', '/api/venues/' . $venue->getId() . $this->confirmQueryFor($this->client, 'venues', $venue->getId(), ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken]));
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame(0, (int) $this->loadScalar('SELECT COUNT(*) FROM "constraint" WHERE id IN (?, ?)', [$named[0]->getId(), $named[1]->getId()]), 'témoin : les deux règles qui nommaient le gymnase sont parties');

        $this->assertValidateAnswers200($entry, 'après la suppression, la période valide encore ses règles, sans lever');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seedLoadClub('regle-emportee');
    }

    private function holiday(string $title, string $start, string $end): string
    {
        $this->scopeGucToClub($this->clubId);
        $entry = (new CalendarEntry)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setKind(CalendarEntryKind::PERIOD)
            ->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle($title)
            ->setStartDate(new DateTimeImmutable($start))->setEndDate(new DateTimeImmutable($end));
        $this->em->persist($entry);
        $this->em->flush();
        self::assertIsString(self::getContainer()->get(SchedulePlanProvisioner::class)->provisionPeriodPlan($entry->getId()), 'décor : la période porte son plan');
        $this->em->flush();

        return $entry->getId();
    }

    private function assertValidateAnswers200(string $entryId, string $what): void
    {
        $this->call('POST', '/api/constraints/validate', ['calendarEntryId' => $entryId]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $what . ' — ' . mb_substr((string) $this->client->getResponse()->getContent(), 0, 400));
    }

    /** @param array<string, mixed> $body */
    private function call(string $method, string $url, array $body = []): void
    {
        $this->client->request($method, $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], 'GET' === $method ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR));
    }
}
