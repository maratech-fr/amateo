<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Coach;
use App\Entity\CoachWish;
use App\Entity\Constraint;
use App\Entity\PlanTeam;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Exception\ScheduleGenerationInProgressException;
use App\Plans\PlanComposition;
use App\Plans\SeasonSlotPhoto;
use App\Plans\SoclePlan;
use App\Structure\PersonDirectory;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * P2-63 PR 5 (volets E + F) — « TRANSFÉRER AU PLANNING » : convertit en MASSE des doléances
 * COCHÉES par le gestionnaire en réglages STANDARDS du plan de leur semaine, pour ne plus
 * convertir « 25 doléances à la main » (mots du fondateur). Geste GESTIONNAIRE explicite,
 * jamais la page publique à jeton, jamais automatique sur re-soumission (SEC §3bis).
 *
 * Ce qu'un transfert écrit, par doléance, DANS une transaction (tout-ou-rien) :
 *  - `slotsWanted > 0` → la ligne de l'équipe dans le plan de la semaine ({@see PlanTeam}) : participe, séances,
 *    `source = coach_wish` (F — réactive une équipe hors périmètre, trace « via doléances ») ;
 *  - `slotsWanted = 0` → la ligne ne participe pas (décision 12) ;
 *  - `unavailableDays` → UNE contrainte DATÉE TEAM `forbiddenDays` HARD : l'équipe ne s'entraîne
 *    pas ces jours-là, pour l'équipe déclarante seule (aucune propagation à un groupe) ;
 *  - chaque ligne de `staffUnavailability` d'une personne du staff COURANT → UNE contrainte DATÉE
 *    `COACH_AVAILABILITY` HARD de cette personne, adjoints compris ;
 *  - `wishedDays` → UNE contrainte DATÉE TEAM/DAY `preferredDays` PREFERRED (décision 6) ;
 *  - la doléance passe `done = true` (Q7).
 *
 * Les contraintes sont DATÉES sur l'entrée qui PORTE le plan de la semaine — enfant si le
 * planning est scindé, MÈRE si c'est un bloc ({@see SchedulePlanProvisioner::periodWeekPlanTarget}).
 * Elles restent donc actives MÊME en vacances, malgré le défaut OFF des contraintes de saison
 * permanentes (lot 3b C) : une datée est un geste explicite POUR cette période.
 *
 * ABSENCE D'UNE PERSONNE : le moteur applique « un coach suffit » entre principaux (le jour n'est
 * fermé que si AUCUN principal ne peut tenir la séance) ; l'absence d'un adjoint ne ferme aucune
 * séance, seulement le relais d'arrivée tardive qu'il aurait pu assurer. Une absence n'atteint le
 * moteur qu'au transfert de la doléance qui la porte. Une ligne dont la personne a quitté l'équipe
 * est ignorée, le reste de la doléance est écrit. Le commentaire vit sur la première contrainte.
 *
 * IDEMPOTENCE (décision 7) : `source = coach_wish` + `sourceOccurrenceId = id de la doléance`.
 * Re-transférer EFFACE d'abord les contraintes du précédent transfert de CETTE doléance puis
 * recrée — jamais une 2ᵉ ligne. Modifier/supprimer une doléance ne touche PAS le plan
 * (décision 8) : seul un nouveau transfert recale. Une `slotsWanted = 0` + `unavailableDays`
 * crée une contrainte INERTE (l'équipe est désactivée) — ce n'est pas une erreur (assumé).
 */
final class CoachWishTransferService
{
    /** Marqueur de provenance « vient des doléances » — override ET contrainte (F, idempotence). */
    public const string SOURCE = 'coach_wish';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClubGenerationLock $clubGenerationLock,
        private readonly SchedulePlanProvisioner $schedulePlanProvisioner,
        private readonly PlanComposition $planComposition,
        private readonly PersonDirectory $personDirectory,
        private readonly SoclePlan $soclePlan,
        private readonly SeasonSlotPhoto $seasonSlotPhoto,
    ) {}

    /**
     * Une doléance appartient-elle à CE club ? Garde applicative « autre club » extraite en
     * prédicat PUR (§3bis #5) pour qu'elle soit directement falsifiable (test unitaire) : en
     * intégration, RLS rend déjà une doléance d'un autre club introuvable (`find` → null), donc
     * la garde n'y est jamais ATTEINTE — c'est ce prédicat, testé à part, qui la tient. Défense
     * en profondeur : `find()` applique bien le `TenantFilter` quand l'entité vient de la base,
     * et RLS scope au club en SQL ; ce prédicat est la 3ᵉ couche (un dépôt simulé la franchirait).
     */
    public static function isOwnedBy(CoachWish $wish, string $clubId): bool
    {
        return $wish->getClubId() === $clubId;
    }

    /**
     * @param list<string> $wishIds les doléances COCHÉES par le gestionnaire (Q7)
     *
     * @throws ScheduleGenerationInProgressException une génération tourne pour ce club (→ 409)
     * @throws UnprocessableEntityHttpException      un plan a été supprimé pendant le transfert (→ 422, B4)
     *
     * @return array{converted: int, ignored: int, ignoredReasons: array<string, int>}
     */
    public function transfer(string $clubId, string $seasonId, array $wishIds): array
    {
        // Q-B = A — refus 409 pendant une génération : elle réécrit le planning, transférer
        // maintenant écraserait son résultat. Simple LECTURE du verrou (patron
        // MutualizeSlotService), jamais une prise de verrou.
        if ($this->clubGenerationLock->isGenerating($clubId)) {
            throw new ScheduleGenerationInProgressException;
        }

        try {
            return $this->entityManager->wrapInTransaction(function () use ($clubId, $seasonId, $wishIds): array {
                $converted = 0;
                $ignored = 0;
                $reasons = [];
                $wishRepository = $this->entityManager->getRepository(CoachWish::class);

                foreach (array_unique($wishIds) as $wishId) {
                    // B3 — un id qui n'est pas un UUID n'atteint jamais `find()` : il casserait la
                    // conversion de la PK `guid` (SQLSTATE 22P02 → 500). Ignoré avec motif, comme un
                    // id inconnu — un id malformé dans un lot de masse ne doit pas faire tomber tout le geste.
                    if (!Uuid::isValid($wishId)) {
                        ++$ignored;
                        $reasons['id_invalide'] = ($reasons['id_invalide'] ?? 0) + 1;

                        continue;
                    }

                    // B1 — verrou pessimiste : deux « Transférer » concurrents de la MÊME doléance se
                    // sérialisent (SELECT … FOR UPDATE), le 2ᵉ attend le commit du 1er avant son
                    // « efface puis recrée » de contraintes (sinon deux jeux concurrents, ou une
                    // suppression qui emporte une création de l'autre transaction).
                    $wish = $wishRepository->find($wishId, LockMode::PESSIMISTIC_WRITE);
                    if (!$wish instanceof CoachWish || !self::isOwnedBy($wish, $clubId)) {
                        ++$ignored;
                        $reasons['introuvable'] = ($reasons['introuvable'] ?? 0) + 1;

                        continue;
                    }

                    // B5 — une doléance d'une AUTRE saison que celle du gestionnaire (en-tête X-Season-Id)
                    // n'est jamais convertie : un lot transféré ne touche QUE la saison de travail.
                    if ($wish->getSeasonId() !== $seasonId) {
                        ++$ignored;
                        $reasons['autre_saison'] = ($reasons['autre_saison'] ?? 0) + 1;

                        continue;
                    }

                    $target = $this->schedulePlanProvisioner->periodWeekPlanTarget($wish->getCalendarEntryId(), $wish->getWeekStart());
                    if (null === $target) {
                        // Semaine sans plan : on ne fait JAMAIS naître un plan (décision 10) — on
                        // ignore et on le dit. Q8 rend ce cas improbable (collecte après planning).
                        ++$ignored;
                        $reasons['semaine_sans_plan'] = ($reasons['semaine_sans_plan'] ?? 0) + 1;

                        continue;
                    }

                    $this->convertOne($wish, $target['planId'], $target['entryId'], $clubId);
                    $wish->setDone(true); // Q7 — une doléance transférée est traitée.
                    ++$converted;
                }

                // B2 — re-sonde le verrou JUSTE AVANT le commit : si une génération a démarré pendant
                // le transfert (entre la 1re sonde et ici), elle va réécrire le planning — on annule
                // TOUT (le throw rollback la transaction) plutôt que de mêler nos écritures aux siennes.
                // ⚠ Fenêtre résiduelle ASSUMÉE : entre cette sonde et le COMMIT réel (puis l'acquisition
                // du ClubGenerationLock par la génération), les deux peuvent encore se chevaucher — on
                // la réduit au minimum, sans verrou partagé (le verrou de génération est pris par le
                // handler, pas ici). C'est le même compromis que MutualizeSlotService.
                if ($this->clubGenerationLock->isGenerating($clubId)) {
                    throw new ScheduleGenerationInProgressException;
                }

                $this->entityManager->flush();

                return ['converted' => $converted, 'ignored' => $ignored, 'ignoredReasons' => $reasons];
            });
        } catch (ForeignKeyConstraintViolationException $e) {
            // B4 — un plan a été supprimé pendant le transfert (validation/réouverture du socle qui
            // balaie les plans futurs, suppression de période) : la FK remonte au flush. Même
            // enveloppe que les processors de période (AssertsSchedulePlanExistsTrait) — 422 propre,
            // jamais un 500 opaque. La transaction est déjà annulée (rien d'écrit).
            throw new UnprocessableEntityHttpException('Ce planning n\'existe plus — rechargez la page.', $e);
        }
    }

    private function convertOne(CoachWish $wish, string $planId, string $entryId, string $clubId): void
    {
        $seasonId = $wish->getSeasonId();
        $teamId = $wish->getTeamId();

        // Volume d'équipe de la semaine, sur sa ligne du plan (la pré-sélection « Fanion + importantes » est posée à la
        // naissance du plan). slotsWanted > 0 : participe + volume + provenance (F). slotsWanted = 0 : ne participe pas
        // la semaine (décision 12).
        $this->writeTeamLine($planId, $teamId, $wish->getSlotsWanted());

        // Idempotence : on efface d'abord TOUTES les contraintes du précédent transfert de
        // cette doléance, puis on recrée le jeu courant (décision 7).
        $this->removePriorTransferConstraints($clubId, $seasonId, $wish->getId());

        $comment = $wish->getComment();

        if ([] !== $wish->getUnavailableDays()) {
            $this->createForbiddenDaysConstraint($wish, $entryId, $clubId, $seasonId, $wish->getUnavailableDays(), $comment);
            $comment = null; // le commentaire vit sur UNE contrainte, pas dupliqué.
        }
        foreach ($wish->staffUnavailabilityAmong($this->currentStaffOf($teamId)) as $line) {
            $this->createStaffAbsenceConstraint($wish, $entryId, $clubId, $seasonId, $line['coachId'], $line['days'], $comment);
            $comment = null;
        }
        if ([] !== $wish->getWishedDays()) {
            $this->createPreferredDaysConstraint($wish, $entryId, $clubId, $seasonId, $comment);
        }
        // B (PR 6) — « garder mes créneaux habituels » cochée par le coach ⇒ une contrainte
        // « Garder ses créneaux de saison » (TEAM, toujours PRÉFÉRÉE). À la génération pleine, le
        // backend émettra pour cette équipe les placements de socle en keep (le moteur garde son
        // jour+heure+gymnase). Idempotente : effacée/recréée par le même nettoyage que les autres.
        if ($wish->keepsSeasonSlots()) {
            $this->createSeasonSlotsConstraint($wish, $entryId, $clubId, $seasonId);
        }
    }

    /**
     * La ligne de l'équipe dans le plan de la semaine (lot 4, PR 3a) : relevée si la pré-sélection l'avait écartée
     * (F réactive une Vétéran via doléances), écartée pour la semaine sinon.
     */
    private function writeTeamLine(string $planId, string $teamId, int $slotsWanted): void
    {
        $line = $this->planComposition->lineOf($planId, $teamId);
        if ($slotsWanted > 0) {
            $line->setParticipating(true)->setSessionsPerWeek($slotsWanted);
        } else {
            // slotsWanted = 0 : l'équipe ne s'entraîne pas cette semaine ; ses séances restent celles de la ligne,
            // sans effet puisqu'elle ne participe pas.
            $line->setParticipating(false);
        }
        $line->setSource(self::SOURCE);
    }

    /** @param list<int> $days */
    private function createStaffAbsenceConstraint(CoachWish $wish, string $entryId, string $clubId, string $seasonId, string $coachId, array $days, ?string $comment): void
    {
        $constraint = $this->newTransferConstraint($wish, $clubId, $seasonId, $entryId, $comment);
        $constraint
            ->setName($this->coachAvailabilityName($coachId, $wish->getTeamId()))
            ->setScope(ConstraintScope::COACH)
            ->setScopeTargetId($coachId)
            ->setFamily(ConstraintFamily::COACH_AVAILABILITY)
            ->setRuleType(RuleIntensity::HARD)
            ->setConfig(['unavailableDays' => $days]);
        $this->entityManager->persist($constraint);
    }

    /** @param list<int> $days */
    private function createForbiddenDaysConstraint(CoachWish $wish, string $entryId, string $clubId, string $seasonId, array $days, ?string $comment): void
    {
        $constraint = $this->newTransferConstraint($wish, $clubId, $seasonId, $entryId, $comment);
        $constraint
            ->setName($this->teamDayName('Jours interdits', $wish->getTeamId()))
            ->setScope(ConstraintScope::TEAM)
            ->setScopeTargetId($wish->getTeamId())
            ->setFamily(ConstraintFamily::DAY)
            ->setRuleType(RuleIntensity::HARD)
            ->setConfig(['forbiddenDays' => $days]);
        $this->entityManager->persist($constraint);
    }

    private function createPreferredDaysConstraint(CoachWish $wish, string $entryId, string $clubId, string $seasonId, ?string $comment): void
    {
        $constraint = $this->newTransferConstraint($wish, $clubId, $seasonId, $entryId, $comment);
        $constraint
            ->setName($this->teamDayName('Jours à privilégier', $wish->getTeamId()))
            ->setScope(ConstraintScope::TEAM)
            ->setScopeTargetId($wish->getTeamId())
            ->setFamily(ConstraintFamily::DAY)
            ->setRuleType(RuleIntensity::PREFERRED)
            ->setConfig(['preferredDays' => $wish->getWishedDays()]);
        $this->entityManager->persist($constraint);
    }

    /**
     * B (PR 6) — « Garder ses créneaux de saison » : TEAM, toujours PRÉFÉRÉE. Le moteur ne la lit
     * jamais comme contrainte ; en génération pleine le backend émet pour l'équipe, en `keep`
     * (jour+heure+gymnase), la PHOTO prise ici, au transfert (bulle, PR 3b : les séances de la
     * version en vigueur du planning de saison ce jour-là). HARD interdit
     * (ConstraintValidationService) : une préférence très forte, jamais un épinglage bloquant.
     */
    private function createSeasonSlotsConstraint(CoachWish $wish, string $entryId, string $clubId, string $seasonId): void
    {
        $constraint = $this->newTransferConstraint($wish, $clubId, $seasonId, $entryId, null);
        $constraint
            ->setName($this->teamDayName('Garder les créneaux de saison', $wish->getTeamId()))
            ->setScope(ConstraintScope::TEAM)
            ->setScopeTargetId($wish->getTeamId())
            ->setFamily(ConstraintFamily::SEASON_SLOTS)
            ->setRuleType(RuleIntensity::PREFERRED);
        $this->seasonSlotPhoto->take($constraint);
        $this->entityManager->persist($constraint);
    }

    /**
     * Une contrainte DATÉE tracée « via doléances », pendue à l'entrée de la semaine/du bloc, rangée au planning de saison
     * (une règle datée ne se range jamais dans le plan de sa période).
     */
    private function newTransferConstraint(CoachWish $wish, string $clubId, string $seasonId, string $entryId, ?string $comment): Constraint
    {
        return (new Constraint)
            ->setClubId($clubId)
            ->setSeasonId($seasonId)
            ->setSchedulePlanId($this->soclePlan->idOf($seasonId))
            ->setCalendarEntryId($entryId)
            ->setSource(self::SOURCE)
            ->setSourceOccurrenceId($wish->getId())
            ->setDescription(null === $comment || '' === trim($comment) ? null : $comment);
    }

    /** Efface les contraintes d'un transfert précédent de cette doléance (idempotence). */
    private function removePriorTransferConstraints(string $clubId, string $seasonId, string $wishId): void
    {
        $prior = $this->entityManager->getRepository(Constraint::class)->findBy([
            'clubId' => $clubId,
            'schedulePlanId' => $this->soclePlan->idOf($seasonId),
            'source' => self::SOURCE,
            'sourceOccurrenceId' => $wishId,
        ]);
        foreach ($prior as $constraint) {
            $this->entityManager->remove($constraint);
        }
    }

    /** @return array<string, true> les personnes encore liées à l'équipe, tout rôle */
    private function currentStaffOf(string $teamId): array
    {
        $staff = [];
        foreach ($this->entityManager->getRepository(TeamCoach::class)->findBy(['teamId' => $teamId]) as $link) {
            $staff[$link->getCoachId()] = true;
        }

        return $staff;
    }

    private function coachAvailabilityName(string $coachId, string $teamId): string
    {
        $coach = $this->entityManager->getRepository(Coach::class)->find($coachId);
        $name = $coach instanceof Coach ? $this->personDirectory->of($coach)->fullName() : '';
        $team = $this->entityManager->getRepository(Team::class)->find($teamId);
        $source = $team instanceof Team ? \sprintf('doléances %s', $team->getName()) : 'doléances';

        return $this->cap('' !== $name ? \sprintf('Indisponibilité de %s (%s)', $name, $source) : \sprintf('Indisponibilité du coach (%s)', $source));
    }

    private function teamDayName(string $prefix, string $teamId): string
    {
        $team = $this->entityManager->getRepository(Team::class)->find($teamId);
        $name = $team instanceof Team ? $team->getName() : '';

        return $this->cap('' !== $name ? \sprintf('%s %s (doléances)', $prefix, $name) : \sprintf('%s (doléances)', $prefix));
    }

    /** `Constraint.name` fait 180 — un nom construit ne doit jamais le dépasser. */
    private function cap(string $name): string
    {
        return mb_substr($name, 0, 180);
    }
}
