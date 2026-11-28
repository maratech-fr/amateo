<?php

declare(strict_types=1);

namespace App\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\VenueTravelRuleSettingResource;
use App\Entity\ImplicitRuleSetting;
use App\Enum\RuleIntensity;
use App\Plans\SoclePlan;
use App\Repository\ImplicitRuleSettingRepository;
use App\Service\ScheduleConstraintBuilder;
use App\Service\SeasonResolver;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Sert le levier de trajet d'un plan (lot 9) : `?schedulePlanId=` nomme un plan de période, son absence le planning de
 * saison. La règle servie est la ligne `travelTime` des réglages de règles de CE plan ; le planning de saison sans
 * ligne sert les défauts (souhaitée, 20 et 20 minutes). Un plan inconnu, d'un autre club ou d'une autre saison que
 * celle de la requête rend 404, sans rien dire de son existence ; un identifiant mal formé rend 400.
 *
 * @implements ProviderInterface<VenueTravelRuleSettingResource>
 */
final class VenueTravelRuleSettingStateProvider implements ProviderInterface
{
    use ReadsUuidQueryParamTrait;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly ImplicitRuleSettingRepository $repository,
        private readonly SeasonResolver $seasonResolver,
        private readonly SoclePlan $soclePlan,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?VenueTravelRuleSettingResource
    {
        // Revue sécurité 2026-08-26 (F-1) : la clé du chemin est VÉRIFIÉE — toute
        // autre chaîne fait 404 au lieu d'aliaser silencieusement l'unique réglage
        // (le piège du jour où une 2ᵉ clé existera, et l'OpenAPI cesse de mentir).
        if (VenueTravelRuleSettingResource::RULE_KEY !== ($uriVariables['ruleKey'] ?? null)) {
            return null;
        }
        $request = $this->requestStack->getCurrentRequest();
        $requestedPlanId = $request instanceof Request ? $this->uuidQueryParam($request, 'schedulePlanId') : null;
        [$clubId, $seasonId] = $this->resolveScope();
        if (null === $clubId || null === $seasonId) {
            return null;
        }

        $planId = $this->soclePlan->fromApi($requestedPlanId, $seasonId);
        if (null !== $requestedPlanId && !$this->isPlanOf($planId, $clubId, $seasonId)) {
            return null;
        }

        $stored = $this->repository->travelRuleOfPlan($clubId, $seasonId, $planId);
        if ($stored instanceof ImplicitRuleSetting) {
            $rule = $stored->travelRuleValues();

            return VenueTravelRuleSettingResource::from(RuleIntensity::from($rule['intensity']), $rule['toleranceMinutes'], $rule['defaultMinutes'], false);
        }
        if (!$this->soclePlan->isSeasonPlan($planId)) {
            // Cas impossible : un plan de période reçoit sa règle de trajet à sa naissance. Jamais un repli sur la saison.
            throw new LogicException(\sprintf('Le planning de période %s ne porte pas sa règle de trajet.', $planId));
        }
        $defaults = ScheduleConstraintBuilder::TRAVEL_DEFAULTS;

        return VenueTravelRuleSettingResource::from(RuleIntensity::from($defaults['intensity']), $defaults['toleranceMinutes'], $defaults['defaultMinutes'], true);
    }

    /** Le plan est-il un plan de ce club et de cette saison ? Club et saison en clause explicite (3e couche tenant). */
    private function isPlanOf(string $planId, string $clubId, string $seasonId): bool
    {
        return false !== $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM schedule_plan WHERE id = :pid AND club_id = :club AND season_id = :season',
            ['pid' => $planId, 'club' => $clubId, 'season' => $seasonId],
        );
    }

    /**
     * Le club + la saison du contexte de la requête (stampés par le listener, ou saison courante).
     *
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
