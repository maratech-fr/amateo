<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use InvalidArgumentException;

/**
 * État de référence de Behat : copie, suppression et renommage de bases, en superutilisateur.
 *
 * Seules la base de Behat et ses quatre copies (`NAMES`) peuvent être visées : chaque DDL passe
 * par une des quatre fabriques, qui refusent tout autre nom. Gardé par `ReferenceStateGuardTest`.
 */
final class ReferenceState
{
    public const array NAMES = [
        'amateo_behat',
        'amateo_behat_neuve',
        'amateo_behat_ref_sans_club',
        'amateo_behat_ref_nu',
        'amateo_behat_ref_valide',
    ];

    private const string BEHAT_DB = 'amateo_behat';

    /** Nul si les deux connexions (lues en direct) visent la base de Behat, le refus sinon. */
    public static function refusal(string $defaultDb, string $adminDb): ?string
    {
        foreach ([$defaultDb, $adminDb] as $db) {
            if (self::BEHAT_DB !== $db) {
                return \sprintf('état de référence refusé : la base visée est « %s », seule amateo_behat peut être restaurée', $db);
            }
        }

        return null;
    }

    /** Nul si la connexion de maintenance vise le serveur de l'application (même démarrage, non vide). */
    public static function serverRefusal(string $appServer, string $maintenanceServer): ?string
    {
        if ('' !== $appServer && $appServer === $maintenanceServer) {
            return null;
        }

        return 'état de référence refusé : la connexion de maintenance ne vise pas le serveur de l\'application';
    }

    public static function dropStatement(string $database): string
    {
        return \sprintf('DROP DATABASE IF EXISTS "%s" WITH (FORCE)', self::allowed($database));
    }

    public static function terminateStatement(string $database): string
    {
        return \sprintf(
            'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = \'%s\' AND pid <> pg_backend_pid()',
            self::allowed($database),
        );
    }

    public static function createFromTemplateStatement(string $target, string $template): string
    {
        return \sprintf('CREATE DATABASE "%s" TEMPLATE "%s"', self::allowed($target), self::allowed($template));
    }

    public static function renameStatement(string $from, string $to): string
    {
        return \sprintf('ALTER DATABASE "%s" RENAME TO "%s"', self::allowed($from), self::allowed($to));
    }

    private static function allowed(string $database): string
    {
        if (!\in_array($database, self::NAMES, true)) {
            throw new InvalidArgumentException(\sprintf('Base « %s » hors de la liste de l\'état de référence.', $database));
        }

        return $database;
    }
}
