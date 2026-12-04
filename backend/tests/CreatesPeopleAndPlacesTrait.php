<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Coach;
use App\Entity\Venue;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Le décor des tests crée un coach comme l'application le fait depuis la PR 7a du lot 6 : une ligne de coach de la
 * saison qui porte son identité (nom, mail, téléphone, genre) ; et un gymnase comme depuis la PR 7b : une ligne de
 * gymnase de la saison qui porte son adresse et sa position. Une seule maison pour ces gestes.
 *
 * Noyau démarré (`KernelTestCase`, `WebTestCase`) : les objets sont confiés à l'EntityManager (persist, sans flush).
 * Sans noyau (test unitaire) : les objets restent en mémoire.
 */
trait CreatesPeopleAndPlacesTrait
{
    private function newCoach(string $clubId, string $seasonId, string $firstName = 'Test', string $lastName = 'Coach'): Coach
    {
        $coach = new Coach()->setClubId($clubId)->setSeasonId($seasonId)->setFirstName($firstName)->setLastName($lastName);

        if (static::$booted) {
            static::getContainer()->get(EntityManagerInterface::class)->persist($coach);
        }

        return $coach;
    }

    /** Un gymnase de saison, sans adresse ni position. */
    private function newVenue(string $clubId, string $seasonId, string $name, ?string $id = null): Venue
    {
        $venue = new Venue()->setClubId($clubId)->setSeasonId($seasonId)->setName($name)->setSource('manual');
        // L'identifiant choisi se pose avant que l'EntityManager ne prenne le gymnase en charge (un test qui range des couples en dépend).
        if (null !== $id) {
            $venue->setId($id);
        }

        if (static::$booted) {
            static::getContainer()->get(EntityManagerInterface::class)->persist($venue);
        }

        return $venue;
    }

    /** La ligne du gymnase, relue en base (le test qui la modifie la flush lui-même). */
    private function managedVenue(Venue $venue): Venue
    {
        $managed = static::getContainer()->get(EntityManagerInterface::class)->find(Venue::class, $venue->getId());
        \assert($managed instanceof Venue, 'la ligne du gymnase existe');

        return $managed;
    }

    /** La ligne du coach, relue en base (le test qui la modifie la flush lui-même). */
    private function managedCoach(Coach $coach): Coach
    {
        $managed = static::getContainer()->get(EntityManagerInterface::class)->find(Coach::class, $coach->getId());
        \assert($managed instanceof Coach, 'la ligne du coach existe');

        return $managed;
    }
}
