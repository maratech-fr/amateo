<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Coach;
use App\Entity\CoachPlayerMembership;
use App\Entity\Constraint;
use App\Entity\ImplicitRuleSetting;
use App\Entity\PlanTeam;
use App\Entity\PriorityTier;
use App\Entity\Reservation;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\TeamLink;
use App\Entity\TeamMatchHabit;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Entity\VenueTravelTime;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\LockLevel;
use App\Enum\LockOrigin;
use App\Enum\RuleIntensity;
use App\Enum\SchedulePlanType;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Plans\PlanLinks;
use App\Plans\SeasonSlotPhoto;
use App\Plans\SoclePlan;
use App\Repository\ImplicitRuleSettingRepository;
use App\Repository\VenueTrainingSlotRepository;
use App\Repository\VenueTravelTimeRepository;
use App\Structure\LiveStructure;
use App\Support\SchemaEpoch;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\ItemInterface;

final class ScheduleConstraintBuilder
{
    /**
     * Version du CONTRAT backend⇄engine que ce payload s'attribue. Ce n'est pas
     * une version « de schéma » indépendante : c'est la MÊME chose que
     * `engine/CONTRACT_VERSION`, que l'engine compare au champ `version` reçu.
     * Elle DOIT valoir exactement la valeur du fichier — gardé par
     * `PayloadVersionMatchesContractVersionTest`.
     */
    public const string CONTRACT_VERSION = '1.12';

    /**
     * La règle de trajet quand rien n'est réglé, dans la forme que lit {@see self::fingerprint} (vocabulaire rangé).
     *
     * @var array{defaultMinutes: int, intensity: string, toleranceMinutes: int}
     */
    public const array TRAVEL_DEFAULTS = ['defaultMinutes' => 20, 'intensity' => 'PREFERRED', 'toleranceMinutes' => 20];
    private const CACHE_TTL_SECONDS = 14_400;
    private const DEFAULT_SOLVER_SEED = 42;
    /**
     * Upper bound on the solve budget (seconds), aligned with the engine input
     * schema default (`solver_timeout_seconds` = 650). The engine derives an
     * adaptive timeout from problem size and caps it at this ceiling — this is
     * the maximum a manager can be made to wait, not a fixed solve time.
     */
    private const DEFAULT_SOLVER_TIMEOUT_SECONDS = 650;

    /**
     * Les clés LIBRES de la demande, par liste (lot 5) : hors de l'empreinte ({@see self::structureHash}). Les
     * lignes d'adjoint et les temps de trajet, libres aussi, s'y retirent à part.
     *
     * @var array<string, list<string>>
     */
    private const array FREE_KEYS = [
        'venues' => ['name'],
        'teams' => ['name'],
        'coaches' => ['firstName', 'lastName', 'isEmployee', 'isVehicled', 'maxDaysOverride'],
        'constraints' => ['name'],
    ];

    /** @var array<string, array<VenueTrainingSlot>> */
    private array $currentAvailabilitiesByVenue = [];

    /**
     * Lot 4bis — nombre de créneaux LIBRES (réservations sans équipe) par case
     * (`venueId|dayOfWeek|H:i`), calculé au début de chaque `buildPayload` depuis ses réservations.
     * `buildTrainingSlots` en retire autant de places à la capacité de la case (créneau supprimé si
     * 0). Un créneau libre n'entre JAMAIS dans `slotTemplates` (le moteur exige un team_id).
     *
     * @var array<string, int>
     */
    private array $currentFreeSlotCountByCase = [];

    /**
     * PR 6 (lot 8), bulle PR 3b — les entrées des PHOTOS des contraintes « Garder ses créneaux de saison » ACTIVES du
     * plan de période en cours de construction ({@see SeasonSlotPhoto}), sans celles dont le gymnase n'existe plus dans
     * la saison. Positionné par `buildForPlan` (période) depuis la sélection déjà résolue, lu par le handler JUSTE APRÈS
     * `buildForPlan` pour greffer les keep. Vide hors build d'overlay (réinitialisé par les autres chemins) : chemin
     * byte-identique.
     *
     * @var list<array{slotId: string, teamId: string, dayOfWeek: int, startTime: string, venueId: string}>
     */
    private array $currentSeasonSlotPhotos = [];

    /**
     * BCK-04 (assumed by design): the three enrichment deps are nullable ON
     * PURPOSE, not by omission. In production the container always autowires
     * them (no runtime null risk). Nullability enables the **light, DB-free
     * mode**: passing only the logger lets a caller build a payload purely from
     * the entities handed to `buildPayload(...)`, skipping cache / tag /
     * sport-category / venue-slot enrichment via the `instanceof` guards below.
     * The blocking `CrossStack/ContractSchemaTest` relies on this to assert the
     * backend↔engine payload SHAPE without a database. Forcing them non-nullable
     * would only push mocks into that critical test for zero prod benefit.
     *
     * Les étiquettes se calculent à la lecture : le builder les obtient du
     * résolveur (`TeamTagResolver`), jamais d'une table.
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?EntityManagerInterface $entityManager = null,
        #[Autowire(service: 'cache.schedule')]
        private readonly ?CacheItemPoolInterface $scheduleCachePool = null,
        private readonly ?VenueTrainingSlotRepository $venueTrainingSlotRepository = null,
        // P2-14 : la résolution de tag et la sélection de période sont EXTERNES (sources
        // uniques partagées avec le gate pré-solve). Nullables pour le même mode léger
        // sans DB que les trois deps ci-dessus — le chemin overlay, lui, les exige.
        private readonly ?TeamTagResolver $tagResolver = null,
        private readonly ?PeriodConstraintSelector $periodConstraintSelector = null,
        // Résout le bloc `implicitRules` (règles bien-être réglables, contrat 2.7). Nullable
        // pour le mode léger sans DB : le chemin `build()` en mémoire retombe alors sur les
        // défauts (tout HARD), byte-identique au payload historique de PR 1 côté absence.
        private readonly ?ImplicitRuleResolver $implicitRuleResolver = null,
        // La règle `travelTime` de chaque plan (lot 9) : sa ligne des réglages de règles. Nullable pour le mode léger
        // sans DB : sans lui (ou sans matrice) → les défauts, payload byte-identique pour un club qui n'a rien réglé.
        private readonly ?ImplicitRuleSettingRepository $ruleSettingRepository = null,
        // V1 « les verrous d'une période survivent à Régénérer » — résout la version SOURCE des
        // verrous d'un plan (maison unique) pour en greffer les HARD en forme canonique sur le
        // payload de période (buildForPlan). LAZY : SchedulePlanProvisioner injecte CE builder,
        // le rendre eager boucle le conteneur ; le proxy ne s'instancie qu'au premier appel overlay.
        // Nullable pour le même mode léger sans DB que les deps ci-dessus (le chemin `build()` en
        // mémoire ne connaît aucun plan) — un build de période sans lui n'hérite d'aucun verrou.
        #[Autowire(lazy: true)]
        private readonly ?SchedulePlanProvisioner $schedulePlanProvisioner = null,
        // L'identité des coachs (prénom, nom) se lit par la porte unique, mode léger compris.
        // Lot 4 : le plan de saison, qui porte les lignes du socle. Nullable pour le mode léger sans DB.
        private readonly ?SoclePlan $soclePlan = null,
        // Lot 4, PR 3a : les équipes d'un plan (séances, plafond par jour), lues sur ses lignes. Nullable pour le mode
        // léger sans DB, qui reçoit les lignes de l'appelant.
        private readonly ?PlanComposition $planComposition = null,
        // Lot 12 : la structure du jour (équipes, gymnases, liens équipe-coach, coachs-joueurs), que lit la demande
        // d'une période. Nullable pour le mode léger sans DB ; le chemin période l'exige.
        private readonly ?LiveStructure $liveStructure = null,
        // Lot 11 : les passerelles qu'un plan coche, à l'intensité de sa case. Nullable pour le mode léger sans DB.
        private readonly ?PlanLinks $planLinks = null,
    ) {}

    /**
     * P2-9ter — la clé porte la SAISON : `buildForPlan` (socle) en reçoit une, et sans elle
     * un club à deux saisons se voyait resservir le payload de l'autre. Elle porte aussi la VERSION
     * dont le payload reprend les séances : obligatoire, un appelant qui l'oublie ne compile pas au lieu
     * de lire le payload d'une autre version. Elle porte enfin la version du CONTRAT : un payload mis en
     * cache par le code d'avant une montée de contrat (champs retirés compris) n'est jamais resservi. Et
     * l'ÉPOQUE du schéma ({@see SchemaEpoch}) : un payload mis en cache par un code aux migrations différentes
     * n'est jamais resservi non plus, même quand la migration ajoutée porte une date ancienne.
     */
    public static function cacheKey(string $clubId, string $seasonId, ?string $lockVersionId): string
    {
        return \sprintf('club.%s.season.%s.version.%s.contract.%s.epoch.%s.schedule_input', $clubId, $seasonId, $lockVersionId ?? 'none', self::CONTRACT_VERSION, SchemaEpoch::current());
    }

    /**
     * Le tag porté par TOUTES les entrées payload d'un club, saisons confondues.
     *
     * ⚠ C'est ce qui rend la clé par saison SÛRE. `CacheInvalidationListener` purge par
     * CLUB, or une entité du payload (`SportCategory`) porte un `clubId` mais AUCUN
     * `seasonId` : l'éditer ne pourrait viser aucune clé. Le listener
     * invalide donc ce tag plutôt que de reconstruire une clé — d'où source unique, et
     * plus de « changer la clé d'un seul côté casse l'invalidation en silence ».
     */
    public static function cacheTag(string $clubId): string
    {
        return \sprintf('club.%s.schedule_input', $clubId);
    }

    /**
     * L'EMPREINTE d'un plan ou d'une version, point d'entrée unique (lot 5) : {@see self::structureHash} de la demande
     * (sans ses clés libres), combinée à la règle de trajet (froide) lue à part — la demande ne la porte que si une
     * matrice (libre) est saisie. Le `snapshotHash` d'une version et le signal « périmé » du plan sortent d'ici.
     *
     * La règle vaut ses défauts quand rien n'est réglé ; aux défauts, l'empreinte est celle de la demande seule (une
     * empreinte d'avant le lot reste valable pour un club qui n'a jamais réglé la règle). `null` : règle inconnue,
     * celle d'une version sans copie du froid (version échouée, ou ni validée ni chargée née avant le lot) — elle
     * compte comme les défauts.
     *
     * La règle arrive dans le vocabulaire rangé (`HARD`) ; l'empreinte hache le mot du moteur
     * ({@see RuleIntensity::engineValue()}), si bien qu'une version générée avant le vocabulaire unique garde la même.
     *
     * @param array<mixed>                                                              $payload
     * @param array{defaultMinutes: int, intensity: string, toleranceMinutes: int}|null $travelRule
     */
    public static function fingerprint(array $payload, ?array $travelRule): string
    {
        $hash = self::structureHash($payload);
        if (null === $travelRule) {
            return $hash;
        }
        $rule = [
            'defaultMinutes' => $travelRule['defaultMinutes'],
            'intensity' => $travelRule['intensity'],
            'toleranceMinutes' => $travelRule['toleranceMinutes'],
        ];
        if (self::TRAVEL_DEFAULTS === $rule) {
            return $hash;
        }
        $rule['intensity'] = RuleIntensity::from($rule['intensity'])->engineValue();

        return hash('sha256', $hash . '|travelRule|' . json_encode($rule, \JSON_THROW_ON_ERROR));
    }

    /**
     * L'empreinte de STRUCTURE d'un payload, maison unique : le `snapshotHash` d'une version et le
     * signal « structure modifiée » du plan doivent sortir de la même recette.
     *
     * Elle ignore les `slotTemplates` non HARD : une séance NONE est un RÉSULTAT du solveur, pas une
     * donnée d'entrée, et l'import la relit à la génération suivante. Elle ignore aussi le `coachId` des
     * séances : c'est un résultat de la tenue, qu'une régénération écrit. Le payload lui-même ne change
     * pas (`/validate-assignments` lit ces séances). Elle ignore enfin `version` : le numéro de contrat
     * n'est pas de la structure, sinon chaque montée de contrat ferait paraître tous les plannings périmés.
     *
     * Elle décrit des PLACEMENTS : ni l'id d'une ligne (une version régénérée réimporte ses verrous sous
     * des ids neufs), ni l'ordre des lignes, et le même placement répété compte une fois. Les contraintes
     * sont triées par id (puis par contenu) : l'ordre lu en base n'est pas de la structure. Changer cette
     * recette impose de réaligner les versions existantes : `app:schedule:prune-unread-snapshot-fields`
     * (allègement du contrat, tri des contraintes, clés libres), `app:schedule:dedupe-snapshot-pins` (épingles).
     *
     * Elle ignore enfin les clés LIBRES (lot 5, {@see self::FREE_KEYS}) : un nom, une case salarié, le véhiculé,
     * les jours maximum d'un coach, un adjoint (ligne `TEAM_COACH` de rôle `ASSISTANT`), les temps de trajet — et
     * avec eux le bloc `implicitRules.travelTime`, émis seulement quand une matrice existe. Les changer ne périme
     * rien ; la demande, elle, les porte toujours.
     *
     * @param array<mixed> $payload
     */
    public static function structureHash(array $payload): string
    {
        unset($payload['version'], $payload['venueTravelTimes']);
        // La règle de trajet ne part qu'avec une matrice saisie (libre) : sa présence suit le libre, elle sort aussi.
        if (\is_array($payload['implicitRules'] ?? null)) {
            unset($payload['implicitRules']['travelTime']);
        }
        foreach (self::FREE_KEYS as $list => $keys) {
            if (!\is_array($payload[$list] ?? null)) {
                continue;
            }
            foreach ($payload[$list] as $index => $row) {
                if (\is_array($row)) {
                    $payload[$list][$index] = array_diff_key($row, array_flip($keys));
                }
            }
        }
        if (\is_array($payload['constraints'] ?? null)) {
            $payload['constraints'] = array_values(array_filter(
                $payload['constraints'],
                static fn (mixed $line): bool => !(\is_array($line) && 'TEAM_COACH' === ($line['type'] ?? null)
                    && \is_array($line['metadata'] ?? null) && TeamCoachRole::ASSISTANT->value === ($line['metadata']['role'] ?? null)),
            ));
        }
        if (\is_array($payload['slotTemplates'] ?? null)) {
            $pins = array_values(array_filter(
                $payload['slotTemplates'],
                static fn (mixed $pin): bool => \is_array($pin) && 'HARD' === ($pin['lockLevel'] ?? null),
            ));
            $byPlacement = [];
            foreach ($pins as $pin) {
                unset($pin['id'], $pin['coachId']);
                $placement = implode('|', [
                    (string) ($pin['teamId'] ?? ''),
                    (string) ($pin['venueId'] ?? ''),
                    (string) ($pin['dayOfWeek'] ?? ''),
                    substr((string) ($pin['startTime'] ?? ''), 0, 5),
                    (string) ($pin['durationMinutes'] ?? ''),
                ]);
                $byPlacement[$placement][] = $pin;
            }
            ksort($byPlacement, \SORT_STRING);
            $payload['slotTemplates'] = [];
            foreach ($byPlacement as $samePlacement) {
                usort($samePlacement, static fn (array $a, array $b): int => json_encode($a, \JSON_THROW_ON_ERROR) <=> json_encode($b, \JSON_THROW_ON_ERROR));
                $payload['slotTemplates'][] = $samePlacement[0];
            }
        }
        if (\is_array($payload['constraints'] ?? null)) {
            $constraints = array_values($payload['constraints']);
            usort($constraints, static fn (mixed $a, mixed $b): int => strcmp(self::constraintSortId($a), self::constraintSortId($b))
                ?: strcmp(json_encode($a, \JSON_THROW_ON_ERROR), json_encode($b, \JSON_THROW_ON_ERROR)));
            $payload['constraints'] = $constraints;
        }

        return hash('sha256', json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    /** L'id d'une ligne de contrainte, en chaîne ; vide si la ligne n'en porte pas. */
    private static function constraintSortId(mixed $constraint): string
    {
        return \is_array($constraint) && \is_scalar($constraint['id'] ?? null) ? (string) $constraint['id'] : '';
    }

    private static function formatNullableTime(?DateTimeInterface $time): ?string
    {
        return $time?->format('H:i:s');
    }

    /**
     * La règle de trajet du plan, lue en direct sur sa ligne `travelTime` des réglages de règles, et sur elle seule
     * (lot 9 : chaque planning a la sienne). Le plan de saison sans ligne vaut les défauts ; un plan de période en
     * porte toujours une (sa naissance, la conversion) : son absence est un cas impossible, qui lève — jamais un repli
     * sur la saison. Mode léger sans DB (aucun dépôt) : les défauts.
     *
     * @return array{defaultMinutes: int, intensity: string, toleranceMinutes: int}
     */
    public function travelRuleOf(string $planId): array
    {
        if (!$this->ruleSettingRepository instanceof ImplicitRuleSettingRepository) {
            return self::TRAVEL_DEFAULTS;
        }
        $em = $this->entityManager;
        if (!$em instanceof EntityManagerInterface) {
            throw new LogicException('ScheduleConstraintBuilder requires Doctrine to read the travel rule of a plan.');
        }
        $plan = $em->getConnection()->fetchAssociative('SELECT club_id, season_id, type FROM schedule_plan WHERE id = :pid', ['pid' => $planId]);
        if (false === $plan) {
            throw new LogicException(\sprintf('Le plan %s n\'existe pas.', $planId));
        }
        $row = $this->ruleSettingRepository->travelRuleOfPlan((string) $plan['club_id'], (string) $plan['season_id'], $planId);
        if ($row instanceof ImplicitRuleSetting) {
            return $row->travelRuleValues();
        }
        if (SchedulePlanType::SEASON === SchedulePlanType::from((string) $plan['type'])) {
            return self::TRAVEL_DEFAULTS;
        }

        throw new LogicException(\sprintf('Le planning de période %s ne porte pas sa règle de trajet : il la reçoit à sa naissance.', $planId));
    }

    /**
     * LA demande au moteur d'un plan, socle comme période (lot 4) : la nature du plan décide d'où
     * viennent les verrous (limite écrite du lot).
     *
     * - plan de saison : les séances d'UNE version, la version chargée, ou celle que `$versionId` nomme
     *   (la source explicite d'une régénération) ; mise en cache ;
     * - plan de période : les séances propres de la version `$versionId` (null = avant génération : aucune),
     *   plus les verrous HARD de la version source du plan ; la sélection de période (`$selection`) est
     *   réutilisée quand l'appelant la tient déjà, recalculée sinon.
     *
     * @return array<string, mixed>
     */
    public function buildForPlan(string $planId, int $solverSeed = self::DEFAULT_SOLVER_SEED, ?string $versionId = null, ?PlanSelection $selection = null): array
    {
        $em = $this->entityManager;
        if (!$em instanceof EntityManagerInterface) {
            throw new LogicException('ScheduleConstraintBuilder requires Doctrine for plan builds.');
        }
        $plan = $em->getConnection()->fetchAssociative('SELECT club_id, season_id, type FROM schedule_plan WHERE id = :pid', ['pid' => $planId]);
        if (false === $plan) {
            throw new LogicException(\sprintf('Le plan %s n\'existe pas.', $planId));
        }
        $clubId = (string) $plan['club_id'];
        $seasonId = (string) $plan['season_id'];

        if (SchedulePlanType::SEASON === SchedulePlanType::from((string) $plan['type'])) {
            if ($selection instanceof PlanSelection) {
                throw new LogicException('A period selection cannot be applied to a season plan build.');
            }

            return $this->buildForSocle($em, $clubId, $seasonId, $solverSeed, $versionId);
        }

        return $this->buildForPeriod($em, $clubId, $seasonId, $planId, $solverSeed, $versionId, $selection);
    }

    /**
     * In-memory builder kept for existing cross-stack contract coverage.
     *
     * @param array<Venue>                 $venues
     * @param array<Team>                  $teams
     * @param array<Coach>                 $coaches
     * @param array<TeamCoach>             $teamCoaches
     * @param array<CoachPlayerMembership> $coachPlayerMemberships
     * @param array<ScheduleSlotTemplate>  $slotTemplates
     * @param array<PriorityTier>          $priorityTiers
     * @param array<Constraint>            $constraints
     * @param array<string, PlanTeam>      $teamLines              la ligne de chaque équipe (séances, plafond), par équipe
     *
     * @return array<string, mixed>
     */
    public function build(
        array $venues,
        array $teams,
        array $coaches,
        array $teamCoaches = [],
        array $coachPlayerMemberships = [],
        array $slotTemplates = [],
        array $priorityTiers = [],
        array $constraints = [],
        array $teamLines = [],
    ): array {
        // In-memory (DB-free) builder: no preloaded availabilities. Reset for symmetry with the
        // DB entry points so a reused instance can never leak a stale map into serializeVenue.
        $this->currentAvailabilitiesByVenue = [];
        $this->currentSeasonSlotPhotos = [];

        return $this->buildPayload(
            clubId: $this->firstString($venues, 'getClubId')
                ?? $this->firstString($teams, 'getClubId')
                ?? $this->firstString($coaches, 'getClubId')
                ?? '',
            seasonId: $this->firstString($venues, 'getSeasonId')
                ?? $this->firstString($teams, 'getSeasonId')
                ?? $this->firstString($coaches, 'getSeasonId')
                ?? '',
            venues: $venues,
            teams: $teams,
            coaches: $coaches,
            teamCoaches: $teamCoaches,
            coachPlayerMemberships: $coachPlayerMemberships,
            slotTemplates: $slotTemplates,
            priorityTiers: $priorityTiers,
            constraints: $constraints,
            teamLines: $teamLines,
        );
    }

    /**
     * @param array<Venue>                                                              $venues
     * @param array<Team>                                                               $teams
     * @param array<Coach>                                                              $coaches
     * @param array<TeamCoach>                                                          $teamCoaches
     * @param array<CoachPlayerMembership>                                              $coachPlayerMemberships
     * @param array<ScheduleSlotTemplate>                                               $slotTemplates
     * @param array<PriorityTier>                                                       $priorityTiers
     * @param array<Constraint>                                                         $constraints
     * @param array<Reservation>                                                        $reservations           persistent team→slot HARD pins (base/overlay)
     * @param array<SharedTrainingBlock>                                                $sharedBlocks           P2-51 mutualisation blocks (base: season plan / period: = planId)
     * @param array<TeamLink>                                                           $teamLinks              lot PASSERELLES — club+season bridges (roster-filtered)
     * @param list<array{row: VenueTravelTime, venueAId: string, venueBId: string}>     $venueTravelTimes       P2-53 RMM-8 — temps de trajet servis pour la saison (VenueTravelTimeRepository::forSeason)
     * @param array<string, array<string, mixed>>|null                                  $implicitRules          le bloc bien-être d'un plan de période déjà résolu ; null = la portée saison
     * @param array<string, PlanTeam>                                                   $teamLines              la ligne de chaque équipe dans le plan construit (séances, plafond), par équipe
     * @param array{defaultMinutes: int, intensity: string, toleranceMinutes: int}|null $travelRule             la règle de trajet du plan construit ({@see self::travelRuleOf}) ; null = les défauts (mode léger sans DB)
     *
     * @return array<string, mixed>
     */
    public function buildPayload(
        string $clubId,
        string $seasonId,
        array $venues = [],
        array $teams = [],
        array $coaches = [],
        array $teamCoaches = [],
        array $coachPlayerMemberships = [],
        array $slotTemplates = [],
        array $priorityTiers = [],
        int $solverSeed = self::DEFAULT_SOLVER_SEED,
        array $constraints = [],
        array $reservations = [],
        array $sharedBlocks = [],
        array $teamLinks = [],
        array $venueTravelTimes = [],
        ?array $implicitRules = null,
        array $teamLines = [],
        ?array $travelRule = null,
    ): array {
        $serializedConstraints = array_merge(
            $this->serializeTeamCoachConstraints($teamCoaches),
            $this->serializeCoachPlayerMembershipConstraints($coachPlayerMemberships),
            $this->serializePriorityTierConstraints($priorityTiers),
            $this->serializeUnifiedConstraints($constraints, $seasonId, $clubId, $teams),
        );

        // Lot 4bis — on sépare les réservations d'ÉQUIPE des créneaux LIBRES (teamId null). Seules
        // les premières deviennent des épingles HARD (`slotTemplates`, le moteur exige un team_id) ;
        // les seconds RETIRENT une place à leur case (capacité −1 dans `buildTrainingSlots`), d'où
        // le décompte par case posé ici, lu pendant la sérialisation des gymnases ci-dessous.
        $teamReservations = array_values(array_filter($reservations, static fn (Reservation $r): bool => null !== $r->getTeamId()));
        $this->currentFreeSlotCountByCase = $this->freeSlotCountByCase($reservations);

        // Reservations feed the SAME engine `slotTemplates` payload (HARD pins) —
        // they are just sourced from the durable Reservation entity instead of the
        // ephemeral, schedule-bound ScheduleSlotTemplate.
        //
        // Incident d'un club pilote : après génération, l'import du résultat réécrit chaque réservation en
        // `ScheduleSlotTemplate` HARD d'origine RESERVATION, au placement exact de la réservation
        // durable. La reprendre ici l'enverrait DEUX fois au moteur (26 épingles → 52 au BCCL) et
        // ferait diverger l'empreinte de structure du `snapshotHash` juste après génération — un
        // faux « périmé ». La `Reservation` durable est la SEULE source de ces épingles : on saute
        // donc le template HARD/RESERVATION (base ET période, ce foyer est partagé). Les HARD
        // MANUAL (verrou de work-loop) et UNKNOWN (origine indécidable) restent repris — filet
        // contre le sur-filtrage.
        $durablePins = array_filter(
            $slotTemplates,
            static fn (ScheduleSlotTemplate $slotTemplate): bool => LockLevel::HARD !== $slotTemplate->getLockLevel()
                || LockOrigin::RESERVATION !== $slotTemplate->getLockOrigin(),
        );
        $serializedSlots = array_merge(
            array_filter(
                array_map($this->serializeSlotTemplate(...), $durablePins),
                static fn (?array $slotTemplate): bool => null !== $slotTemplate,
            ),
            array_map($this->serializeReservation(...), $teamReservations),
        );

        // Règles implicites « bien-être » (contrat 2.7) : le bloc RÉSOLU des 4 clés, réglages
        // stockés par-dessus les défauts. PORTÉE (ADR-0002 inv. 5) : un build de PÉRIODE passe le
        // bloc résolu sur la COPIE du plan (`resolveForPlan`, repli saison si le plan est legacy) ;
        // un build de BASE n'en passe pas et résout la portée saison (`resolve`). Sans
        // résolveur (mode léger sans DB) ou sans club/saison → défauts (tout HARD), payload
        // d'absence de PR 1.
        $implicitRules ??= ($this->implicitRuleResolver instanceof ImplicitRuleResolver && '' !== $clubId && '' !== $seasonId)
            ? $this->implicitRuleResolver->resolve($clubId, $seasonId)
            : ImplicitRuleResolver::defaults();

        // P2-53 RMM-8 PR-2 — la règle implicite `travelTime` naît OPT-IN : elle n'est émise ACTIVE
        // que si le club a AU MOINS une ligne de matrice de trajet. C'est « l'activation au premier
        // geste sur la matrice » (précédent opt-in P2-42) : un club qui n'a rien saisi voit un
        // payload byte-identique à avant (ni bloc `venueTravelTimes`, ni règle). La règle est
        // DÉRIVÉE ICI de la présence de matrice — pas un `ImplicitRuleSetting` stocké — ce qui
        // garde `implicitRules` (bien-être) == sortie du résolveur pour les 5 clés historiques
        // (invariant `ImplicitRulePayloadParityTest`).
        //
        // L'INTENSITÉ, elle, est un RÉGLAGE stocké (levier Obligatoire), propre à chaque plan (lot 9 : la ligne
        // `travelTime` des réglages de règles du plan construit, {@see self::travelRuleOf}) : le cran, le battement
        // TOLÉRÉ (`toleranceMinutes`) et le temps par défaut (`defaultMinutes`) de la ligne, ou les défauts
        // (PREFERRED, 20, 20) — un club qui n'a rien réglé garde un payload byte-identique. Gardé par
        // `VenueTravelTimePayloadParityTest`.
        //
        // ⚠ Cran OFF « Inactive » (décision fondateur 2026-09-30) : la règle N'EST PAS émise ET la
        // matrice non plus — payload d'un club sans matrice (la matrice reste STOCKÉE, simplement pas
        // envoyée). On vide donc `serializedTravelTimes` avant l'émission.
        $travelRule ??= self::TRAVEL_DEFAULTS;
        $travelIntensity = RuleIntensity::from($travelRule['intensity']);
        $serializedTravelTimes = $this->serializeVenueTravelTimes($venueTravelTimes);
        if (RuleIntensity::OFF === $travelIntensity) {
            $serializedTravelTimes = [];
        }
        if ([] !== $serializedTravelTimes) {
            $implicitRules['travelTime'] = [
                'intensity' => $travelIntensity->engineValue(),
                'defaultMinutes' => $travelRule['defaultMinutes'],
                'toleranceMinutes' => $travelRule['toleranceMinutes'],
            ];
        }

        return [
            'version' => self::CONTRACT_VERSION,
            'clubId' => $clubId,
            'seasonId' => $seasonId,
            'solverSeed' => $solverSeed,
            'solverTimeoutSeconds' => self::DEFAULT_SOLVER_TIMEOUT_SECONDS,
            'venues' => array_map($this->serializeVenue(...), $venues),
            'teams' => array_map(fn (Team $team): array => $this->serializeTeam($team, $seasonId, $teamLines[$team->getId()] ?? throw new LogicException(\sprintf('L\'équipe %s n\'a pas de ligne dans le plan construit.', $team->getId()))), $teams),
            'coaches' => array_map($this->serializeCoach(...), $coaches),
            'constraints' => $serializedConstraints,
            'slotTemplates' => array_values($serializedSlots),
            'implicitRules' => $implicitRules,
            // P2-51 — mutualisation par BLOC (SEULE notion de mutualisation depuis PR-7) : ce que
            // le club STOCKE (blocs {équipes, commonSessions}, ancrés au plan) devient le bloc
            // `sharedBlocks` du payload, FILTRÉ au roster (une équipe en pause sort, un bloc réduit
            // à <2 est abandonné). Vide (aucun bloc) ⇒ [] : chemin byte-identique côté moteur
            // (default_factory=list). Gardé par SharedBlockPayloadParityTest.
            'sharedBlocks' => $this->serializeSharedBlocks($sharedBlocks, $teams),
            // Lot PASSERELLES — ce que le club STOCKE (passerelles club+saison) devient le bloc
            // `teamLinks` du payload, FILTRÉ au roster (les deux équipes présentes). Vide ⇒ [] :
            // chemin byte-identique côté moteur (default_factory=list). Inerte en PR-1 (accepté,
            // non consommé). Gardé par TeamLinkPayloadParityTest.
            'teamLinks' => $this->serializeTeamLinks($teamLinks, $teams),
            // P2-53 RMM-8 PR-2 — matrice de trajet entre gymnases (barème voiture/à pied par
            // couple), TRIÉE (venueAId, venueBId). Vide ⇒ [] : chemin byte-identique côté moteur
            // (default_factory=list) ET règle `travelTime` inactive (ci-dessus). Gardé par
            // VenueTravelTimePayloadParityTest.
            'venueTravelTimes' => $serializedTravelTimes,
        ];
    }

    /**
     * P3-21 — greffe le bloc `previousAssignments` (terme de STABILITÉ moteur : faire
     * CONVERGER une régénération vers son placement précédent, en départageant les ex æquo
     * exacts de score, jamais en arbitrant) sur un payload DÉJÀ construit.
     *
     * ⚠ Ce bloc n'entre PAS dans le payload construit/caché par `buildForPlan`
     * (`buildPayload`) : le payload y est caché par club+saison, sa clé ne connaît pas la
     * version source. Le handler l'injecte donc APRÈS coup — et, décision B, APRÈS le hash
     * de snapshot : le précédent est une préférence de CONVERGENCE, pas une donnée de
     * STRUCTURE. L'inclure dans `snapshotHash` le ferait diverger de l'empreinte de structure
     * (`SchedulePlanProvisioner::structureHashOfPlan`, recalculée sans lui) à chaque régénération.
     *
     * Chaque placement = `{teamId, venueId, dayOfWeek, startTime}` (H:i:s — l'engine
     * normalise via `_time_to_minutes`, H:i et H:i:s convergent). TOUS les placements de la
     * source, HARD compris : un créneau HARD n'a pas de variable côté solveur (il est
     * épinglé), le terme de stabilité le saute donc naturellement — aucun double paiement.
     * Liste vide ⇒ clé absente : chemin byte-identique à l'historique (première génération).
     *
     * @param array<string, mixed>        $payload
     * @param array<ScheduleSlotTemplate> $sourceSlots placements de la version source
     *
     * @return array<string, mixed>
     */
    public function withPreviousAssignments(array $payload, array $sourceSlots): array
    {
        if ([] === $sourceSlots) {
            return $payload;
        }

        $payload['previousAssignments'] = array_map(
            static fn (ScheduleSlotTemplate $slot): array => [
                'teamId' => $slot->getTeamId(),
                'venueId' => $slot->getVenueId(),
                'dayOfWeek' => $slot->getDayOfWeek(),
                'startTime' => $slot->getStartTime()->format('H:i:s'),
            ],
            array_values($sourceSlots),
        );

        return $payload;
    }

    /**
     * PR-3 (comblement référencé au socle) — greffe le bloc `socleReferenceAssignments` (RÉFÉRENCE
     * de comblement : le solveur reçoit un BONUS par tier quand une séance comblée retrouve le
     * jour+heure d'un placement de la version pointée du socle) sur un payload d'overlay DÉJÀ
     * construit. « Combler en faisant bouger le planning de référence LE MOINS POSSIBLE ».
     *
     * DIFFÉRENCES avec `withPreviousAssignments` (à ne pas confondre) :
     *  - la référence est le SOCLE (cross-plan, la version pointée du plan SEASON), pas la lignée
     *    du plan de période — c'est la SEULE greffe qui traverse la frontière socle→période ;
     *  - chaque entrée est `{teamId, dayOfWeek, startTime}` SANS `venueId` : le gymnase est LIBRE
     *    (changer de gymnase est acceptable, changer de jour/heure est coûteux) ;
     *  - le terme moteur est un BONUS de PHASE 1 (placement), pas le tie-break de phase 2.
     *
     * Comme `withPreviousAssignments`, ce bloc n'entre PAS dans `buildPayload`/le snapshot : le
     * handler l'injecte APRÈS le hash de snapshot — c'est une préférence de CONVERGENCE, jamais
     * une donnée de STRUCTURE (sinon `snapshotHash` divergerait de l'empreinte de structure).
     *
     * FILTRÉ au ROSTER du payload (équipes seulement — pas de gymnase dans la clé) : une référence
     * dont l'équipe est hors sélection de période serait un id fantôme côté moteur. DÉDUPLIQUÉ par
     * `(teamId, dayOfWeek, startTime)` (heure normalisée H:i) : le socle peut porter plusieurs
     * slots au même horaire pour une équipe (multi-gymnases), la référence n'en garde qu'un.
     * Liste vide (ou tout hors roster) ⇒ clé absente : chemin byte-identique.
     *
     * @param array<string, mixed>        $payload
     * @param array<ScheduleSlotTemplate> $socleSlots placements de la version pointée du socle
     *
     * @return array<string, mixed>
     */
    public function withSocleReferenceAssignments(array $payload, array $socleSlots): array
    {
        if ([] === $socleSlots) {
            return $payload;
        }

        $rosterTeams = [];
        foreach ($payload['teams'] ?? [] as $team) {
            if (\is_array($team) && isset($team['id'])) {
                $rosterTeams[(string) $team['id']] = true;
            }
        }

        $seen = [];
        $entries = [];
        foreach ($socleSlots as $slot) {
            $teamId = $slot->getTeamId();
            if (!isset($rosterTeams[$teamId])) {
                continue; // équipe hors sélection de période : jamais un id fantôme au moteur
            }
            $dayOfWeek = $slot->getDayOfWeek();
            $startTime = $slot->getStartTime()->format('H:i:s');
            $key = $teamId . '|' . $dayOfWeek . '|' . substr($startTime, 0, 5);
            if (isset($seen[$key])) {
                continue; // même horaire déjà référencé (le socle peut le porter sur 2 gymnases)
            }
            $seen[$key] = true;
            $entries[] = [
                'teamId' => $teamId,
                'dayOfWeek' => $dayOfWeek,
                'startTime' => $startTime,
            ];
        }

        if ([] === $entries) {
            return $payload;
        }

        $payload['socleReferenceAssignments'] = $entries;

        return $payload;
    }

    /**
     * Les entrées des photos des contraintes « Garder ses créneaux de saison » ACTIVES du DERNIER plan de période
     * construit (`buildForPlan`), sans celles dont le gymnase n'existe plus dans la saison. Le handler les lit juste
     * après le build pour greffer les keep. Vide hors build d'overlay.
     *
     * @return list<array{slotId: string, teamId: string, dayOfWeek: int, startTime: string, venueId: string}>
     */
    public function lastSeasonSlotPhotos(): array
    {
        return $this->currentSeasonSlotPhotos;
    }

    /**
     * PR 6 (lot 8), bulle PR 3b — « Garder ses créneaux de saison » : greffe `socleReferenceAssignments` en régime KEEP
     * (gymnase INCLUS, `keep: true`) à partir des PHOTOS rangées dans les règles de la période ({@see SeasonSlotPhoto}),
     * sur un payload de plan de période DÉJÀ construit, en génération PLEINE. Le solveur garde alors le jour+heure+gymnase
     * de la photo (préférence très forte) ; changer de gymnase reste possible (barème partiel), perdre le créneau aussi
     * quand placer une séance l'exige (Q3bis). Le planning de saison n'est pas relu : la photo est ce que la saison était
     * le jour de la demande.
     *
     * DIFFÉRENCES avec `withSocleReferenceAssignments` (régime COMBLEMENT, à ne pas confondre — les deux sont EXCLUSIFS,
     * jamais émis ensemble : le comblement est un fill, le keep une génération pleine) : chaque entrée porte `venueId` +
     * `keep: true`, et seules les équipes « garder ses créneaux » sont référencées.
     *
     * Comme le comblement, ce bloc n'entre PAS dans le snapshot/hash : le handler l'injecte APRÈS le hash. FILTRÉ au
     * ROSTER (une équipe hors sélection serait un id fantôme) ; TRIÉ sur l'identifiant de séance de la photo ;
     * DÉDUPLIQUÉ par `(teamId, dayOfWeek, HH:MM)`. Liste vide ⇒ clé absente : chemin byte-identique.
     *
     * @param array<string, mixed>                                                                            $payload
     * @param list<array{slotId: string, teamId: string, dayOfWeek: int, startTime: string, venueId: string}> $photoEntries
     *
     * @return array<string, mixed>
     */
    public function withSeasonSlotKeepReferences(array $payload, array $photoEntries): array
    {
        if ([] === $photoEntries) {
            return $payload;
        }

        $rosterTeams = [];
        foreach ($payload['teams'] ?? [] as $team) {
            if (\is_array($team) && isset($team['id'])) {
                $rosterTeams[(string) $team['id']] = true;
            }
        }

        usort($photoEntries, static fn (array $a, array $b): int => strcmp($a['slotId'], $b['slotId']) ?: strcmp($a['teamId'], $b['teamId']));
        $seen = [];
        $entries = [];
        foreach ($photoEntries as $entry) {
            $teamId = $entry['teamId'];
            if (!isset($rosterTeams[$teamId])) {
                continue; // équipe hors sélection de période
            }
            $key = $teamId . '|' . $entry['dayOfWeek'] . '|' . substr($entry['startTime'], 0, 5);
            if (isset($seen[$key])) {
                continue; // un créneau de saison = un keep
            }
            $seen[$key] = true;
            $entries[] = [
                'teamId' => $teamId,
                'dayOfWeek' => $entry['dayOfWeek'],
                'startTime' => $entry['startTime'],
                'venueId' => $entry['venueId'],
                'keep' => true,
            ];
        }

        if ([] === $entries) {
            return $payload;
        }

        $payload['socleReferenceAssignments'] = $entries;

        return $payload;
    }

    /**
     * P2-44 PR-3 (comblement) — greffe, DANS LE PAYLOAD SEUL, les placements d'une version
     * SOURCE de la même période comme épingles HARD (des `slotTemplates`), sur un payload
     * d'overlay DÉJÀ construit. « Tout ce qui est déjà placé reste EXACTEMENT en place, seuls
     * les trous — les équipes sous leur volume de séances — sont placés par le solveur. ».
     *
     * Rien n'est persisté en base (décision fondateur : les verrous de la copie sont déjà HARD
     * révocables) ; ces épingles ne vivent QUE le temps de ce solve partiel. `lockLevel` est
     * FORCÉ HARD quel que soit celui de la source — un HARD n'a pas de variable côté moteur
     * (`objective.py`), donc les placements figés ne bougent pas ET ne re-paient pas le terme de
     * stabilité (c'est pourquoi le handler saute `withPreviousAssignments` en mode fill). Le
     * comblement n'a besoin d'AUCUN changement moteur : le solveur place le RESTE des séances par
     * équipe (`sessionsPerWeek` du payload) une fois les épingles honorées.
     *
     * Deux garde-fous, mêmes doctrines que `buildForPlan` :
     *  - FILTRÉ au roster du payload (équipes + gymnases) : une source qui nomme une entité hors
     *    sélection de période serait un id fantôme rendant le solve INFEASIBLE ;
     *  - DÉDUPLIQUÉ par placement (équipe, gymnase, jour, heure) contre les épingles DÉJÀ
     *    présentes — les `Reservation` du plan sortent en HARD depuis `buildForPlan`, et la
     *    copie transcrite reprend ces mêmes placements : sans dédup, l'équipe se retrouverait
     *    avec DEUX épingles pour UNE séance (compte de séances faussé / sur-contrainte).
     *
     * @param array<string, mixed>        $payload
     * @param array<ScheduleSlotTemplate> $sourceSlots placements de la version source à figer
     *
     * @return array<string, mixed>
     */
    public function withPinnedAssignments(array $payload, array $sourceSlots): array
    {
        if ([] === $sourceSlots) {
            return $payload;
        }

        $rosterTeams = [];
        foreach ($payload['teams'] ?? [] as $team) {
            if (\is_array($team) && isset($team['id'])) {
                $rosterTeams[(string) $team['id']] = true;
            }
        }
        $rosterVenues = [];
        foreach ($payload['venues'] ?? [] as $venue) {
            if (\is_array($venue) && isset($venue['id'])) {
                $rosterVenues[(string) $venue['id']] = true;
            }
        }

        $existingSlots = \is_array($payload['slotTemplates'] ?? null) ? $payload['slotTemplates'] : [];
        $seen = [];
        foreach ($existingSlots as $pin) {
            if (\is_array($pin)) {
                $seen[$this->pinKey((string) ($pin['teamId'] ?? ''), (string) ($pin['venueId'] ?? ''), (int) ($pin['dayOfWeek'] ?? -1), (string) ($pin['startTime'] ?? ''))] = true;
            }
        }

        $pins = [];
        foreach ($sourceSlots as $slot) {
            if (!isset($rosterTeams[$slot->getTeamId()], $rosterVenues[$slot->getVenueId()])) {
                continue; // hors sélection de période : jamais un id fantôme au moteur
            }
            $serialized = $this->serializeSlotTemplate($slot);
            $serialized['lockLevel'] = LockLevel::HARD->value; // le comblement FIGE le placé
            $key = $this->pinKey((string) $serialized['teamId'], (string) $serialized['venueId'], (int) $serialized['dayOfWeek'], (string) $serialized['startTime']);
            if (isset($seen[$key])) {
                continue; // déjà épinglé (réservation) — pas de double épingle pour une séance
            }
            $seen[$key] = true;
            $pins[] = $serialized;
        }

        $payload['slotTemplates'] = array_merge($existingSlots, $pins);

        return $payload;
    }

    /**
     * Le payload de saison reprend les séances d'UNE version : la version chargée, ou celle que
     * `$lockVersionId` nomme (la source explicite d'une régénération).
     *
     * @return array<string, mixed>
     */
    private function buildForSocle(EntityManagerInterface $em, string $clubId, string $seasonId, int $solverSeed, ?string $lockVersionId): array
    {
        $lockVersionId ??= $this->schedulePlanProvisioner?->loadedVersionIdOfSeason($seasonId);

        $cacheItem = null;
        if ($this->scheduleCachePool instanceof CacheItemPoolInterface) {
            $cacheItem = $this->scheduleCachePool->getItem(self::cacheKey($clubId, $seasonId, $lockVersionId));
            if ($cacheItem->isHit()) {
                $cached = $cacheItem->get();
                if (\is_array($cached)) {
                    return $cached;
                }
            }
        }

        // Base plan only: dated constraints (attached to a CalendarEntry period)
        // are excluded from generation. See specs/courantes/calendar-entry-modele-donnees.md §c.
        $constraints = $this->sortedById($em->getRepository(Constraint::class)->findPermanentByClubSeason($clubId, $seasonId));
        // Lot 4 : le socle a son plan — grille, réservations et groupes du socle portent le plan de saison.
        $soclePlanId = $this->soclePlanIdOf($seasonId);
        // Lot 6, PR 4 — les cases du planning de saison : une équipe ou un gymnase décoché sort de la demande par les
        // sept filtres d'une période, dans le même ordre (`buildForPeriod`). Ses réservations et ses séances ne partent
        // pas non plus, comme en période (lot 6, PR 8d : le décochage les retire, la demande ne les sert jamais).
        ['teams' => $deactivatedTeamIds, 'venues' => $disabledVenueIds] = $this->uncheckedOf($soclePlanId);

        // Pre-load venue availabilities to avoid N+1 queries in serializeVenue().
        // Base plan only: the season plan's slots — a period's own slots (a gym lent
        // for a window) must never leak into the base generation.
        $availabilitiesByVenue = [];
        if ($this->venueTrainingSlotRepository instanceof VenueTrainingSlotRepository) {
            $rows = $this->venueTrainingSlotRepository->findBy(['clubId' => $clubId, 'seasonId' => $seasonId, 'schedulePlanId' => $soclePlanId], ['id' => 'ASC']);
            foreach ($rows as $row) {
                if (isset($disabledVenueIds[$row->getVenueId()])) {
                    continue; // gymnase décoché : il ne sert pas ce planning
                }
                $availabilitiesByVenue[$row->getVenueId()][] = $row;
            }
        }

        $this->currentAvailabilitiesByVenue = $availabilitiesByVenue;
        $this->currentSeasonSlotPhotos = [];

        $payload = $this->buildPayload(
            clubId: $clubId,
            seasonId: $seasonId,
            venues: array_values(array_filter(
                $this->findByClubSeason(Venue::class, $clubId, $seasonId, $em),
                static fn (Venue $venue): bool => !isset($disabledVenueIds[$venue->getId()]),
            )),
            teams: array_values(array_filter(
                $this->findByClubSeason(Team::class, $clubId, $seasonId, $em),
                static fn (Team $team): bool => !isset($deactivatedTeamIds[$team->getId()]),
            )),
            coaches: $this->findByClubSeason(Coach::class, $clubId, $seasonId, $em),
            teamCoaches: $this->findByClubSeason(TeamCoach::class, $clubId, $seasonId, $em),
            coachPlayerMemberships: $this->findByClubSeason(CoachPlayerMembership::class, $clubId, $seasonId, $em),
            // Les séances de la SEULE version chargée : ni celles d'un overlay (palier B), ni celles
            // d'une version sœur, dont un verrou retiré ou déplacé reviendrait sinon. Celles d'un gymnase ou d'une
            // équipe décochés ne partent pas.
            slotTemplates: null === $lockVersionId ? [] : array_values(array_filter(
                $this->findSlotTemplatesOfVersion($lockVersionId, $em),
                static fn (ScheduleSlotTemplate $template): bool => !isset($disabledVenueIds[$template->getVenueId()]) && !isset($deactivatedTeamIds[$template->getTeamId()]),
            )),
            priorityTiers: $em->getRepository(PriorityTier::class)->findBy([], ['id' => 'ASC']),
            solverSeed: $solverSeed,
            constraints: $constraints,
            // Base-plan reservations (the season plan) — durable HARD pins ; celles d'un gymnase ou d'une équipe décochés
            // ne partent pas (un créneau libre, sans équipe, reste).
            reservations: array_values(array_filter(
                $em->getRepository(Reservation::class)->findBy(['clubId' => $clubId, 'seasonId' => $seasonId, 'schedulePlanId' => $soclePlanId], ['id' => 'ASC']),
                static fn (Reservation $reservation): bool => !isset($disabledVenueIds[$reservation->getVenueId()])
                    && (null === $reservation->getTeamId() || !isset($deactivatedTeamIds[$reservation->getTeamId()])),
            )),
            // Base-plan mutualisation blocks (the season plan, P2-51). Un membre en pause
            // est filtré au roster dans serializeSharedBlocks.
            sharedBlocks: $em->getRepository(SharedTrainingBlock::class)->findBy(['clubId' => $clubId, 'seasonId' => $seasonId, 'schedulePlanId' => $soclePlanId], ['id' => 'ASC']),
            // Passerelles (lot 11) : celles que le planning de saison coche, à l'intensité de sa case. Filtrées au
            // roster dans serializeTeamLinks.
            teamLinks: $this->linksOf($soclePlanId),
            // P2-53 RMM-8 — matrice de trajet : temps au club entre deux lieux (lot 3, PR 5), servis
            // pour la saison (les deux lieux y ont un gymnase), nommés par ses gymnases ; la même
            // nourrit socle et périodes. Triée à la sérialisation ; sa présence (≥1 ligne) active la
            // règle implicite `travelTime` (opt-in au premier geste).
            venueTravelTimes: $this->travelTimesOfSeason($clubId, $seasonId, $em),
            // Les séances et le plafond de chaque équipe : sa ligne du socle.
            teamLines: $this->teamLinesOf($soclePlanId),
            // La règle de trajet du plan de saison, la sienne seule.
            travelRule: $this->travelRuleOf($soclePlanId),
        );

        $this->currentAvailabilitiesByVenue = [];
        $payload = $this->withoutRulesOfUnchecked($payload, $deactivatedTeamIds, $disabledVenueIds);

        if ($cacheItem instanceof CacheItemInterface) {
            $cacheItem->set($payload);
            $cacheItem->expiresAfter(self::CACHE_TTL_SECONDS);
            // Taguer par CLUB : c'est le tag, et non la clé, que le listener invalide.
            // ⚠ La garde porte sur le POOL, pas sur l'item : `CacheItem::tag()` lève une
            // LogicException si l'item ne vient pas d'un pool tag-aware, et son drapeau
            // `isTaggable` est protected — un `instanceof ItemInterface` ne dirait rien.
            if ($this->scheduleCachePool instanceof TagAwareAdapterInterface && $cacheItem instanceof ItemInterface) {
                $cacheItem->tag(self::cacheTag($clubId));
            }
            $this->scheduleCachePool->save($cacheItem);
        }

        return $payload;
    }

    /**
     * Le payload d'une période (palier B), hors cache (les périodes sont rares ; la clé du socle reste
     * propre), à partir de ses SEULS scalaires — calculable AVANT toute génération (P2-9ter).
     *
     * - fermeture : toutes les règles de saison par défaut (moins celles décochées) + les datées ;
     * - vacances (reprise) : les règles de saison selon le défaut de la nature, + les datées.
     *
     * Une entrée datée `config.type=venue_closed` ne produit AUCUNE contrainte : depuis P2-5 5b le
     * gymnase fermé PERD ses créneaux les jours de semaine effectivement fermés (incident ∩ fenêtre).
     * Pas de créneau ⇒ pas de variable ⇒ le solveur ne peut pas placer là ce jour-là.
     *
     * Une contrainte d'ÉQUIPE dont l'équipe est écartée de la période est abandonnée (son équipe est
     * absente du payload — aucun teamId fantôme).
     *
     * `$scheduleId` null = avant génération : aucun `ScheduleSlotTemplate` n'existe encore, et c'est
     * SÉMANTIQUEMENT JUSTE — les verrous durables sont les `Reservation`, portées par le
     * `schedulePlanId`, qui sont lues dans les deux cas.
     *
     * @return array<string, mixed>
     */
    private function buildForPeriod(
        EntityManagerInterface $em,
        string $clubId,
        string $seasonId,
        string $schedulePlanId,
        int $solverSeed,
        ?string $scheduleId,
        ?PlanSelection $selection,
    ): array {
        if (!$this->periodConstraintSelector instanceof PeriodConstraintSelector) {
            throw new LogicException('ScheduleConstraintBuilder requires the period constraint selector for overlay builds.');
        }
        if (!$this->liveStructure instanceof LiveStructure) {
            throw new LogicException('ScheduleConstraintBuilder requires the live structure for overlay builds.');
        }
        $liveStructure = $this->liveStructure;

        // P2-14 — LA sélection (quelles entités partent au solveur, pourquoi les autres
        // non) est calculée par la source UNIQUE partagée avec le gate pré-solve. Ce qui
        // suit ne fait plus que SÉRIALISER cette sélection ; les post-filtres sur lignes
        // sérialisées plus bas restent en défense en profondeur (ils attrapent les
        // expansions par équipe, invisibles au niveau entité).
        // Les équipes servent DEUX fois (la sélection dérive ses actives, le payload les
        // sérialise) : une seule requête, passée à la sélection (revue #340 round 1).
        // La structure se lit du jour, triée par id.
        $clubSeasonTeams = $liveStructure->rows($clubId, $seasonId, Team::class);
        // Sélection RÉUTILISÉE quand l'appelant la tient déjà (le gate pré-solve la calcule
        // pour ses warnings) : la recalculer coûtait ~7 requêtes par ouverture de récap pour
        // une valeur en main (revue #341).
        // Une sélection fournie DOIT être celle de ce plan : sinon on mélangerait deux
        // périodes en silence (revue #341 round 2). Une incohérence ici est une faute de
        // programmation, pas une donnée douteuse — on lève.
        if ($selection instanceof PlanSelection && $selection->schedulePlanId !== $schedulePlanId) {
            throw new LogicException('The provided period selection belongs to another schedule plan.');
        }
        $selection ??= $this->periodConstraintSelector->selectForPlan($schedulePlanId, $clubSeasonTeams);
        $deactivatedTeamIds = $selection->deactivatedTeamIds;
        $disabledVenueIds = $selection->disabledVenueIds;
        $constraints = $this->sortedById($selection->kept);
        $seasonVenues = $liveStructure->rows($clubId, $seasonId, Venue::class);

        // PR 6 (lot 8), bulle PR 3b — les photos des contraintes « Garder ses créneaux de saison » ACTIVES de ce plan,
        // extraites de la sélection déjà calculée. Le handler les lit après `buildForPlan` pour greffer les keep. La
        // famille SEASON_SLOTS est filtrée du payload moteur (serializeUnifiedConstraints) : ici on n'en garde que la
        // photo. Une entrée dont le gymnase n'existe plus dans la saison n'est pas émise ; une règle sans photo (base
        // non convertie) lève ({@see SeasonSlotPhoto::entriesOf}).
        $liveVenueIds = [];
        foreach ($seasonVenues as $venue) {
            $liveVenueIds[$venue->getId()] = true;
        }
        $photos = [];
        foreach ($constraints as $constraint) {
            if (ConstraintFamily::SEASON_SLOTS === $constraint->getFamily() && $constraint->getIsActive() && null !== $constraint->getScopeTargetId()) {
                foreach (SeasonSlotPhoto::entriesOf($constraint) as $entry) {
                    if (isset($liveVenueIds[$entry['venueId']])) {
                        $photos[] = $entry;
                    }
                }
            }
        }
        $this->currentSeasonSlotPhotos = $photos;

        // P2-5 5b / P2-38 / indispo informative — granularité JOUR des fermetures : les jours de
        // semaine EFFECTIVEMENT fermés par gymnase (incident × masque manuel), portés par la
        // SÉLECTION. La composition vit dans la MAISON UNIQUE `PlanVenueClosures`, TRANSVERSALE
        // (toutes entrées confondues) : le gate et le garde partagent la même — sinon payload,
        // récap et OrphanPinGuard diraient trois choses des mêmes fermetures. Pas de créneau ⇒ pas
        // de variable ⇒ le solveur ne peut pas placer là ; il PEUT les autres jours (dont ceux
        // rouverts OPEN par le gestionnaire, l'incident étant désormais informatif).
        $closedWeekdaysByVenue = $selection->effectiveClosedWeekdaysByVenue;

        // La grille de la PÉRIODE, et elle seule — aucune union avec les créneaux de
        // saison. C'est ce qui rend le modèle sûr : un gymnase n'a jamais deux jeux de
        // créneaux dans une période, donc rien ne peut se chevaucher entre couches ni
        // rendre un verrou ambigu (deux créneaux au même horaire, l'un « de saison »
        // l'autre « de période »). P2-5 5b : un gymnase fermé perd ses créneaux sur ses
        // jours FERMÉS uniquement (day-précis) — le reste passe.
        $availabilitiesByVenue = [];
        if ($this->venueTrainingSlotRepository instanceof VenueTrainingSlotRepository) {
            foreach ($this->venueTrainingSlotRepository->findBy(['schedulePlanId' => $schedulePlanId], ['id' => 'ASC']) as $row) {
                $rowVenueId = $row->getVenueId();
                if (isset($disabledVenueIds[$rowVenueId])) {
                    continue; // gymnase désactivé : il ne sert pas cette période
                }
                if (isset($closedWeekdaysByVenue[$rowVenueId][$row->getDayOfWeek()])) {
                    continue; // gymnase fermé ce jour-là : créneau retiré du payload
                }
                $availabilitiesByVenue[$rowVenueId][] = $row;
            }
        }
        $this->currentAvailabilitiesByVenue = $availabilitiesByVenue;

        // Deactivated teams (computed by the selection) are dropped from the payload.
        $teams = array_values(array_filter(
            $clubSeasonTeams,
            static fn (Team $team): bool => !isset($deactivatedTeamIds[$team->getId()]),
        ));

        $payload = $this->buildPayload(
            clubId: $clubId,
            seasonId: $seasonId,
            // Un gymnase DÉSACTIVÉ sort du payload : l'y laisser avec 0 créneau serait
            // inoffensif pour le solveur, mais toute contrainte le nommant deviendrait un
            // id fantôme (cf. post-filtre plus bas) — on le retire à la source.
            venues: array_values(array_filter(
                $seasonVenues,
                static fn (Venue $venue): bool => !isset($disabledVenueIds[$venue->getId()]),
            )),
            teams: $teams,
            coaches: $this->findByClubSeason(Coach::class, $clubId, $seasonId, $em),
            // La structure du jour rend les liens équipe-coach par date de création : la demande les veut par id.
            teamCoaches: $this->sortedLinksById($liveStructure->rows($clubId, $seasonId, TeamCoach::class)),
            coachPlayerMemberships: $liveStructure->rows($clubId, $seasonId, CoachPlayerMembership::class),
            // Overlay's OWN slot templates (its work-loop locks), not the base plan's.
            // Filtre défensif : un verrou sur un gymnase désactivé pointerait un gymnase
            // absent du payload. Un verrou ORPHELIN (plus aucun créneau à cet horaire) est,
            // lui, une ERREUR annoncée AVANT la génération (GenerateScheduleController) —
            // on ne l'escamote pas en silence.
            // ⚠ Court-circuit d'INTENTION et d'économie, pas une branche de comportement :
            // `scheduleId` est NOT NULL sur l'entité, donc `findBy(['scheduleId' => null])`
            // rendrait `[]` de toute façon. Le retirer ne changerait aucun résultat — il
            // évite une requête inutile à chaque appel pré-génération et dit au lecteur
            // que « pas de version » n'est pas un cas dégradé. Aucun test ne peut donc le
            // faire tomber : ne pas en écrire un qui prétendrait le contraire.
            slotTemplates: null === $scheduleId ? [] : array_values(array_filter(
                $em->getRepository(ScheduleSlotTemplate::class)->findBy(['scheduleId' => $scheduleId], ['id' => 'ASC']),
                static fn (ScheduleSlotTemplate $template): bool => !isset($disabledVenueIds[$template->getVenueId()]) && !isset($deactivatedTeamIds[$template->getTeamId()]),
            )),
            priorityTiers: $em->getRepository(PriorityTier::class)->findBy([], ['id' => 'ASC']),
            solverSeed: $solverSeed,
            constraints: $constraints,
            // Overlay reservations: this period's own pins (base ones don't leak in,
            // mirroring how HOLIDAY overlays use only dated constraints). Celles d'une équipe décochée ne partent pas
            // (lot 6, PR 8d ; un créneau libre, sans équipe, reste).
            reservations: array_values(array_filter(
                $em->getRepository(Reservation::class)->findBy(['schedulePlanId' => $schedulePlanId], ['id' => 'ASC']),
                static fn (Reservation $reservation): bool => !isset($disabledVenueIds[$reservation->getVenueId()])
                    && (null === $reservation->getTeamId() || !isset($deactivatedTeamIds[$reservation->getTeamId()])),
            )),
            // Period mutualisation blocks: this plan's own (schedulePlanId = planId, P2-51). Un
            // membre désactivé pour la période est filtré au roster dans serializeSharedBlocks.
            sharedBlocks: $em->getRepository(SharedTrainingBlock::class)->findBy(['schedulePlanId' => $schedulePlanId], ['id' => 'ASC']),
            // Passerelles (lot 11) : celles que CE plan coche, à l'intensité de sa case, sous l'identifiant de la
            // passerelle. Le roster de période filtre : une équipe désactivée pour la période sort du payload, son lien
            // est abandonné (serializeTeamLinks).
            teamLinks: $this->linksOf($schedulePlanId),
            // P2-53 RMM-8 — matrice de trajet : STRUCTURE de club+saison, mêmes lignes que le
            // socle (jamais une copie ancrée au plan) — le trajet entre deux gymnases ne change
            // pas parce qu'on est en période. Sa présence active `travelTime` (opt-in).
            venueTravelTimes: $this->travelTimesOfSeason($clubId, $seasonId, $em),
            // ADR-0002 inv. 5 — le bloc `implicitRules` résout la COPIE de CE plan (repli saison
            // si legacy), jamais la portée saison directement : c'est ce que le socle
            // fait, ici on porte la période.
            implicitRules: $this->implicitRuleResolver?->resolveForPlan($clubId, $seasonId, $schedulePlanId),
            // Les séances et le plafond de chaque équipe : sa ligne dans CE plan, posée à sa naissance.
            teamLines: $this->teamLinesOf($schedulePlanId),
            // La règle de trajet de CE plan, posée à sa naissance : jamais celle de la saison.
            travelRule: $this->travelRuleOf($schedulePlanId),
        );

        $this->currentAvailabilitiesByVenue = [];
        // ⚠ Ne PAS réinitialiser `currentSeasonSlotPhotos` ici : il est posé plus haut (depuis la
        // sélection) et le handler le LIT APRÈS le retour de `buildForPlan` pour greffer les keep.
        // Le champ ci-dessus est transient (consommé PENDANT buildPayload) ; celui-ci est un
        // RÉSULTAT du build, exposé par `lastSeasonSlotPhotos()`.

        // P2-5 5b : les gymnases fermés sont retirés de l'availability day-précisément
        // (ci-dessus) — le forbid tous-jours `expandClosedVenues` est supprimé (l'engine
        // forbidden_assignments était day-blind, il fermait le gymnase TOUTE la semaine
        // même si l'incident n'en couvrait qu'une partie).

        $payload = $this->withoutRulesOfUnchecked($payload, $deactivatedTeamIds, $disabledVenueIds);

        // V1 — LES VERROUS D'UNE PÉRIODE SURVIVENT À « RÉGÉNÉRER ». Une version NUE (celle que crée
        // « Régénérer ») n'a aucun slotTemplate propre : sans cette greffe les verrous HARD ne
        // partaient qu'en `previousAssignments` (SOFT, convergence) et revenaient NONE. On greffe
        // donc les HARD de la version SOURCE du plan (maison unique) comme épingles, en forme
        // CANONIQUE pour que le hash de structure soit STABLE d'une génération à l'autre :
        //  - `id` DÉRIVÉ DU PLACEMENT (team:venue:jour:HH:MM), jamais l'id de ligne (scopé par
        //    version, il divergerait entre la source V et la version V+1 et ferait clignoter le
        //    bandeau « à régénérer ») ;
        //  - `pendingConstraintSuggestion` à null, tri par placement — déterministe.
        // Dédupliqué par PLACEMENT, le PROPRE gagnant : les slotTemplates propres (gate sur une
        // version existante) et les réservations déjà dans le payload priment ; un verrou repassé
        // NONE ne revient pas (il n'est plus HARD dans la source). Source absente (1re génération)
        // ou aucun HARD ⇒ payload byte-identique à avant V1 — rien n'est appendé.
        $payload['slotTemplates'] = $this->appendInheritedCanonicalHardSlots(
            \is_array($payload['slotTemplates'] ?? null) ? $payload['slotTemplates'] : [],
            $schedulePlanId,
            $disabledVenueIds,
            $deactivatedTeamIds,
        );

        return $payload;
    }

    /**
     * Les deux derniers des sept filtres d'un plan (période, et planning de saison depuis le lot 6, PR 4), sur les règles
     * SÉRIALISÉES.
     *
     * Drop any SERIALIZED TEAM row targeting a team deactivated for the plan — an original TEAM constraint, OR a CLUB/tag
     * constraint expanded per-team during serialization (serializeConstraintRow emits scope=TEAM + scopeTargetId=teamId).
     * The team is absent from the payload roster, so a ghost teamId here could turn the solve INFEASIBLE. Filtering the
     * serialized payload (not the entity list) catches the CLUB+targetTag expansion the entity-level scope check would
     * miss.
     *
     * Miroir du filtre équipes, côté GYMNASES : une contrainte qui nomme un gymnase absent du payload est un id fantôme.
     * Le gestionnaire en est AVERTI au récap (ValidateConstraintsController) — ignorer sans le dire était le défaut de
     * #285. Les clés qui nomment un gymnase sont celles du validateur (`uuidKeys()`), liste unique partagée avec le
     * sélecteur de période : le récap et le solveur voient le MÊME jeu de contraintes.
     *
     * @param array<string, mixed> $payload
     * @param array<string, true>  $deactivatedTeamIds
     * @param array<string, true>  $disabledVenueIds
     *
     * @return array<string, mixed>
     */
    private function withoutRulesOfUnchecked(array $payload, array $deactivatedTeamIds, array $disabledVenueIds): array
    {
        if ([] !== $deactivatedTeamIds && \is_array($payload['constraints'] ?? null)) {
            $payload['constraints'] = array_values(array_filter(
                $payload['constraints'],
                static fn (mixed $row): bool => !\is_array($row)
                    || ConstraintScope::TEAM->value !== ($row['scope'] ?? null)
                    || !isset($deactivatedTeamIds[(string) ($row['scopeTargetId'] ?? '')]),
            ));
        }

        if ([] !== $disabledVenueIds && \is_array($payload['constraints'] ?? null)) {
            $venueKeys = new ConstraintConfigValidator()->uuidKeys();
            $payload['constraints'] = array_values(array_filter(
                $payload['constraints'],
                static function (mixed $row) use ($disabledVenueIds, $venueKeys): bool {
                    if (!\is_array($row)) {
                        return true;
                    }
                    if (ConstraintScope::FACILITY->value === ($row['scope'] ?? null)
                        && isset($disabledVenueIds[(string) ($row['scopeTargetId'] ?? '')])) {
                        return false;
                    }
                    $config = \is_array($row['config'] ?? null) ? $row['config'] : [];
                    foreach ($venueKeys as $venueKey) {
                        if (isset($disabledVenueIds[(string) ($config[$venueKey] ?? '')])) {
                            return false;
                        }
                    }

                    return true;
                },
            ));
        }

        return $payload;
    }

    /**
     * Les équipes et les gymnases décochés d'un plan, lus sur ses lignes (lot 6, PR 4).
     *
     * @return array{teams: array<string, true>, venues: array<string, true>}
     */
    private function uncheckedOf(string $planId): array
    {
        if (!$this->planComposition instanceof PlanComposition) {
            throw new LogicException('ScheduleConstraintBuilder requires the plan composition for club/season and period builds.');
        }

        return $this->planComposition->uncheckedOf($planId);
    }

    /**
     * Les lignes d'équipes d'un plan (lot 4, PR 3a) ; lève si une ligne manque.
     *
     * @return array<string, PlanTeam>
     */
    private function teamLinesOf(string $planId): array
    {
        if (!$this->planComposition instanceof PlanComposition) {
            throw new LogicException('ScheduleConstraintBuilder requires the plan composition for club/season and period builds.');
        }

        return $this->planComposition->teamsOf($planId);
    }

    /** Le plan de saison, qui porte les lignes du socle (lot 4). */
    private function soclePlanIdOf(string $seasonId): string
    {
        if (!$this->soclePlan instanceof SoclePlan) {
            throw new LogicException('ScheduleConstraintBuilder requires the season plan (SoclePlan) for club/season builds.');
        }

        return $this->soclePlan->idOf($seasonId);
    }

    /**
     * Greffe les verrous HARD HÉRITÉS de la version SOURCE du plan ({@see SchedulePlanProvisioner::
     * lockSourceScheduleIdOfPlan}) sur les slotTemplates DÉJÀ sérialisés, en forme CANONIQUE et
     * dédupliqués par placement (les existants — propres + réservations — gagnent). Voir le POURQUOI
     * au seul site d'appel (buildForPlan, période). Sans résolveur (mode sans DB) ou sans source → rend
     * la liste telle quelle.
     *
     * @param array<mixed>        $existing           slotTemplates déjà dans le payload (propres ∪ réservations)
     * @param array<string, true> $disabledVenueIds
     * @param array<string, true> $deactivatedTeamIds
     *
     * @return array<mixed>
     */
    private function appendInheritedCanonicalHardSlots(array $existing, string $schedulePlanId, array $disabledVenueIds, array $deactivatedTeamIds): array
    {
        if (!$this->schedulePlanProvisioner instanceof SchedulePlanProvisioner || !$this->entityManager instanceof EntityManagerInterface) {
            return $existing;
        }
        $sourceId = $this->schedulePlanProvisioner->lockSourceScheduleIdOfPlan($schedulePlanId);
        if (null === $sourceId) {
            return $existing;
        }

        $seen = [];
        foreach ($existing as $slot) {
            if (\is_array($slot)) {
                $seen[$this->pinKey((string) ($slot['teamId'] ?? ''), (string) ($slot['venueId'] ?? ''), (int) ($slot['dayOfWeek'] ?? -1), (string) ($slot['startTime'] ?? ''))] = true;
            }
        }

        $inherited = [];
        foreach ($this->entityManager->getRepository(ScheduleSlotTemplate::class)->findBy(['scheduleId' => $sourceId], ['id' => 'ASC']) as $template) {
            if (LockLevel::HARD !== $template->getLockLevel()) {
                continue; // un verrou repassé NONE ne revient pas
            }
            if (isset($disabledVenueIds[$template->getVenueId()])) {
                continue; // gymnase désactivé : même filtre défensif que les templates propres
            }
            if (isset($deactivatedTeamIds[$template->getTeamId()])) {
                continue; // équipe décochée : sa séance ne part pas (lot 6, PR 8d)
            }
            $key = $this->pinKey($template->getTeamId(), $template->getVenueId(), $template->getDayOfWeek(), $template->getStartTime()->format('H:i'));
            if (isset($seen[$key])) {
                continue; // placement déjà épinglé (propre ou réservation) — le propre gagne
            }
            $seen[$key] = true;
            $serialized = $this->serializeSlotTemplate($template);
            // Forme CANONIQUE : id dérivé du placement (jamais l'id de ligne), suggestion à null.
            $serialized['id'] = \sprintf('%s:%s:%d:%s', $serialized['teamId'], $serialized['venueId'], $serialized['dayOfWeek'], substr((string) $serialized['startTime'], 0, 5));
            $serialized['pendingConstraintSuggestion'] = null;
            $inherited[$key] = $serialized;
        }

        // Tri par placement (clé canonique) : ordre déterministe, indépendant des id de ligne.
        ksort($inherited);

        return array_merge(array_values($existing), array_values($inherited));
    }

    /** Identité d'un placement épinglé (heure normalisée H:i — la source peut porter les secondes). */
    private function pinKey(string $teamId, string $venueId, int $dayOfWeek, string $startTime): string
    {
        return $teamId . '|' . $venueId . '|' . $dayOfWeek . '|' . substr($startTime, 0, 5);
    }

    /**
     * Sérialise les blocs de mutualisation (P2-51) en `{id, teamIds, commonSessions}`. Les membres
     * sont filtrés au ROSTER du payload (une équipe désactivée pour la période sort du payload,
     * son id serait fantôme dans le bloc) ; un bloc qui tombe sous 2 membres actifs est ABANDONNÉ
     * (le schéma moteur exige ≥ 2). teamIds triés = déterminisme du hash de snapshot.
     *
     * @param array<SharedTrainingBlock> $blocks
     * @param array<Team>                $teams
     *
     * @return array<int, array{id: string, teamIds: list<string>, commonSessions: int}>
     */
    private function serializeSharedBlocks(array $blocks, array $teams): array
    {
        if ([] === $blocks || !$this->entityManager instanceof EntityManagerInterface) {
            return [];
        }

        $rosterIds = [];
        foreach ($teams as $team) {
            $rosterIds[$team->getId()] = true;
        }

        $result = [];
        foreach ($blocks as $block) {
            $rows = $this->entityManager->getRepository(SharedTrainingBlockTeam::class)
                ->findBy(['blockId' => $block->getId()], ['teamId' => 'ASC']);
            $teamIds = [];
            foreach ($rows as $row) {
                if (isset($rosterIds[$row->getTeamId()])) {
                    $teamIds[] = $row->getTeamId();
                }
            }
            sort($teamIds);
            if (\count($teamIds) < 2) {
                continue; // moins de 2 membres actifs : le bloc n'a plus de sens
            }
            $result[] = [
                'id' => $block->getId(),
                'teamIds' => $teamIds,
                'commonSessions' => $block->getCommonSessions(),
            ];
        }

        return $result;
    }

    /**
     * Sérialise les passerelles en `{id, teamAId, teamBId, intensity}`. FILTRÉ au ROSTER du
     * payload : une passerelle dont l'une des deux équipes est absente du roster (désactivée pour
     * la période) est ABANDONNÉE — jamais un teamId fantôme (miroir de serializeSharedBlocks).
     * `intensity` = l'intensité CÔTÉ ENTRAÎNEMENT (rangée HARD/PREFERRED, émise par `RuleIntensity::engineValue()` : HARD part MANDATORY). Inerte en PR-1.
     *
     * @param array<TeamLink> $links
     * @param array<Team>     $teams
     *
     * @return array<int, array{id: string, teamAId: string, teamBId: string, intensity: string}>
     */
    private function serializeTeamLinks(array $links, array $teams): array
    {
        if ([] === $links) {
            return [];
        }

        $rosterIds = [];
        foreach ($teams as $team) {
            $rosterIds[$team->getId()] = true;
        }

        $result = [];
        foreach ($links as $link) {
            if (!isset($rosterIds[$link->getTeamAId()], $rosterIds[$link->getTeamBId()])) {
                continue; // une équipe hors roster : le lien n'a pas de sens dans ce payload
            }
            $result[] = [
                'id' => $link->getId(),
                'teamAId' => $link->getTeamAId(),
                'teamBId' => $link->getTeamBId(),
                'intensity' => $link->getTrainingIntensity()->engineValue(),
            ];
        }

        return $result;
    }

    /**
     * Sérialise la matrice de trajet en `{venueAId, venueBId, drivingMinutes, walkingMinutes}`,
     * TRIÉE par (venueAId, venueBId) — tri déterministe pour un payload stable. Les couples sont
     * nommés par les gymnases de la saison et rangés selon eux, venueAId < venueBId
     * ({@see VenueTravelTimeRepository::forSeason}) ; on ne filtre PAS au roster des gymnases (le
     * moteur ne lit un couple que si les deux gymnases portent des séances). Les minutes NULLABLES
     * passent telles quelles : le moteur applique le défaut 20.
     *
     * @param list<array{row: VenueTravelTime, venueAId: string, venueBId: string}> $rows
     *
     * @return array<int, array{venueAId: string, venueBId: string, drivingMinutes: ?int, walkingMinutes: ?int}>
     */
    private function serializeVenueTravelTimes(array $rows): array
    {
        $result = [];
        foreach ($rows as $served) {
            $result[] = [
                'venueAId' => $served['venueAId'],
                'venueBId' => $served['venueBId'],
                'drivingMinutes' => $served['row']->getDrivingMinutes(),
                'walkingMinutes' => $served['row']->getWalkingMinutes(),
            ];
        }

        usort(
            $result,
            static fn (array $a, array $b): int => [$a['venueAId'], $a['venueBId']] <=> [$b['venueAId'], $b['venueBId']],
        );

        return $result;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $className
     *
     * @return array<T>
     */
    private function findByClubSeason(string $className, string $clubId, string $seasonId, ?EntityManagerInterface $entityManager = null): array
    {
        $em = $entityManager ?? $this->entityManager;
        if (!$em instanceof EntityManagerInterface) {
            throw new LogicException('Entity manager is not available.');
        }

        return $em->getRepository($className)->findBy(
            ['clubId' => $clubId, 'seasonId' => $seasonId],
            ['id' => 'ASC'],
        );
    }

    /** @return list<array{row: VenueTravelTime, venueAId: string, venueBId: string}> */
    private function travelTimesOfSeason(string $clubId, string $seasonId, EntityManagerInterface $em): array
    {
        $repository = $em->getRepository(VenueTravelTime::class);

        return $repository->forSeason($clubId, $seasonId);
    }

    /**
     * Contraintes triées sur l'identifiant émis ({@see Constraint::engineId} : celui de l'origine d'une copie de période,
     * le sien sinon) : sans ORDER BY, PostgreSQL rend l'ordre physique, qui change dès qu'une ligne est réécrite — la
     * même donnée doit donner la même demande au moteur.
     *
     * @param array<Constraint> $constraints
     *
     * @return list<Constraint>
     */
    private function sortedById(array $constraints): array
    {
        usort($constraints, static fn (Constraint $a, Constraint $b): int => strcmp($a->engineId(), $b->engineId()));

        return $constraints;
    }

    /**
     * Les passerelles cochées dans un plan, à l'intensité de leur case, par identifiant de passerelle (lot 11).
     *
     * @return list<TeamLink>
     */
    private function linksOf(string $planId): array
    {
        if (!$this->planLinks instanceof PlanLinks) {
            throw new LogicException('ScheduleConstraintBuilder requires the plan links for club/season and period builds.');
        }

        return $this->planLinks->ofPlan($planId);
    }

    /**
     * Liens équipe-coach triés par id, l'ordre de la demande.
     *
     * @param list<TeamCoach> $links
     *
     * @return list<TeamCoach>
     */
    private function sortedLinksById(array $links): array
    {
        usort($links, static fn (TeamCoach $a, TeamCoach $b): int => strcmp($a->getId(), $b->getId()));

        return $links;
    }

    /** @return array<ScheduleSlotTemplate> */
    private function findSlotTemplatesOfVersion(string $scheduleId, EntityManagerInterface $em): array
    {
        return $em->getRepository(ScheduleSlotTemplate::class)->findBy(['scheduleId' => $scheduleId], ['id' => 'ASC']);
    }

    /** @return array<string, mixed> */
    private function serializeVenue(Venue $venue): array
    {
        // Contrat allégé (ENG-60) — couleur, coordonnées, source, référence externe, « gymnase
        // extérieur » et lien de saison ne partent plus : le solveur ne les lit pas. Le nom reste
        // (diagnostics lisibles). Retirer un champ d'ici impose de réaligner les snapshots
        // (`app:schedule:prune-unread-snapshot-fields`).
        return [
            'id' => $venue->getId(),
            'name' => $venue->getName(),
            'trainingSlots' => $this->buildTrainingSlots($this->currentAvailabilitiesByVenue[$venue->getId()] ?? [], $venue->getCanSplit()),
        ];
    }

    /**
     * @param array<VenueTrainingSlot> $slots
     *
     * @return array<int, array{dayOfWeek: int, startTime: string, durationMinutes: int, capacity: int}>
     */
    private function buildTrainingSlots(array $slots, bool $canSplit): array
    {
        if ([] === $slots) {
            return [];
        }

        $result = [];
        foreach ($slots as $slot) {
            // Divisibility is a venue property: an indivisible venue (single
            // court) can host at most one team per slot, whatever the slot's
            // stored capacity. Only a splittable venue may expose capacity > 1.
            $capacity = $canSplit ? $slot->getCapacity() : 1;
            // Lot 4bis — un créneau LIBRE posé sur cette case RETIRE une place. Non sécable (cap 1)
            // → le créneau DISPARAÎT du payload (capacité 0) ; le solveur ne peut plus y placer
            // personne, exactement comme une capacité en moins (reco A + C). On ne touche la case que
            // s'il EXISTE des créneaux libres — sinon on n'accède même pas au venueId (économie +
            // compatibilité avec les créneaux de test sans venueId).
            if ([] !== $this->currentFreeSlotCountByCase) {
                $key = $slot->getVenueId() . '|' . $slot->getDayOfWeek() . '|' . $slot->getStartTime()->format('H:i');
                $capacity -= $this->currentFreeSlotCountByCase[$key] ?? 0;
                if ($capacity <= 0) {
                    continue;
                }
            }
            $result[] = [
                'dayOfWeek' => $slot->getDayOfWeek(),
                'startTime' => $slot->getStartTime()->format('H:i'),
                'durationMinutes' => $slot->getDurationMinutes(),
                'capacity' => $capacity,
            ];
        }

        usort($result, static fn (array $a, array $b): int => $a['dayOfWeek'] <=> $b['dayOfWeek'] ?: strcmp($a['startTime'], $b['startTime']));

        return $result;
    }

    /**
     * Lot 4bis — nombre de créneaux LIBRES (réservations sans équipe) par case
     * (`venueId|dayOfWeek|H:i`). `buildTrainingSlots` en retire autant de places à la capacité.
     *
     * @param array<Reservation> $reservations
     *
     * @return array<string, int>
     */
    private function freeSlotCountByCase(array $reservations): array
    {
        $byCase = [];
        foreach ($reservations as $reservation) {
            if (null !== $reservation->getTeamId()) {
                continue;
            }
            $key = $reservation->getVenueId() . '|' . $reservation->getDayOfWeek() . '|' . $reservation->getStartTime()->format('H:i');
            $byCase[$key] = ($byCase[$key] ?? 0) + 1;
        }

        return $byCase;
    }

    /** @return array<string, mixed> */
    private function serializeTeam(Team $team, string $seasonId, PlanTeam $line): array
    {
        $sportCategory = null;
        if ($this->entityManager instanceof EntityManagerInterface) {
            $sportCategory = $this->entityManager->getRepository(SportCategory::class)->find($team->getSportCategoryId());
        }

        // Contrat 1.3 (ENG-53) — `tags`, `minSessionsOverride` et `isActive` d'entité ont quitté le
        // payload : aucun n'était lu par le solveur. La désactivation qui compte passe par les
        // overrides de période (`deactivatedTeamIds`), qui filtrent l'équipe du payload en amont ;
        // `Team.isActive` reste un attribut d'archivage SANS effet solveur. Les tags ne voyagent
        // plus : ils ne servent qu'à éclater les règles de groupe (`TeamTagResolver`).
        // Contrat 1.10 — séances max par jour, émis SEULEMENT au-delà de 1 : un club resté partout à
        // 1 garde un payload (et une empreinte de structure) byte-identique à celui d'avant le champ.
        $maxPerDay = $line->getMaxSessionsPerDay();

        // Contrat allégé (ENG-60) — catégorie, âge maximal, genre, niveau et lien de saison ne
        // partent plus : le solveur ne les lit pas. `ageMin` et le nom restent.
        return [
            'id' => $team->getId(),
            'ageMin' => $sportCategory?->getAgeMin(),
            'priorityTierId' => $team->getPriorityTierId(),
            'name' => $team->getName(),
            'sessionsPerWeek' => $line->getSessionsPerWeek(),
            'matchDay' => $this->deriveMatchDay($team, $seasonId),
            // Lot 9, PR 6 : la clé reste, toujours nulle, jusqu'au prochain changement de contrat ; le gymnase
            // imposé ne vit plus que dans la règle « impose ce gymnase » (`constraints[].config.forcedVenueId`).
            'forcedVenueId' => null,
            ...($maxPerDay > 1 ? ['maxSessionsPerDay' => $maxPerDay] : []),
        ];
    }

    /**
     * matchDay ÉMIS = jour de match DÉRIVÉ (RMM-5 PR-3, 3ᵉ décision fondateur : « le repos suit
     * l'image ») : le DERNIER jour de match ISO de la semaine =
     * `max(jours ISO des habitudes de l'équipe)`.
     * Le repos qui compte est celui d'APRÈS ce dernier match ; le moteur en dérive
     * `rest_day = match_day % 7 + 1`, formule JUSTE en ISO uniquement
     * (`engine/app/solver/objective.py`, `_rest_day_terms` : « the day after (m mod 7 + 1) »,
     * « a SUNDAY match makes Monday the rest day »). La valeur émise reste donc dans le format
     * que l'ENGINE attend — ISO 1..7. Dérivation déterministe (`max`, insensible à l'ordre).
     *
     * P4-271 — les créneaux partagés (rotations) ont disparu : une équipe déclare UNE seule
     * habitude, `max` reste correct (et donne le même résultat que l'ancien
     * `max(habitudes ∪ rotations)` sur les données migrées, chaque membre de rotation étant
     * devenu une habitude le MÊME jour).
     *
     * Équipe SANS habitude → null : l'habitude est le seul porteur du jour de match (lot 9, PR 6).
     */
    private function deriveMatchDay(Team $team, string $seasonId): ?int
    {
        $days = [];
        if ($this->entityManager instanceof EntityManagerInterface) {
            foreach ($this->entityManager->getRepository(TeamMatchHabit::class)->findBy([
                'teamId' => $team->getId(),
                'seasonId' => $seasonId,
            ]) as $habit) {
                $days[] = $habit->getDayOfWeek();
            }
        }

        return [] !== $days ? max($days) : null;
    }

    /** @return array<string, mixed> */
    private function serializeCoach(Coach $coach): array
    {
        $person = $coach->identity();

        return [
            'id' => $coach->getId(),
            'firstName' => $person->firstName,
            'lastName' => $person->lastName,
            // Contrat 1.3 (RGPD-03) — `email`/`phone` du coach ne voyagent plus : le solveur ne les
            // lisait jamais, ils n'ont donc plus à partir ni à se dupliquer dans les snapshots et les
            // feedbacks. `isActive` d'entité (jamais lu) retiré avec eux (ENG-53).
            'maxDaysOverride' => $coach->getMaxDaysOverride(),
            // Contrat 1.6 (chantier H) — `acceptableLateMinutes` RETIRÉ : levier MORT (aucune UI,
            // jamais lu par le moteur). La tolérance d'arrivée tardive est désormais portée par la
            // SÉANCE (`Reservation.coachLateToleranceMinutes` → slotTemplates), pas par la personne.
            'isEmployee' => $coach->isEmployee(),
            // P2-53 RMM-8 PR-2 — statut véhiculé : décide du barème de trajet du coach
            // (véhiculé → voiture, sinon à pied) dans la règle implicite `travelTime`.
            'isVehicled' => $coach->isVehicled(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeSlotTemplate(ScheduleSlotTemplate $slotTemplate): array
    {
        // ENG-21: no SOFT-lock penalty is built — the engine never consumes it (placebo),
        // and SOFT locks are rejected at the write endpoint. Only NONE/HARD reach here.
        $pendingConstraintSuggestion = $slotTemplate->getPendingConstraintSuggestion();

        return [
            'id' => $slotTemplate->getId(),
            'teamId' => $slotTemplate->getTeamId(),
            'venueId' => $slotTemplate->getVenueId(),
            'coachId' => $slotTemplate->getCoachId(),
            'dayOfWeek' => $slotTemplate->getDayOfWeek(),
            'startTime' => $this->formatTime($slotTemplate->getStartTime()),
            'durationMinutes' => $slotTemplate->getDurationMinutes(),
            'lockLevel' => $slotTemplate->getLockLevel()->value,
            // Contrat 1.6 (chantier H) — la tolérance d'arrivée tardive voyage sur le slotTemplate
            // (recopiée de la réservation à l'import/transcription + pins hérités). 0 = aucune.
            'coachLateToleranceMinutes' => $slotTemplate->getCoachLateToleranceMinutes(),
            'pendingConstraintSuggestion' => $pendingConstraintSuggestion,
        ];
    }

    /**
     * A Reservation is a HARD team→slot pin — same engine payload shape as a
     * HARD ScheduleSlotTemplate, minus the pending suggestion which reservations
     * never carry.
     *
     * @return array<string, mixed>
     */
    private function serializeReservation(Reservation $reservation): array
    {
        return [
            'id' => $reservation->getId(),
            'teamId' => $reservation->getTeamId(),
            'venueId' => $reservation->getVenueId(),
            'coachId' => null,
            'dayOfWeek' => $reservation->getDayOfWeek(),
            'startTime' => $this->formatTime($reservation->getStartTime()),
            'durationMinutes' => $reservation->getDurationMinutes(),
            'lockLevel' => LockLevel::HARD->value,
            // Contrat 1.6 (chantier H) — la tolérance d'arrivée tardive de CETTE séance part au
            // moteur : elle autorise le coach principal à rejoindre en retard si un adjoint ouvre.
            'coachLateToleranceMinutes' => $reservation->getCoachLateToleranceMinutes(),
            'pendingConstraintSuggestion' => null,
        ];
    }

    /**
     * @param array<TeamCoach> $teamCoaches
     *
     * @return array<array<string, mixed>>
     */
    private function serializeTeamCoachConstraints(array $teamCoaches): array
    {
        return array_map(static fn (TeamCoach $teamCoach): array => [
            'id' => \sprintf('team-coach:%s', $teamCoach->getId()),
            'teamId' => $teamCoach->getTeamId(),
            'type' => 'TEAM_COACH',
            'value' => $teamCoach->getCoachId(),
            'metadata' => [
                'coachId' => $teamCoach->getCoachId(),
                'role' => $teamCoach->getRole()->value,
            ],
        ], $teamCoaches);
    }

    /**
     * @param array<CoachPlayerMembership> $memberships
     *
     * @return array<array<string, mixed>>
     */
    private function serializeCoachPlayerMembershipConstraints(array $memberships): array
    {
        return array_map(static fn (CoachPlayerMembership $membership): array => [
            'id' => \sprintf('coach-player-unavailability:%s', $membership->getId()),
            'teamId' => $membership->getTeamId(),
            'type' => 'COACH_PLAYER_UNAVAILABILITY',
            'severity' => $membership->getIsActive() ? 'HARD' : 'SOFT',
            'value' => $membership->getCoachId(),
            'metadata' => [
                'coachId' => $membership->getCoachId(),
                'teamId' => $membership->getTeamId(),
                'position' => $membership->getPosition(),
                'isActive' => $membership->getIsActive(),
            ],
        ], $memberships);
    }

    /**
     * @param array<PriorityTier> $priorityTiers
     *
     * @return array<array<string, mixed>>
     */
    private function serializePriorityTierConstraints(array $priorityTiers): array
    {
        // orToolsWeight is intentionally NOT sent: the solver enforces tier
        // priority with fixed hardcoded weights (S=10000/A=1000/B=100/C=10/D=1),
        // so a per-tier weight would be accepted then ignored. The engine reads
        // only metadata.id + metadata.defaultMinSessions from this constraint.
        return array_map(static fn (PriorityTier $priorityTier): array => [
            'id' => \sprintf('priority-tier:%d', $priorityTier->getId()),
            'teamId' => '*',
            'type' => 'PRIORITY_TIER',
            'severity' => 'SOFT',
            'value' => null,
            'metadata' => [
                'id' => $priorityTier->getId(),
                'label' => $priorityTier->getLabel(),
                'defaultMinSessions' => $priorityTier->getDefaultMinSessions(),
            ],
        ], $priorityTiers);
    }

    private function formatTime(DateTimeInterface $time): string
    {
        return $time->format('H:i:s');
    }

    /**
     * @param array<Constraint> $constraints
     * @param array<Team>       $teams
     *
     * @return array<array<string, mixed>>
     */
    private function serializeUnifiedConstraints(array $constraints, string $seasonId, string $clubId, array $teams = []): array
    {
        $result = [];

        foreach ($constraints as $constraint) {
            $scope = $constraint->getScope();
            $config = $constraint->getConfig();

            // PR 6 (lot 8) — « Garder ses créneaux de saison » n'est JAMAIS une contrainte du moteur :
            // famille inconnue de lui, son effet passe par `socleReferenceAssignments` (keep, greffé
            // par le handler en génération pleine). On la filtre ici pour ne pas polluer le payload
            // d'une famille qu'aucun handler solveur ne lit.
            if (ConstraintFamily::SEASON_SLOTS === $constraint->getFamily()) {
                continue;
            }

            // Resolve a CLUB constraint targeted by tag(s) into N TEAM constraints.
            // P2-29 : targetTag (legacy, one tag), targetTags (INTERSECTION) or
            // excludeTags (UNION subtracted; alone = every team of the season, D8).
            if (ConstraintScope::CLUB === $scope && TeamTagResolver::targetsTags($config)) {
                $teamIds = $this->resolveTagToTeamIds($config, $seasonId, $clubId, $teams);

                // An empty resolution (typo, tags not re-applied after a season
                // rollover, teams deactivated) must be a NO-OP: running the
                // "forbidden outside the tag" loop below with zero tagged teams
                // would ban the venue for EVERY team of the club (audit review).
                // Kept as a BACKSTOP for the new form too (a resolution can go
                // empty AFTER the write-time 422 — teams disabled since).
                if ([] === $teamIds) {
                    $this->logger->warning('Tag targeting "{label}" resolves to no team — constraint {id} skipped.', [
                        'label' => TeamTagResolver::tagTargetLabel($config),
                        'id' => $constraint->engineId(),
                    ]);

                    continue;
                }

                foreach ($teamIds as $teamId) {
                    $resolvedConfig = $config;
                    // P2-29 D11 : le contrat ne bouge pas — aucune clé de tag ne
                    // part au moteur (grep `targetTag*` dans engine/ = zéro).
                    foreach (TeamTagResolver::TAG_CONFIG_KEYS as $tagKey) {
                        unset($resolvedConfig[$tagKey]);
                    }

                    $result[] = $this->serializeConstraintRow($constraint, $constraint->engineId() . ':' . $teamId, $teamId, $resolvedConfig);
                }

                // D1 (décision fondateur, lecture 1) — « impose Y au groupe X » FORCE le
                // groupe sur le gymnase et NE RÉSERVE RIEN aux autres équipes : plus aucune
                // ligne `forbiddenVenueId` implicite « interdit hors tag ». Une exclusivité,
                // si elle est voulue, se saisit — elle ne se déduit pas d'un « impose ».

                continue;
            }

            // Resolve a club-wide TIME/DAY/FACILITY rule ("Toutes les équipes")
            // into one TEAM constraint per team: the engine only applies these
            // families to a team target — a CLUB-scope one was a silent no-op
            // (audit P0.1, dead "all teams" cell). Same expansion pattern as
            // CLUB+targetTag above. COACH_AVAILABILITY is coach-scoped and
            // FACILITY_CAPACITY venue-keyed → both pass through untouched.
            $expandableFamilies = [ConstraintFamily::TIME, ConstraintFamily::DAY, ConstraintFamily::FACILITY];
            if (ConstraintScope::CLUB === $scope && \in_array($constraint->getFamily(), $expandableFamilies, true)) {
                foreach ($teams as $team) {
                    $result[] = $this->serializeConstraintRow($constraint, $constraint->engineId() . ':' . $team->getId(), $team->getId(), $config);
                }

                continue;
            }

            // Pass through as-is (TEAM, COACH, or CLUB variants handled above)
            $result[] = [
                'id' => $constraint->engineId(),
                'scope' => $scope->value,
                'scopeTargetId' => $constraint->getScopeTargetId(),
                'family' => $constraint->getFamily()->value,
                'ruleType' => $constraint->getRuleType()->value,
                'name' => $constraint->getName(),
                'config' => $config,
                'isActive' => $constraint->getIsActive(),
            ];
        }

        return $result;
    }

    /**
     * One serialized TEAM-scope constraint row (the shared shape of the three
     * expansion paths — tag, forbidden-outside-tag, club-wide).
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function serializeConstraintRow(Constraint $constraint, string $id, string $teamId, array $config, ?string $name = null, ?string $ruleType = null): array
    {
        return [
            'id' => $id,
            'scope' => ConstraintScope::TEAM->value,
            'scopeTargetId' => $teamId,
            'family' => $constraint->getFamily()->value,
            'ruleType' => $ruleType ?? $constraint->getRuleType()->value,
            'name' => $name ?? $constraint->getName(),
            'config' => $config,
            'isActive' => $constraint->getIsActive(),
        ];
    }

    /**
     * Resolve a tag-targeted CLUB config to its final list of team IDs for the season
     * — (∩ targetTags) − (∪ excludeTags), D8 exclude-only base = every season team.
     *
     * @param array<string, mixed> $config
     * @param array<Team>          $teams  the season roster (D8 base for exclude-only)
     *
     * @return list<string>
     */
    private function resolveTagToTeamIds(array $config, string $seasonId, string $clubId, array $teams): array
    {
        // P2-14 / P2-29 : la résolution vit dans TeamTagResolver (source unique, partagée
        // avec la sélection de période — le gate en dépend transitivement, d'où la parité).
        // Le mode léger sans DB (ContractSchemaTest) n'a pas de résolveur : aucune ligne.
        if (!$this->tagResolver instanceof TeamTagResolver) {
            return [];
        }

        $seasonTeamIds = array_values(array_map(static fn (Team $team): string => $team->getId(), $teams));

        return $this->tagResolver->resolveConstraintTeamIds($config, $seasonId, $clubId, $seasonTeamIds);
    }

    /** @param array<object> $entities */
    private function firstString(array $entities, string $method): ?string
    {
        foreach ($entities as $entity) {
            if (!method_exists($entity, $method)) {
                continue;
            }

            $value = $entity->$method();
            if (\is_string($value) && '' !== $value) {
                return $value;
            }
        }

        return null;
    }
}
