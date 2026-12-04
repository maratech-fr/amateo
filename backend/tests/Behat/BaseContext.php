<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Behat\Context\Context;
use Behat\Hook\BeforeScenario;
use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Socle commun aux contexts fonctionnels (Behat).
 *
 * Ces scénarios parlent HTTP à la stack qui tourne (même cible que les smokes :
 * l'API derrière nginx), afin de prouver le rail réel de bout en bout. Ils
 * n'ouvrent aucun noyau Symfony en mémoire : le jeton, les lectures/écritures
 * base et la garde bac-à-sable passent par `bin/console`, exactement comme le
 * faisait le script shell qu'ils remplacent.
 */
abstract class BaseContext implements Context
{
    protected HttpClientInterface $client;

    private readonly string $apiBase;

    private readonly string $projectDir;

    public function __construct()
    {
        $this->apiBase = rtrim((string) (getenv('BEHAT_API_BASE') ?: 'http://nginx/api'), '/') . '/';
        $this->projectDir = \dirname(__DIR__, 2);
        $this->client = HttpClient::create(['base_uri' => $this->apiBase]);
    }

    /** Refus de la garde pour la base visée, null si c'est amateo_behat (une cible non résolue arrive vide). */
    public static function refusalFor(string $db): ?string
    {
        if ('amateo_behat' === $db) {
            return null;
        }

        return \sprintf('garde Behat : cible refusée « %s » — Behat ne tourne que sur sa base amateo_behat. Lance « make -C backend behat ».', $db);
    }

    /**
     * Garde fail-closed : ces scénarios MUTENT la base (création + génération
     * d'un planning). Behat ne tourne que sur SA base, amateo_behat (posée par
     * `backend/scripts/with-behat-base.sh`) — jamais le bac à sable amateo_dev,
     * la base de jeu du fondateur (amateo_local), la base de PHPUnit ni la prod.
     * Les DEUX connexions sont lues : l'admin traverse la RLS et sert les écritures
     * de mise en place, une seule hors amateo_behat suffit au refus.
     */
    #[BeforeScenario]
    public function guardSandbox(): void
    {
        foreach ([false, true] as $admin) {
            $refusal = self::refusalFor($this->dbalScalar('SELECT current_database() AS behatval', $admin));

            if (null !== $refusal) {
                throw new RuntimeException($refusal);
            }
        }
    }

    /**
     * Forge un jeton de développement pour l'email donné, comme le smoke le
     * faisait via `lexik:jwt:generate-token`.
     */
    protected function mintToken(string $email): string
    {
        $token = trim($this->console([
            'php', 'bin/console', 'lexik:jwt:generate-token',
            $email, '--ttl=31536000', '--user-class=App\\Entity\\User',
        ]));

        if (1 !== preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token)) {
            throw new RuntimeException(\sprintf('impossible de forger un jeton de développement pour %s', $email));
        }

        return $token;
    }

    /**
     * Lit une valeur scalaire en base. La connexion admin (amateo_owner)
     * traverse la RLS — indispensable pour les lectures/écritures multi-tenant
     * de mise en place et de restauration.
     */
    protected function dbalScalar(string $sql, bool $admin = false): string
    {
        $args = ['php', 'bin/console', 'dbal:run-sql'];
        if ($admin) {
            $args[] = '--connection';
            $args[] = 'admin';
        }
        $args[] = $sql;

        foreach (explode("\n", $this->console($args)) as $line) {
            $value = trim($line);
            if ('' === $value || 'behatval' === $value) {
                continue;
            }
            if (1 === preg_match('/^-+$/', $value)) {
                continue;
            }
            // `dbal:run-sql` imprime cette bannière de succès quand la requête
            // ne ramène AUCUNE ligne. Ce n'est pas une valeur : c'est une
            // absence. La rendre telle quelle la ferait filer dans la requête
            // suivante (WHERE id='[OK] The query yielded…'), qui échouerait en
            // erreur de type ou, pire, porterait silencieusement sur rien.
            if (str_contains($value, 'The query yielded an empty result set')) {
                return '';
            }

            return $value;
        }

        return '';
    }

    /**
     * Exécute une commande console sur la stack (patron mintToken/dbalExec, APP_ENV=dev).
     * Sert les scénarios qui éprouvent un cron réel de bout en bout (ex. la purge des
     * comptes sans club). Rend la sortie standard de la commande.
     *
     * @param list<string> $args ex. ['php', 'bin/console', 'app:users:purge-orphaned']
     */
    protected function runConsole(array $args): string
    {
        return $this->console($args);
    }

    protected function dbalExec(string $sql, bool $admin = false): void
    {
        $args = ['php', 'bin/console', 'dbal:run-sql'];
        if ($admin) {
            $args[] = '--connection';
            $args[] = 'admin';
        }
        $args[] = $sql;

        $this->console($args);
    }

    /**
     * Nettoyage SQL d'équipes ou de gymnases jetables : les lignes qui les désignent partent d'abord, les clés
     * `(colonne, club_id) → cible` refusant un parent effacé avant ses enfants. `$ids` : une sous-requête qui rend les
     * identifiants visés (connexion admin).
     *
     * @param 'team'|'venue' $target
     */
    protected function purgeRowsReferencing(string $target, string $ids): void
    {
        $columns = [
            'team' => ['coach_player_membership.team_id', 'coach_wish.team_id', 'coach_wish_mutualization.team_id', 'schedule_diagnostic.team_id', 'schedule_slot_template.team_id', 'shared_training_block_team.team_id', 'team_coach.team_id', 'plan_team_link.team_a_id', 'plan_team_link.team_b_id', 'team_link.team_a_id', 'team_link.team_b_id', 'team_match_habit.team_id', 'reservation.team_id', 'plan_team.team_id', 'fixture.team_id', 'engagement.team_id'],
            'venue' => ['match_constraint.venue_id', 'plan_venue.venue_id', 'reservation.venue_id', 'schedule_diagnostic.venue_id', 'schedule_slot_template.venue_id', 'venue_match_window.venue_id', 'venue_occupancy.venue_id', 'venue_training_slot.venue_id'],
        ][$target];
        $deletes = [];
        foreach ($columns as $column) {
            [$table, $name] = explode('.', $column);
            $deletes[] = \sprintf('DELETE FROM %s WHERE %s IN (%s)', $table, $name, $ids);
        }
        $this->dbalExec(implode('; ', $deletes), admin: true);
    }

    /**
     * Le planning de saison de la saison que voit ce compte (`GET /api/me` → `seasonPlan.id`, saison choisie par
     * `X-Season-Id` le cas échéant) : le planning visé se nomme, planning de saison compris (lot 6, PR 8c).
     *
     * @param array<string, string> $headers
     */
    protected function seasonPlanIdFor(string $token, array $headers = []): string
    {
        $me = $this->apiGet('me', $token, $headers)['json'];
        $planId = \is_array($me['seasonPlan'] ?? null) ? ($me['seasonPlan']['id'] ?? null) : null;
        if (!\is_string($planId) || '' === $planId) {
            throw new RuntimeException('/api/me ne sert aucun planning de saison');
        }

        return $planId;
    }

    /**
     * La ligne d'une équipe ou d'un gymnase dans un plan, lue par l'API (`GET /api/plan_teams|plan_venues?schedulePlanId=`) :
     * les réglages d'une période s'écrivent par cette ligne (lot 6, PR 8c). Lève si l'API refuse ou si la ligne manque.
     *
     * @param 'plan_teams'|'plan_venues' $route
     *
     * @return array<string, mixed>
     */
    protected function planLine(string $route, string $planId, string $objectId, string $token): array
    {
        $field = 'plan_teams' === $route ? 'teamId' : 'venueId';
        $read = $this->apiGet(\sprintf('%s?schedulePlanId=%s', $route, $planId), $token);
        if (200 !== $read['status']) {
            throw new RuntimeException(\sprintf('lire les lignes du plan (%s) a répondu %d (200 attendu)', $route, $read['status']));
        }
        $rows = \is_array($read['json']['member'] ?? null) ? $read['json']['member'] : $read['json'];
        foreach ($rows as $row) {
            if (\is_array($row) && $objectId === ($row[$field] ?? null) && \is_string($row['id'] ?? null)) {
                /* @var array<string, mixed> $row */
                return $row;
            }
        }

        throw new RuntimeException(\sprintf('l\'objet %s n\'a pas de ligne dans le plan %s', $objectId, $planId));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, json: array<mixed>}
     */
    protected function apiGet(string $path, string $token, array $headers = []): array
    {
        return $this->decode($this->client->request('GET', ltrim($path, '/'), [
            'headers' => $this->authHeaders($token, $headers),
        ]));
    }

    /**
     * @param array<mixed>          $body
     * @param array<string, string> $headers
     *
     * @return array{status: int, json: array<mixed>}
     */
    protected function apiPost(string $path, array $body, string $token, array $headers = []): array
    {
        $options = ['headers' => $this->authHeaders($token, $headers)];
        if ([] !== $body) {
            $options['json'] = $body;
        }

        return $this->decode($this->client->request('POST', ltrim($path, '/'), $options));
    }

    /**
     * @param array<mixed>          $body
     * @param array<string, string> $headers
     *
     * @return array{status: int, json: array<mixed>}
     */
    protected function apiPut(string $path, array $body, string $token, array $headers = []): array
    {
        $options = ['headers' => $this->authHeaders($token, $headers)];
        if ([] !== $body) {
            $options['json'] = $body;
        }

        return $this->decode($this->client->request('PUT', ltrim($path, '/'), $options));
    }

    /**
     * PATCH `application/merge-patch+json` (API Platform exige ce media type pour un PATCH).
     * Le corps part en RAW (pas l'option `json`, qui imposerait ld+json et dérouterait le PATCH).
     *
     * @param array<mixed>          $body
     * @param array<string, string> $headers
     *
     * @return array{status: int, json: array<mixed>}
     */
    protected function apiPatch(string $path, array $body, string $token, array $headers = []): array
    {
        return $this->decode($this->client->request('PATCH', ltrim($path, '/'), [
            'headers' => $this->authHeaders($token, ['Content-Type' => 'application/merge-patch+json', ...$headers]),
            'body' => json_encode($body, \JSON_THROW_ON_ERROR),
        ]));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, json: array<mixed>}
     */
    protected function apiDelete(string $path, string $token, array $headers = []): array
    {
        return $this->decode($this->client->request('DELETE', ltrim($path, '/'), [
            'headers' => $this->authHeaders($token, $headers),
        ]));
    }

    /**
     * Le geste de la fenêtre de suppression d'une équipe, d'un gymnase ou d'un coach (lot 6, PR 2) : lire l'annonce
     * (`GET /api/{route}/{id}/deletion-impact`), puis supprimer en renvoyant son jeton (`?confirm=`). Une annonce qui ne
     * sert aucun jeton laisse supprimer sans lui ; `$requireToken` en fait un échec (l'étape « en confirmant »).
     *
     * @param 'teams'|'venues'|'coaches' $route
     *
     * @return array{status: int, json: array<mixed>}
     */
    protected function apiDeleteConfirmed(string $route, string $id, string $token, bool $requireToken = false): array
    {
        $impact = $this->apiGet(\sprintf('%s/%s/deletion-impact', $route, $id), $token);
        $confirm = $impact['json']['confirmToken'] ?? null;
        if (\is_string($confirm) && '' !== $confirm) {
            return $this->apiDelete(\sprintf('%s/%s?confirm=%s', $route, $id, rawurlencode($confirm)), $token);
        }
        if ($requireToken) {
            throw new RuntimeException(\sprintf('l\'annonce de suppression de %s/%s ne sert aucun jeton de confirmation (HTTP %d) : %s', $route, $id, $impact['status'], json_encode($impact['json'], \JSON_UNESCAPED_UNICODE)));
        }

        return $this->apiDelete(\sprintf('%s/%s', $route, $id), $token);
    }

    /**
     * Lecture publique SANS jeton — le chemin non authentifié (page publique de
     * vœux). Aucun en-tête Authorization n'est posé : le token dans l'URL EST
     * l'identité, jamais le JWT.
     *
     * @return array{status: int, json: array<mixed>}
     */
    protected function publicGet(string $path): array
    {
        return $this->decode($this->client->request('GET', ltrim($path, '/'), [
            'headers' => ['Accept' => 'application/ld+json'],
        ]));
    }

    /**
     * Écriture publique SANS jeton — le seul chemin d'écriture /api non
     * authentifié (soumission d'un vœu, inscription d'un club). On ne « répare »
     * jamais l'appel avec un Bearer.
     *
     * @param array<mixed> $body
     *
     * @return array{status: int, json: array<mixed>, headers: array<string, list<string>>}
     */
    protected function publicPost(string $path, array $body): array
    {
        $options = ['headers' => ['Accept' => 'application/ld+json']];
        if ([] !== $body) {
            $options['json'] = $body;
        }

        return $this->decodeWithHeaders($this->client->request('POST', ltrim($path, '/'), $options));
    }

    /**
     * Requête HTTP brute vers une URL ABSOLUE (hors API — ex. le webmail Mailpit,
     * d'où l'inscription retire son lien de vérification). base_uri est ignoré
     * quand l'URL est absolue.
     *
     * @return array{status: int, json: array<mixed>, headers: array<string, list<string>>}
     */
    protected function httpGet(string $url): array
    {
        return $this->decodeWithHeaders($this->client->request('GET', $url));
    }

    /**
     * @param array<string> $args
     */
    private function console(array $args): string
    {
        $process = new Process($args, $this->projectDir, ['APP_ENV' => 'dev']);
        $process->setTimeout(120.0);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(\sprintf("échec de « %s » :\n%s", implode(' ', $args), $process->getErrorOutput() ?: $process->getOutput()));
        }

        return $process->getOutput();
    }

    /**
     * @param array<string, string> $extra
     *
     * @return array<string, string>
     */
    private function authHeaders(string $token, array $extra): array
    {
        return ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/ld+json'] + $extra;
    }

    /**
     * @return array{status: int, json: array<mixed>}
     */
    private function decode(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $raw = $response->getContent(false);
        $json = '' === $raw ? [] : json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);

        return ['status' => $status, 'json' => \is_array($json) ? $json : []];
    }

    /**
     * Comme decode(), mais rend aussi les en-têtes de réponse — indispensable
     * pour lire le cookie httpOnly BEARER que /register/verify pose (ce n'est pas
     * un navigateur : on le récupère dans Set-Cookie, exactement comme le smoke).
     *
     * @return array{status: int, json: array<mixed>, headers: array<string, list<string>>}
     */
    private function decodeWithHeaders(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $raw = $response->getContent(false);
        $decoded = '' === $raw ? [] : json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);

        return [
            'status' => $status,
            'json' => \is_array($decoded) ? $decoded : [],
            'headers' => $response->getHeaders(false),
        ];
    }
}
