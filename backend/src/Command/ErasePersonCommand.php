<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\TenantConnectionContext;
use App\Structure\PersonEraser;
use App\Structure\PersonErasureBlockedException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Action de support : effacer une personne du club (RGPD, art. 17), désignée par chacune de ses lignes de coach (une
 * par saison où elle entraîne, `--coach` répété). Aucune route, aucun écran.
 *
 * La recherche des lignes se fait sous le contexte du club désigné (RLS) ET avec le club en clause : une ligne d'un
 * autre club, ou inconnue, parmi les désignées rend « introuvable » (code 1) et rien ne bouge. Une ligne du même nom
 * qui n'est pas désignée n'est jamais effacée (elle peut être celle d'une homonyme) : la sortie la nomme par son
 * identifiant, comme une ligne non désignée de même e-mail ou même téléphone (un nom corrigé d'une saison à l'autre).
 * La sortie ne parle qu'en identifiants et en comptes, jamais en nom ni en adresse ; la trace d'audit est posée par
 * {@see PersonEraser}, sans acteur (une commande de support n'a pas d'utilisateur connecté). Une génération ou un
 * placement de matchs en cours dans le club refuse l'effacement (code 1, rien ne bouge). `--club <uuid>
 * --sweep-files` rejoue la suppression des PDF stockés du club après un arrêt entre la validation et les fichiers.
 */
#[AsCommand(
    name: 'app:people:erase',
    description: 'Erase a person of a club (right to erasure), designated by each of their coach lines (one per season): every trace. Support action.',
)]
final class ErasePersonCommand extends Command
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantConnectionContext $tenantConnectionContext,
        private readonly PersonEraser $personEraser,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('club', null, InputOption::VALUE_REQUIRED, 'Club id (required).');
        $this->addOption('coach', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Id of a coach line of the person, one per season (required, repeat the option for each line).');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count what would be erased without erasing anything.');
        $this->addOption('sweep-files', null, InputOption::VALUE_NONE, 'Without --coach: delete the stored PDF renders of every schedule of the club (resume after a stop between the erasure commit and the file deletion).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $clubId = $input->getOption('club');
        /** @var list<mixed> $coachOption */
        $coachOption = (array) $input->getOption('coach');
        if (true === $input->getOption('sweep-files')) {
            if (!\is_string($clubId) || 1 !== preg_match(self::UUID, $clubId) || [] !== $coachOption) {
                $io->error('--sweep-files takes --club <uuid> and no --coach.');

                return Command::FAILURE;
            }

            try {
                $swept = $this->personEraser->sweepRenderFiles($clubId);
                $io->success(\sprintf('Stored PDF renders of %d schedule(s) of club %s deleted.', $swept, $clubId));

                return Command::SUCCESS;
            } finally {
                $this->tenantConnectionContext->clear();
                $this->entityManager->clear();
            }
        }
        $coachIds = [];
        foreach ($coachOption as $coachId) {
            if (!\is_string($coachId) || 1 !== preg_match(self::UUID, $coachId)) {
                $coachIds = [];

                break;
            }
            $coachIds[$coachId] = true;
        }
        $coachIds = array_map(strval(...), array_keys($coachIds));
        if (!\is_string($clubId) || 1 !== preg_match(self::UUID, $clubId) || [] === $coachIds) {
            $io->error('--club <uuid> and at least one --coach <uuid> are required.');

            return Command::FAILURE;
        }

        try {
            $this->tenantConnectionContext->setClubId($clubId);
            $found = $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT id FROM coach WHERE club_id = ? AND id IN (?)',
                [$clubId, $coachIds],
                [1 => ArrayParameterType::STRING],
            );
            if (\count($found) !== \count($coachIds)) {
                $io->error(\sprintf('Coach line(s) %s not found in club %s: nothing erased.', implode(', ', array_diff($coachIds, array_map(strval(...), $found))), $clubId));

                return Command::FAILURE;
            }

            if (true === $input->getOption('dry-run')) {
                $io->success(\sprintf('[dry-run] %d coach line(s) of club %s would be erased (%s).', \count($coachIds), $clubId, implode(', ', $coachIds)));
                $this->warnSameName($io, $this->personEraser->sameNameCoachIdsOf($clubId, $coachIds));
                $this->warnSameContact($io, $this->personEraser->sameContactCoachIdsOf($clubId, $coachIds));

                return Command::SUCCESS;
            }

            try {
                $result = $this->personEraser->erase($clubId, $coachIds);
            } catch (PersonErasureBlockedException $blocked) {
                $io->error($blocked->getMessage() . ' Nothing erased: retry once the generation or placement is over.');

                return Command::FAILURE;
            } catch (InvalidArgumentException $notFound) {
                $io->error($notFound->getMessage() . ' Nothing erased.');

                return Command::FAILURE;
            }
            $io->success(\sprintf(
                'Club %s: %d coach line(s) erased (%s), %d wish comment(s) cleared, %d version(s), %d feedback(s) and %d mailbox message(s) rewritten.',
                $clubId,
                \count($result['removedCoachIds']),
                implode(', ', $result['removedCoachIds']),
                $result['blankedWishes'],
                $result['rewrittenSchedules'],
                $result['rewrittenFeedbacks'],
                $result['rewrittenMailboxMessages'],
            ));
            $this->warnSameName($io, $result['sameNameCoachIds']);
            $this->warnSameContact($io, $result['sameContactCoachIds']);

            return Command::SUCCESS;
        } finally {
            $this->tenantConnectionContext->clear();
            $this->entityManager->clear();
        }
    }

    /** @param list<string> $sameNameCoachIds */
    private function warnSameName(SymfonyStyle $io, array $sameNameCoachIds): void
    {
        if ([] !== $sameNameCoachIds) {
            $io->warning(\sprintf(
                'Not erased, same name but not designated (may be a namesake): %s. Re-run with these lines if they are the same person.',
                implode(', ', $sameNameCoachIds),
            ));
        }
    }

    /** @param list<string> $sameContactCoachIds */
    private function warnSameContact(SymfonyStyle $io, array $sameContactCoachIds): void
    {
        if ([] !== $sameContactCoachIds) {
            $io->warning(\sprintf(
                'Not erased, same e-mail or phone but not designated (may be the same person under a corrected name): %s. Re-run with these lines if they are the same person.',
                implode(', ', $sameContactCoachIds),
            ));
        }
    }
}
