<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use RuntimeException;

/**
 * La case « participe » d'un planning (lot 6, PR 4), pour les scénarios : le geste du gestionnaire passe par l'API
 * (`GET /api/plan_teams|plan_venues?schedulePlanId=…` pour trouver la ligne, puis `PUT …/{id} {participates}`) ; la
 * lecture de vérification est un pointage SQL sur la ligne du plan (`plan_team`, `plan_venue`).
 *
 * Un objet se désigne par son nom dans sa saison : une équipe (`team`) ou un gymnase (`venue`).
 *
 * @phpstan-require-extends BaseContext
 */
trait PlanCheckboxTrait
{
    /** Le planning de saison d'une saison (pointage). */
    private function seasonPlanOf(string $seasonId): string
    {
        $planId = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE season_id=\'%s\' AND type=\'SEASON\'', $seasonId), admin: true);
        if ('' === $planId) {
            throw new RuntimeException(\sprintf('la saison %s n\'a pas de planning de saison', $seasonId));
        }

        return $planId;
    }

    /** `team` ou `venue` : la nature de l'objet qui porte ce nom dans la saison ; lève si aucun ou les deux. */
    private function kindOfNamed(string $seasonId, string $name): string
    {
        $found = [];
        foreach (['team', 'venue'] as $kind) {
            if ('0' !== $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM %s WHERE season_id=\'%s\' AND name=\'%s\'', $kind, $seasonId, str_replace('\'', '\'\'', $name)), admin: true)) {
                $found[] = $kind;
            }
        }
        if (1 !== \count($found)) {
            throw new RuntimeException(\sprintf('« %s » devrait nommer une équipe ou un gymnase de la saison, un seul ; trouvé : %s', $name, json_encode($found)));
        }

        return $found[0];
    }

    /** L'identifiant de l'objet qui porte ce nom dans la saison. */
    private function idOfNamed(string $seasonId, string $kind, string $name): string
    {
        $id = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM %s WHERE season_id=\'%s\' AND name=\'%s\'', $kind, $seasonId, str_replace('\'', '\'\'', $name)), admin: true);
        if ('' === $id) {
            throw new RuntimeException(\sprintf('aucun objet « %s » (%s) dans la saison %s', $name, $kind, $seasonId));
        }

        return $id;
    }

    /**
     * Le geste de la case : la ligne de l'objet dans le plan, lue par l'API, puis écrite. Lève si l'API refuse.
     *
     * @param array<string, string> $headers
     */
    private function checkInPlan(string $planId, string $kind, string $objectId, bool $participates, string $token, array $headers = []): void
    {
        $route = 'team' === $kind ? 'plan_teams' : 'plan_venues';
        $field = 'team' === $kind ? 'teamId' : 'venueId';
        $read = $this->apiGet(\sprintf('%s?schedulePlanId=%s', $route, $planId), $token, $headers);
        if (200 !== $read['status']) {
            throw new RuntimeException(\sprintf('lire les cases du plan (%s) a répondu %d (200 attendu) : %s', $route, $read['status'], $this->refusalOf($read['json'])));
        }
        $rows = \is_array($read['json']['member'] ?? null) ? $read['json']['member'] : $read['json'];
        $lineId = null;
        foreach ($rows as $row) {
            if (\is_array($row) && $objectId === ($row[$field] ?? null) && \is_string($row['id'] ?? null)) {
                $lineId = $row['id'];
            }
        }
        if (null === $lineId) {
            throw new RuntimeException(\sprintf('l\'objet %s n\'a pas de case dans le plan %s', $objectId, $planId));
        }
        $confirm = '';
        if ('team' === $kind && !$participates) {
            // Le geste de l'écran (PR 8d) : décocher une équipe lit d'abord son annonce, puis écrit avec son jeton,
            // exigé dès que l'annonce retire une réservation ou une séance verrouillée.
            $impact = $this->apiGet(\sprintf('plan_teams/%s/uncheck-impact', $lineId), $token, $headers);
            $confirmToken = $impact['json']['confirmToken'] ?? null;
            if (200 !== $impact['status'] || !\is_string($confirmToken) || '' === $confirmToken) {
                throw new RuntimeException(\sprintf('l\'annonce « décocher » a répondu %d sans jeton (200 et jeton attendus) : %s', $impact['status'], $this->refusalOf($impact['json'])));
            }
            $confirm = '?confirm=' . rawurlencode($confirmToken);
        }
        $written = $this->apiPut(\sprintf('%s/%s%s', $route, $lineId, $confirm), ['participates' => $participates], $token, $headers);
        if (200 !== $written['status']) {
            throw new RuntimeException(\sprintf('%s la case a répondu %d (200 attendu) : %s', $participates ? 'cocher' : 'décocher', $written['status'], $this->refusalOf($written['json'])));
        }
    }

    /**
     * Le motif d'une réponse refusée, sans la pile d'appels que l'environnement de développement y ajoute.
     *
     * @param array<mixed> $json
     */
    private function refusalOf(array $json): string
    {
        unset($json['trace']);

        return (string) json_encode($json, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /** La case de l'objet dans le plan, relue en base : `true`, `false`, ou `''` si la ligne manque. */
    private function caseIn(string $planId, string $kind, string $objectId): string
    {
        return $this->dbalScalar(
            \sprintf('SELECT participates::text AS behatval FROM plan_%s WHERE schedule_plan_id=\'%s\' AND %s_id=\'%s\'', $kind, $planId, $kind, $objectId),
            admin: true,
        );
    }
}
