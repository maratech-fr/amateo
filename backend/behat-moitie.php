<?php

declare(strict_types=1);

use Behat\Config\Config;

/*
 * Une moitié de la suite Behat : `BEHAT_MOITIE=b` joue les suites de `behatMoitieB()`,
 * `BEHAT_MOITIE=a` toutes les autres (une suite ajoutée à `behat.dist.php` tombe en a).
 * Le reste de la config est celui de `behat.dist.php`, inchangé. La CI joue les deux moitiés
 * en deux jobs ; `BehatHalvesCoverEverySuiteTest` garde que leur union est la suite entière.
 *
 * Rééquilibrer = déplacer un nom de la liste. Équilibre : la durée de chaque suite lue dans les
 * journaux des deux jobs CI (horodatage de chaque « Fonctionnalité: »), deux moitiés de durée
 * voisine. Les deux plus lourdes, `bulle` et `overlay`, sont dans deux moitiés différentes.
 */

if (!function_exists('behatMoitieB')) {
    /** @return list<string> */
    function behatMoitieB(): array
    {
        return [
            'petit-club',
            'deux-seances-par-jour',
            'placement',
            'fermeture-matchs',
            'traitement',
            'overlay',
            'voeux',
            'valider-sans-regenerer',
            'retrait-seance',
            'isolation',
            'contrainte',
            'verrou',
            'verrou-periode',
            'fermeture-enjambe-vacances',
            'alias-gymnase',
            'ecart-salle-non-place',
            'conflits-verite',
            'conflits-aux-coachs',
            'conflits-resolution',
            'validation-ligue',
            'personne-deux-endroits',
            'invitation',
            'suppression-en-cascade',
            'passerelles-structure',
            'charger-une-version',
        ];
    }
}

$moitie = (string) getenv('BEHAT_MOITIE');
if (!in_array($moitie, ['a', 'b'], true)) {
    throw new RuntimeException(sprintf('BEHAT_MOITIE doit valoir « a » ou « b » (reçu : « %s »). Ce fichier ne joue qu\'une moitié de Behat ; la suite entière se lance sans --config.', $moitie));
}

$settings = (require __DIR__ . '/behat.dist.php')->toArray();
$settings['default']['suites'] = array_filter(
    $settings['default']['suites'],
    static fn (string $suite): bool => ('b' === $moitie) === in_array($suite, behatMoitieB(), true),
    ARRAY_FILTER_USE_KEY,
);

return new Config($settings);
