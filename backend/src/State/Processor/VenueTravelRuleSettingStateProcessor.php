<?php

declare(strict_types=1);

namespace App\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\VenueTravelRuleSettingResource;
use App\Dto\VenueTravelRuleSettingInput;
use App\Entity\ImplicitRuleSetting;
use App\Enum\RuleIntensity;
use App\Plans\SoclePlan;
use App\Repository\ImplicitRuleSettingRepository;
use App\Service\ScheduleConstraintBuilder;
use App\Service\SeasonAccessGuard;
use App\Service\SeasonResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Upsert (PUT) du levier de trajet d'un plan (lot 9) : la ligne `travelTime` des réglages de règles du plan nommé par
 * `schedulePlanId`, sinon du planning de saison. Régler un plan ne touche aucun autre plan.
 *
 * Écriture = management, refusée au Membre par le contrôle central (`ClubAccessListener`) avant
 * le 409 de saison archivée (la saison de la requête, puis celle du plan nommé).
 * L'intensité n'accepte que OFF|PREFERRED|HARD ({@see RuleIntensity}) ; toute autre
 * valeur rend 422. Battement toléré (0-60) et temps par défaut (1-120) bornés par le DTO. Un plan inconnu, d'un autre
 * club ou d'une autre saison que celle de la requête rend le même 422 : son existence ne se devine pas.
 *
 * @implements ProcessorInterface<mixed, VenueTravelRuleSettingResource>
 */
final class VenueTravelRuleSettingStateProcessor implements ProcessorInterface
{
    use AssertsSchedulePlanExistsTrait;

    private const string UNKNOWN_PLAN = 'Ce planning n\'existe plus — rechargez la page.';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly ImplicitRuleSettingRepository $repository,
        private readonly SeasonResolver $seasonResolver,
        private readonly SeasonAccessGuard $seasonAccessGuard,
        private readonly SoclePlan $soclePlan,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): VenueTravelRuleSettingResource
    {
        // Revue sécurité 2026-08-26 (F-1) : même garde que le provider — une clé
        // inconnue fait 404, jamais une écriture aliasée sur le réglage réel.
        if (VenueTravelRuleSettingResource::RULE_KEY !== ($uriVariables['ruleKey'] ?? null)) {
            throw new NotFoundHttpException('Réglage inconnu.');
        }
        $request = $this->requestStack->getCurrentRequest();

        $this->seasonAccessGuard->assertWritable($request);

        [$clubId, $seasonId] = $this->resolveScope();
        if (null === $clubId || null === $seasonId) {
            throw new NotFoundHttpException('Ressource introuvable.');
        }

        \assert($data instanceof VenueTravelRuleSettingInput);

        $planId = $this->soclePlan->fromApi($data->schedulePlanId, $seasonId);
        if (null !== $data->schedulePlanId) {
            // Une chaîne vide passe `Assert\Uuid` : la garde commune la refuse comme un plan inconnu (jamais un 500).
            $this->assertSchedulePlanExists($this->entityManager, $planId);
            $planSeasonId = $this->entityManager->getConnection()->fetchOne(
                'SELECT season_id FROM schedule_plan WHERE id = :pid AND club_id = :club',
                ['pid' => $planId, 'club' => $clubId],
            );
            if (!\is_string($planSeasonId)) {
                throw new UnprocessableEntityHttpException(self::UNKNOWN_PLAN);
            }
            $this->seasonAccessGuard->assertWritable($request, $planSeasonId);
            if ($planSeasonId !== $seasonId) {
                throw new UnprocessableEntityHttpException(self::UNKNOWN_PLAN);
            }
        }

        $intensity = RuleIntensity::tryFrom($data->intensity ?? '')
            ?? throw new UnprocessableEntityHttpException(\sprintf('« %s » n\'est pas une intensité connue. Valeurs acceptées : %s.', $data->intensity ?? '(absente)', implode(', ', RuleIntensity::values())));

        $entity = $this->repository->travelRuleOfPlan($clubId, $seasonId, $planId);
        // Un champ omis garde la valeur rangée (les défauts à la création).
        $current = $entity instanceof ImplicitRuleSetting ? $entity->travelRuleValues() : ScheduleConstraintBuilder::TRAVEL_DEFAULTS;
        $tolerance = $data->toleranceMinutes ?? $current['toleranceMinutes'];
        $default = $data->defaultMinutes ?? $current['defaultMinutes'];
        $entity ??= (new ImplicitRuleSetting)
            ->setClubId($clubId)
            ->setSeasonId($seasonId)
            ->setSchedulePlanId($planId)
            ->setRuleKeyValue(ImplicitRuleSetting::TRAVEL_KEY);
        $entity->setIntensity($intensity);
        $entity->setParams(ImplicitRuleSetting::travelParams($tolerance, $default));

        $this->rejectingConcurrentPlanDeletion(function () use ($entity): void {
            $this->entityManager->persist($entity);
            $this->entityManager->flush();
        });

        return VenueTravelRuleSettingResource::from($intensity, $tolerance, $default, false);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveScope(): array
    {
        $request = $this->requestStack->getCurrentRequest();
        $clubId = $request?->attributes->get('_club_id');
        if (!\is_string($clubId) || '' === $clubId) {
            return [null, null];
        }

        $seasonId = $request->attributes->get('_season_id') ?? $request->headers->get('X-Season-Id');
        if (!\is_string($seasonId) || '' === $seasonId) {
            $seasonId = $this->seasonResolver->currentSeason($clubId)?->getId();
        }

        return [$clubId, \is_string($seasonId) && '' !== $seasonId ? $seasonId : null];
    }
}
