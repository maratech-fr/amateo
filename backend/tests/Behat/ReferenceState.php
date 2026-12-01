<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use InvalidArgumentException;
use PDO;
use PDOException;
use Redis;
use RuntimeException;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;

/**
 * État de référence de Behat : copie, suppression et renommage de bases, en superutilisateur.
 *
 * Seules la base de Behat et ses quatre copies (`NAMES`) peuvent être visées : chaque DDL passe
 * par une des quatre fabriques, qui refusent tout autre nom. Gardé par `ReferenceStateGuardTest`.
 *
 * Les DDL passent par une connexion de maintenance (base `postgres`) ; avant chaque sauvegarde et
 * restauration, la garde relit en direct la base des deux connexions de l'application et vérifie
 * que la maintenance vise le même serveur, puis la file Messenger est attendue vide.
 */
final class ReferenceState
{
    public const array NAMES = [
        'amateo_behat',
        'amateo_behat_neuve',
        'amateo_behat_ref_sans_club',
        'amateo_behat_ref_nu',
        'amateo_behat_ref_valide',
    ];

    private const string BEHAT_DB = 'amateo_behat';

    private const string FRESH_DB = 'amateo_behat_neuve';

    /** Les quatre verrous Redis d'un club (`src/Service/*Lock.php`), suivis de l'identifiant du club. */
    private const array LOCK_PREFIXES = [
        'schedule_generation:club:',
        'conflict_mailing:club:',
        'match_placement:club:',
        'travel_compute:club:',
    ];

    /** Flux Messenger (`MESSENGER_TRANSPORT_DSN`), son groupe et sa file des messages retardés. */
    private const string STREAM = 'messages';

    private const string GROUP = 'symfony';

    private const string DELAYED = 'messages__queue';

    private static ?self $shared = null;

    private ?PDO $maintenance = null;

    private ?Redis $redis = null;

    /** Prochain identifiant de transaction du serveur au moment de l'ancre ; nul sans ancre. */
    private ?string $anchor = null;

    /** @var array<string, array{email: string, clubId: string, userId: string, ara: string, teamIds: array<string,string>, venueIds: array<string,string>, coachIds: array<string,string>, scheduleId?: string, devClock?: ?string}> */
    private array $memory = [];

    private function __construct(private readonly string $projectDir) {}

    /** L'objet unique du processus Behat : sa mémoire survit d'un scénario à l'autre. */
    public static function shared(): self
    {
        return self::$shared ??= new self(\dirname(__DIR__, 2));
    }

    /** Nul si les deux connexions (lues en direct) visent la base de Behat, le refus sinon. */
    public static function refusal(string $defaultDb, string $adminDb): ?string
    {
        foreach ([$defaultDb, $adminDb] as $db) {
            if (self::BEHAT_DB !== $db) {
                return \sprintf('état de référence refusé : la base visée est « %s », seule amateo_behat peut être restaurée', $db);
            }
        }

        return null;
    }

    /** Nul si la connexion de maintenance vise le serveur de l'application (même démarrage, non vide). */
    public static function serverRefusal(string $appServer, string $maintenanceServer): ?string
    {
        if ('' !== $appServer && $appServer === $maintenanceServer) {
            return null;
        }

        return 'état de référence refusé : la connexion de maintenance ne vise pas le serveur de l\'application';
    }

    public static function dropStatement(string $database): string
    {
        return \sprintf('DROP DATABASE IF EXISTS "%s" WITH (FORCE)', self::allowed($database));
    }

    public static function terminateStatement(string $database): string
    {
        return \sprintf(
            'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = \'%s\' AND pid <> pg_backend_pid()',
            self::allowed($database),
        );
    }

    public static function createFromTemplateStatement(string $target, string $template): string
    {
        return \sprintf('CREATE DATABASE "%s" TEMPLATE "%s"', self::allowed($target), self::allowed($template));
    }

    public static function renameStatement(string $from, string $to): string
    {
        return \sprintf('ALTER DATABASE "%s" RENAME TO "%s"', self::allowed($from), self::allowed($to));
    }

    private static function allowed(string $database): string
    {
        if (!\in_array($database, self::NAMES, true)) {
            throw new InvalidArgumentException(\sprintf('Base « %s » hors de la liste de l\'état de référence.', $database));
        }

        return $database;
    }

    /**
     * Une fois par processus : garde en direct, verrou du serveur (un seul Behat à la fois),
     * suppression des modèles d'un lancement précédent et de la base intermédiaire. Ne recrée rien :
     * `amateo_behat` est recréée de zéro par `with-behat-base.sh` et par le job CI.
     */
    public function begin(): void
    {
        if ($this->maintenance instanceof PDO) {
            return;
        }

        $maintenance = $this->connectMaintenance();
        $this->guard($maintenance);
        if (true !== $maintenance->query('SELECT pg_try_advisory_lock(hashtext(\'amateo_behat_reference_state\'))')->fetchColumn()) {
            throw new RuntimeException('état de référence : un autre Behat tourne déjà sur ce serveur');
        }
        $this->maintenance = $maintenance;

        foreach (ReferenceStateName::cases() as $state) {
            $maintenance->exec(self::dropStatement($state->template()));
        }
        $maintenance->exec(self::dropStatement(self::FRESH_DB));
    }

    public function has(ReferenceStateName $state): bool
    {
        $query = $this->maintenance()->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $query->execute([$state->template()]);

        return false !== $query->fetchColumn();
    }

    /** Copie `amateo_behat` dans le modèle de l'état ; sauvegarder `nu` supprime le modèle `valide`. */
    public function save(ReferenceStateName $state, ?string $clubId): void
    {
        $maintenance = $this->maintenance();
        $this->guard($maintenance);
        $this->awaitQuiescence($clubId);

        $maintenance->exec(self::dropStatement($state->template()));
        // Un tiers (cron, healthcheck, worker) peut se reconnecter entre la coupure et la copie :
        // un seul nouvel essai.
        try {
            $maintenance->exec(self::terminateStatement(self::BEHAT_DB));
            $maintenance->exec(self::createFromTemplateStatement($state->template(), self::BEHAT_DB));
        } catch (PDOException) {
            $maintenance->exec(self::terminateStatement(self::BEHAT_DB));
            $maintenance->exec(self::createFromTemplateStatement($state->template(), self::BEHAT_DB));
        }

        if (ReferenceStateName::Nu === $state) {
            $maintenance->exec(self::dropStatement(ReferenceStateName::Valide->template()));
        }
    }

    /** Remplace `amateo_behat` par une copie du modèle de l'état : copie, suppression, renommage. */
    public function restore(ReferenceStateName $state, ?string $clubId): void
    {
        $maintenance = $this->maintenance();
        $this->guard($maintenance);
        $this->awaitQuiescence($clubId);

        if (!$this->has($state)) {
            throw new RuntimeException(\sprintf('état de référence « %s » absent : rien à restaurer', $state->value));
        }
        $maintenance->exec(self::dropStatement(self::FRESH_DB));
        $maintenance->exec(self::createFromTemplateStatement(self::FRESH_DB, $state->template()));
        $maintenance->exec(self::dropStatement(self::BEHAT_DB));
        $maintenance->exec(self::renameStatement(self::FRESH_DB, self::BEHAT_DB));
    }

    /**
     * Attend la file Messenger vide (flux, messages en cours, messages retardés), $seconds au plus.
     * File vide et verrou du club encore posé : aucun détenteur légitime ne reste (un message du
     * worker remplirait la file, une requête a été attendue par Behat), le verrou est orphelin —
     * les quatre clés de CE club sont supprimées. Seule écriture Redis de l'attente.
     */
    public function awaitQuiescence(?string $clubId, int $seconds = 30): void
    {
        $redis = $this->redis();
        $keys = null === $clubId ? [] : array_map(static fn (string $prefix): string => $prefix . $clubId, self::LOCK_PREFIXES);
        $deadline = microtime(true) + $seconds;

        while (true) {
            $length = (int) $redis->xLen(self::STREAM);
            $pending = $redis->xPending(self::STREAM, self::GROUP);
            $running = \is_array($pending) ? (int) ($pending[0] ?? 0) : 0;
            $delayed = (int) $redis->zCard(self::DELAYED);
            $held = array_values(array_filter($keys, static fn (string $key): bool => (bool) $redis->exists($key)));

            if (0 === $length && 0 === $running && 0 === $delayed) {
                if ([] !== $held) {
                    $redis->del($keys);
                    fwrite(\STDERR, \sprintf("\n[SmallClubFixture] verrou orphelin supprimé : %s\n", implode(', ', $held)));
                }

                return;
            }
            if (microtime(true) >= $deadline) {
                throw new RuntimeException(\sprintf('état de référence : une tâche de fond tourne encore après %d s (%d en attente, %d en cours, verrous : %s)', $seconds, max(0, $length - $running) + $delayed, $running, [] === $held ? 'aucun' : implode(', ', $held)));
            }
            usleep(250_000);
        }
    }

    /**
     * Supprime les causes d'échec de trajets mémorisées pour ce club (`opponent_travel_failures:<club>:*`,
     * `OpponentTravelFailureStore`) : Postgres est restauré, Redis non, et le club garde ses identifiants.
     */
    public function forgetTravelFailures(string $clubId): void
    {
        $redis = $this->redis();
        $iterator = null;
        while (false !== ($keys = $redis->scan($iterator, 'opponent_travel_failures:' . $clubId . ':*'))) {
            if ([] !== $keys) {
                $redis->del($keys);
            }
        }
    }

    /**
     * Ancre posée en dernier geste d'une fabrication ou restauration : le prochain identifiant de
     * transaction du serveur, lu sur la connexion de maintenance. Il est commun à tout le serveur :
     * une écriture dans une autre base (cron, autovacuum, bases du poste) le fait avancer aussi, et
     * le club passe pour modifié — une génération faite pour rien, jamais un état repris à tort.
     */
    public function anchor(): void
    {
        $this->anchor = $this->nextTransactionId();
    }

    public function dropAnchor(): void
    {
        $this->anchor = null;
    }

    public function anchored(): bool
    {
        return null !== $this->anchor;
    }

    /** Vrai si aucune transaction n'a écrit sur le serveur depuis l'ancre ; faux sans ancre. */
    public function untouchedSinceRestore(): bool
    {
        return null !== $this->anchor && $this->anchor === $this->nextTransactionId();
    }

    /**
     * Ce que le scénario a besoin de retrouver d'un état restauré. Jamais de jeton : il est reforgé
     * à chaque restauration.
     *
     * @param array{email: string, clubId: string, userId: string, ara: string, teamIds: array<string,string>, venueIds: array<string,string>, coachIds: array<string,string>, scheduleId?: string, devClock?: ?string} $facts
     */
    public function remember(ReferenceStateName $state, array $facts): void
    {
        $this->memory[$state->value] = $facts;
    }

    /**
     * @return array{email: string, clubId: string, userId: string, ara: string, teamIds: array<string,string>, venueIds: array<string,string>, coachIds: array<string,string>, scheduleId?: string, devClock?: ?string}
     */
    public function recalled(ReferenceStateName $state): array
    {
        if (!isset($this->memory[$state->value])) {
            throw new RuntimeException(\sprintf('état de référence « %s » : rien en mémoire', $state->value));
        }

        return $this->memory[$state->value];
    }

    private function nextTransactionId(): string
    {
        return (string) $this->maintenance()->query('SELECT pg_snapshot_xmax(pg_current_snapshot())::text')->fetchColumn();
    }

    private function maintenance(): PDO
    {
        $this->begin();

        return $this->maintenance ?? throw new RuntimeException('état de référence : connexion de maintenance absente');
    }

    /**
     * Garde en direct : les deux connexions de l'application, lues par console, visent
     * `amateo_behat`, et la connexion de maintenance vise le même serveur (même démarrage).
     */
    private function guard(PDO $maintenance): void
    {
        $sql = 'SELECT current_database() || \'|\' || extract(epoch FROM pg_postmaster_start_time())::text AS behatval';
        [$defaultDb] = explode('|', $this->consoleScalar($sql, false)) + ['', ''];
        [$adminDb, $appServer] = explode('|', $this->consoleScalar($sql, true)) + ['', ''];

        $refusal = self::refusal($defaultDb, $adminDb)
            ?? self::serverRefusal($appServer, (string) $maintenance->query('SELECT extract(epoch FROM pg_postmaster_start_time())::text')->fetchColumn());
        if (null !== $refusal) {
            throw new RuntimeException($refusal);
        }
    }

    /** Lecture d'une valeur par `dbal:run-sql`, comme `BaseContext::dbalScalar` (`''` = absent). */
    private function consoleScalar(string $sql, bool $admin): string
    {
        $args = ['php', 'bin/console', 'dbal:run-sql', ...($admin ? ['--connection', 'admin'] : []), $sql];
        $process = new Process($args, $this->projectDir, ['APP_ENV' => 'dev']);
        $process->setTimeout(120.0);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new RuntimeException(\sprintf("échec de « %s » :\n%s", implode(' ', $args), $process->getErrorOutput() ?: $process->getOutput()));
        }

        foreach (explode("\n", $process->getOutput()) as $line) {
            $value = trim($line);
            if ('' === $value || 'behatval' === $value || 1 === preg_match('/^-+$/', $value)) {
                continue;
            }

            return str_contains($value, 'The query yielded an empty result set') ? '' : $value;
        }

        return '';
    }

    /** Connexion de maintenance : hôte, rôle et mot de passe de `DATABASE_ADMIN_URL`, base `postgres`. */
    private function connectMaintenance(): PDO
    {
        $url = parse_url($this->env('DATABASE_ADMIN_URL'));
        if (!\is_array($url) || !isset($url['host'], $url['user'])) {
            throw new RuntimeException('état de référence : DATABASE_ADMIN_URL illisible');
        }

        return new PDO(
            \sprintf('pgsql:host=%s;port=%d;dbname=postgres', $url['host'], $url['port'] ?? 5432),
            urldecode($url['user']),
            urldecode($url['pass'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    private function redis(): Redis
    {
        if ($this->redis instanceof Redis) {
            return $this->redis;
        }

        $url = parse_url($this->env('REDIS_URL'));
        if (!\is_array($url) || !isset($url['host'])) {
            throw new RuntimeException('état de référence : REDIS_URL illisible');
        }
        $redis = new Redis;
        $redis->connect($url['host'], $url['port'] ?? 6379);
        if (isset($url['pass'])) {
            $redis->auth(urldecode($url['pass']));
        }
        $database = ltrim($url['path'] ?? '', '/');
        if ('' !== $database) {
            $redis->select((int) $database);
        }

        return $this->redis = $redis;
    }

    /** Variable de l'environnement, sinon des fichiers dotenv de l'environnement dev, dans leur ordre de priorité. */
    private function env(string $name): string
    {
        $value = getenv($name);
        if (\is_string($value) && '' !== $value) {
            return $value;
        }

        $values = [];
        foreach (['.env', '.env.local', '.env.dev', '.env.dev.local'] as $file) {
            $path = $this->projectDir . '/' . $file;
            if (is_file($path)) {
                $values = [...$values, ...new Dotenv()->parse((string) file_get_contents($path), $path)];
            }
        }

        return $values[$name] ?? throw new RuntimeException(\sprintf('état de référence : %s introuvable', $name));
    }
}
