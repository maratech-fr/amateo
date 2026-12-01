<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Schedule;
use App\Entity\Season;
use App\Enum\CalendarEntryPeriodType;
use App\Service\SchedulePlanProvisioner;
use App\Tests\PeriodPlanAutoValidationDecorTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * NR (axe « cycle de vie du planning », lot 6, PR 9) — « Rouvrir » n'existe plus : une période dont le planning est
 * validé se supprime AVEC ANNONCE. `GET /api/calendar_entries/{id}/deletion-impact` dit que le planning validé sera
 * effacé et sert un jeton ; `DELETE` sans ce jeton (ou avec celui d'une autre période) répond 409 `impact_to_confirm`
 * et n'efface rien ; avec lui, la période, son plan et toutes ses versions partent — le planning de la saison reste.
 * Une période non validée se supprime comme avant, sans jeton. La période d'un autre club répond le même 404 qu'une
 * période inconnue, à l'annonce comme à la suppression.
 *
 * Patron de la suppression forte (lot 6, PR 2) : `Api/StrongDeletionTest`, `Security/StrongDeletionAbuseTest`. Le
 * Membre (403, jeton en main ou non) : `Security/MemberWriteSweepTest` (`DELETE /api/calendar_entries/{id}`).
 * Gate : step `Blocking suite` de `ci.yml` + `docs/testing/blocking-tests.md`.
 */
#[Group('phase1')]
#[Group('integration')]
final class ValidatedPeriodDeletionTest extends WebTestCase
{
    use PeriodPlanAutoValidationDecorTrait;

    private const string LINE_KEY = 'validated_period_plan';

    private const string UNKNOWN_ENTRY = '00000000-0000-4000-8000-0000000000ee';

    private KernelBrowser $client;

    /** Sans jeton, la période validée n'est pas supprimée : 409 `impact_to_confirm` avec l'annonce, rien n'est effacé. */
    public function testAValidatedPeriodIsNotDeletedWithoutConfirmation(): void
    {
        ['club' => $club, 'seasons' => [$season], 'manager' => $manager] = $this->seedDecorClub('SUPPV1');
        ['entryId' => $entryId, 'planId' => $planId] = $this->seedDecorPeriod($season, '2027-02-08', '2027-02-14');
        $validated = $this->validatedVersion($season, $entryId);

        self::assertSame(409, $this->deleteEntry($this->decorToken($manager), $entryId));
        $body = $this->responseJson();
        self::assertSame('impact_to_confirm', $body['code'] ?? null, 'le refus demande confirmation');
        self::assertIsArray($body['impact'] ?? null, 'le refus porte l\'annonce');

        self::assertTrue($this->rowExists($club->getId(), 'calendar_entry', $entryId), 'la période reste');
        self::assertTrue($this->rowExists($club->getId(), 'schedule_plan', $planId), 'son plan reste');
        self::assertSame($validated, $this->decorChosenOf($club->getId(), $planId), 'sa version validée reste en vigueur');
    }

    /** L'annonce d'une période validée dit que son planning validé sera effacé et sert le jeton qui le confirme. */
    public function testTheAnnouncementSaysTheValidatedPlanningWillBeErased(): void
    {
        ['seasons' => [$season], 'manager' => $manager] = $this->seedDecorClub('SUPPV2');
        ['entryId' => $entryId] = $this->seedDecorPeriod($season, '2027-02-08', '2027-02-14');
        $this->validatedVersion($season, $entryId);

        $impact = $this->impactOf($this->decorToken($manager), $entryId);

        self::assertTrue($impact['strong'] ?? null, 'la suppression est forte');
        self::assertSame(1, $this->lineCount($impact, self::LINE_KEY), 'une ligne annonce le planning validé effacé');
        self::assertIsString($impact['confirmToken'] ?? null);
        self::assertNotSame('', $impact['confirmToken'], 'l\'annonce sert un jeton');
    }

    /**
     * Avec le jeton : la période, son plan et TOUTES ses versions (la validée et les autres) partent ; le planning de
     * la saison — sa version en vigueur — n'est pas touché.
     */
    public function testWithTheTokenThePeriodItsPlanAndAllItsVersionsAreErased(): void
    {
        ['club' => $club, 'seasons' => [$season], 'manager' => $manager] = $this->seedDecorClub('SUPPV3');
        $seasonVersion = $this->settleSeasonPlan($season)->getId();
        ['entryId' => $entryId, 'planId' => $planId] = $this->seedDecorPeriod($season, '2027-02-08', '2027-02-14');
        $validated = $this->validatedVersion($season, $entryId);
        $draft = $this->seedDecorVersion($season, $entryId);
        $token = $this->decorToken($manager);

        self::assertSame(204, $this->deleteEntry($token, $entryId, $this->confirmTokenOf($token, $entryId)), $this->shortBody());

        self::assertFalse($this->rowExists($club->getId(), 'calendar_entry', $entryId), 'la période part');
        self::assertFalse($this->rowExists($club->getId(), 'schedule_plan', $planId), 'son plan part');
        self::assertFalse($this->decorVersionExists($club->getId(), $validated), 'sa version validée part');
        self::assertFalse($this->decorVersionExists($club->getId(), $draft), 'son autre version aussi');
        self::assertTrue($this->decorVersionExists($club->getId(), $seasonVersion), 'la version en vigueur de la saison reste');
        self::assertSame($seasonVersion, $this->decorChosenOf($club->getId(), $this->seasonPlanId($season)), 'le planning de la saison reste en vigueur');
    }

    /**
     * Une fermeture découpée en semaines dont UNE semaine est validée : la mère ne se supprime pas sans jeton (sa
     * semaine validée resterait sinon effacée sans annonce) ; avec le jeton de la mère, mère et semaines partent.
     */
    public function testASplitPeriodWithAValidatedWeekNeedsTheMothersToken(): void
    {
        ['club' => $club, 'seasons' => [$season], 'manager' => $manager] = $this->seedDecorClub('SUPPV4');
        ['entryId' => $mother] = $this->seedDecorPeriod($season, '2027-02-01', '2027-02-14', CalendarEntryPeriodType::CLOSURE, title: 'Gymnase fermé');
        ['entryId' => $week1, 'planId' => $week1Plan] = $this->seedDecorPeriod($season, '2027-02-01', '2027-02-07', CalendarEntryPeriodType::CLOSURE, parentEntryId: $mother, title: 'Semaine 1');
        $validatedWeek = $this->validatedVersion($season, $week1);
        ['entryId' => $week2] = $this->seedDecorPeriod($season, '2027-02-08', '2027-02-14', CalendarEntryPeriodType::CLOSURE, parentEntryId: $mother, title: 'Semaine 2');
        $token = $this->decorToken($manager);

        self::assertSame(409, $this->deleteEntry($token, $mother));
        self::assertSame('impact_to_confirm', $this->responseJson()['code'] ?? null);
        self::assertTrue($this->rowExists($club->getId(), 'calendar_entry', $week1), 'la semaine validée reste');
        self::assertSame($validatedWeek, $this->decorChosenOf($club->getId(), $week1Plan), 'et reste en vigueur');
        self::assertTrue($this->rowExists($club->getId(), 'calendar_entry', $week2), 'l\'autre semaine aussi');

        self::assertSame(204, $this->deleteEntry($token, $mother, $this->confirmTokenOf($token, $mother)), $this->shortBody());
        self::assertFalse($this->rowExists($club->getId(), 'calendar_entry', $mother), 'la mère part');
        self::assertFalse($this->rowExists($club->getId(), 'calendar_entry', $week1), 'sa semaine validée part');
        self::assertFalse($this->decorVersionExists($club->getId(), $validatedWeek), 'avec sa version validée');
        self::assertFalse($this->rowExists($club->getId(), 'calendar_entry', $week2), 'son autre semaine aussi');
    }

    /**
     * Lot 6, PR 9 (revue de sécurité, F1) : le jeton engage les plannings validés annoncés, pas leur nombre — lu quand la
     * semaine 1 de la fermeture était validée, il ne supprime pas la mère une fois la semaine 1 libérée et la semaine 2
     * validée à sa place (même compte, « 1 planning validé effacé ») : 409 `impact_to_confirm`, rien n'est effacé.
     * Jumeau du F2 de 8d : `Api/PlanLinesApiTest::testAnUncheckTokenDoesNotConfirmAnotherReservationOfTheSameCount`.
     */
    public function testAMothersTokenDoesNotConfirmAnotherValidatedWeekOfTheSameCount(): void
    {
        ['club' => $club, 'seasons' => [$season], 'manager' => $manager] = $this->seedDecorClub('SUPPV7');
        ['entryId' => $mother] = $this->seedDecorPeriod($season, '2027-02-01', '2027-02-14', CalendarEntryPeriodType::CLOSURE, title: 'Gymnase fermé');
        ['entryId' => $week1, 'planId' => $week1Plan] = $this->seedDecorPeriod($season, '2027-02-01', '2027-02-07', CalendarEntryPeriodType::CLOSURE, parentEntryId: $mother, title: 'Semaine 1');
        $this->validatedVersion($season, $week1);
        ['entryId' => $week2, 'planId' => $week2Plan] = $this->seedDecorPeriod($season, '2027-02-08', '2027-02-14', CalendarEntryPeriodType::CLOSURE, parentEntryId: $mother, title: 'Semaine 2');
        $token = $this->decorToken($manager);
        $stale = $this->confirmTokenOf($token, $mother);

        $this->scopeGucToClub($club->getId());
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->executeStatement('UPDATE schedule_plan SET chosen_schedule_id = NULL WHERE id = :id', ['id' => $week1Plan]);
        self::assertNull($this->decorChosenOf($club->getId(), $week1Plan), 'décor : la semaine 1 est libérée');
        $validatedWeek2 = $this->validatedVersion($season, $week2);
        self::assertSame(1, $this->lineCount($this->impactOf($token, $mother), self::LINE_KEY), 'décor : l\'annonce dit toujours 1 planning validé effacé');

        self::assertSame(409, $this->deleteEntry($token, $mother, $stale), 'un jeton lu pour une autre semaine validée ne supprime pas — ' . $this->shortBody());
        self::assertSame('impact_to_confirm', $this->responseJson()['code'] ?? null, 'même refus qu\'un jeton périmé');
        self::assertTrue($this->rowExists($club->getId(), 'calendar_entry', $mother), 'la mère reste');
        self::assertTrue($this->rowExists($club->getId(), 'calendar_entry', $week1), 'la semaine 1 reste');
        self::assertTrue($this->rowExists($club->getId(), 'calendar_entry', $week2), 'la semaine 2 reste');
        self::assertSame($validatedWeek2, $this->decorChosenOf($club->getId(), $week2Plan), 'la semaine 2, jamais annoncée, reste en vigueur');
    }

    /**
     * Le jeton d'une autre période ne confirme rien, même quand les deux annonces sont identiques ligne pour ligne (une
     * version validée chacune) — le cas qui fait rougir une empreinte qui oublie la période.
     */
    public function testATokenOfAnotherPeriodDoesNotConfirm(): void
    {
        ['club' => $club, 'seasons' => [$season], 'manager' => $manager] = $this->seedDecorClub('SUPPV5');
        ['entryId' => $christmas, 'planId' => $christmasPlan] = $this->seedDecorPeriod($season, '2027-02-08', '2027-02-14', title: 'Vacances d\'hiver');
        $validated = $this->validatedVersion($season, $christmas);
        ['entryId' => $easter] = $this->seedDecorPeriod($season, '2027-04-12', '2027-04-18', title: 'Vacances de printemps');
        $this->validatedVersion($season, $easter);
        $token = $this->decorToken($manager);

        self::assertSame(409, $this->deleteEntry($token, $christmas, $this->confirmTokenOf($token, $easter)), 'le jeton d\'une autre période ne confirme pas');
        self::assertSame('impact_to_confirm', $this->responseJson()['code'] ?? null);
        self::assertTrue($this->rowExists($club->getId(), 'calendar_entry', $christmas), 'la période reste');
        self::assertSame($validated, $this->decorChosenOf($club->getId(), $christmasPlan), 'et reste en vigueur');
        self::assertTrue($this->rowExists($club->getId(), 'calendar_entry', $easter), 'l\'autre aussi');
    }

    /** La période validée d'un autre club : même 404 qu'une période inconnue, à l'annonce et à la suppression ; rien n'est écrit chez lui. */
    public function testAnotherClubsPeriodAnswersTheSame404AsAnUnknownOne(): void
    {
        ['club' => $theirClub, 'seasons' => [$theirSeason], 'manager' => $theirManager] = $this->seedDecorClub('SUPPVB');
        ['entryId' => $theirEntry, 'planId' => $theirPlan] = $this->seedDecorPeriod($theirSeason, '2027-02-08', '2027-02-14');
        $theirVersion = $this->validatedVersion($theirSeason, $theirEntry);
        $theirToken = $this->confirmTokenOf($this->decorToken($theirManager), $theirEntry);
        ['manager' => $attacker] = $this->seedDecorClub('SUPPVA');
        $token = $this->decorToken($attacker);

        foreach (['GET' => '/deletion-impact', 'DELETE' => '?confirm=' . rawurlencode($theirToken)] as $method => $suffix) {
            $this->client->request($method, '/api/calendar_entries/' . $theirEntry . $suffix, [], [], $this->headers($token));
            $foreign = $this->answerWithoutTrace();
            $this->client->request($method, '/api/calendar_entries/' . self::UNKNOWN_ENTRY . $suffix, [], [], $this->headers($token));
            $missing = $this->answerWithoutTrace();
            self::assertSame(404, $foreign[0], $method . ' : la période d\'un autre club est introuvable');
            self::assertSame($missing, $foreign, $method . ' : même statut, même corps qu\'une période inconnue');
        }

        self::assertTrue($this->rowExists($theirClub->getId(), 'calendar_entry', $theirEntry), 'la période de l\'autre club reste');
        self::assertSame($theirVersion, $this->decorChosenOf($theirClub->getId(), $theirPlan), 'et reste en vigueur');
    }

    /** Une période non validée (une version terminée, aucune en vigueur) se supprime comme avant : sans jeton, versions comprises. */
    public function testANonValidatedPeriodIsDeletedWithoutAToken(): void
    {
        ['club' => $club, 'seasons' => [$season], 'manager' => $manager] = $this->seedDecorClub('SUPPV6');
        ['entryId' => $entryId, 'planId' => $planId] = $this->seedDecorPeriod($season, '2027-02-08', '2027-02-14');
        $draft = $this->seedDecorVersion($season, $entryId);
        $token = $this->decorToken($manager);

        self::assertFalse($this->impactOf($token, $entryId)['strong'] ?? null, 'rien de validé : la suppression n\'est pas forte');
        self::assertSame(204, $this->deleteEntry($token, $entryId), $this->shortBody());
        self::assertFalse($this->rowExists($club->getId(), 'calendar_entry', $entryId), 'la période part');
        self::assertFalse($this->rowExists($club->getId(), 'schedule_plan', $planId), 'son plan part');
        self::assertFalse($this->decorVersionExists($club->getId(), $draft), 'sa version aussi');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    /** Une version terminée du plan de la période, validée (le plan la pointe) ; rend son id. */
    private function validatedVersion(Season $season, string $entryId): string
    {
        $id = $this->seedDecorVersion($season, $entryId);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->scopeGucToClub($season->getClubId());
        $schedule = $em->find(Schedule::class, $id);
        self::assertInstanceOf(Schedule::class, $schedule);
        self::assertTrue(self::getContainer()->get(SchedulePlanProvisioner::class)->choose($schedule), 'décor : la version doit être validée');
        $em->flush();

        return $id;
    }

    private function seasonPlanId(Season $season): string
    {
        $this->scopeGucToClub($season->getClubId());
        $id = self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT id FROM schedule_plan WHERE season_id = :season AND type = \'SEASON\'', ['season' => $season->getId()]);
        self::assertIsString($id, 'décor : la saison porte son plan');

        return $id;
    }

    /** @return array<string, string> */
    private function headers(string $jwt): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt];
    }

    /** @return array<string, mixed> */
    private function impactOf(string $jwt, string $entryId): array
    {
        $this->client->request('GET', '/api/calendar_entries/' . $entryId . '/deletion-impact', [], [], $this->headers($jwt));
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $this->shortBody());

        return $this->responseJson();
    }

    private function confirmTokenOf(string $jwt, string $entryId): string
    {
        $token = $this->impactOf($jwt, $entryId)['confirmToken'] ?? null;
        self::assertIsString($token, 'l\'annonce sert un jeton');

        return $token;
    }

    private function deleteEntry(string $jwt, string $entryId, ?string $confirm = null): int
    {
        $query = null === $confirm ? '' : '?confirm=' . rawurlencode($confirm);
        $this->client->request('DELETE', '/api/calendar_entries/' . $entryId . $query, [], [], $this->headers($jwt));

        return $this->client->getResponse()->getStatusCode();
    }

    /** @return array<string, mixed> */
    private function responseJson(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($body) ? $body : [];
    }

    /** Le statut et le début du corps de la dernière réponse — le message d'un échec, sans la page d'erreur entière. */
    private function shortBody(): string
    {
        $response = $this->client->getResponse();

        return $response->getStatusCode() . ' ' . mb_substr((string) $response->getContent(), 0, 300);
    }

    /** @param array<string, mixed> $impact */
    private function lineCount(array $impact, string $key): int
    {
        foreach (\is_array($impact['lines'] ?? null) ? $impact['lines'] : [] as $line) {
            if (\is_array($line) && $key === ($line['key'] ?? null)) {
                return (int) ($line['count'] ?? 0);
            }
        }

        return 0;
    }

    /**
     * Statut et corps de la dernière réponse, sans la pile d'appels que l'environnement de test ajoute aux erreurs (elle
     * cite la ligne du test, seule différence entre deux 404 identiques pour un client).
     *
     * @return array{0: int, 1: mixed}
     */
    private function answerWithoutTrace(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        if (\is_array($body)) {
            unset($body['trace']);
        }

        return [$this->client->getResponse()->getStatusCode(), $body];
    }

    private function rowExists(string $clubId, string $table, string $id): bool
    {
        $this->scopeGucToClub($clubId);

        return 1 === (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE id = :id', $table), ['id' => $id]);
    }
}
