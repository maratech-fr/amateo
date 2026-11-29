<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\Club;
use App\Entity\Constraint;
use App\Service\ClubDay;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

/**
 * « Garder ses créneaux de saison » retient une PHOTO (chantier « bulle », PR 3b, ADR-0008 décision 7) : les séances de
 * l'équipe dans la version EN VIGUEUR du planning de saison le jour où la règle est demandée, une par (jour, HH:MM), la
 * première dans l'ordre de leur identifiant, avec leur gymnase. La génération de la période émet cette photo, plus
 * jamais les séances du planning de saison relues au moment de générer : « si après la saison change, je ne dois pas
 * être impacté ».
 *
 * La photo est tout le réglage de la règle, écrit par le serveur seul :
 * `{takenOn: 'AAAA-MM-JJ' (jour du club), seasonSlots: [{slotId, dayOfWeek, startTime: 'HH:MM:SS', venueId}]}`. Aucun
 * planning de saison en vigueur, ou aucune séance de l'équipe : `seasonSlots` vide, rien à garder.
 *
 * SQL brut pour les séances : la saison de la règle n'est pas forcément la saison active de la requête ; la RLS borne
 * le club.
 */
final readonly class SeasonSlotPhoto
{
    /** La commande qui donne sa photo à une règle d'une base d'avant la PR 3b. */
    public const string CONVERSION_COMMAND = 'app:plans:convert-period-rules';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private InForce $inForce,
        private ClubDay $clubDay,
    ) {}

    /**
     * Les entrées de la photo, l'équipe de la règle en plus ; lève si la règle n'a pas de photo (une base non convertie
     * ne part jamais en silence au moteur).
     *
     * @return list<array{slotId: string, teamId: string, dayOfWeek: int, startTime: string, venueId: string}>
     */
    public static function entriesOf(Constraint $rule): array
    {
        $config = $rule->getConfig();
        if (!\array_key_exists('seasonSlots', $config) || !\is_array($config['seasonSlots'])) {
            throw new LogicException(\sprintf('La règle « garder ses créneaux de saison » %s n\'a pas de photo : jouez la commande %s.', $rule->getId(), self::CONVERSION_COMMAND));
        }
        $teamId = (string) $rule->getScopeTargetId();
        $entries = [];
        foreach ($config['seasonSlots'] as $slot) {
            if (!\is_array($slot)) {
                continue;
            }
            $entries[] = [
                'slotId' => (string) ($slot['slotId'] ?? ''),
                'teamId' => $teamId,
                'dayOfWeek' => (int) ($slot['dayOfWeek'] ?? 0),
                'startTime' => (string) ($slot['startTime'] ?? ''),
                'venueId' => (string) ($slot['venueId'] ?? ''),
            ];
        }

        return $entries;
    }

    /** Pose la photo du jour dans le réglage de la règle (ne flush pas). */
    public function take(Constraint $rule): void
    {
        $club = $this->entityManager->find(Club::class, $rule->getClubId());
        if (!$club instanceof Club) {
            throw new LogicException(\sprintf('Le club de la règle %s est introuvable : sa photo ne se prend pas.', $rule->getId()));
        }

        $slots = [];
        $versionId = $this->inForce->socleVersionId($rule->getSeasonId());
        $teamId = $rule->getScopeTargetId();
        if (null !== $versionId && null !== $teamId) {
            $seen = [];
            foreach ($this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT id, day_of_week, start_time, venue_id FROM schedule_slot_template WHERE schedule_id = :version AND team_id = :team ORDER BY id',
                ['version' => $versionId, 'team' => $teamId],
            ) as $row) {
                $startTime = substr((string) $row['start_time'], 0, 8);
                $key = $row['day_of_week'] . '|' . substr($startTime, 0, 5);
                if (isset($seen[$key])) {
                    continue; // le même horaire dans deux gymnases : un créneau de saison, une entrée
                }
                $seen[$key] = true;
                $slots[] = ['slotId' => (string) $row['id'], 'dayOfWeek' => (int) $row['day_of_week'], 'startTime' => $startTime, 'venueId' => (string) $row['venue_id']];
            }
        }

        $rule->setConfig(['takenOn' => $this->clubDay->todayYmdFor($club), 'seasonSlots' => $slots]);
    }
}
