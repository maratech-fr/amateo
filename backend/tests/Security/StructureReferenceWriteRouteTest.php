<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\SeasonPlanOf;
use App\Tests\StrongDeletionDecorTrait;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Test d'abus, axe *tenant isolation* (lot conception 6, PR 3) : une route d'écriture qui reçoit l'identifiant d'une
 * équipe, d'un gymnase ou d'un coach inconnu — ou celui d'un autre club — répond proprement (4xx), jamais 500, et
 * n'écrit rien. Depuis les clés composées, la base refuse cette ligne ; la route doit le dire avant elle, sans laisser
 * remonter la violation de clé.
 *
 * Une route par colonne exposée à l'écriture : réservation (équipe, gymnase), coach d'équipe (coach), créneau, occupation
 * et fenêtre de match (gymnase), passerelle, groupe mutualisé et habitude de match (équipe). Pour chaque route : un
 * identifiant inconnu et l'objet d'un autre club donnent le même statut (on ne distingue pas « n'existe pas » de
 * « n'est pas à vous »), différent de 500 ; le nombre de lignes de la table ne bouge pas.
 *
 * Jumeau cité : {@see StructureReferenceTenantIsolationTest} (la base refuse, en SQL brut) — ici la réponse de l'API.
 *
 * Bloquant (step `Blocking suite` de `ci.yml`, `docs/testing/blocking-tests.md`).
 */
#[Group('phase1')]
#[Group('integration')]
final class StructureReferenceWriteRouteTest extends WebTestCase
{
    use StrongDeletionDecorTrait;

    private const string UNKNOWN = '00000000-0000-4000-8000-0000000000fe';

    private KernelBrowser $client;

    /** Le planning de saison du club qui écrit, lu une fois : un refus peut fermer l'unité de travail. */
    private string $writerPlan = '';

    /** @return iterable<string, array{0: string, 1: string, 2: string}> route, table, objet désigné */
    public static function routes(): iterable
    {
        yield 'réservation → équipe' => ['/api/reservations', 'reservation', 'team'];
        yield 'réservation → gymnase' => ['/api/reservations', 'reservation', 'venue'];
        yield 'coach d\'équipe → coach' => ['/api/team_coaches', 'team_coach', 'coach'];
        yield 'coach d\'équipe → équipe' => ['/api/team_coaches', 'team_coach', 'team'];
        yield 'créneau → gymnase' => ['/api/venue_training_slots', 'venue_training_slot', 'venue'];
        yield 'occupation → gymnase' => ['/api/venue_occupancies', 'venue_occupancy', 'venue'];
        yield 'fenêtre de match → gymnase' => ['/api/venue_match_windows', 'venue_match_window', 'venue'];
        yield 'passerelle → équipe' => ['/api/team_links', 'team_link', 'team'];
        yield 'groupe mutualisé → équipe' => ['/api/shared_training_blocks', 'shared_training_block_team', 'team'];
        yield 'habitude de match → équipe' => ['/api/team_match_habits', 'team_match_habit', 'team'];
    }

    #[DataProvider('routes')]
    public function testAnUnknownOrForeignReferenceIsRefusedCleanlyAndWritesNothing(string $route, string $table, string $kind): void
    {
        $this->seedDeletionClub('club-cible');
        $foreign = ['team' => $this->deletionTeam('SM1')->getId(), 'venue' => $this->deletionVenue('Gymnase Nord')->getId(), 'coach' => $this->deletionCoach('Camille')->getId()][$kind];

        $this->seedDeletionClub('club-ecrivain');
        // Lot 6, PR 8c : le planning visé se nomme, planning de saison compris.
        $this->writerPlan = SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $own = ['team' => $this->deletionTeam('U15M1')->getId(), 'team2' => $this->deletionTeam('U17M1')->getId(), 'venue' => $this->deletionVenue('Gymnase Sud')->getId(), 'coach' => $this->deletionCoach('Dominique')->getId()];

        $this->client->request('POST', $route, [], [], $this->deletionHeaders(null, null), json_encode($this->body($route, $own), \JSON_THROW_ON_ERROR));
        self::assertLessThan(300, $this->client->getResponse()->getStatusCode(), 'témoin : la même écriture vers les objets du club passe : ' . $this->client->getResponse()->getContent());
        $before = $this->rowsOf($table);

        $statuses = [];
        foreach (['inconnu' => self::UNKNOWN, 'd\'un autre club' => $foreign] as $label => $target) {
            $designated = $own;
            $designated[$kind] = $target;
            $this->client->request('POST', $route, [], [], $this->deletionHeaders(null, null), json_encode($this->body($route, $designated), \JSON_THROW_ON_ERROR));
            $status = $this->client->getResponse()->getStatusCode();
            self::assertNotSame(500, $status, \sprintf('%s %s : un objet %s ne fait jamais une erreur serveur : %s', $route, $kind, $label, $this->client->getResponse()->getContent()));
            self::assertGreaterThanOrEqual(400, $status, \sprintf('%s %s : un objet %s est refusé', $route, $kind, $label));
            $statuses[$label] = $status;
        }
        self::assertSame($statuses['inconnu'], $statuses['d\'un autre club'], 'l\'objet d\'un autre club répond comme un objet inconnu');
        self::assertSame($before, $this->rowsOf($table), 'rien n\'est écrit');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    /**
     * @param array<string, string> $ids
     *
     * @return array<string, mixed>
     */
    private function body(string $route, array $ids): array
    {
        $plan = $this->writerPlan;

        return match ($route) {
            '/api/reservations' => ['teamId' => $ids['team'], 'venueId' => $ids['venue'], 'dayOfWeek' => 2, 'startTime' => '20:30', 'durationMinutes' => 120, 'schedulePlanId' => $plan],
            '/api/team_coaches' => ['teamId' => $ids['team'], 'coachId' => $ids['coach'], 'role' => 'MAIN'],
            '/api/venue_training_slots' => ['venueId' => $ids['venue'], 'dayOfWeek' => 1, 'startTime' => '18:00', 'durationMinutes' => 90, 'capacity' => 1, 'schedulePlanId' => $plan],
            '/api/venue_occupancies' => ['venueId' => $ids['venue'], 'dayOfWeek' => 4, 'startTime' => '08:00', 'durationMinutes' => 90, 'label' => 'École', 'schedulePlanId' => $plan],
            '/api/venue_match_windows' => ['venueId' => $ids['venue'], 'dayOfWeek' => 6, 'startTime' => '14:00', 'endTime' => '22:00'],
            '/api/team_links' => ['teamAId' => $ids['team'], 'teamBId' => $ids['team2'], 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $plan],
            '/api/shared_training_blocks' => ['schedulePlanId' => $plan, 'teamIds' => [$ids['team'], $ids['team2']], 'commonSessions' => 1],
            '/api/team_match_habits' => ['teamId' => $ids['team'], 'dayOfWeek' => 6, 'kickoffTime' => '15:30'],
            default => throw new LogicException($route),
        };
    }

    private function rowsOf(string $table): int
    {
        $this->scopeGucToClub($this->club->getId());

        return (int) $this->em()->getConnection()->fetchOne(\sprintf('SELECT COUNT(*) FROM %s', $table));
    }
}
