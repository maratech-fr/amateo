<?php

declare(strict_types=1);

namespace App\Plans;

/**
 * Ce qui diffère entre deux copies du froid d'un plan ({@see PlanState::changesTo}) : une ligne par famille qui
 * change, avec le nombre de lignes ajoutées, retirées ou modifiées. Une ligne d'un champ froid porte `cold: true` ; la
 * ligne des séances déplacées ({@see self::MOVED_SESSIONS}), posée à la validation d'une version, est pour information
 * seulement (`cold: false`). Aucune ne supprime de planning de période (ADR-0008).
 *
 * Elle garde aussi les lignes changées elles-mêmes (avant, après), que lit le contrôle d'incohérences pour savoir
 * quelles séances la modification touche ({@see InForceCoherence::touchedSlotIds}).
 */
final readonly class PlanChanges
{
    /** La famille de la ligne « séances déplacées » : les séances d'une version, hors du froid. */
    public const string MOVED_SESSIONS = 'ScheduleSlotTemplate';

    /**
     * La ligne de la règle de trajet : rangée parmi les réglages de règles (lot 9), elle s'annonce à part (« La règle
     * de trajet change »), sous le nom de son ancienne famille, que l'écran connaît.
     */
    public const string TRAVEL_RULE = 'VenueTravelRuleSetting';

    /**
     * Chantier « bulle », PR 2 — les familles de STRUCTURE : une ligne de l'une d'elles rend « à revoir » les plans de
     * période où son équipe ou son gymnase est coché ({@see self::structureObjects}, lu par la validation). L'annonce le
     * sert ligne par ligne (`structure`, {@see self::servedLines}) : l'écran le lit, il ne le redérive pas.
     */
    public const array STRUCTURE_FAMILIES = ['Team', 'Venue', 'TeamCoach', 'CoachPlayerMembership'];

    /**
     * Les lignes de composition d'un planning (équipe, gymnase, case de passerelle) : une ligne née depuis la copie et
     * décochée appartient à un objet créé depuis, que « Charger » laisse décoché — elle n'est pas un réglage perdu.
     */
    private const array COMPOSITION_FAMILIES = ['PlanTeam', 'PlanVenue', 'PlanTeamLink'];

    /**
     * @param list<array{family: string, count: int, cold: bool}>                                             $lines
     * @param array<string, array<string, array{0: array<string, mixed>|null, 1: array<string, mixed>|null}>> $rows  famille => id => [avant, après]
     */
    public function __construct(private array $lines, private array $rows = []) {}

    public function isEmpty(): bool
    {
        return [] === $this->lines;
    }

    /** Vrai si au moins une ligne porte sur un champ froid (une doléance reçue avant porte alors la mention). */
    public function changesCold(): bool
    {
        foreach ($this->lines as $line) {
            if ($line['cold']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vrai si un RÉGLAGE du planning change (lot 12) : une ligne hors des familles de structure
     * ({@see self::STRUCTURE_FAMILIES}), sauf une ligne de composition née depuis et décochée
     * ({@see self::COMPOSITION_FAMILIES}). C'est ce que « Charger » perdrait.
     */
    public function changesSettings(): bool
    {
        foreach ($this->rows as $family => $rows) {
            if (\in_array($family, self::STRUCTURE_FAMILIES, true)) {
                continue;
            }
            foreach ($rows as [$before, $after]) {
                $bornUnchecked = null === $before && \is_array($after) && false === ($after['participates'] ?? null);
                if (!$bornUnchecked || !\in_array($family, self::COMPOSITION_FAMILIES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** L'empreinte de la liste : une confirmation porte le jeton de la liste vue. */
    public function token(): string
    {
        return hash('sha256', json_encode($this->lines, \JSON_THROW_ON_ERROR));
    }

    /** @return list<array{family: string, count: int, cold: bool}> */
    public function lines(): array
    {
        return $this->lines;
    }

    /**
     * La liste servie par l'annonce : chaque ligne dit en plus si elle porte de la structure ({@see self::STRUCTURE_FAMILIES}).
     * Le jeton reste celui de {@see self::lines}.
     *
     * @return list<array{family: string, count: int, cold: bool, structure: bool}>
     */
    public function servedLines(): array
    {
        return array_map(static fn (array $line): array => [...$line, 'structure' => \in_array($line['family'], self::STRUCTURE_FAMILIES, true)], $this->lines);
    }

    /** @return array<string, array<string, array{0: array<string, mixed>|null, 1: array<string, mixed>|null}>> famille => id => [avant, après] */
    public function rows(): array
    {
        return $this->rows;
    }

    /**
     * Les équipes et les gymnases que touche un changement de STRUCTURE de la liste (chantier « bulle », PR 2) : une
     * équipe ou un gymnase modifié, ajouté ou retiré, l'équipe d'un lien de coach ou d'un coach-joueur qui change. Les
     * plans de période où l'un d'eux est coché seront « à revoir » ({@see StructureMark::markWhereChecked}).
     *
     * @return array{teams: list<string>, venues: list<string>}
     */
    public function structureObjects(): array
    {
        $teams = [];
        foreach (array_keys($this->rows['Team'] ?? []) as $teamId) {
            $teams[(string) $teamId] = true;
        }
        foreach (['TeamCoach', 'CoachPlayerMembership'] as $family) {
            foreach ($this->rows[$family] ?? [] as [$before, $after]) {
                foreach ([$before, $after] as $row) {
                    if (\is_array($row) && \is_string($row['teamId'] ?? null)) {
                        $teams[$row['teamId']] = true;
                    }
                }
            }
        }
        $venues = array_map(strval(...), array_keys($this->rows['Venue'] ?? []));

        return ['teams' => array_map(strval(...), array_keys($teams)), 'venues' => $venues];
    }

    /** La même liste, plus la ligne des séances déplacées quand il y en a (pour information, hors du froid). */
    public function withMovedSessions(int $count): self
    {
        if ($count <= 0) {
            return $this;
        }
        $lines = [...$this->lines, ['family' => self::MOVED_SESSIONS, 'count' => $count, 'cold' => false]];
        usort($lines, static fn (array $a, array $b): int => strcmp($a['family'], $b['family']));

        return new self($lines, $this->rows);
    }
}
