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
     * Vrai si un RÉGLAGE du planning change (lot 12) : toute ligne (la copie ne porte plus la structure), sauf une ligne
     * de composition née depuis et décochée ({@see self::COMPOSITION_FAMILIES}). C'est ce que « Charger » perdrait.
     */
    public function changesSettings(): bool
    {
        foreach ($this->rows as $family => $rows) {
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

    /** @return array<string, array<string, array{0: array<string, mixed>|null, 1: array<string, mixed>|null}>> famille => id => [avant, après] */
    public function rows(): array
    {
        return $this->rows;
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
