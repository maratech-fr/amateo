<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CalendarEntry;
use App\Entity\Constraint;
use App\Entity\Team;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintScope;
use App\Plans\InForce;
use App\Plans\PlanComposition;
use App\Plans\SoclePlan;
use App\Repository\ConstraintRepository;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Psr\Log\LoggerInterface;

/**
 * P2-14 — LA source unique de « quelles contraintes partent au solveur pour cette
 * période ». Avant, la réponse vivait en DEUX exemplaires entretenus à la main :
 * `ScheduleConstraintBuilder::buildForPlan` (le payload) et
 * `ValidateConstraintsController::constraintsForPeriod` (le gate pré-solve) — dont les
 * commentaires assumaient l'aveu (« miroir EXACT du filtre gymnases »). Deux endroits
 * qui répondent à la même question, c'est le motif qui a produit 40 défauts en 4 rounds
 * sur la bascule ADR-0002 ; ici il avait déjà produit deux divergences réelles, alignées
 * par cette classe :
 *
 * - une contrainte DATÉE visant une équipe désactivée restait validée par le gate alors
 *   que le payload la filtrait (le gate ne filtrait que les permanentes).
 *
 * (D1, décision fondateur lecture 1 : « impose Y au groupe X » ne réserve plus le gymnase
 * aux autres équipes — le builder n'émet plus de lignes « interdit hors tag », le gate ne
 * garde plus une CLUB+tag que par ses lignes PAR ÉQUIPE.)
 *
 * La sélection opère sur les ENTITÉS — ce dont le gate a besoin (`validate()`,
 * `detectConflicts()`, ids d'erreurs). Le builder sérialise ensuite `kept` et garde ses
 * post-filtres sur lignes SÉRIALISÉES en défense en profondeur (ils attrapent les
 * expansions par équipe, invisibles au niveau entité).
 */
final class PeriodConstraintSelector
{
    private const TAG_KEEP = 'keep';

    private const TAG_DROP_DISABLED_VENUE = 'drop_disabled_venue';

    private const TAG_DROP_INERT = 'drop_inert';

    public function __construct(
        private readonly ConstraintRepository $constraintRepository,
        private readonly TeamTagResolver $tagResolver,
        private readonly PlanVenueClosures $planVenueClosures,
        private readonly LoggerInterface $logger,
        private readonly ConstraintConfigValidator $configValidator,
        private readonly PlanComposition $planComposition,
        private readonly SoclePlan $soclePlan,
        private readonly EntityManagerInterface $entityManager,
        private readonly InForce $inForce,
    ) {}

    /**
     * La sélection d'un plan de période, lue sur le plan : son club, sa saison et son entrée de calendrier.
     *
     * @param list<Team>|null $clubSeasonTeams les équipes du club/saison si l'appelant
     *                                         les a DÉJÀ chargées (le builder les charge
     *                                         pour le payload) — évite une requête doublon
     */
    public function selectForPlan(string $schedulePlanId, ?array $clubSeasonTeams = null): PlanSelection
    {
        $plan = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT club_id, season_id, calendar_entry_id FROM schedule_plan WHERE id = :pid',
            ['pid' => $schedulePlanId],
        );
        if (false === $plan || null === $plan['calendar_entry_id']) {
            throw new LogicException(\sprintf('Le plan %s n\'a pas d\'entrée de calendrier.', $schedulePlanId));
        }
        $clubId = (string) $plan['club_id'];
        $seasonId = (string) $plan['season_id'];
        $entry = $this->entityManager->getRepository(CalendarEntry::class)->find((string) $plan['calendar_entry_id']);
        if (!$entry instanceof CalendarEntry) {
            throw new LogicException(\sprintf('L\'entrée de calendrier du plan %s est introuvable.', $schedulePlanId));
        }

        $periodType = $entry->getPeriodType();
        if (!\in_array($periodType, [CalendarEntryPeriodType::CLOSURE, CalendarEntryPeriodType::HOLIDAY], true)) {
            throw new LogicException('Period constraint selection supports only closure and holiday periods.');
        }

        // P2-59 — modèle FAIT/GENÈSE : un plan lit SES genèses (pendues à l'entrée-enfant)
        // ∪ les faits de SA mère (source unique CalendarEntry::datedConstraintSourceIds).
        // Une racine lit ses seules datées. findBy avec une liste → IN.
        /** @var list<Constraint> $dated */
        $dated = $this->constraintRepository->findBy(['calendarEntryId' => $entry->datedConstraintSourceIds(), 'clubId' => $clubId]);

        // Lot 4, PR 4 — les règles de saison appliquées par le plan, lues sur ses lignes (une par contrainte permanente,
        // au défaut de la nature tant que le gestionnaire ne l'a pas cochée ou décochée) ; une ligne manquante lève.
        $ruleLines = $this->planComposition->constraintsOf($schedulePlanId);

        // Lot 4, PR 3a — les équipes du plan, lues sur ses lignes : écartée = la ligne ne participe pas ; séances et
        // plafond « propres à la période » = ceux d'une ligne qui diffèrent de la ligne du socle.
        $deactivatedTeamIds = [];
        $sessionOverrides = [];
        $maxPerDayOverrides = [];
        $socleLines = $this->planComposition->teamsOf($this->soclePlan->idOf($seasonId));
        foreach ($this->planComposition->teamsOf($schedulePlanId) as $teamId => $line) {
            if (!$line->isParticipating()) {
                $deactivatedTeamIds[$teamId] = true;
            }
            $socle = $socleLines[$teamId] ?? null;
            if (null === $socle || $line->getSessionsPerWeek() !== $socle->getSessionsPerWeek()) {
                $sessionOverrides[$teamId] = $line->getSessionsPerWeek();
            }
            if (null === $socle || $line->getMaxSessionsPerDay() !== $socle->getMaxSessionsPerDay()) {
                $maxPerDayOverrides[$teamId] = $line->getMaxSessionsPerDay();
            }
        }

        // L'ÉTAT EFFECTIF (gymnases désactivés + jours effectivement fermés) vient de la MAISON
        // UNIQUE `PlanVenueClosures` : le gate et le payload le partagent PAR CONSTRUCTION via la
        // sélection, jamais deux calculs. `disabledVenueIds` (mode DISABLED) reste ce qui SORT un
        // gymnase entier ; les jours fermés composés (incident × masque) servent au filtre créneaux.
        $effectiveState = $this->planVenueClosures->effectiveStateForEntry($entry, $schedulePlanId);
        $disabledVenueIds = $effectiveState['disabledVenueIds'];
        $effectiveClosedWeekdaysByVenue = $effectiveState['effectiveClosedWeekdaysByVenue'];

        $activeTeamIds = [];
        $allSeasonTeamIds = [];
        foreach ($clubSeasonTeams ?? $this->inForce->rows($seasonId, Team::class) as $team) {
            $allSeasonTeamIds[] = $team->getId();
            if (!isset($deactivatedTeamIds[$team->getId()])) {
                $activeTeamIds[$team->getId()] = true;
            }
        }

        // Une règle de saison part si la ligne du plan dit qu'elle s'applique. Le défaut d'une ligne vient de la nature
        // du plan (`SchedulePlanType::keepsSocleConstraintByDefault`) : fermeture, tout ; vacances (reprise), seules les
        // règles de tout le club (décision fondateur 2026-10-10) ; la coche du gestionnaire dévie du défaut dans les deux
        // sens. Les STRUCTURES — blocs de mutualisation, liens coach↔équipe, coach↔joueur, passerelles — passent hors de
        // ce sélecteur (elles ne sont pas des `Constraint`) et ne changent donc pas.
        $permanent = [];
        $deadRules = null;
        foreach ($this->inForce->rows($seasonId, Constraint::class) as $constraint) {
            if (null !== $constraint->getCalendarEntryId()) {
                continue; // une datée n'est pas une règle de saison
            }
            // Bulle, PR 2 — une règle que l'en vigueur porte encore mais que la suppression d'une équipe, d'un gymnase ou
            // d'un coach a emportée (ses lignes avec elle) n'a plus de ligne : elle est écartée, jamais une levée.
            if (!isset($ruleLines[$constraint->getId()]) && isset(($deadRules ??= $this->inForce->deadRuleIds($seasonId))[$constraint->getId()])) {
                continue;
            }
            $line = $ruleLines[$constraint->getId()] ?? throw new LogicException(\sprintf('La contrainte %s n\'a pas de ligne dans le plan %s.', $constraint->getId(), $schedulePlanId));
            if ($line->applies()) {
                $permanent[] = $constraint;
            }
        }

        $kept = [];
        $droppedForDisabledVenue = [];
        $droppedForInertTag = [];
        $partiallyAppliedForDisabledVenue = [];
        foreach ([...$permanent, ...$dated] as $constraint) {
            // Équipe désactivée : sa contrainte TEAM ne produit aucune ligne — permanente
            // OU datée (le gate ne filtrait que les permanentes : divergence alignée ici).
            if (ConstraintScope::TEAM === $constraint->getScope() && isset($deactivatedTeamIds[$constraint->getScopeTargetId() ?? ''])) {
                continue;
            }

            // Une CLUB+targetTag a son propre verdict : ses LIGNES ne portent pas toutes
            // la config d'origine (les « interdit hors tag » la remplacent), donc ni le
            // filtre gymnase ni le filtre équipe ci-dessus ne disent seuls si elle émet
            // encore quelque chose (revue #340 round 1 — un drop entité aveugle effaçait
            // l'exclusivité de gymnase dédié quand une clé SECONDAIRE visait un gymnase
            // désactivé, un cas que le post-filtre par ligne préservait).
            $config = $constraint->getConfig();
            if (ConstraintScope::CLUB === $constraint->getScope() && TeamTagResolver::targetsTags($config)) {
                switch ($this->clubTagVerdict($constraint, $clubId, $seasonId, $activeTeamIds, $disabledVenueIds, $allSeasonTeamIds)) {
                    case self::TAG_KEEP:
                        $kept[] = $constraint;
                        // KEEP ne veut pas dire INTACTE (revue #340 round 2) : si ses lignes
                        // PAR ÉQUIPE meurent parce qu'une clé de config vise un gymnase
                        // désactivé, seule l'exclusivité du gymnase dédié survit — l'ancien
                        // gate avertissait ce cas, on ne le laisse pas redevenir muet.
                        $partialVenueId = $this->disabledVenueNamedBy($constraint, $disabledVenueIds);
                        if (null !== $partialVenueId) {
                            $partiallyAppliedForDisabledVenue[] = ['constraint' => $constraint, 'venueId' => $partialVenueId];
                        }
                        break;
                    case self::TAG_DROP_DISABLED_VENUE:
                        $droppedForDisabledVenue[] = ['constraint' => $constraint, 'venueId' => (string) $this->disabledVenueNamedBy($constraint, $disabledVenueIds)];
                        break;
                    default: // TAG_DROP_INERT
                        // Miroir du log que le builder émettait à la sérialisation — l'entité
                        // ne l'atteignant plus, le silence reviendrait sans lui (revue #340).
                        $this->logger->warning('Tag targeting "{label}" resolves to no active team — constraint {id} dropped from the period selection.', [
                            'label' => TeamTagResolver::tagTargetLabel($config),
                            'id' => $constraint->getId(),
                        ]);
                        // Une DATÉE inerte est un geste explicite du gestionnaire POUR cette
                        // période : la faire disparaître en silence est le motif que le gate
                        // combat (#8, « avertir plutôt que disparaître »). Une permanente
                        // héritée reste silencieuse — comme le gate l'a toujours fait.
                        if (null !== $constraint->getCalendarEntryId()) {
                            $droppedForInertTag[] = $constraint;
                        }
                }

                continue;
            }

            // Gymnase désactivé nommé (scope FACILITY, ou une clé de config) : la
            // contrainte ne partira pas — le gestionnaire en est AVERTI, pas mis devant
            // un silence (raison exposée, le gate en fait son warning).
            $disabledVenueId = $this->disabledVenueNamedBy($constraint, $disabledVenueIds);
            if (null !== $disabledVenueId) {
                $droppedForDisabledVenue[] = ['constraint' => $constraint, 'venueId' => $disabledVenueId];

                continue;
            }
            $kept[] = $constraint;
        }

        return new PlanSelection(
            schedulePlanId: $schedulePlanId,
            kept: $kept,
            droppedForDisabledVenue: $droppedForDisabledVenue,
            droppedForInertTag: $droppedForInertTag,
            partiallyAppliedForDisabledVenue: $partiallyAppliedForDisabledVenue,
            dated: $dated,
            disabledVenueIds: $disabledVenueIds,
            effectiveClosedWeekdaysByVenue: $effectiveClosedWeekdaysByVenue,
            deactivatedTeamIds: $deactivatedTeamIds,
            sessionOverrides: $sessionOverrides,
            maxPerDayOverrides: $maxPerDayOverrides,
        );
    }

    /**
     * Le verdict d'une CLUB+targetTag, calqué sur les LIGNES que le builder émettrait —
     * pas sur l'entité :
     *
     * - lignes PAR ÉQUIPE (config d'origine, moins le tag) : elles survivent s'il reste
     *   une équipe taguée ACTIVE et qu'aucune clé de config ne vise un gymnase désactivé.
     *
     * D1 (décision fondateur lecture 1) : plus aucune ligne « interdit hors tag » — « impose
     * Y au groupe X » ne réserve pas le gymnase aux autres équipes. Une CLUB+tag ne survit
     * donc QUE par ses lignes par équipe.
     *
     * Tag inconnu ou résolution vide : le builder saute la contrainte entière (aucune ligne).
     *
     * P2-29 : passe par le MÊME foyer que le builder (`resolveConstraintTeamIds`) — cibles
     * multiples (intersection) et exclusions comprises, D13 (l'exclusivité de gymnase dédié
     * s'applique au set résolu FINAL).
     *
     * @param array<string, true> $activeTeamIds
     * @param array<string, true> $disabledVenueIds
     * @param list<string>        $allSeasonTeamIds base D8 (exclusion sans cible)
     */
    private function clubTagVerdict(Constraint $constraint, string $clubId, string $seasonId, array $activeTeamIds, array $disabledVenueIds, array $allSeasonTeamIds): string
    {
        $tagTeamIds = $this->tagResolver->resolveConstraintTeamIds($constraint->getConfig(), $seasonId, $clubId, $allSeasonTeamIds);
        $hasActiveTagged = false;
        foreach ($tagTeamIds as $teamId) {
            if (isset($activeTeamIds[$teamId])) {
                $hasActiveTagged = true;
                break;
            }
        }

        // D1 (décision fondateur, lecture 1) — « impose Y au groupe X » ne RÉSERVE plus
        // rien aux autres équipes : le builder n'émet plus de lignes « interdit hors tag ».
        // Le gate suit à l'identique — une CLUB+tag ne survit que par ses lignes PAR ÉQUIPE.
        $perTeamRowsSurvive = [] !== $tagTeamIds && $hasActiveTagged && null === $this->disabledVenueNamedBy($constraint, $disabledVenueIds);

        if ($perTeamRowsSurvive) {
            return self::TAG_KEEP;
        }

        // Plus aucune ligne. La raison à annoncer : un gymnase désactivé nommé (le gate
        // avertissait déjà ce cas), sinon l'inertie du tag.
        return null !== $this->disabledVenueNamedBy($constraint, $disabledVenueIds)
            ? self::TAG_DROP_DISABLED_VENUE
            : self::TAG_DROP_INERT;
    }

    /**
     * L'id du gymnase désactivé que cette contrainte NOMME, ou null. Les deux façons de
     * nommer un gymnase sont celles du builder : le scope FACILITY, et les clés de config
     * du validateur (`ConstraintConfigValidator::uuidKeys()`, liste unique que le builder lit aussi).
     *
     * @param array<string, true> $disabledVenueIds
     */
    private function disabledVenueNamedBy(Constraint $constraint, array $disabledVenueIds): ?string
    {
        $scopeTargetId = $constraint->getScopeTargetId();
        if (ConstraintScope::FACILITY === $constraint->getScope() && \is_string($scopeTargetId) && isset($disabledVenueIds[$scopeTargetId])) {
            return $scopeTargetId;
        }

        $config = $constraint->getConfig();
        foreach ($this->configValidator->uuidKeys() as $venueKey) {
            $venueId = $config[$venueKey] ?? null;
            if (\is_string($venueId) && isset($disabledVenueIds[$venueId])) {
                return $venueId;
            }
        }

        return null;
    }
}
