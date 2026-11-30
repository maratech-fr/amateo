<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Coach;
use App\Entity\Fixture;
use App\Entity\Team;
use App\Entity\TeamMatchHabit;
use App\Entity\Venue;
use App\Plans\PlanComposition;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Les clés étrangères du lot 6 (PR 3) refusent une ligne qui désigne une équipe, un gymnase ou un coach absent de son
 * club. Un décor qui forgeait l'identifiant de l'objet désigné, sans le créer, l'écrit ici d'abord : la ligne de
 * structure naît sous l'identifiant forgé, dans le club et la saison donnés, avec le minimum que la table exige
 * (le gymnase avec son lieu, le coach avec sa fiche). Écriture immédiate, sous le club posé par l'appelant
 * (`scopeGucToClub`) ; une ligne déjà présente n'est pas touchée.
 */
trait CreatesReferencedStructureTrait
{
    /** @var array<string, array<string, array<string, string>>> sorte => identifiant forgé => club => identifiant réel */
    private array $claimedStructureIds = [];

    /**
     * L'équipe qu'un décor forgeait sous le même identifiant dans plusieurs clubs : le premier club garde l'identifiant
     * forgé, chaque autre club reçoit la sienne, sous un identifiant neuf (une équipe n'appartient qu'à un club). Rend
     * l'identifiant de l'équipe du club, qui existe.
     */
    private function clubTeamId(string $forgedId, string $clubId, string $seasonId): string
    {
        return $this->clubStructureId('ensureTeamRow', $forgedId, $clubId, $seasonId);
    }

    /** Le gymnase, sur la règle de {@see clubTeamId}. */
    private function clubVenueId(string $forgedId, string $clubId, string $seasonId): string
    {
        return $this->clubStructureId('ensureVenueRow', $forgedId, $clubId, $seasonId);
    }

    private function clubStructureId(string $ensure, string $forgedId, string $clubId, string $seasonId): string
    {
        if (!isset($this->claimedStructureIds[$ensure][$forgedId][$clubId])) {
            $id = [] === ($this->claimedStructureIds[$ensure][$forgedId] ?? []) ? $forgedId : (string) $this->referencedStructureConnection()->fetchOne('SELECT gen_random_uuid()::text');
            $this->{$ensure}($id, $clubId, $seasonId);
            $this->claimedStructureIds[$ensure][$forgedId][$clubId] = $id;
        }

        return $this->claimedStructureIds[$ensure][$forgedId][$clubId];
    }

    private function ensureTeamRow(string $teamId, string $clubId, string $seasonId, string $name = 'Équipe du décor'): void
    {
        $this->referencedStructureConnection()->executeStatement(
            'INSERT INTO team (id, version, created_at, updated_at, club_id, season_id, sport_category_id, priority_tier_id, name, is_active)'
            . ' SELECT ?, 1, now(), now(), ?, ?, \'33333333-3333-3333-3333-333333333333\', 1, ?, true WHERE NOT EXISTS (SELECT 1 FROM team WHERE id = ?)',
            [$teamId, $clubId, $seasonId, $name, $teamId],
        );
    }

    /**
     * L'équipe, puis ses lignes dans chaque plan de la saison, comme la porte de création les pose
     * ({@see PlanComposition::ensureLines}, qui écrit d'abord ce que le gestionnaire d'entités attend d'écrire).
     */
    private function ensureTeamRowInPlans(string $teamId, string $clubId, string $seasonId, string $name = 'Équipe du décor'): void
    {
        $this->ensureTeamRow($teamId, $clubId, $seasonId, $name);
        static::getContainer()->get(PlanComposition::class)->ensureLines($seasonId);
    }

    /** Une équipe neuve du club, sous un identifiant tiré au hasard ; rend l'identifiant. */
    private function newTeamRowId(string $clubId, string $seasonId): string
    {
        $teamId = (string) $this->referencedStructureConnection()->fetchOne('SELECT gen_random_uuid()::text');
        $this->ensureTeamRow($teamId, $clubId, $seasonId);

        return $teamId;
    }

    /** Un gymnase neuf du club, sous un identifiant tiré au hasard ; rend l'identifiant. */
    private function newVenueRowId(string $clubId, string $seasonId): string
    {
        $venueId = (string) $this->referencedStructureConnection()->fetchOne('SELECT gen_random_uuid()::text');
        $this->ensureVenueRow($venueId, $clubId, $seasonId);

        return $venueId;
    }

    private function ensureVenueRow(string $venueId, string $clubId, string $seasonId, string $name = 'Gymnase du décor'): void
    {
        $connection = $this->referencedStructureConnection();
        if (false !== $connection->fetchOne('SELECT 1 FROM venue WHERE id = ?', [$venueId])) {
            return;
        }
        $placeId = $connection->fetchOne('SELECT gen_random_uuid()::text');
        $connection->executeStatement('INSERT INTO place (id, version, created_at, updated_at, club_id) VALUES (?, 1, now(), now(), ?)', [$placeId, $clubId]);
        $connection->executeStatement(
            'INSERT INTO venue (id, version, created_at, updated_at, club_id, season_id, name, source, is_active, place_id) VALUES (?, 1, now(), now(), ?, ?, ?, \'manual\', true, ?)',
            [$venueId, $clubId, $seasonId, $name, $placeId],
        );
    }

    private function ensureCoachRow(string $coachId, string $clubId, string $seasonId): void
    {
        $connection = $this->referencedStructureConnection();
        if (false !== $connection->fetchOne('SELECT 1 FROM coach WHERE id = ?', [$coachId])) {
            return;
        }
        $personId = $connection->fetchOne('SELECT gen_random_uuid()::text');
        $connection->executeStatement('INSERT INTO person (id, version, created_at, updated_at, club_id, first_name, last_name) VALUES (?, 1, now(), now(), ?, \'Coach\', \'Décor\')', [$personId, $clubId]);
        $connection->executeStatement(
            'INSERT INTO coach (id, version, created_at, updated_at, club_id, season_id, is_active, is_employee, person_id) VALUES (?, 1, now(), now(), ?, ?, true, false, ?)',
            [$coachId, $clubId, $seasonId, $personId],
        );
    }

    /**
     * L'équipe, le gymnase et le coach que désigne une ligne de décor (`getTeamId`, `getVenueId`, `getCoachId`), créés
     * s'ils manquent, dans le club et la saison de la ligne. Un objet déjà confié au gestionnaire d'entités n'est pas
     * doublé : il sera écrit, avant la ligne, au flush de l'appelant. `$withPlanLines` : une équipe créée reçoit aussi
     * ses lignes de plan ({@see ensureTeamRowInPlans}), quand le code éprouvé les lit.
     */
    private function ensureReferencedStructureOf(object $row, bool $withPlanLines = false): void
    {
        if (!method_exists($row, 'getClubId') || !method_exists($row, 'getSeasonId')) {
            return;
        }
        $unitOfWork = static::getContainer()->get(EntityManagerInterface::class)->getUnitOfWork();
        $clubId = (string) $row->getClubId();
        $seasonId = (string) $row->getSeasonId();
        $team = [Team::class, $withPlanLines ? 'ensureTeamRowInPlans' : 'ensureTeamRow'];
        foreach (['getTeamId' => $team, 'getTeamAId' => $team, 'getTeamBId' => $team, 'getVenueId' => [Venue::class, 'ensureVenueRow'], 'getCoachId' => [Coach::class, 'ensureCoachRow']] as $getter => [$class, $ensure]) {
            // Le gymnase d'un match ou d'une habitude n'a pas de clé (KEEP, CUSTOM) : un décor peut le vouloir absent.
            $unkeyed = 'getVenueId' === $getter && ($row instanceof Fixture || $row instanceof TeamMatchHabit);
            $id = method_exists($row, $getter) && !$unkeyed ? $row->{$getter}() : null;
            if (!\is_string($id) || false !== $unitOfWork->tryGetById($id, $class)) {
                continue;
            }
            $this->{$ensure}($id, $clubId, $seasonId);
        }
    }

    private function referencedStructureConnection(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
