<?php

declare(strict_types=1);

namespace App\Structure;

use App\Entity\ClubMailboxMessage;
use App\Entity\Coach;
use App\Entity\Feedback;
use App\Entity\Schedule;
use App\Entity\ScheduleDiagnostic;
use App\Entity\Season;
use App\Enum\AuditAction;
use App\Enum\ConstraintScope;
use App\Plans\PlanState;
use App\Plans\PlanStates;
use App\Service\AuditTrail;
use App\Service\ClubGenerationLock;
use App\Service\CoachWishCampaignTokenSync;
use App\Service\DisablesTenantFilters;
use App\Service\EntityCascadeDeleter;
use App\Service\MatchPlacementLock;
use App\Service\PdfGenerator;
use App\Service\ScheduleConstraintBuilder;
use App\Service\TenantConnectionContext;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Throwable;

/**
 * Efface une personne du club (RGPD, art. 17), désignée par ses lignes de coach (une par saison) : tout ce qui
 * vient d'elle quitte la base, saisons en lecture seule comprises. Ses séances restent, sans coach ; la collecte ouverte
 * passe au coach suivant ; ce qui ne vient pas d'elle reste lisible.
 *
 * **Une seule règle de remplacement**, par {@see self::PLACEHOLDER} :
 *  - données structurées, par IDENTIFIANT seulement : la ligne de ses rôles dans une demande figée
 *    (prénom et nom), le nom de ses règles (portée coach, cible = l'un de ses rôles) et le libellé
 *    de tout tableau qui en porte l'identifiant (`constraintId`, cause d'un diagnostic) ;
 *  - textes libres (diagnostics, signalements, boîte d'un club de démonstration, demandes figées) :
 *    son nom composé « prénom nom », mot entier, casse ignorée. Un nom réduit à un seul mot n'est
 *    JAMAIS remplacé par texte : il se retrouverait dans le nom d'une autre personne ;
 *  - dans les diagnostics et les signalements, le nom EXACT de chacune de ses règles, relevé par
 *    identifiant avant la cascade (« Indispo Camille mardi » ne porte pas son nom composé). Une règle
 *    d'équipe ou de club nommée à la main avec son prénom n'est pas à elle : elle reste.
 * Une homonyme exacte du même club, ligne non désignée, garde donc sa ligne, ses règles et sa place dans les
 * demandes ; un autre club n'est jamais lu (club en clause explicite, et RLS sous le contexte du club).
 * Une erreur du moteur d'expressions lève : la transaction est annulée, jamais un texte vidé.
 *
 * Joué sous les verrous de génération et de placement du club (refus si l'un est tenu, rendus après
 * succès comme après échec), sous le contexte de club (GUC posé, puis rendu à sa valeur d'avant),
 * dans une transaction. Les fichiers PDF et le cache des demandes, hors base, sont traités après la
 * validation ; un arrêt entre les deux se rattrape par {@see self::sweepRenderFiles()}.
 *
 * Appelée par la seule commande de support `app:people:erase` : les filtres de tenant désactivés par
 * {@see DisablesTenantFilters} ne sont JAMAIS restaurés (la commande vit le temps d'un effacement).
 * La trace d'audit ne nomme pas d'acteur : une commande de support n'a pas d'utilisateur connecté.
 */
final class PersonEraser
{
    use DisablesTenantFilters;

    public const string PLACEHOLDER = 'Personne supprimée';

    /** Durée de vie des verrous du club pendant l'effacement (secondes) : large devant une transaction. */
    private const int LOCK_TTL_SECONDS = 600;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantConnectionContext $tenantConnectionContext,
        private readonly EntityCascadeDeleter $cascadeDeleter,
        private readonly CoachWishCampaignTokenSync $tokenSync,
        private readonly AuditTrail $auditTrail,
        #[Autowire(service: 'cache.schedule')]
        private readonly TagAwareCacheInterface $scheduleCache,
        private readonly ClubGenerationLock $generationLock,
        private readonly MatchPlacementLock $placementLock,
        private readonly PlanStates $planStates,
    ) {}

    /**
     * Efface les lignes de coach désignées (une par saison où elle entraîne). Une ligne du club du même nom qui n'est
     * pas désignée n'est jamais effacée (elle peut être celle d'une homonyme) : elle est rendue par son identifiant.
     *
     * @param list<string> $coachIds
     *
     * @throws InvalidArgumentException      aucune ligne désignée, ou l'une n'existe pas dans ce club : rien n'est écrit
     * @throws PersonErasureBlockedException une génération ou un placement de matchs est en cours dans le club
     *
     * @return array{removedCoachIds: list<string>, blankedWishes: int, rewrittenSchedules: int, rewrittenFeedbacks: int, rewrittenMailboxMessages: int, sameNameCoachIds: list<string>, sameContactCoachIds: list<string>}
     */
    public function erase(string $clubId, array $coachIds): array
    {
        $coachIds = array_values(array_unique($coachIds));
        if ([] === $coachIds) {
            throw new InvalidArgumentException('Aucune ligne de coach désignée.');
        }

        $generationToken = $this->generationLock->acquire($clubId, self::LOCK_TTL_SECONDS);
        if (null === $generationToken) {
            throw new PersonErasureBlockedException(\sprintf('A schedule generation is in progress in club %s.', $clubId));
        }

        $placementToken = null;

        try {
            $placementToken = $this->placementLock->acquire($clubId, self::LOCK_TTL_SECONDS);
            if (null === $placementToken) {
                throw new PersonErasureBlockedException(\sprintf('A match placement is in progress in club %s.', $clubId));
            }

            return $this->asClub($clubId, function () use ($clubId, $coachIds): array {
                $this->disableTenantFilters($this->entityManager);
                /** @var list<Coach> $coaches */
                $coaches = $this->entityManager->createQuery('SELECT c FROM App\Entity\Coach c WHERE c.clubId = :c AND c.id IN (:ids) ORDER BY c.id')
                    ->setParameter('c', $clubId)
                    ->setParameter('ids', $coachIds)
                    ->getResult();
                if (\count($coaches) !== \count($coachIds)) {
                    throw new InvalidArgumentException(\sprintf('Une ligne de coach désignée est introuvable dans le club %s.', $clubId));
                }

                // Transaction tenue à la main, pas `wrapInTransaction` : un échec annule et vide l'unité
                // de travail sans fermer le gestionnaire d'entités (un nouvel essai reste possible).
                $connection = $this->entityManager->getConnection();
                $connection->beginTransaction();

                try {
                    $result = $this->eraseInTransaction($clubId, $coaches);
                    $this->entityManager->flush();
                    $connection->commit();
                } catch (Throwable $failure) {
                    if ($connection->isTransactionActive()) {
                        $connection->rollBack();
                    }
                    $this->entityManager->clear();

                    throw $failure;
                }

                // Hors base : après la validation, jamais avant (un fichier supprimé ne revient pas).
                $this->deleteRendersAndCache($clubId, $result['scheduleIds']);
                unset($result['scheduleIds']);

                return $result;
            });
        } finally {
            if (null !== $placementToken) {
                $this->placementLock->release($clubId, $placementToken);
            }
            $this->generationLock->release($clubId, $generationToken);
        }
    }

    /**
     * Pour l'essai à blanc : les lignes du club du même nom qu'une ligne désignée, non désignées, par identifiant (la
     * même règle que {@see erase()}), sans rien écrire. Une ligne désignée absente du club ne compte pour aucun nom.
     *
     * @param list<string> $coachIds
     *
     * @return list<string>
     */
    public function sameNameCoachIdsOf(string $clubId, array $coachIds): array
    {
        return $this->asClub($clubId, function () use ($clubId, $coachIds): array {
            $names = [];
            foreach ($this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT first_name, last_name FROM coach WHERE club_id = ? AND id IN (?)',
                [$clubId, $coachIds],
                [1 => ArrayParameterType::STRING],
            ) as $row) {
                $names[$row['first_name'] . "\0" . $row['last_name']] = [(string) $row['first_name'], (string) $row['last_name']];
            }

            return $this->sameNameCoachIds($clubId, array_values($names), array_fill_keys($coachIds, true));
        });
    }

    /**
     * Pour l'essai à blanc : les lignes du club de même e-mail ou même téléphone qu'une ligne désignée, non désignées,
     * par identifiant (la même règle que {@see erase()}), sans rien écrire.
     *
     * @param list<string> $coachIds
     *
     * @return list<string>
     */
    public function sameContactCoachIdsOf(string $clubId, array $coachIds): array
    {
        return $this->asClub($clubId, function () use ($clubId, $coachIds): array {
            $emails = [];
            $phones = [];
            foreach ($this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT email, phone FROM coach WHERE club_id = ? AND id IN (?)',
                [$clubId, $coachIds],
                [1 => ArrayParameterType::STRING],
            ) as $row) {
                $emails[] = null === $row['email'] ? null : (string) $row['email'];
                $phones[] = null === $row['phone'] ? null : (string) $row['phone'];
            }

            return $this->sameContactCoachIds($clubId, $emails, $phones, array_fill_keys($coachIds, true));
        });
    }

    /**
     * Reprise de ce qui suit la validation (arrêt entre le commit et la suppression des fichiers) :
     * les rendus `schedule-<id>-*` de chaque planning du club, et le cache de ses demandes. Aucun
     * fichier d'un autre club : seuls les plannings du club sont lus (club en clause, RLS).
     *
     * @return int le nombre de plannings balayés
     */
    public function sweepRenderFiles(string $clubId): int
    {
        return $this->asClub($clubId, function () use ($clubId): int {
            /** @var list<string> $scheduleIds */
            $scheduleIds = $this->entityManager->getConnection()->fetchFirstColumn('SELECT id FROM schedule WHERE club_id = ?', [$clubId]);
            $this->deleteRendersAndCache($clubId, $scheduleIds);

            return \count($scheduleIds);
        });
    }

    /** @param list<string> $scheduleIds */
    private function deleteRendersAndCache(string $clubId, array $scheduleIds): void
    {
        foreach ($scheduleIds as $scheduleId) {
            PdfGenerator::deleteRendersOf($scheduleId);
        }
        $this->scheduleCache->invalidateTags([ScheduleConstraintBuilder::cacheTag($clubId)]);
    }

    /**
     * @param list<Coach> $coaches les lignes désignées, toutes du club
     *
     * @return array{removedCoachIds: list<string>, blankedWishes: int, rewrittenSchedules: int, rewrittenFeedbacks: int, rewrittenMailboxMessages: int, sameNameCoachIds: list<string>, sameContactCoachIds: list<string>, scheduleIds: list<string>}
     */
    private function eraseInTransaction(string $clubId, array $coaches): array
    {
        $coachIds = array_map(static fn (Coach $coach): string => $coach->getId(), $coaches);
        $byId = array_fill_keys($coachIds, true);
        // Ses noms et ses adresses, lus sur ses lignes avant leur suppression (une ligne corrigée dans une saison
        // peut porter un autre nom ou une autre adresse que celle d'une autre saison).
        $names = [];
        $emails = [];
        $phones = [];
        foreach ($coaches as $coach) {
            $names[$coach->getFirstName() . "\0" . $coach->getLastName()] = [$coach->getFirstName(), $coach->getLastName()];
            if (null !== $coach->getEmail()) {
                $emails[] = $coach->getEmail();
            }
            $phones[] = $coach->getPhone();
        }
        $names = array_values($names);
        $namePattern = $this->namePattern($names);
        $sameNameCoachIds = $this->sameNameCoachIds($clubId, $names, $byId);
        $sameContactCoachIds = $this->sameContactCoachIds($clubId, $emails, $phones, $byId);
        // Ses règles, relevées par identifiant AVANT que la cascade ne les supprime : les diagnostics
        // et signalements qui restent en citent l'identifiant et le nom.
        $herRules = $this->rulesOf($clubId, $coachIds);

        // 1. Le commentaire des doléances dont elle est l'auteur (la cascade va les dé-attribuer).
        $blankedWishes = [] === $coachIds ? 0 : (int) $this->entityManager->createQuery(
            'UPDATE App\Entity\CoachWish w SET w.comment = NULL WHERE w.clubId = :c AND w.coachId IN (:ids) AND w.comment IS NOT NULL',
        )->setParameter('c', $clubId)->setParameter('ids', $coachIds)->execute();

        // 2-3. Ses rôles, saison par saison : la cascade de suppression d'un coach, la ligne, puis la
        // règle du destinataire dans les collectes ouvertes (les jetons partent par clé étrangère).
        $seasonIds = [];
        foreach ($coaches as $coach) {
            $this->cascadeDeleter->purgeChildrenOfCoach($coach);
            $seasonIds[$coach->getSeasonId()] = true;
            $this->entityManager->remove($coach);
        }
        $this->entityManager->flush();
        foreach (array_keys($seasonIds) as $seasonId) {
            $this->tokenSync->syncSeason($clubId, (string) $seasonId);
        }

        $ruleNames = $this->ruleNamesToReplace($herRules, $namePattern);

        // 4. Demandes figées (empreinte réalignée) ; 7. PDF stockés : adresses remises à vide.
        $rewrittenSchedules = 0;
        $scheduleIds = [];
        foreach ($this->entityManager->getRepository(Schedule::class)->findBy(['clubId' => $clubId]) as $schedule) {
            $scheduleIds[] = $schedule->getId();
            /** @var array<string, mixed> $snapshot */
            $snapshot = $this->scrub($schedule->getSnapshotData(), $byId, $namePattern, $herRules, []);
            $graft = $schedule->getPayloadGraft();
            /** @var array<string, mixed>|null $newGraft */
            $newGraft = null === $graft ? null : $this->scrub($graft, $byId, $namePattern, $herRules, []);
            if ($snapshot !== $schedule->getSnapshotData() || $newGraft !== $graft) {
                // Lot 5 : l'empreinte réalignée garde la règle de trajet que la version a vue (sa copie du froid).
                $schedule->setSnapshotData($snapshot)->setPayloadGraft($newGraft)
                    ->setSnapshotHash(ScheduleConstraintBuilder::fingerprint($snapshot, $this->planStates->travelRuleOfVersion($schedule->getId())));
                ++$rewrittenSchedules;
            }
            if (null !== $schedule->getPdfExportUrl() || 'completed' === $schedule->getPdfExportStatus() || null !== $schedule->getPdfExportRequestId()) {
                // L'identifiant de la demande livrée part avec l'adresse : sinon la demande relue serait
                // tenue pour déjà rendue et le PDF jamais refabriqué.
                $schedule->setPdfExportUrl(null)->setPdfExportStatus(null)->setPdfExportRequestId(null);
            }
        }
        foreach ($this->entityManager->getRepository(Season::class)->findBy(['clubId' => $clubId]) as $season) {
            if (null !== $season->getExportPdfUrl()) {
                $season->setExportPdfUrl(null);
            }
        }

        // 4. Les diagnostics qui restent (ceux qui portent l'identifiant d'un de ses rôles sont partis par la cascade).
        foreach ($this->entityManager->getRepository(ScheduleDiagnostic::class)->findBy(['clubId' => $clubId]) as $diagnostic) {
            $diagnostic->setMessage($this->replaceText($diagnostic->getMessage(), $namePattern, $ruleNames));
            /** @var array<string, mixed> $suggestions */
            $suggestions = $this->scrub($diagnostic->getSuggestions(), $byId, $namePattern, $herRules, $ruleNames);
            /** @var list<array<string, mixed>> $causes */
            $causes = $this->scrub($diagnostic->getCauses(), $byId, $namePattern, $herRules, $ruleNames);
            $diagnostic->setSuggestions($suggestions)->setCauses($causes);
        }

        // 4. Les signalements du club : demande et diagnostics embarqués, branche « génération en échec » comprise.
        $rewrittenFeedbacks = 0;
        foreach ($this->entityManager->getRepository(Feedback::class)->findBy(['clubId' => $clubId]) as $feedback) {
            $context = $feedback->getContext();
            if (null === $context) {
                continue;
            }
            /** @var array<string, mixed> $scrubbed */
            $scrubbed = $this->scrub($context, $byId, $namePattern, $herRules, $ruleNames);
            if ($scrubbed !== $context) {
                $feedback->setContext($scrubbed);
                ++$rewrittenFeedbacks;
            }
        }

        // 5. Les copies du froid des versions (toutes saisons) : ses liens de coach principal et de joueur, ses règles.
        foreach ($this->entityManager->getRepository(Schedule::class)->findBy(['clubId' => $clubId]) as $schedule) {
            if (!$this->planStates->has($schedule->getId())) {
                continue;
            }
            $data = $this->planStates->of($schedule->getId())->toArray();
            $stripped = $this->withoutHerRows($data, $byId);
            if ($stripped !== $data) {
                $this->planStates->store($schedule, new PlanState($stripped));
            }
        }

        // 6. La boîte d'un club de démonstration : ce qui lui est adressé part, le reste perd son nom.
        $rewrittenMailboxMessages = 0;
        $htmlPattern = $this->namePattern(array_map(static fn (array $name): array => [htmlspecialchars($name[0]), htmlspecialchars($name[1])], $names));
        foreach ($this->entityManager->getRepository(ClubMailboxMessage::class)->findBy(['clubId' => $clubId]) as $message) {
            if ($this->isAddressedToAny($message->getToAddress(), $emails)) {
                $this->entityManager->remove($message);
                continue;
            }
            $subject = $this->replaceName($message->getSubject(), $namePattern);
            $text = null === $message->getBodyText() ? null : $this->replaceName($message->getBodyText(), $namePattern);
            $html = null === $message->getBodyHtml() ? null : $this->replaceName($this->replaceName($message->getBodyHtml(), $namePattern), $htmlPattern);
            if ($subject !== $message->getSubject() || $text !== $message->getBodyText() || $html !== $message->getBodyHtml()) {
                $message->setSubject($subject)->setBodyText($text)->setBodyHtml($html);
                ++$rewrittenMailboxMessages;
            }
        }
        $this->entityManager->flush();

        $result = [
            'removedCoachIds' => $coachIds,
            'blankedWishes' => $blankedWishes,
            'rewrittenSchedules' => $rewrittenSchedules,
            'rewrittenFeedbacks' => $rewrittenFeedbacks,
            'rewrittenMailboxMessages' => $rewrittenMailboxMessages,
            'sameNameCoachIds' => $sameNameCoachIds,
            'sameContactCoachIds' => $sameContactCoachIds,
        ];
        // 8. Trace d'audit : identifiants et comptes, jamais un nom ni une adresse. Acteur non tracé
        // (null) : la commande de support n'a pas d'utilisateur connecté.
        $this->auditTrail->record(AuditAction::PERSON_ERASED, null, $clubId, 'Coach', $coachIds[0] ?? null, $result);

        return $result + ['scheduleIds' => $scheduleIds];
    }

    /**
     * Les lignes de coach du club, toutes saisons, au prénom et au nom exacts de l'une des lignes désignées, sans
     * être désignées : jamais effacées (une homonyme), rendues par leur identifiant.
     *
     * @param list<array{0: string, 1: string}> $names
     * @param array<string, true>               $designated
     *
     * @return list<string>
     */
    private function sameNameCoachIds(string $clubId, array $names, array $designated): array
    {
        $ids = [];
        foreach ($names as [$firstName, $lastName]) {
            /** @var list<string> $found */
            $found = $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT id FROM coach WHERE club_id = ? AND first_name = ? AND last_name = ?',
                [$clubId, $firstName, $lastName],
            );
            foreach ($found as $id) {
                if (!isset($designated[(string) $id])) {
                    $ids[(string) $id] = true;
                }
            }
        }
        $ids = array_map(strval(...), array_keys($ids));
        sort($ids);

        return $ids;
    }

    /**
     * Les lignes de coach du club, toutes saisons, de même e-mail (casse ignorée) ou de même téléphone que l'une des
     * lignes désignées, sans être désignées : jamais effacées (un nom corrigé d'une saison à l'autre), rendues par leur
     * identifiant. Un contact absent ou vide n'est jamais « le même ».
     *
     * @param list<string|null>   $emails
     * @param list<string|null>   $phones
     * @param array<string, true> $designated
     *
     * @return list<string>
     */
    private function sameContactCoachIds(string $clubId, array $emails, array $phones, array $designated): array
    {
        $emails = array_values(array_unique(array_filter(array_map(static fn (?string $email): string => mb_strtolower(trim((string) $email)), $emails), static fn (string $email): bool => '' !== $email)));
        $phones = array_values(array_unique(array_filter(array_map(static fn (?string $phone): string => trim((string) $phone), $phones), static fn (string $phone): bool => '' !== $phone)));
        // Une condition par liste non vide (`IN ()` n'est pas du SQL) ; le club reste en clause dans tous les cas.
        $conditions = [];
        $params = [$clubId];
        $types = [];
        foreach (['LOWER(TRIM(email)) IN (?)' => $emails, 'TRIM(phone) IN (?)' => $phones] as $condition => $values) {
            if ([] !== $values) {
                $conditions[] = $condition;
                $types[\count($params)] = ArrayParameterType::STRING;
                $params[] = $values;
            }
        }
        if ([] === $conditions) {
            return [];
        }
        /** @var list<string> $found */
        $found = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM coach WHERE club_id = ? AND (' . implode(' OR ', $conditions) . ')',
            $params,
            $types,
        );
        $ids = array_values(array_filter(array_map(strval(...), $found), static fn (string $id): bool => !isset($designated[$id])));
        sort($ids);

        return $ids;
    }

    /**
     * Ses règles (portée coach, cible = l'un de ses rôles), toutes saisons du club : identifiant => nom.
     *
     * @param list<string> $coachIds
     *
     * @return array<string, string>
     */
    private function rulesOf(string $clubId, array $coachIds): array
    {
        if ([] === $coachIds) {
            return [];
        }
        /** @var list<array{id: string, name: string}> $rows */
        $rows = $this->entityManager->createQuery(
            'SELECT r.id, r.name FROM App\Entity\Constraint r WHERE r.clubId = :c AND r.scope = :scope AND r.scopeTargetId IN (:ids)',
        )->setParameter('c', $clubId)->setParameter('scope', ConstraintScope::COACH)->setParameter('ids', $coachIds)->getArrayResult();

        $rules = [];
        foreach ($rows as $row) {
            $rules[(string) $row['id']] = $row['name'];
        }

        return $rules;
    }

    /**
     * Les noms exacts de ses règles à remplacer par texte dans les diagnostics et les signalements :
     * ceux qui ne portent pas son nom composé (celui-là se remplace par le motif, le reste du nom de la
     * règle restant lisible).
     *
     * @param array<string, string> $herRules
     *
     * @return array<string, string> nom => {@see self::PLACEHOLDER}
     */
    private function ruleNamesToReplace(array $herRules, ?string $namePattern): array
    {
        $names = [];
        foreach ($herRules as $name) {
            if ('' !== $name && !$this->containsName($name, $namePattern)) {
                $names[$name] = self::PLACEHOLDER;
            }
        }

        return $names;
    }

    /**
     * La règle de remplacement sur une valeur JSON : par identifiant, la ligne d'un de ses rôles, le
     * nom de ses règles et le libellé de ce qui en porte l'identifiant ; par texte, le nom exact de ses
     * règles (`$ruleNames`) puis son nom composé dans chaque chaîne.
     *
     * @param array<string, true>   $coachIds
     * @param array<string, string> $herRules  identifiant => nom
     * @param array<string, string> $ruleNames nom => remplacement
     */
    private function scrub(mixed $value, array $coachIds, ?string $namePattern, array $herRules, array $ruleNames): mixed
    {
        if (\is_string($value)) {
            return $this->replaceText($value, $namePattern, $ruleNames);
        }
        if (!\is_array($value)) {
            return $value;
        }
        if (\is_string($value['id'] ?? null) && isset($coachIds[$value['id']]) && (\array_key_exists('firstName', $value) || \array_key_exists('lastName', $value))) {
            $value['firstName'] = self::PLACEHOLDER;
            $value['lastName'] = '';
        }
        if (ConstraintScope::COACH->value === ($value['scope'] ?? null) && \is_string($value['scopeTargetId'] ?? null) && isset($coachIds[$value['scopeTargetId']]) && \is_string($value['name'] ?? null)) {
            $value['name'] = $this->herRuleLabel($value['name'], $namePattern);
        }
        if (\is_string($value['constraintId'] ?? null) && isset($herRules[$value['constraintId']])) {
            foreach (['label', 'name'] as $key) {
                if (\is_string($value[$key] ?? null)) {
                    $value[$key] = $this->herRuleLabel($value[$key], $namePattern);
                }
            }
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->scrub($item, $coachIds, $namePattern, $herRules, $ruleNames);
        }

        return $value;
    }

    /**
     * Le nom d'une de ses règles, désignée par identifiant : son nom composé y est remplacé ; un nom
     * qui ne le contient pas tel quel (prénom seul, initiale, autre graphie) est remplacé en entier.
     */
    private function herRuleLabel(string $label, ?string $namePattern): string
    {
        return $this->containsName($label, $namePattern) ? $this->replaceName($label, $namePattern) : self::PLACEHOLDER;
    }

    /** @param array<string, string> $ruleNames nom exact => remplacement */
    private function replaceText(string $text, ?string $namePattern, array $ruleNames): string
    {
        return $this->replaceName([] === $ruleNames ? $text : strtr($text, $ruleNames), $namePattern);
    }

    private function containsName(string $text, ?string $namePattern): bool
    {
        if (null === $namePattern) {
            return false;
        }
        $matched = preg_match($namePattern, $text);
        if (false === $matched) {
            throw new RuntimeException('Name pattern failed: ' . preg_last_error_msg());
        }

        return 1 === $matched;
    }

    /** Une erreur du moteur d'expressions lève (transaction annulée) : jamais un texte vidé en silence. */
    private function replaceName(string $text, ?string $namePattern): string
    {
        if (null === $namePattern) {
            return $text;
        }
        $replaced = preg_replace($namePattern, self::PLACEHOLDER, $text);
        if (null === $replaced) {
            throw new RuntimeException('Name replacement failed: ' . preg_last_error_msg());
        }

        return $replaced;
    }

    /**
     * Le motif de ses noms composés « prénom nom » (un par graphie relevée sur ses lignes), mot entier (ni lettre, ni
     * chiffre, ni trait d'union autour), casse ignorée. Un nom d'un seul mot n'y entre pas : jamais remplacé par
     * texte ; null si aucun n'y entre.
     *
     * @param list<array{0: string, 1: string}> $names
     */
    private function namePattern(array $names): ?string
    {
        $alternatives = [];
        foreach ($names as [$firstName, $lastName]) {
            $firstName = trim($firstName);
            $lastName = trim($lastName);
            if ('' === $firstName || '' === $lastName) {
                continue;
            }
            $words = preg_split('/\s+/u', $firstName . ' ' . $lastName, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
            $alternatives[] = implode('\s+', array_map(static fn (string $word): string => preg_quote($word, '/'), $words));
        }
        if ([] === $alternatives) {
            return null;
        }

        return '/(?<![\p{L}\p{N}_-])(?:' . implode('|', array_unique($alternatives)) . ')(?![\p{L}\p{N}_-])/iu';
    }

    /**
     * Une copie du froid sans ce qui la désigne par l'un de ses rôles (rien de libre n'y est : ni nom, ni contact).
     *
     * @param array<string, array<string, array<string, mixed>>> $data
     * @param array<string, true>                                $coachIds
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function withoutHerRows(array $data, array $coachIds): array
    {
        $keep = [
            'TeamCoach' => static fn (array $row): bool => !isset($coachIds[(string) ($row['coachId'] ?? '')]),
            'CoachPlayerMembership' => static fn (array $row): bool => !isset($coachIds[(string) ($row['coachId'] ?? '')]),
            'Constraint' => static fn (array $row): bool => ConstraintScope::COACH->value !== ($row['scope'] ?? null) || !isset($coachIds[(string) ($row['scopeTargetId'] ?? '')]),
        ];
        foreach ($keep as $family => $filter) {
            if (isset($data[$family])) {
                $data[$family] = array_filter($data[$family], $filter);
            }
        }

        return $data;
    }

    /**
     * Destinataires joints par « , » ; chaque adresse comparée sans la casse.
     *
     * @param list<string> $emails
     */
    private function isAddressedToAny(string $toAddress, array $emails): bool
    {
        foreach (explode(',', $toAddress) as $recipient) {
            foreach ($emails as $email) {
                if (0 === strcasecmp(trim($recipient), trim($email))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Joue `$work` sous le contexte du club, puis rend au GUC sa valeur d'avant (vide s'il l'était).
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function asClub(string $clubId, callable $work): mixed
    {
        $previous = (string) $this->entityManager->getConnection()->fetchOne('SELECT COALESCE(current_setting(\'app.club_id\', true), \'\')');
        $this->tenantConnectionContext->setClubId($clubId);

        try {
            return $work();
        } finally {
            '' === $previous ? $this->tenantConnectionContext->clear() : $this->tenantConnectionContext->setClubId($previous);
        }
    }
}
