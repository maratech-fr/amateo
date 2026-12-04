<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Lot 6, PR 2 (la suppression forte) — le geste de la fenêtre pour les tests qui suppriment une équipe, un gymnase ou un
 * coach par l'API : lire l'annonce (`GET /api/{route}/{id}/deletion-impact`) avec les mêmes en-têtes que la suppression,
 * puis renvoyer son jeton en `?confirm=`. Le contrat lui-même : `Api/StrongDeletionTest`.
 */
trait ConfirmsStrongDeletionTrait
{
    /**
     * Le suffixe `?confirm=<jeton>` de la suppression, d'après l'annonce lue à l'instant.
     *
     * @param 'teams'|'venues'|'coaches' $route
     * @param array<string, string>      $server les en-têtes de la suppression
     */
    private function confirmQueryFor(KernelBrowser $client, string $route, string $id, array $server): string
    {
        $client->request('GET', \sprintf('/api/%s/%s/deletion-impact', $route, $id), [], [], $server);
        $token = json_decode((string) $client->getResponse()->getContent(), true)['confirmToken'] ?? '';

        return '?confirm=' . rawurlencode(\is_string($token) ? $token : '');
    }
}
