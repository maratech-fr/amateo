<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Club;
use App\Entity\Constraint;
use App\Entity\Schedule;
use App\Entity\TeamLink;
use App\Plans\InForce;
use App\Plans\PlanBirth;
use App\Plans\PlanState;
use App\Plans\PlanStates;
use App\Plans\SeasonSlotPhoto;
use App\Service\TenantConnectionContext;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * La conversion du chantier « Les plannings dans leur bulle », PR 3b (ADR-0008) : chaque plan de période né avant elle
 * reçoit sa copie des règles permanentes et des passerelles en vigueur, et chaque règle « garder ses créneaux de saison »
 * reçoit sa photo. Jouée UNE fois par la procédure manuelle, site fermé, après les migrations et
 * `app:plans:capture-version-states` ; rien d'automatique ne la lance.
 *
 * Pour chaque plan de période qui porte encore des lignes `plan_constraint`, dans une transaction par saison :
 *  - une copie par règle permanente en vigueur (lue par la porte {@see InForce}), coche = celle de sa ligne ET la case
 *    de la règle ; une règle en vigueur qui n'existe plus et n'a plus de ligne (emportée avec son équipe, son gymnase
 *    ou son coach) est écartée, comme la lisait la génération ; une copie par passerelle en vigueur ;
 *  - la copie de chaque version du plan reçoit les copies des règles et des passerelles, chacune à la coche que la
 *    version portait (sa ligne, à défaut celle du plan), et perd ses lignes de règle ;
 *  - les lignes converties sont supprimées.
 * Puis chaque règle « garder ses créneaux de saison » sans photo reçoit celle du jour ({@see SeasonSlotPhoto::take}).
 *
 * Elle s'arrête sans rien écrire (code 1) si une règle en vigueur n'a pas sa ligne, si une ligne ne correspond à aucune
 * règle en vigueur, ou si une règle « garder ses créneaux » est permanente (elle n'existe que datée) : chaque cas est
 * nommé. Rejouée, elle n'écrit rien. `--check` n'écrit rien et rend 1 tant qu'une ligne `plan_constraint` reste ou
 * qu'une règle « garder ses créneaux » n'a pas sa photo.
 */
#[AsCommand(
    name: SeasonSlotPhoto::CONVERSION_COMMAND,
    description: 'Give every period plan born before the bubble rules copies of its season rules and links, and every keep-season-slots rule its photo. Run once by the release procedure; --check only verifies.',
)]
final class ConvertPeriodRulesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantConnectionContext $tenantConnectionContext,
        private readonly InForce $inForce,
        private readonly PlanBirth $planBirth,
        private readonly PlanStates $planStates,
        private readonly SeasonSlotPhoto $seasonSlotPhoto,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Write nothing; fail while a plan_constraint line remains or a keep-season-slots rule has no photo.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $clubIds = array_map(
            static fn (Club $club): string => $club->getId(),
            $this->entityManager->getRepository(Club::class)->findAll(),
        );
        $this->entityManager->clear();

        if ((bool) $input->getOption('check')) {
            $missing = [];
            foreach ($clubIds as $clubId) {
                $this->inClub($clubId, function () use (&$missing): void {
                    array_push($missing, ...$this->unconverted());
                });
            }
            if ([] !== $missing) {
                $io->error(\sprintf("%d item(s) not converted:\n  - %s", \count($missing), implode("\n  - ", $missing)));

                return Command::FAILURE;
            }
            $io->success('Every period plan carries its rule copies and every keep-season-slots rule has its photo.');

            return Command::SUCCESS;
        }

        // Tout se vérifie avant la première écriture : un arrêt n'écrit rien, dans aucun club.
        $errors = [];
        foreach ($clubIds as $clubId) {
            $this->inClub($clubId, function () use (&$errors): void {
                array_push($errors, ...$this->permanentKeepRules());
                foreach ($this->plansWithLines() as $plan) {
                    array_push($errors, ...$this->analysed($plan['id'], $plan['seasonId'])['errors']);
                }
            });
        }
        if ([] !== $errors) {
            $io->error(\sprintf("The conversion stops, nothing is written:\n  - %s", implode("\n  - ", $errors)));

            return Command::FAILURE;
        }

        $plans = 0;
        $photos = 0;
        foreach ($clubIds as $clubId) {
            $this->inClub($clubId, function () use (&$plans, &$photos): void {
                $bySeason = [];
                foreach ($this->plansWithLines() as $plan) {
                    $bySeason[$plan['seasonId']][] = $plan['id'];
                }
                foreach ($bySeason as $seasonId => $planIds) {
                    $this->entityManager->wrapInTransaction(function () use ($seasonId, $planIds): void {
                        foreach ($planIds as $planId) {
                            $this->convertPlan($planId, $seasonId);
                        }
                    });
                    $plans += \count($planIds);
                }
                $photos += $this->givePhotos();
            });
        }
        $io->success(\sprintf('%d period plan(s) converted, %d keep-season-slots rule(s) given their photo.', $plans, $photos));

        return Command::SUCCESS;
    }

    /** @param callable(): void $work */
    private function inClub(string $clubId, callable $work): void
    {
        $this->tenantConnectionContext->setClubId($clubId);
        try {
            $work();
        } finally {
            $this->entityManager->clear();
            $this->tenantConnectionContext->clear();
        }
    }

    /** @return list<array{id: string, seasonId: string}> les plans de période du club qui portent encore des lignes */
    private function plansWithLines(): array
    {
        return array_map(
            static fn (array $row): array => ['id' => (string) $row['id'], 'seasonId' => (string) $row['season_id']],
            $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT p.id, p.season_id FROM schedule_plan p WHERE p.type <> \'SEASON\' AND EXISTS (SELECT 1 FROM plan_constraint l WHERE l.schedule_plan_id = p.id) ORDER BY p.season_id, p.id',
            ),
        );
    }

    /**
     * Ce que la conversion d'un plan écrirait, et ce qui l'en empêche.
     *
     * @return array{rules: list<array{rule: Constraint, applies: bool}>, links: list<TeamLink>, lines: array<string, bool>, sourceActive: array<string, bool>, errors: list<string>}
     */
    private function analysed(string $planId, string $seasonId): array
    {
        /** @var array<string, bool> $lines */
        $lines = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative('SELECT constraint_id, applies FROM plan_constraint WHERE schedule_plan_id = ? ORDER BY constraint_id', [$planId]) as $row) {
            $lines[(string) $row['constraint_id']] = (bool) $row['applies'];
        }
        $dead = $this->inForce->deadRuleIds($seasonId);
        $rules = [];
        $sourceActive = [];
        $errors = [];
        foreach ($this->inForce->rows($seasonId, Constraint::class) as $rule) {
            if (null !== $rule->getCalendarEntryId()) {
                continue;
            }
            $sourceActive[$rule->getId()] = $rule->getIsActive();
            if (!isset($lines[$rule->getId()])) {
                if (!isset($dead[$rule->getId()])) {
                    $errors[] = \sprintf('La règle en vigueur %s n\'a pas de ligne dans le planning de période %s.', $rule->getId(), $planId);
                }

                continue;
            }
            $rules[] = ['rule' => $rule, 'applies' => $lines[$rule->getId()]];
        }
        foreach (array_keys($lines) as $constraintId) {
            if (!isset($sourceActive[$constraintId])) {
                $errors[] = \sprintf('La ligne de la règle %s du planning de période %s ne correspond à aucune règle en vigueur.', $constraintId, $planId);
            }
        }

        return ['rules' => $rules, 'links' => $this->inForce->rows($seasonId, TeamLink::class), 'lines' => $lines, 'sourceActive' => $sourceActive, 'errors' => $errors];
    }

    private function convertPlan(string $planId, string $seasonId): void
    {
        $analysis = $this->analysed($planId, $seasonId);
        foreach ($analysis['rules'] as ['rule' => $rule, 'applies' => $applies]) {
            $this->planBirth->copyRuleInto($planId, $rule, $applies && $rule->getIsActive());
        }
        foreach ($analysis['links'] as $link) {
            $this->planBirth->copyLinkInto($planId, $link);
        }
        $this->entityManager->flush();

        $this->convertVersionStates($planId, $analysis['lines'], $analysis['sourceActive']);
        $this->entityManager->getConnection()->executeStatement('DELETE FROM plan_constraint WHERE schedule_plan_id = ?', [$planId]);
    }

    /**
     * La copie de chaque version du plan porte désormais ses copies de règle et de passerelle, à la coche que la version
     * portait (sa ligne de règle, à défaut celle du plan) ET la case de la règle ; elle perd ses lignes de règle.
     *
     * @param array<string, bool> $planLines    origine => coche de la ligne du plan
     * @param array<string, bool> $sourceActive origine => case de la règle en vigueur
     */
    private function convertVersionStates(string $planId, array $planLines, array $sourceActive): void
    {
        $live = $this->planStates->capture($planId)->toArray();
        $origins = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative('SELECT id, copied_from_id FROM "constraint" WHERE schedule_plan_id = ?', [$planId]) as $row) {
            $origins[(string) $row['id']] = (string) $row['copied_from_id'];
        }

        foreach ($this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT s.id FROM schedule s WHERE s.schedule_plan_id = ? AND EXISTS (SELECT 1 FROM schedule_state st WHERE st.schedule_id = s.id) ORDER BY s.id',
            [$planId],
        ) as $versionId) {
            $version = $this->entityManager->find(Schedule::class, (string) $versionId);
            if (!$version instanceof Schedule) {
                continue;
            }
            $families = $this->planStates->of($version->getId())->toArray();
            $ticks = [];
            foreach ($families['PlanConstraint'] ?? [] as $line) {
                if (\is_string($line['constraintId'] ?? null)) {
                    $ticks[$line['constraintId']] = true === ($line['applies'] ?? null);
                }
            }
            $rules = [];
            foreach ($live['Constraint'] ?? [] as $copyId => $row) {
                $origin = $origins[(string) $copyId] ?? '';
                $row['isActive'] = ($ticks[$origin] ?? $planLines[$origin] ?? false) && ($sourceActive[$origin] ?? false);
                $rules[(string) $copyId] = $row;
            }
            unset($families['PlanConstraint']);
            $families['Constraint'] = $rules;
            $families['TeamLink'] = $live['TeamLink'] ?? [];
            ksort($families);
            $this->planStates->store($version, new PlanState($families));
        }
    }

    /** @return int les règles « garder ses créneaux » du club qui reçoivent leur photo */
    private function givePhotos(): int
    {
        $given = 0;
        foreach ($this->keepRulesWithoutPhoto() as $row) {
            $rule = $this->entityManager->getRepository(Constraint::class)->findOneBy(['id' => $row['id'], 'schedulePlanId' => $row['planId']]);
            if ($rule instanceof Constraint) {
                $this->seasonSlotPhoto->take($rule);
                ++$given;
            }
        }
        $this->entityManager->flush();

        return $given;
    }

    /** @return list<array{id: string, planId: string}> */
    private function keepRulesWithoutPhoto(): array
    {
        return array_map(
            static fn (array $row): array => ['id' => (string) $row['id'], 'planId' => (string) $row['schedule_plan_id']],
            $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT c.id, c.schedule_plan_id FROM "constraint" c JOIN schedule_plan p ON p.id = c.schedule_plan_id'
                . ' WHERE c.family = \'SEASON_SLOTS\' AND NOT jsonb_exists(c.config::jsonb, \'seasonSlots\') ORDER BY c.id',
            ),
        );
    }

    /** @return list<string> les règles « garder ses créneaux » permanentes du club, nommées */
    private function permanentKeepRules(): array
    {
        return array_map(
            static fn (mixed $id): string => \sprintf('La règle « garder ses créneaux de saison » %s est permanente : elle n\'existe que datée, pour la période qui la demande.', (string) $id),
            $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT c.id FROM "constraint" c JOIN schedule_plan p ON p.id = c.schedule_plan_id WHERE c.family = \'SEASON_SLOTS\' AND c.calendar_entry_id IS NULL ORDER BY c.id',
            ),
        );
    }

    /** @return list<string> ce qui n'est pas converti dans le club */
    private function unconverted(): array
    {
        $missing = array_map(
            static fn (array $plan): string => \sprintf('Le planning de période %s porte encore des lignes de règle.', $plan['id']),
            $this->plansWithLines(),
        );
        foreach ($this->keepRulesWithoutPhoto() as $row) {
            $missing[] = \sprintf('La règle « garder ses créneaux de saison » %s n\'a pas sa photo.', $row['id']);
        }

        return $missing;
    }
}
