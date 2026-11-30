<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Coach;
use App\Entity\Place;
use App\Entity\Venue;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Le décor des tests crée un coach comme l'application le fait depuis la PR 7a du lot 6 : une ligne de coach de la
 * saison qui porte son identité (nom, mail, téléphone, genre) ; et un gymnase comme depuis la PR 4 du lot 3 : un lieu
 * au club (adresse, position), puis le gymnase de la saison qui le pointe. Une seule maison pour ces gestes, que les
 * tests reprennent au lieu de poser l'adresse sur `Venue`.
 *
 * Noyau démarré (`KernelTestCase`, `WebTestCase`) : les objets sont confiés à l'EntityManager (persist, sans flush),
 * le lieu avant le gymnase, pour que la clé étrangère composée `(place_id, club_id)` le trouve au flush de
 * l'appelant. Sans noyau (test unitaire) : les objets restent en mémoire.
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

    /**
     * Un gymnase de saison comme l'application le crée depuis la PR 4 du lot 3 : un lieu neuf au club
     * (adresse et position, vides ici), puis le gymnase de la saison qui en est l'usage.
     */
    private function newVenue(string $clubId, string $seasonId, string $name, ?string $id = null): Venue
    {
        $place = (new Place)->setClubId($clubId);
        $venue = new Venue($place)->setClubId($clubId)->setSeasonId($seasonId)->setName($name)->setSource('manual');
        // L'identifiant choisi se pose avant que l'EntityManager ne prenne le gymnase en charge (un test qui range des couples en dépend).
        if (null !== $id) {
            $venue->setId($id);
        }

        if (static::$booted) {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->persist($place);
            $em->persist($venue);
        }

        return $venue;
    }

    /** Le lieu dont un gymnase est l'usage, relu en base (le test qui le modifie le flush lui-même). */
    private function placeOf(Venue $venue): Place
    {
        $place = static::getContainer()->get(EntityManagerInterface::class)->find(Place::class, $venue->getPlaceId());
        \assert($place instanceof Place, 'le gymnase pointe un lieu qui existe');

        return $place;
    }

    /** La ligne du coach, relue en base (le test qui la modifie la flush lui-même). */
    private function managedCoach(Coach $coach): Coach
    {
        $managed = static::getContainer()->get(EntityManagerInterface::class)->find(Coach::class, $coach->getId());
        \assert($managed instanceof Coach, 'la ligne du coach existe');

        return $managed;
    }
}
