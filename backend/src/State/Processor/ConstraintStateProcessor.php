<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\ApiResource\ConstraintResource;
use App\Dto\ConstraintInput;
use App\Entity\Coach;
use App\Entity\Constraint;
use App\Entity\Team;
use App\Entity\Venue;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Plans\PlanComposition;
use App\Plans\SeasonSlotPhoto;
use App\Service\ClosurePinRemover;
use App\Service\ConstraintConfigValidator;
use App\Service\ManagementAccessGuard;
use App\Service\SchedulePlanProvisioner;
use App\Service\SeasonAccessGuard;
use App\Service\SeasonResolver;
use App\Service\TeamTagResolver;
use App\Service\TeamTagService;
use Doctrine\ORM\EntityManagerInterface;
use Error;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * @extends AbstractStateProcessor<Constraint, ConstraintInput, ConstraintResource>
 */
class ConstraintStateProcessor extends AbstractStateProcessor
{
    /** Vrai quand l'écriture en cours crée la règle (POST) ; lu par {@see afterPersist}. */
    private bool $createdByThisWrite = false;

    public function __construct(
        EntityManagerInterface $entityManager,
        RequestStack $requestStack,
        SeasonResolver $seasonResolver,
        SeasonAccessGuard $seasonAccessGuard,
        ManagementAccessGuard $managementAccessGuard,
        private readonly ConstraintConfigValidator $configValidator,
        private readonly TeamTagResolver $tagResolver,
        private readonly ClosurePinRemover $closurePinRemover,
        private readonly SchedulePlanProvisioner $schedulePlanProvisioner,
        private readonly TeamTagService $tagService,
        private readonly PlanComposition $planComposition,
        private readonly SeasonSlotPhoto $seasonSlotPhoto,
    ) {
        parent::__construct($entityManager, $requestStack, $seasonResolver, $seasonAccessGuard, $managementAccessGuard);
    }

    protected function getEntityClass(): string
    {
        return Constraint::class;
    }

    // Plus d'afterPersist ici : depuis « le plan de période naît du geste d'Adapter » le plan
    // n'est pas encore créé au POST de la datée `venue_closed`, donc le recalage de nom qui
    // vivait ici était INOPÉRANT (0 ligne touchée). Et il n'a plus d'objet : le nom du plan de
    // période naît désormais du TITRE de son entrée de calendrier (décision fondateur 2026-08-23),
    // il n'y a plus de nom générique à recaler quand le gymnase devient connu.

    /**
     * Lot 4, PR 4 — un créateur de règle permanente passe par la porte des lignes (rejouable, ne touche aucune ligne
     * existante). Bulle, PR 3b : une règle ajoutée au planning de saison n'entre dans aucune période déjà née ; une
     * période née ensuite en prend la copie (ADR-0008).
     *
     * @param Constraint $entity
     */
    protected function afterPersist(object $entity): void
    {
        if ($this->createdByThisWrite && null === $entity->getCalendarEntryId()) {
            $this->planComposition->ensureLines($entity->getSeasonId());
        }
        // Bulle, PR 3b — « Garder ses créneaux de saison » retient la photo du jour de sa création (ADR-0008 décision 7).
        if ($this->createdByThisWrite && ConstraintFamily::SEASON_SLOTS === $entity->getFamily()) {
            $this->seasonSlotPhoto->take($entity);
            $this->entityManager->flush();
        }
        $this->createdByThisWrite = false;
    }

    /**
     * « Enregistrer une fermeture vaut geste » (chantier « Fermetures de gymnase », C3bis) — le POST
     * de la contrainte `venue_closed` rattachée à une entrée de calendrier COMPLÈTE la fermeture
     * (l'entrée seule ne ferme rien) : dans la MÊME transaction, sous le verrou des fenêtres du club,
     * {@see ClosurePinRemover} retire des plans de période qui gouvernent les dates nouvellement
     * fermées les verrous HARD et les réservations au gymnase fermé — et la réponse dit `removed`.
     * Une génération en vol → 409 `generation_in_progress`, rien d'écrit (pas même la contrainte).
     *
     * @param ConstraintInput $input
     */
    protected function processPost(object $input, ?string $clubId, ?string $seasonId): object
    {
        $resolvedSeasonId = $this->resolveSeasonId($clubId, $seasonId);
        if (null === $clubId || null === $resolvedSeasonId || null === $input->calendarEntryId
            || ConstraintFamily::FACILITY->value !== $input->family || 'venue_closed' !== ($input->config['type'] ?? null)) {
            return parent::processPost($input, $clubId, $seasonId);
        }

        return $this->entityManager->wrapInTransaction(function () use ($input, $clubId, $seasonId, $resolvedSeasonId): ConstraintResource {
            $this->schedulePlanProvisioner->lockClubWindows($clubId, $resolvedSeasonId);
            $before = $this->closurePinRemover->closedDatesSnapshot($clubId, $resolvedSeasonId);

            $output = parent::processPost($input, $clubId, $seasonId);

            $new = $this->closurePinRemover->newClosedDatesSince($clubId, $resolvedSeasonId, $before);
            $output->removed = $this->closurePinRemover->applyAll($clubId, $resolvedSeasonId, $new, array_fill_keys(array_keys($new), $output->id));

            return $output;
        });
    }

    /**
     * @param ConstraintInput $input
     */
    protected function createEntityFromInput(object $input): Constraint
    {
        $this->createdByThisWrite = true;
        $entity = new Constraint;
        // Rangée au planning de saison de la saison de la requête, datée comprise (bulle, PR 3a) : aucun champ ne laisse
        // choisir le plan.
        $entity->setSchedulePlanId($this->seasonPlanOfRequest());
        $entity->setName($input->name ?? '');
        $entity->setDescription($input->description);
        $entity->setScope($this->parseScope($input->scope));
        // Une règle de tout le club ne vise rien : une cible envoyée est effacée, comme à la mise à jour.
        $entity->setScopeTargetId(ConstraintScope::CLUB === $entity->getScope() ? null : $input->scopeTargetId);
        $entity->setFamily($this->parseFamily($input->family));
        $entity->setRuleType($this->parseRuleType($input->ruleType));
        if (ConstraintFamily::SEASON_SLOTS === $entity->getFamily()) {
            // Bulle, PR 3b — la photo ne vaut que pour la période qui la demande : une règle « garder ses créneaux » est
            // toujours datée. Son réglage est la photo du serveur, prise après l'écriture ({@see afterPersist}) : un
            // réglage envoyé est ignoré.
            if (null === $input->calendarEntryId) {
                $this->refuse('« Garder ses créneaux de saison » se demande pour une période : datez la règle.');
            }
            $entity->setConfig([]);
        } else {
            // SEC-13 : le `config` était le seul champ sans contrôle — une clé mal
            // orthographiée entrait en base et le solveur l'ignorait en silence.
            $this->assertConfigIsValid($entity->getFamily(), $input->config ?? []);
            $entity->setConfig($input->config ?? []);
        }
        $entity->setCreatedBy($input->createdBy);
        $entity->setSource($input->source);
        $entity->setSourceOccurrenceId($input->sourceOccurrenceId);
        $entity->setCalendarEntryId($input->calendarEntryId);
        $entity->setIsActive($input->isActive ?? true);
        $entity->setSortOrder($input->sortOrder ?? 0);
        $this->assertPreferredVenueIsNotMandatory($entity);
        $this->assertClosedVenueBelongsToTheClub($entity);
        $this->assertScopeTargetBelongsToTheClub($entity);

        return $entity;
    }

    /**
     * @param Constraint      $entity
     * @param ConstraintInput $input
     */
    protected function updateEntityFromInput(object $entity, object $input): void
    {
        // Correction E2b — la porte DÉROBÉE : une fermeture rattachée à une entrée de calendrier ne
        // change ni de gymnase ni de dates par ici (on fermerait sans rien retirer) ; elle se
        // modifie depuis le calendrier, où le retrait s'annonce puis s'applique.
        $attachedClosure = $this->isVenueClosed($entity) && null !== $entity->getCalendarEntryId();
        $closureBefore = $attachedClosure ? $this->closureIdentity($entity) : null;
        // Bulle, PR 3b — une photo ne naît qu'à la création d'une règle datée : aucune écriture ne fait passer une règle
        // vers « garder ses créneaux de saison », ni l'en fait sortir.
        $keepsSeasonSlots = $this->keepsSeasonSlots($entity);
        if (null !== $input->family && $keepsSeasonSlots !== (ConstraintFamily::SEASON_SLOTS === $this->parseFamily($input->family))) {
            $this->refuse('« Garder ses créneaux de saison » ne se change pas en une autre règle, ni l\'inverse : supprimez-la et créez la nouvelle.');
        }
        $previousTargetId = $entity->getScopeTargetId();
        if (null !== $input->name) {
            $entity->setName($input->name);
        }
        if (null !== $input->description) {
            $entity->setDescription($input->description);
        }
        if (null !== $input->scope) {
            $entity->setScope($this->parseScope($input->scope));
        }
        if (null !== $input->scopeTargetId) {
            $entity->setScopeTargetId($input->scopeTargetId);
        }
        // Invariant: a CLUB-scoped constraint has NO target. A PUT that widens a
        // TEAM/COACH rule to CLUB sends scopeTargetId=null, but a null field means
        // "leave unchanged" above — so clear it explicitly, else a stale target id
        // survives with scope=CLUB (mis-read by expandClosedVenues, ScheduleConstraintBuilder).
        if (ConstraintScope::CLUB === $entity->getScope()) {
            $entity->setScopeTargetId(null);
        }
        if (null !== $input->family) {
            $entity->setFamily($this->parseFamily($input->family));
        }
        if (null !== $input->ruleType) {
            $entity->setRuleType($this->parseRuleType($input->ruleType));
        }
        if (null !== $input->config && !$keepsSeasonSlots) {
            // La famille FINALE, pas celle du payload : un PUT peut changer l'une
            // sans l'autre, et un `config` valide pour TIME ne l'est pas pour DAY.
            // Le réglage d'une règle « garder ses créneaux » est la photo du serveur : un réglage envoyé est ignoré.
            $this->assertConfigIsValid($entity->getFamily(), $input->config);
            $entity->setConfig($input->config);
        }
        if (null !== $input->createdBy) {
            $entity->setCreatedBy($input->createdBy);
        }
        if (null !== $input->source) {
            $entity->setSource($input->source);
        }
        if (null !== $input->sourceOccurrenceId) {
            $entity->setSourceOccurrenceId($input->sourceOccurrenceId);
        }
        if (null !== $input->calendarEntryId) {
            // Lot 6, PR 8b — une copie de période (seules les copies prises à la naissance d'un plan portent
            // `copiedFromId`) ne change jamais d'entrée : datée d'une autre, elle quitterait sa période et entrerait
            // dans la sélection d'une autre sous l'identifiant moteur de sa copie à elle.
            if (null !== $entity->getCopiedFromId() && $input->calendarEntryId !== $entity->getCalendarEntryId()) {
                $this->refuse('Une règle copiée dans une période reste à cette période : elle ne se date pas d\'une autre entrée du calendrier.');
            }
            // Bulle, PR 3b — dater une règle du planning de saison ne touche aucune période : chacune garde la copie
            // prise à sa naissance (ADR-0008).
            $entity->setCalendarEntryId($input->calendarEntryId);
        }
        // Bulle, PR 3b — changer l'équipe visée est une demande modifiée : la photo est reprise, sur la version en
        // vigueur du jour. Renommer, éteindre ou rallumer la garde.
        if ($keepsSeasonSlots && $entity->getScopeTargetId() !== $previousTargetId) {
            $this->seasonSlotPhoto->take($entity);
        }
        if (null !== $input->isActive) {
            $entity->setIsActive($input->isActive);
        }
        if (null !== $input->sortOrder) {
            $entity->setSortOrder($input->sortOrder);
        }
        $this->assertPreferredVenueIsNotMandatory($entity);
        if (null !== $closureBefore && $closureBefore !== $this->closureIdentity($entity)) {
            $this->refuse('Modifiez la fermeture depuis le calendrier.');
        }
        $this->assertClosedVenueBelongsToTheClub($entity);
        $this->assertScopeTargetBelongsToTheClub($entity);
    }

    /**
     * @param Constraint $entity
     */
    protected function mapEntityToOutput(object $entity): ConstraintResource
    {
        return ConstraintResource::fromEntity($entity);
    }

    /**
     * La règle est-elle « garder ses créneaux de saison » ? Une entité partielle de test unitaire n'a pas toujours sa
     * famille : elle ne l'est pas.
     */
    private function keepsSeasonSlots(Constraint $entity): bool
    {
        try {
            return ConstraintFamily::SEASON_SLOTS === $entity->getFamily();
        } catch (Error) {
            return false;
        }
    }

    private function isVenueClosed(Constraint $entity): bool
    {
        return 'venue_closed' === ($entity->getConfig()['type'] ?? null);
    }

    /** Ce qui fait l'identité d'une fermeture : son gymnase et ses dates. */
    private function closureIdentity(Constraint $entity): string
    {
        $config = $entity->getConfig();

        return \sprintf('%s|%s|%s|%s', $entity->getScopeTargetId() ?? '', \is_scalar($config['startDate'] ?? null) ? (string) $config['startDate'] : '', \is_scalar($config['endDate'] ?? null) ? (string) $config['endDate'] : '', $this->isVenueClosed($entity) ? 'closed' : 'other');
    }

    /**
     * Une fermeture ne vise qu'un gymnase DU CLUB : le `TenantFilter` borne la lecture, un gymnase
     * d'un autre club se signale inconnu (422), jamais une fermeture qui pendrait sur un tiers.
     */
    private function assertClosedVenueBelongsToTheClub(Constraint $entity): void
    {
        if (!$this->isVenueClosed($entity)) {
            return;
        }
        $venueId = $entity->getScopeTargetId();
        if (null !== $venueId && !$this->entityManager->getRepository(Venue::class)->findOneBy(['id' => $venueId]) instanceof Venue) {
            $this->refuse('Le gymnase de cette fermeture est inconnu du club.');
        }
    }

    /**
     * La cible d'une règle (`scopeTargetId`, selon la portée : une équipe, un entraîneur, un gymnase) appartient au club
     * ET à la saison de la requête, jugée sur l'état FINAL, à la création comme à la mise à jour. Aucune clé étrangère ne
     * tient cette colonne : la lecture sous les filtres tenant et saison (`findOneBy`, jamais `find()` qui sert l'identity
     * map et saute les filtres) rend null pour l'objet d'un autre club ou d'une autre saison, qui se signale inconnu
     * (422). Une fermeture garde son propre message ({@see assertClosedVenueBelongsToTheClub}).
     */
    private function assertScopeTargetBelongsToTheClub(Constraint $entity): void
    {
        $targetId = $entity->getScopeTargetId();
        if (null === $targetId || ConstraintScope::CLUB === $entity->getScope() || $this->isVenueClosed($entity)) {
            return;
        }
        [$class, $message] = match ($entity->getScope()) {
            ConstraintScope::TEAM => [Team::class, 'Équipe inconnue pour ce club.'],
            ConstraintScope::COACH => [Coach::class, 'Entraîneur inconnu pour ce club.'],
            default => [Venue::class, 'Gymnase inconnu pour ce club.'],
        };
        if (null === $this->entityManager->getRepository($class)->findOneBy(['id' => $targetId])) {
            $this->refuse($message);
        }
    }

    /**
     * D1 — « préférer ce gymnase » (preferredVenueId) est TOUJOURS une préférence
     * (PREFERRED) : jamais un must. L'obligatoire, c'est le mode « impose »
     * (forcedVenueId). On refuse à la SOURCE une préférence de gymnase épinglée
     * HARD (le wizard n'en émet plus, mais un script/une donnée legacy pourrait) —
     * garde sur l'état FINAL, create comme update.
     */
    private function assertPreferredVenueIsNotMandatory(Constraint $entity): void
    {
        // `config` (défaut `[]`) est testé en PREMIER : sans la clé, on ne touche pas aux
        // propriétés typées `family`/`ruleType` — inutile ici, et non initialisées sur une
        // entité partielle de test unitaire.
        if (!\array_key_exists('preferredVenueId', $entity->getConfig())) {
            return;
        }
        if (ConstraintFamily::FACILITY === $entity->getFamily()
            && RuleIntensity::HARD === $entity->getRuleType()
        ) {
            $this->refuse('Une préférence de gymnase ne peut pas être obligatoire — choisissez « impose ».');
        }
    }

    /**
     * SEC-13 — refuse un `config` hors liste blanche, en NOMMANT la clé fautive.
     *
     * 422 et non 400 : la requête est bien formée, c'est son contenu métier qui
     * est irrecevable — même sémantique que les autres refus de validation de
     * l'API. Le message est destiné au gestionnaire ET au développeur : il liste
     * les réglages acceptés pour la famille, ce qui suffit à corriger une faute
     * de frappe sans ouvrir le code.
     *
     * @param array<string, mixed> $config
     */
    private function assertConfigIsValid(ConstraintFamily $family, array $config): void
    {
        $errors = $this->configValidator->errors($family, $config);
        if ([] !== $errors) {
            throw new UnprocessableEntityHttpException(implode(' ', $errors));
        }

        $this->assertVenuesExist($config);
        $this->assertTagsResolve($config);
    }

    /**
     * P2-29 D10 — la NOUVELLE forme de ciblage par tag (`targetTags`/`excludeTags`) est
     * jugée CONTRE LA SAISON COURANTE : un groupe inconnu du club, ou une résolution vide
     * (intersection sans équipe commune, exclusion qui vide la cible), sont refusés à
     * l'écriture — le gestionnaire saurait tout de suite que la contrainte n'aurait aucun
     * effet, au lieu de la découvrir muette au solve.
     *
     * ⚠ Le legacy `targetTag` (un seul tag) GARDE son comportement : aucune validation DB,
     * rétro-compat stricte — un tag inconnu y reste un NO-OP + warning au build. La nouvelle
     * forme seule (présence de `targetTags`/`excludeTags`) déclenche ce contrôle.
     *
     * Un groupe est un nom du catalogue fermé, le même pour tous les clubs : il est connu même
     * quand aucune étiquette n'est enregistrée (elles se calculent à la lecture). Le refus
     * « ne désigne aucune équipe » couvre alors le club sans équipe dans ce groupe.
     *
     * @param array<string, mixed> $config
     */
    private function assertTagsResolve(array $config): void
    {
        $isNewForm = \array_key_exists('targetTags', $config) || \array_key_exists('excludeTags', $config);
        if (!$isNewForm) {
            return;
        }

        $request = $this->requestStack->getCurrentRequest();
        $clubId = $request?->attributes->get('_club_id');
        if (!\is_string($clubId) || '' === $clubId) {
            return; // hors contexte HTTP tenant (fixtures, CLI) : rien à résoudre ici.
        }
        $rawSeason = $request->attributes->get('_season_id') ?? $request->headers->get('X-Season-Id');
        $seasonId = $this->resolveSeasonId($clubId, \is_string($rawSeason) ? $rawSeason : null);
        if (!\is_string($seasonId) || '' === $seasonId) {
            return;
        }

        // Nom hors du catalogue → 422.
        foreach ([...TeamTagResolver::targetTagNames($config), ...TeamTagResolver::excludeTagNames($config)] as $tagName) {
            if (!$this->tagService->isCatalogName($tagName)) {
                throw new UnprocessableEntityHttpException(\sprintf('Le groupe « %s » n\'existe pas dans ce club.', $tagName));
            }
        }

        // Résolution vide contre la saison courante → 422 nommant les groupes.
        $seasonTeamIds = array_map(
            static fn (Team $team): string => $team->getId(),
            $this->entityManager->getRepository(Team::class)->findBy(['clubId' => $clubId, 'seasonId' => $seasonId]),
        );
        if ([] === $this->tagResolver->resolveConstraintTeamIds($config, $seasonId, $clubId, $seasonTeamIds)) {
            throw new UnprocessableEntityHttpException(\sprintf('Le ciblage « %s » ne désigne aucune équipe cette saison — la contrainte n\'aurait aucun effet.', TeamTagResolver::tagTargetLabel($config)));
        }
    }

    /**
     * AUD-BCK-13 — un UUID de gymnase du `config` était validé EN FORME seulement.
     *
     * ⚑ Mesuré sur le moteur avant d'écrire une ligne : un `forcedVenueId` qui ne
     * correspond à aucun gymnase du payload fait forcer à 0 **toutes** les affectations de
     * l'équipe (`add_forced_venue_constraints` : « quand un gymnase est imposé, tous les
     * autres sont fixés à 0 » — et aucun n'est celui-là). Résultat observé : `completed`,
     * **zéro créneau**, l'équipe absente du planning.
     *
     * ⚠ Et le diagnostic ment sur la cause. Il tombe bien en ERROR, mais annonce « tous les
     * créneaux compatibles étaient déjà occupés par des équipes plus prioritaires, ou en
     * conflit avec ses contraintes (coach indisponible, gymnase fermé, jour interdit) » —
     * quatre pistes, toutes fausses. Le gestionnaire chercherait une indisponibilité qui
     * n'existe pas.
     *
     * Aucune fuite : RLS borne la lecture, un UUID étranger ne rend rien. Le défaut est
     * qu'on ENREGISTRE une contrainte inapplicable au lieu de la refuser tout de suite.
     *
     * @param array<string, mixed> $config
     */
    private function assertVenuesExist(array $config): void
    {
        // La liste des clés porteuses d'un uuid de gymnase se DÉRIVE du SPEC du
        // validateur (`uuidKeys()`), jamais d'une copie : c'est déjà le foyer que D-??
        // avait établi après avoir trouvé deux listes divergentes ailleurs.
        foreach ($this->configValidator->uuidKeys() as $key) {
            $venueId = $config[$key] ?? null;
            if (!\is_string($venueId) || '' === $venueId) {
                continue;
            }

            // ⚑ Aucun `clubId` passé ici, et c'est VOULU : le `TenantFilter` Doctrine est
            // déjà actif (listener priorité 7, après le firewall) et borne la requête au
            // club courant. Un gymnase d'un autre club ne se trouve donc pas, et se
            // signale comme INCONNU — jamais comme « interdit », ce qui révélerait son
            // existence. Re-filtrer à la main dupliquerait la frontière tenant et ferait
            // croire qu'elle se tient ici.
            $venue = $this->entityManager->getRepository(Venue::class)->findOneBy(['id' => $venueId]);
            if (!$venue instanceof Venue) {
                throw new UnprocessableEntityHttpException(\sprintf('« %s » désigne un gymnase inconnu (%s). Une contrainte qui impose un gymnase inexistant rend l\'équipe impossible à placer, sans que le planning le dise.', $key, $venueId));
            }
        }
    }

    /**
     * AUD-BCK-12 — ces trois champs retombaient EN SILENCE sur CLUB / TIME / HARD.
     *
     * ⚑ **Le finding est réfuté sur le chemin réel** : `ConstraintInput` porte
     * `Assert\NotBlank` + `Assert\Choice` sur les trois, donc un `family` fautif est
     * rejeté en 422 par le validateur AVANT d'atteindre ce processeur — mesuré, pas
     * déduit (`ConstraintApiTest::testAnInvalidEnumValueIsRefusedNeverSilentlyCoerced`).
     * Le repli était donc inatteignable, pas dangereux.
     *
     * ⚠ Il restait néanmoins **muet sur sa propre inutilité** : rien ne reliait le repli à
     * la validation qui le rend mort. Le jour où un `Assert\Choice` saute — un DTO
     * réécrit, une famille ajoutée sans son entrée — une contrainte « DAYS » deviendrait
     * une contrainte TIME, enregistrée, envoyée au solveur, et honorée comme telle. Le
     * gestionnaire aurait posé une règle de jour et obtenu une règle d'heure, sans un mot.
     *
     * Défense en profondeur : on échoue bruyamment. Cette exception ne peut pas se
     * déclencher aujourd'hui ; c'est exactement ce qu'on veut d'un filet.
     */
    private function parseScope(?string $value): ConstraintScope
    {
        return ConstraintScope::tryFrom($value ?? '') ?? throw $this->unknownEnumValue('scope', $value, ConstraintScope::values());
    }

    private function parseFamily(?string $value): ConstraintFamily
    {
        return ConstraintFamily::tryFrom($value ?? '') ?? throw $this->unknownEnumValue('family', $value, ConstraintFamily::values());
    }

    private function parseRuleType(?string $value): RuleIntensity
    {
        $accepted = RuleIntensity::withoutOff();

        return null !== $value && \in_array($value, $accepted, true) ? RuleIntensity::from($value) : throw $this->unknownEnumValue('ruleType', $value, $accepted);
    }
}
