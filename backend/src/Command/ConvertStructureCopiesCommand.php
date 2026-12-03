<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Club;
use App\Entity\CoachPlayerMembership;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Plans\PlanStates;
use App\Plans\StructureMark;
use App\Service\ClubDay;
use App\Service\SeasonResolver;
use App\Service\TenantConnectionContext;
use App\Structure\FamilyCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * La conversion des copies de version du lot 12 : la copie ne porte plus la structure du club (équipes, gymnases, coachs
 * principaux, coachs-joueurs), lue en direct.
 *
 * - Sans option : club par club (le GUC `app.club_id` posé, puis rendu), une transaction par club. Pour chaque copie d'une
 *   saison non archivée au jour du club qui porte encore une des quatre familles : avant de les retirer, une ligne qui
 *   diffère de la structure du jour sur un champ déclaré (le coach principal seul pour les liens équipe-coach) marque
 *   « à revoir » les plans où son équipe ou son gymnase est coché ({@see StructureMark}, qui écarte un plan jamais généré
 *   et une période terminée). Puis les quatre clés quittent la copie ; le reste demeure. Rejouée, elle n'écrit rien.
 *   Une saison archivée garde ses copies telles quelles (l'effacement d'une personne les filtre).
 * - `--preview` : la même conversion, annulée ; nomme par club et par planning les écarts par famille et les plannings
 *   qui seront marqués — par leur nom, jamais un identifiant.
 * - `--check` : n'écrit rien, rend 1 tant qu'une copie d'une saison non archivée porte une des quatre familles.
 */
#[AsCommand(
    name: 'app:plans:convert-structure-copies',
    description: 'Remove the club structure (teams, venues, main coaches, coach-players) from every version copy of a season that is not archived; a copy that differed from today\'s structure first marks the plans to review. --preview names what it will do; --check only verifies.',
)]
final class ConvertStructureCopiesCommand extends Command
{
    /** Les quatre familles de structure, sous leur nom de copie, et ce qu'elles disent à un lecteur. */
    private const array FAMILIES = [
        'Team' => 'équipes',
        'Venue' => 'gymnases',
        'TeamCoach' => 'coachs principaux',
        'CoachPlayerMembership' => 'coachs-joueurs',
    ];

    /** @var array<string, class-string> */
    private const array CLASSES = [
        'Team' => Team::class,
        'Venue' => Venue::class,
        'TeamCoach' => TeamCoach::class,
        'CoachPlayerMembership' => CoachPlayerMembership::class,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantConnectionContext $tenantConnectionContext,
        private readonly PlanStates $planStates,
        private readonly StructureMark $structureMark,
        private readonly ClubDay $clubDay,
        private readonly FamilyCatalog $catalog,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('preview', null, InputOption::VALUE_NONE, 'Write nothing; name, club by club and plan by plan, the differences per family and the plans that will be marked.');
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Write nothing; fail while a version copy of a season that is not archived still carries the club structure.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!(bool) $this->entityManager->getConnection()->fetchOne('SELECT to_regclass(\'public.schedule_state\') IS NOT NULL')) {
            $io->success('Aucune copie de version : rien à convertir.');

            return Command::SUCCESS;
        }

        $clubs = [];
        foreach ($this->entityManager->getRepository(Club::class)->findAll() as $club) {
            $clubs[$club->getId()] = $club->getName();
        }
        $this->entityManager->clear();

        if ((bool) $input->getOption('check')) {
            $missing = [];
            foreach ($clubs as $clubId => $clubName) {
                $this->inClub($clubId, function () use ($clubId, $clubName, &$missing): void {
                    foreach ($this->copiesToConvert($clubId) as $copy) {
                        $missing[] = \sprintf('%s — %s : une copie porte encore la structure.', $clubName, $copy['plan_name']);
                    }
                });
            }
            if ([] !== $missing) {
                $io->error(\sprintf("%d copie(s) non convertie(s) :\n  - %s", \count($missing), implode("\n  - ", $missing)));

                return Command::FAILURE;
            }
            $io->success('Aucune copie d\'une saison en cours ne porte la structure.');

            return Command::SUCCESS;
        }

        if ((bool) $input->getOption('preview')) {
            $lines = ['Aperçu de la conversion des copies de structure — lecture seule, rien n\'est écrit'];
            foreach ($clubs as $clubId => $clubName) {
                $this->inClub($clubId, function () use ($clubId, $clubName, &$lines): void {
                    $connection = $this->entityManager->getConnection();
                    $connection->beginTransaction();
                    try {
                        $marksBefore = $this->marks($clubId);
                        $differences = $this->convertClub($clubId, $this->copiesToConvert($clubId));
                        $marked = array_keys(array_diff_assoc($this->marks($clubId), $marksBefore));
                        $names = $this->planNames($clubId);
                    } finally {
                        $connection->rollBack();
                    }
                    if ([] === $differences) {
                        return;
                    }
                    $lines[] = '';
                    $lines[] = $clubName;
                    foreach ($differences as $planName => $families) {
                        $lines[] = \sprintf('  %s : %s', $planName, [] === $families ? 'aucun écart' : implode(', ', array_map(
                            static fn (string $family, int $count): string => \sprintf('%s (%d écart(s))', self::FAMILIES[$family], $count),
                            array_keys($families),
                            $families,
                        )));
                    }
                    $lines[] = \sprintf('  Seront marqués « à revoir » : %s', [] === $marked ? 'aucun planning' : implode(', ', array_map(static fn (string $planId): string => $names[$planId] ?? 'planning', $marked)));
                });
            }
            $io->writeln($lines);

            return Command::SUCCESS;
        }

        $converted = 0;
        foreach (array_keys($clubs) as $clubId) {
            $this->inClub($clubId, function () use ($clubId, &$converted): void {
                $this->entityManager->wrapInTransaction(function () use ($clubId, &$converted): void {
                    $copies = $this->copiesToConvert($clubId);
                    $this->convertClub($clubId, $copies);
                    $converted += \count($copies);
                });
            });
        }
        $io->success(\sprintf('%d copie(s) de version convertie(s).', $converted));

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

    /**
     * Marque puis retire la structure des copies à convertir du club ({@see self::copiesToConvert}).
     *
     * @param list<array{schedule_id: string, season_id: string, plan_name: string, data: string}> $copies
     *
     * @return array<string, array<string, int>> nom du planning => famille => lignes qui diffèrent du jour (aperçu)
     */
    private function convertClub(string $clubId, array $copies): array
    {
        $connection = $this->entityManager->getConnection();
        $differences = [];
        $teams = [];
        $venues = [];
        $today = [];
        foreach ($copies as $copy) {
            $seasonId = $copy['season_id'];
            $today[$seasonId] ??= $this->planStates->structureOfSeason($clubId, $seasonId);
            $data = json_decode($copy['data'], true, 512, \JSON_THROW_ON_ERROR);
            $differences[$copy['plan_name']] ??= [];
            foreach (array_keys(self::FAMILIES) as $family) {
                if (!\is_array($data) || !\is_array($data[$family] ?? null)) {
                    continue;
                }
                $changed = $this->changedRows($this->counted($family, $data[$family]), $today[$seasonId][$family] ?? []);
                if ([] === $changed) {
                    continue;
                }
                $differences[$copy['plan_name']][$family] = ($differences[$copy['plan_name']][$family] ?? 0) + \count($changed);
                foreach ($changed as $rowId => $rows) {
                    if ('Venue' === $family) {
                        $venues[$seasonId][$rowId] = true;
                    } elseif ('Team' === $family) {
                        $teams[$seasonId][$rowId] = true;
                    } else {
                        foreach ($rows as $row) {
                            if (\is_string($row['teamId'] ?? null)) {
                                $teams[$seasonId][$row['teamId']] = true;
                            }
                        }
                    }
                }
            }
        }

        foreach ($teams as $seasonId => $ids) {
            $this->structureMark->markWhereTeamsChecked($clubId, $seasonId, array_map(strval(...), array_keys($ids)));
        }
        foreach ($venues as $seasonId => $ids) {
            $this->structureMark->markWhereVenuesChecked($clubId, $seasonId, array_map(strval(...), array_keys($ids)));
        }
        foreach ($copies as $copy) {
            $connection->executeStatement(
                'UPDATE schedule_state SET data = (data::jsonb - CAST(? AS text[]))::json WHERE schedule_id = ? AND club_id = ?',
                ['{' . implode(',', array_keys(self::FAMILIES)) . '}', $copy['schedule_id'], $clubId],
            );
        }

        return $differences;
    }

    /**
     * Les lignes d'une famille de la copie qui comptent pour la structure (les seules lignes de coach principal).
     *
     * @param array<mixed> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private function counted(string $family, array $rows): array
    {
        $only = $this->catalog->structureOf(self::CLASSES[$family])['rows'] ?? [];
        $counted = [];
        foreach ($rows as $rowId => $row) {
            if (!\is_array($row)) {
                continue;
            }
            foreach ($only as $field => $value) {
                if (($row[$field] ?? null) !== $value) {
                    continue 2;
                }
            }
            $counted[(string) $rowId] = $row;
        }

        return $counted;
    }

    /**
     * Les lignes présentes d'un seul côté ou qui diffèrent (l'ordre des clés n'est pas une différence).
     *
     * @param array<string, array<string, mixed>> $copy
     * @param array<string, array<string, mixed>> $live
     *
     * @return array<string, list<array<string, mixed>>> id => ses lignes (copie, jour)
     */
    private function changedRows(array $copy, array $live): array
    {
        $changed = [];
        foreach (array_unique([...array_keys($copy), ...array_keys($live)]) as $rowId) {
            $before = $copy[$rowId] ?? null;
            $after = $live[$rowId] ?? null;
            if (\is_array($before)) {
                ksort($before);
            }
            if (\is_array($after)) {
                ksort($after);
            }
            if ($before !== $after) {
                $changed[(string) $rowId] = array_values(array_filter([$before, $after], is_array(...)));
            }
        }

        return $changed;
    }

    /**
     * Les copies du club à convertir : celles d'une saison non archivée au jour du club qui portent encore une des
     * quatre familles.
     *
     * @return list<array{schedule_id: string, season_id: string, plan_name: string, data: string}>
     */
    private function copiesToConvert(string $clubId): array
    {
        $club = $this->entityManager->find(Club::class, $clubId);
        if (!$club instanceof Club) {
            return [];
        }
        $seasons = $this->entityManager->getRepository(Season::class)->findBy(['clubId' => $clubId], ['startDate' => 'ASC']);
        $today = $this->clubDay->todayFor($club);
        $archived = [];
        foreach ($seasons as $season) {
            if (SeasonResolver::isReadonlyAmong($season, $seasons, $today)) {
                $archived[] = $season->getId();
            }
        }

        $copies = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT st.schedule_id, st.season_id, p.name AS plan_name, st.data::text AS data FROM schedule_state st'
            . ' JOIN schedule s ON s.id = st.schedule_id JOIN schedule_plan p ON p.id = s.schedule_plan_id'
            . ' WHERE st.club_id = ? AND jsonb_exists_any(st.data::jsonb, CAST(? AS text[])) ORDER BY (p.type = \'SEASON\') DESC, p.created_at, p.name, st.schedule_id',
            [$clubId, '{' . implode(',', array_keys(self::FAMILIES)) . '}'],
        ) as $row) {
            if (\in_array((string) $row['season_id'], $archived, true)) {
                continue;
            }
            $copies[] = ['schedule_id' => (string) $row['schedule_id'], 'season_id' => (string) $row['season_id'], 'plan_name' => (string) $row['plan_name'], 'data' => (string) $row['data']];
        }

        return $copies;
    }

    /** @return array<string, string> plan => sa marque (vide : aucune) */
    private function marks(string $clubId): array
    {
        $marks = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative('SELECT id, COALESCE(structure_changed_at::text, \'\') AS mark FROM schedule_plan WHERE club_id = ?', [$clubId]) as $row) {
            $marks[(string) $row['id']] = (string) $row['mark'];
        }

        return $marks;
    }

    /** @return array<string, string> plan => son nom */
    private function planNames(string $clubId): array
    {
        $names = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative('SELECT id, name FROM schedule_plan WHERE club_id = ?', [$clubId]) as $row) {
            $names[(string) $row['id']] = (string) $row['name'];
        }

        return $names;
    }
}
