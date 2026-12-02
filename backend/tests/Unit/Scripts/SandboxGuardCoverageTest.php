<?php

declare(strict_types=1);

namespace App\Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * P4-141 — garde-fou anti-pollution : chaque script mutateur de `backend/scripts/`
 * DOIT sourcer `lib/sandbox-guard.sh`, sinon il peut écrire dans n'importe quelle
 * base (dont la base de JEU du fondateur `amateo_local`, ou la prod `amateo`).
 *
 * Ce test rougit dès qu'un `.sh` de `backend/scripts/` n'inclut plus la garde —
 * y compris un NOUVEAU script ajouté sans elle. La garde elle-même, sous
 * `backend/scripts/lib/`, est une bibliothèque (elle est SOURCÉE, pas exécutée
 * comme un mutateur) : elle est exclue du balayage.
 *
 * NON gatant (ce n'est pas un axe structurant §7.1) : ce test tourne dans
 * `backend-tests`, il n'est volontairement listé NI dans `.github/workflows/ci.yml`
 * (job `blocking-tests`) NI dans `docs/testing/blocking-tests.md`.
 */
#[Group('phase1')]
final class SandboxGuardCoverageTest extends TestCase
{
    public function testEveryMutatingScriptSourcesTheSandboxGuard(): void
    {
        $backend = \dirname(__DIR__, 3);
        $scriptsDir = $backend . '/scripts';
        $libDir = $scriptsDir . '/lib/';

        self::assertFileExists(
            $scriptsDir . '/lib/sandbox-guard.sh',
            'La bibliothèque de garde doit exister : backend/scripts/lib/sandbox-guard.sh',
        );

        $offenders = [];
        /** @var iterable<string, SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scriptsDir, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $path => $file) {
            if (!$file->isFile() || 'sh' !== $file->getExtension()) {
                continue;
            }

            // La garde elle-même n'est pas un mutateur : elle est sourcée par eux.
            if (str_starts_with(str_replace('\\', '/', $path), str_replace('\\', '/', $libDir))) {
                continue;
            }

            // `with-sandbox.sh` n'est PAS un mutateur : c'est un wrapper qui bascule
            // l'env vers le bac à sable puis RESTAURE le mode play (trap), sans jamais
            // écrire en base. Il ne DOIT justement pas sourcer la garde — elle le
            // tuerait avant qu'il puisse basculer. La commande qu'il wrappe, elle,
            // source la garde comme d'habitude.
            if ('with-sandbox.sh' === $file->getFilename()) {
                continue;
            }

            // `with-behat-base.sh` bascule l'application sur la base de Behat, amateo_behat, puis
            // rend le mode play (trap). La garde refuse amateo_behat (seuls amateo_dev et *_test
            // passent) : sourcée, elle le tuerait. Sa propre garde tient le fail-closed — rien ne
            // s'écrit tant que `current_database()` ne rend pas amateo_behat (section G de
            // `lib/stack-resolve-test.sh`) ; le premier scénario refuse toute autre base
            // (`Unit/Behat/BehatBaseGuardTest`).
            if ('with-behat-base.sh' === $file->getFilename()) {
                continue;
            }

            // `migration-rollback-drill.sh` (INF-05) ne mute JAMAIS une base partagée :
            // il crée puis DÉTRUIT sa propre base JETABLE (amateo_migration_drill), lit
            // son URL admin depuis backend/.env (jamais .env.local), et REFUSE toute URL
            // visant une base « local ». Il ne DOIT pas sourcer la garde — celle-ci
            // n'autorise que amateo_dev / *_test et tuerait le drill sur sa base jetable ;
            // sa propre garde (refus des URL « local » + base éphémère) tient le fail-closed.
            if ('migration-rollback-drill.sh' === $file->getFilename()) {
                continue;
            }

            $contents = file_get_contents($path);
            self::assertIsString($contents);

            if (!str_contains($contents, 'lib/sandbox-guard.sh')) {
                $offenders[] = str_replace($backend . '/', '', $path);
            }
        }

        sort($offenders);
        self::assertSame(
            [],
            $offenders,
            'Tout script mutateur de backend/scripts/ doit sourcer backend/scripts/lib/sandbox-guard.sh (garde fail-closed P4-141).',
        );
    }
}
