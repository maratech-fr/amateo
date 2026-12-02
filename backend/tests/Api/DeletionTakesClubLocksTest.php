<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Coach;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Service\ClubGenerationLock;
use App\Service\MatchPlacementLock;
use App\Tests\SeasonPlanOf;
use App\Tests\StrongDeletionDecorTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use PHPUnit\Framework\Attributes\Group;
use Redis;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 6, PR 2, ligne 7 du plan ; détail tranché 4) : toute suppression d'une équipe, d'un gymnase ou d'un coach,
 * forte ou non, prend le verrou de génération puis celui de placement du club, les tient pendant la cascade et les rend
 * après, succès comme échec. Une génération ou un placement en cours la refuse (409 `generation_in_progress`, rien
 * n'est écrit, le verrou de l'autre reste à lui) ; pendant qu'elle les tient, une génération lancée ne prend pas le sien.
 *
 * Le témoin est un coach dont rien ne dépend (suppression simple, sans jeton) : les verrous ne dépendent pas de la
 * force. Ce qui se passe PENDANT la cascade est observé à l'effacement de la ligne (`preRemove` Doctrine), première requête
 * du client, donc sur le conteneur où l'écouteur est posé. Les clés Redis posées sont retirées une par une en fin de test
 * — jamais FLUSHALL. Patron du verrou tenu : `Structure/PersonEraser::erase`.
 */
#[Group('integration')]
final class DeletionTakesClubLocksTest extends WebTestCase
{
    use StrongDeletionDecorTrait;

    private KernelBrowser $client;

    /** Une génération du club tient son verrou : la suppression est refusée, rien n'est écrit, le verrou reste au générateur. */
    public function testADeletionIsRefusedWhileAGenerationHoldsTheClubLock(): void
    {
        $coach = $this->deletionCoach('Lou');
        $held = self::getContainer()->get(ClubGenerationLock::class)->acquire($this->club->getId(), 60);
        self::assertIsString($held, 'décor : le verrou de génération du club est libre');

        self::assertSame(409, $this->deleteObject('coaches', $coach->getId()), 'une génération en cours refuse la suppression');
        self::assertSame('generation_in_progress', $this->responseJson()['code'] ?? null);
        self::assertTrue($this->rowExists('coach', $coach->getId()), 'rien n\'est écrit');
        self::assertSame($held, $this->redis()->get('schedule_generation:club:' . $this->club->getId()), 'le verrou reste à la génération qui le tient');
    }

    /** Un placement de matchs du club tient son verrou : même refus. */
    public function testADeletionIsRefusedWhileAMatchPlacementHoldsTheClubLock(): void
    {
        $coach = $this->deletionCoach('Lou');
        $held = self::getContainer()->get(MatchPlacementLock::class)->acquire($this->club->getId(), 60);
        self::assertIsString($held, 'décor : le verrou de placement du club est libre');

        self::assertSame(409, $this->deleteObject('coaches', $coach->getId()), 'un placement en cours refuse la suppression');
        self::assertSame('generation_in_progress', $this->responseJson()['code'] ?? null);
        self::assertTrue($this->rowExists('coach', $coach->getId()), 'rien n\'est écrit');
        self::assertSame($held, $this->redis()->get('match_placement:club:' . $this->club->getId()), 'le verrou reste au placement qui le tient');
        self::assertFalse((bool) $this->redis()->exists('schedule_generation:club:' . $this->club->getId()), 'et la suppression refusée ne garde pas celui de génération');
    }

    /**
     * Lot 6, Restes A3b (A3-6) : un créneau de gymnase ne se supprime pas non plus pendant une génération du club — la
     * séance qu'il porte pourrait partir sous le moteur. Créneau libre (suppression simple) : le refus ne dépend pas de
     * la force.
     */
    public function testASlotDeletionIsRefusedWhileAGenerationHoldsTheClubLock(): void
    {
        $slot = $this->slotAt($this->deletionVenue('Nord'));
        $held = self::getContainer()->get(ClubGenerationLock::class)->acquire($this->club->getId(), 60);
        self::assertIsString($held, 'décor : le verrou de génération du club est libre');

        self::assertSame(409, $this->deleteObject('venue_training_slots', $slot->getId()), 'une génération en cours refuse la suppression du créneau');
        self::assertSame('generation_in_progress', $this->responseJson()['code'] ?? null);
        self::assertTrue($this->rowExists('venue_training_slot', $slot->getId()), 'le créneau est toujours là');
        self::assertSame($held, $this->redis()->get('schedule_generation:club:' . $this->club->getId()), 'le verrou reste à la génération qui le tient');
    }

    /** Pendant la cascade, les deux verrous sont tenus : une génération lancée à cet instant ne prend pas le sien. */
    public function testWhileADeletionRunsAGenerationOfTheClubIsRefused(): void
    {
        $coach = $this->deletionCoach('Lou');
        $clubId = $this->club->getId();
        $seen = [];
        $this->onRemovalOf($coach, static function () use ($clubId, &$seen): void {
            $container = self::getContainer();
            $seen['generation'] = $container->get(ClubGenerationLock::class)->acquire($clubId, 5);
            $seen['placement'] = $container->get(MatchPlacementLock::class)->isHeld($clubId);
        });

        self::assertSame(204, $this->deleteObject('coaches', $coach->getId()));
        self::assertArrayHasKey('generation', $seen, 'témoin : l\'écouteur a vu l\'effacement du coach');
        self::assertNull($seen['generation'], 'pendant la suppression, une génération du club ne prend pas son verrou');
        self::assertTrue($seen['placement'], 'pendant la suppression, le verrou de placement du club est tenu');
    }

    /** Après une suppression réussie, les deux verrous sont rendus. */
    public function testBothLocksAreReleasedAfterASuccessfulDeletion(): void
    {
        $coach = $this->deletionCoach('Lou');

        self::assertSame(204, $this->deleteObject('coaches', $coach->getId()));
        $this->assertLocksFree();
    }

    /** Une suppression qui échoue en pleine cascade rend aussi les deux verrous. */
    public function testBothLocksAreReleasedAfterAFailedDeletion(): void
    {
        $coach = $this->deletionCoach('Lou');
        $clubId = $this->club->getId();
        $held = false;
        $this->onRemovalOf($coach, static function () use ($clubId, &$held): never {
            $held = self::getContainer()->get(MatchPlacementLock::class)->isHeld($clubId);

            throw new RuntimeException('échec forcé pendant la cascade');
        });

        $this->client->catchExceptions(true);
        self::assertSame(500, $this->deleteObject('coaches', $coach->getId()), 'témoin : la suppression a échoué en pleine cascade');
        self::assertTrue($held, 'quand l\'échec tombe en pleine cascade, la suppression tient le verrou de placement du club');
        $this->assertLocksFree();
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->seedDeletionClub('verrous-suppression');
    }

    protected function tearDown(): void
    {
        if (isset($this->club)) {
            $redis = $this->redis();
            // DEL ciblé des seules clés du club du décor — jamais FLUSHALL.
            $redis->del('schedule_generation:club:' . $this->club->getId());
            $redis->del('match_placement:club:' . $this->club->getId());
        }
        parent::tearDown();
    }

    /** Un créneau libre du gymnase, mardi 18:00, dans la grille du planning de saison. */
    private function slotAt(Venue $venue): VenueTrainingSlot
    {
        $this->scopeGucToClub($this->club->getId());
        $slot = (new VenueTrainingSlot)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))->setVenueId($venue->getId())
            ->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)->setCapacity(1);
        $this->em()->persist($slot);
        $this->em()->flush();

        return $slot;
    }

    /** Appelle `$probe` au moment où la ligne du coach est effacée, dans la requête de suppression. */
    private function onRemovalOf(Coach $coach, callable $probe): void
    {
        $listener = new class($coach->getId(), $probe) {
            /** @param callable(): void $probe */
            public function __construct(private readonly string $coachId, private $probe) {}

            /** @param LifecycleEventArgs<EntityManagerInterface> $args */
            public function preRemove(LifecycleEventArgs $args): void
            {
                $entity = $args->getObject();
                if ($entity instanceof Coach && $entity->getId() === $this->coachId) {
                    ($this->probe)();
                }
            }
        };
        $this->em()->getEventManager()->addEventListener([Events::preRemove], $listener);
    }

    private function assertLocksFree(): void
    {
        $clubId = $this->club->getId();
        self::assertFalse((bool) $this->redis()->exists('schedule_generation:club:' . $clubId), 'le verrou de génération est rendu');
        self::assertFalse((bool) $this->redis()->exists('match_placement:club:' . $clubId), 'le verrou de placement est rendu');
    }

    /** Lecture DIRECTE de Redis : la sonde ne dépend pas du code des verrous qu'elle surveille. */
    private function redis(): Redis
    {
        $parts = parse_url((string) ($_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? 'redis://redis:6379/0'));
        \assert(\is_array($parts) && isset($parts['host']));
        $redis = new Redis;
        $redis->connect($parts['host'], (int) ($parts['port'] ?? 6379));
        if (isset($parts['pass'])) {
            $redis->auth($parts['pass']);
        }
        $database = ltrim((string) ($parts['path'] ?? ''), '/');
        if (ctype_digit($database)) {
            $redis->select((int) $database);
        }

        return $redis;
    }
}
