<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Club;
use App\Entity\PlanTeamLink;
use App\Entity\Schedule;
use App\Plans\PlanState;
use App\Plans\PlanStates;
use App\Service\TenantConnectionContext;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * La conversion des passerelles du lot 11 (la passerelle monte dans la structure, chaque planning porte sa case).
 * Procédure de mise en production : aperçu (`--preview`, AVANT la migration) → site fermé → migrations →
 * `app:plans:capture-version-states` → `app:plans:convert-period-rules` → cette commande → les trois `--check` à 0 →
 * `cache:pool:clear cache.schedule` → site rouvert.
 *
 * - `--preview`, sur l'ancien schéma, en lecture seule : joue les étapes de calcul de la migration ({@see self::PREPARE},
 *   les mêmes requêtes que `Version20261217120000`) dans une transaction annulée et nomme, par planning, ce qu'elle
 *   écrira — plannings et équipes par leur nom, jamais un identifiant.
 * - Sans option : club par club (le GUC `app.club_id` posé, la RLS cache le reste), la copie de chaque version perd la
 *   famille `TeamLink` et reçoit la famille `PlanTeamLink`, même vide : une case cochée par couple présent, à l'intensité
 *   de la copie, sous l'identifiant de la passerelle de structure du même couple. Un couple qui a quitté la structure
 *   (« couple disparu ») n'est écrit que dans la version en vigueur du planning de saison, si ses deux équipes existent
 *   encore, sous l'identifiant de l'ancienne ligne et avec son couple : une référence morte, que la règle du bandeau compte
 *   « retirée ». Rejouée, elle n'écrit rien.
 * - `--check` : n'écrit rien, rend 1 tant qu'une copie porte la famille `TeamLink` ou n'a pas la famille `PlanTeamLink`,
 *   qu'un planning n'a pas la case d'une passerelle de sa saison, ou qu'une saison dépasse 50 passerelles.
 */
#[AsCommand(
    name: 'app:plans:convert-structure-links',
    description: 'Turn the team links of every version copy into plan boxes (team links now live in the season structure). --preview, run before the migration, names what the migration will write; --check only verifies.',
)]
final class ConvertStructureLinksCommand extends Command
{
    /**
     * Les étapes de calcul de la migration du lot 11, sur l'ancien schéma (tables temporaires, détruites à la fin de la
     * transaction) ; la migration les joue, puis écrit les cases et retire les copies. L'aperçu les joue et les lit.
     *
     *  - `lot11_link` : toute passerelle d'avant, et si c'est une copie (une origine encore présente, au même couple, hors
     *    planning de saison).
     *  - `lot11_keeper` : la passerelle de structure de chaque couple d'une saison — la ligne du planning de saison, à défaut
     *    le plus petit identifiant (une copie orpheline, une copie au couple déplacé de son origine ou une création de
     *    période est ainsi promue sous son identifiant) ;
     *    le type est celui de la ligne gardée.
     *  - `lot11_case` : la case de chaque (planning, passerelle de structure), par règle — (a) le planning portait une ligne
     *    du couple : cochée, son intensité ; (b) le club n'a jamais eu de copie : cochée ; (c) passerelle du planning de
     *    saison née après le planning : décochée s'il est validé, cochée sinon ; (d) sinon décochée. Hors (a), l'intensité
     *    est celle de la structure.
     */
    public const array PREPARE = [
        <<<'SQL'
            CREATE TEMP TABLE lot11_link ON COMMIT DROP AS
            SELECT l.id, l.club_id, l.season_id, l.schedule_plan_id, l.team_a_id, l.team_b_id, l.link_type, l.training_intensity, l.created_at,
                COALESCE(l.schedule_plan_id = sp.id, false) AS in_season_plan,
                (COALESCE(l.schedule_plan_id <> sp.id, true) AND l.copied_from_id IS NOT NULL AND EXISTS (SELECT 1 FROM team_link o WHERE o.id = l.copied_from_id AND o.team_a_id = l.team_a_id AND o.team_b_id = l.team_b_id)) AS is_copy
            FROM team_link l
            LEFT JOIN schedule_plan sp ON sp.season_id = l.season_id AND sp.type = 'SEASON'
            SQL,
        <<<'SQL'
            CREATE TEMP TABLE lot11_keeper ON COMMIT DROP AS
            SELECT DISTINCT ON (club_id, season_id, team_a_id, team_b_id) id, club_id, season_id, schedule_plan_id, team_a_id, team_b_id, link_type, training_intensity, created_at, in_season_plan
            FROM lot11_link
            WHERE NOT is_copy
            ORDER BY club_id, season_id, team_a_id, team_b_id, in_season_plan DESC, id
            SQL,
        <<<'SQL'
            CREATE TEMP TABLE lot11_case ON COMMIT DROP AS
            SELECT r.*, (r.rule IN ('a', 'b') OR ('c' = r.rule AND NOT r.validated)) AS participates
            FROM (
                SELECT p.id AS plan_id, p.club_id, p.season_id, k.id AS link_id, k.team_a_id, k.team_b_id,
                    p.chosen_schedule_id IS NOT NULL AS validated,
                    COALESCE(own.training_intensity, k.training_intensity) AS training_intensity,
                    CASE
                        WHEN own.id IS NOT NULL THEN 'a'
                        WHEN NOT EXISTS (SELECT 1 FROM team_link c WHERE c.club_id = p.club_id AND c.copied_from_id IS NOT NULL) THEN 'b'
                        WHEN k.in_season_plan AND k.created_at > p.created_at THEN 'c'
                        ELSE 'd'
                    END AS rule
                FROM schedule_plan p
                JOIN lot11_keeper k ON k.club_id = p.club_id AND k.season_id = p.season_id
                LEFT JOIN LATERAL (
                    SELECT o.id, o.training_intensity FROM lot11_link o
                    WHERE o.schedule_plan_id = p.id AND o.team_a_id = k.team_a_id AND o.team_b_id = k.team_b_id
                    ORDER BY o.id LIMIT 1
                ) own ON true
            ) r
            SQL,
    ];

    /** Le plafond de passerelles d'une saison. */
    private const int SEASON_CAP = 50;

    private const array INTENSITY = ['HARD' => 'obligatoire', 'PREFERRED' => 'préférée'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantConnectionContext $tenantConnectionContext,
        private readonly PlanStates $planStates,
        #[Autowire(service: 'doctrine.dbal.admin_connection')]
        private readonly Connection $adminConnection,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('preview', null, InputOption::VALUE_NONE, 'Before the migration, write nothing; name, plan by plan, the boxes the migration will write.');
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Write nothing; fail while a version copy still carries team links, has no plan boxes, a plan misses the box of a link, or a season holds more than 50 links.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ((bool) $input->getOption('preview')) {
            return $this->preview($io);
        }

        $clubIds = array_map(
            static fn (Club $club): string => $club->getId(),
            $this->entityManager->getRepository(Club::class)->findAll(),
        );
        $this->entityManager->clear();

        if ((bool) $input->getOption('check')) {
            $missing = [];
            foreach ($clubIds as $clubId) {
                $this->inClub($clubId, function () use ($clubId, &$missing): void {
                    array_push($missing, ...$this->unconverted($clubId));
                });
            }
            if ([] !== $missing) {
                $io->error(\sprintf("%d item(s) not converted:\n  - %s", \count($missing), implode("\n  - ", $missing)));

                return Command::FAILURE;
            }
            $io->success('Every version copy carries plan boxes, every plan has the box of each link of its season.');

            return Command::SUCCESS;
        }

        $converted = 0;
        foreach ($clubIds as $clubId) {
            $this->inClub($clubId, function () use ($clubId, &$converted): void {
                $this->entityManager->wrapInTransaction(function () use ($clubId, &$converted): void {
                    $converted += $this->convertClub($clubId);
                });
            });
        }
        $io->success(\sprintf('%d version copy(ies) converted.', $converted));

        return Command::SUCCESS;
    }

    /**
     * Le travail dans un club, le GUC `app.club_id` posé ; le contexte d'avant est remis à la fin (vide en production).
     *
     * @param callable(): void $work
     */
    private function inClub(string $clubId, callable $work): void
    {
        $previous = (string) $this->entityManager->getConnection()->fetchOne('SELECT COALESCE(current_setting(\'app.club_id\', true), \'\')');
        $this->tenantConnectionContext->setClubId($clubId);
        try {
            $work();
        } finally {
            $this->entityManager->clear();
            if ('' === $previous) {
                $this->tenantConnectionContext->clear();
            } else {
                $this->tenantConnectionContext->setClubId($previous);
            }
        }
    }

    /** @return int les copies de version du club converties */
    private function convertClub(string $clubId): int
    {
        $connection = $this->entityManager->getConnection();
        $structure = [];
        foreach ($connection->fetchAllAssociative('SELECT id, season_id, team_a_id, team_b_id FROM team_link WHERE club_id = ?', [$clubId]) as $row) {
            $structure[$row['season_id'] . '|' . $row['team_a_id'] . '|' . $row['team_b_id']] = (string) $row['id'];
        }
        $teams = array_flip(array_map(strval(...), $connection->fetchFirstColumn('SELECT id FROM team WHERE club_id = ?', [$clubId])));
        $inForce = array_flip(array_map(strval(...), $connection->fetchFirstColumn(
            'SELECT chosen_schedule_id FROM schedule_plan WHERE club_id = ? AND type = \'SEASON\' AND chosen_schedule_id IS NOT NULL',
            [$clubId],
        )));

        $converted = 0;
        foreach ($connection->fetchAllAssociative(
            'SELECT st.schedule_id, s.schedule_plan_id, st.season_id FROM schedule_state st JOIN schedule s ON s.id = st.schedule_id WHERE st.club_id = ? ORDER BY st.schedule_id',
            [$clubId],
        ) as $row) {
            $versionId = (string) $row['schedule_id'];
            $planId = (string) $row['schedule_plan_id'];
            $families = $this->planStates->of($versionId)->toArray();
            if (!\array_key_exists('TeamLink', $families) && \array_key_exists('PlanTeamLink', $families)) {
                continue; // convertie
            }
            $boxes = $families['PlanTeamLink'] ?? [];
            foreach ($families['TeamLink'] ?? [] as $oldId => $link) {
                $teamA = (string) ($link['teamAId'] ?? '');
                $teamB = (string) ($link['teamBId'] ?? '');
                $linkId = $structure[$row['season_id'] . '|' . $teamA . '|' . $teamB] ?? null;
                if (null === $linkId) {
                    // Couple disparu : seulement dans la version en vigueur du planning de saison, ses deux équipes vivantes.
                    if (!isset($inForce[$versionId], $teams[$teamA], $teams[$teamB])) {
                        continue;
                    }
                    $linkId = (string) $oldId;
                }
                $box = ['participates' => true, 'teamAId' => $teamA, 'teamBId' => $teamB, 'teamLinkId' => $linkId, 'trainingIntensity' => $link['trainingIntensity'] ?? 'PREFERRED'];
                ksort($box);
                $boxes[PlanTeamLink::lineId($planId, $linkId)] = $box;
            }
            ksort($boxes, \SORT_STRING);
            unset($families['TeamLink']);
            $families['PlanTeamLink'] = $boxes;
            ksort($families);
            $version = $this->entityManager->find(Schedule::class, $versionId);
            if ($version instanceof Schedule) {
                $this->planStates->store($version, new PlanState($families));
                ++$converted;
            }
        }

        return $converted;
    }

    /** @return list<string> ce qui n'est pas converti dans le club */
    private function unconverted(string $clubId): array
    {
        $connection = $this->entityManager->getConnection();
        $missing = [];
        foreach ($connection->fetchFirstColumn(
            'SELECT schedule_id FROM schedule_state WHERE club_id = ? AND ((data::jsonb -> \'TeamLink\') IS NOT NULL OR (data::jsonb -> \'PlanTeamLink\') IS NULL) ORDER BY schedule_id',
            [$clubId],
        ) as $versionId) {
            $missing[] = \sprintf('La copie de la version %s porte encore ses passerelles, ou n\'a pas ses cases.', (string) $versionId);
        }
        foreach ($connection->fetchAllAssociative(
            'SELECT p.id AS plan_id, l.id AS link_id FROM schedule_plan p JOIN team_link l ON l.season_id = p.season_id AND l.club_id = p.club_id'
            . ' WHERE p.club_id = ? AND NOT EXISTS (SELECT 1 FROM plan_team_link c WHERE c.schedule_plan_id = p.id AND c.team_link_id = l.id) ORDER BY p.id, l.id',
            [$clubId],
        ) as $row) {
            $missing[] = \sprintf('Le planning %s n\'a pas la case de la passerelle %s.', (string) $row['plan_id'], (string) $row['link_id']);
        }
        foreach ($connection->fetchAllAssociative(
            'SELECT season_id, COUNT(*) AS links FROM team_link WHERE club_id = ? GROUP BY season_id HAVING COUNT(*) > ? ORDER BY season_id',
            [$clubId, self::SEASON_CAP],
        ) as $row) {
            $missing[] = \sprintf('La saison %s porte %d passerelles (plafond : %d).', (string) $row['season_id'], (int) $row['links'], self::SEASON_CAP);
        }

        return $missing;
    }

    /** L'aperçu, sur l'ancien schéma : les étapes de calcul de la migration jouées dans une transaction annulée. */
    private function preview(SymfonyStyle $io): int
    {
        $admin = $this->adminConnection;
        if ((bool) $admin->fetchOne('SELECT to_regclass(\'public.plan_team_link\') IS NOT NULL')) {
            $io->error('The structure links migration has already run: the preview reads the schema before it.');

            return Command::FAILURE;
        }

        $admin->beginTransaction();
        try {
            foreach (self::PREPARE as $sql) {
                $admin->executeStatement($sql);
            }
            $lines = $this->previewLines($admin);
        } finally {
            $admin->rollBack();
        }

        $io->writeln($lines);

        return Command::SUCCESS;
    }

    /** @return list<string> */
    private function previewLines(Connection $admin): array
    {
        $lines = ['Aperçu de la conversion des passerelles — lecture seule, rien n\'est écrit'];
        $couple = static fn (array $row): string => \sprintf('%s ↔ %s', (string) $row['team_a'], (string) $row['team_b']);
        $intensity = static fn (mixed $value): string => self::INTENSITY[(string) $value] ?? (string) $value;

        foreach ($admin->fetchAllAssociative(
            'SELECT k.club_id, k.season_id, cl.name AS club_name, se.name AS season_name, COUNT(*) AS links FROM lot11_keeper k'
            . ' JOIN club cl ON cl.id = k.club_id JOIN season se ON se.id = k.season_id'
            . ' GROUP BY k.club_id, k.season_id, cl.name, se.name ORDER BY cl.name, k.club_id, se.name, k.season_id',
        ) as $season) {
            $lines[] = '';
            $lines[] = \sprintf(
                '%s — saison %s : %d passerelle(s) de structure après conversion (plafond : %d)%s',
                (string) $season['club_name'],
                (string) $season['season_name'],
                (int) $season['links'],
                self::SEASON_CAP,
                (int) $season['links'] > self::SEASON_CAP ? ' — AU-DESSUS DU PLAFOND' : '',
            );
            $params = [$season['season_id']];

            $plan = null;
            foreach ($admin->fetchAllAssociative(
                'SELECT c.plan_id, p.name AS plan_name, p.type AS plan_type, c.validated, c.rule, c.participates, c.training_intensity,'
                . ' k.training_intensity AS structure_intensity, to_char(k.created_at, \'DD/MM\') AS created, ta.name AS team_a, tb.name AS team_b'
                . ' FROM lot11_case c JOIN lot11_keeper k ON k.id = c.link_id JOIN schedule_plan p ON p.id = c.plan_id'
                . ' JOIN team ta ON ta.id = c.team_a_id JOIN team tb ON tb.id = c.team_b_id'
                . ' WHERE c.season_id = ? ORDER BY (p.type = \'SEASON\') DESC, p.created_at, p.name, p.id, c.rule, ta.name, tb.name',
                $params,
            ) as $case) {
                if ($plan !== $case['plan_id']) {
                    $plan = $case['plan_id'];
                    $lines[] = \sprintf('  %s (%s)', (string) $case['plan_name'], true === $case['validated'] ? 'validé' : 'en préparation');
                }
                $line = \sprintf('    %s (%s) : %s (%s)', true === $case['participates'] ? 'Cochée' : 'Décochée', (string) $case['rule'], $couple($case), $intensity($case['training_intensity']));
                if ('a' === $case['rule'] && $case['training_intensity'] !== $case['structure_intensity']) {
                    $line .= \sprintf(' — intensité propre à ce planning, la structure dit %s', $intensity($case['structure_intensity']));
                }
                if ('c' === $case['rule']) {
                    $line .= \sprintf(' — créée le %s, après ce planning', (string) $case['created']);
                    if (true === $case['participates'] && 'SEASON' !== $case['plan_type']) {
                        $line .= ' ; ce planning la respectera à sa prochaine génération';
                    }
                }
                $lines[] = $line;
            }

            foreach ($admin->fetchAllAssociative(
                'SELECT p.name AS plan_name, ta.name AS team_a, tb.name AS team_b FROM lot11_keeper k JOIN schedule_plan p ON p.id = k.schedule_plan_id'
                . ' JOIN team ta ON ta.id = k.team_a_id JOIN team tb ON tb.id = k.team_b_id'
                . ' WHERE k.season_id = ? AND NOT k.in_season_plan ORDER BY ta.name, tb.name',
                $params,
            ) as $promoted) {
                $lines[] = \sprintf('  Promue : %s — créée dans « %s », devient une passerelle du club ; comptera pour les matchs de toute la saison dès la conversion', $couple($promoted), (string) $promoted['plan_name']);
            }

            foreach ($admin->fetchAllAssociative(
                'SELECT p.name AS plan_name, ta.name AS team_a, tb.name AS team_b, l.link_type, k.link_type AS kept_type FROM lot11_link l'
                . ' JOIN lot11_keeper k ON k.club_id = l.club_id AND k.season_id = l.season_id AND k.team_a_id = l.team_a_id AND k.team_b_id = l.team_b_id AND k.id <> l.id'
                . ' JOIN schedule_plan p ON p.id = l.schedule_plan_id JOIN team ta ON ta.id = l.team_a_id JOIN team tb ON tb.id = l.team_b_id'
                . ' WHERE l.season_id = ? AND NOT l.is_copy ORDER BY ta.name, tb.name, p.name',
                $params,
            ) as $duplicate) {
                $lines[] = \sprintf(
                    '  Doublon fusionné : %s de « %s »%s',
                    $couple($duplicate),
                    (string) $duplicate['plan_name'],
                    $duplicate['link_type'] !== $duplicate['kept_type'] ? \sprintf(' — son type %s devient %s', (string) $duplicate['link_type'], (string) $duplicate['kept_type']) : '',
                );
            }

            array_push($lines, ...$this->pendingAtTheBanner($admin, (string) $season['season_id']));
        }
        $lines[] = '';
        $lines[] = 'À relire : les lignes (c). Une passerelle supprimée puis ramenée par « Charger » peut y figurer à tort.';

        return $lines;
    }

    /**
     * Les changements de passerelle en attente au bandeau du planning de saison validé (sa copie en vigueur comparée à ses
     * lignes du jour), et ce qu'ils deviennent à la conversion.
     *
     * @return list<string>
     */
    private function pendingAtTheBanner(Connection $admin, string $seasonId): array
    {
        $data = $admin->fetchOne(
            'SELECT st.data FROM schedule_plan p JOIN schedule_state st ON st.schedule_id = p.chosen_schedule_id WHERE p.season_id = ? AND p.type = \'SEASON\'',
            [$seasonId],
        );
        if (!\is_string($data)) {
            return [];
        }
        try {
            $decoded = json_decode($data, true, 512, \JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }
        $before = \is_array($decoded) && \is_array($decoded['TeamLink'] ?? null) ? $decoded['TeamLink'] : [];
        $names = [];
        foreach ($admin->fetchAllAssociative('SELECT t.id, t.name FROM team t WHERE t.season_id = ?', [$seasonId]) as $team) {
            $names[(string) $team['id']] = (string) $team['name'];
        }
        $name = static fn (mixed $a, mixed $b): string => \sprintf('%s ↔ %s', $names[(string) $a] ?? 'équipe supprimée', $names[(string) $b] ?? 'équipe supprimée');

        $lines = [];
        $live = [];
        foreach ($admin->fetchAllAssociative(
            'SELECT l.id, l.team_a_id, l.team_b_id, l.link_type FROM lot11_link l WHERE l.season_id = ? AND l.in_season_plan ORDER BY l.id',
            [$seasonId],
        ) as $row) {
            $live[(string) $row['id']] = true;
            $old = $before[(string) $row['id']] ?? null;
            if (!\is_array($old)) {
                $lines[] = \sprintf('  Bandeau du planning de saison : %s créée en attente — les matchs la liront dès la conversion', $name($row['team_a_id'], $row['team_b_id']));
            } elseif (($old['linkType'] ?? null) !== $row['link_type']) {
                $lines[] = \sprintf('  Bandeau du planning de saison : type modifié en attente (%s) — les matchs liront le nouveau type dès la conversion', $name($row['team_a_id'], $row['team_b_id']));
            }
        }
        foreach ($before as $id => $old) {
            if (isset($live[(string) $id]) || !\is_array($old)) {
                continue;
            }
            $teamsAlive = isset($names[(string) ($old['teamAId'] ?? '')], $names[(string) ($old['teamBId'] ?? '')]);
            $lines[] = \sprintf(
                '  Bandeau du planning de saison : %s supprimée en attente — %s',
                $name($old['teamAId'] ?? '', $old['teamBId'] ?? ''),
                $teamsAlive ? 'comptée « retirée »' : 'une de ses équipes est supprimée : le bandeau n\'en dit rien',
            );
        }

        return $lines;
    }
}
