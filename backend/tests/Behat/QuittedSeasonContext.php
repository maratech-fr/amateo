<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use DateTimeImmutable;
use RuntimeException;

/**
 * Promesse (lot 6, PR 7c, ligne 49 du plan) : trente jours après le début de la saison suivante, la tâche de nuit
 * (`app:seasons:purge`, la même qui purge les vieilles saisons) efface le téléphone et l'e-mail des coachs de la saison
 * quittée, l'adresse et la position de ses gymnases ; les noms, les séances, le planning et les temps de trajet restent,
 * la saison suivante garde tout. Avant les trente jours rien ne bouge ; `--no-grace` efface aussitôt ; `--dry-run`
 * n'écrit rien. La saison quittée ne se dit vidée (`/api/me`, `seasons[].contactsCleared`) qu'une fois l'effacement
 * fait (annexe 2, C7).
 *
 * Les gardes à nombreux cas (un autre club, la tâche rejouée, le compte du `--dry-run`, la saison en cours et une saison
 * future entières, un club à une seule saison, la démonstration sous horloge simulée, la trace d'audit) sont portées
 * par `Security/QuittedSeasonContactsTest` (bloquant), qui cite ce scénario.
 *
 * Décor DÉDIÉ ({@see SmallClubFixtureTrait}) passé hors Découverte par le geste support réel, comme
 * `SeasonTransitionContext` : la saison suivante ne se prépare qu'au 1er mai et qu'une fois réglée. « La tâche de nuit
 * passe » : l'horloge de dev globale se fige au jour dit, à 03:00, puis la commande tourne SANS `--date`, comme le
 * cron (en dev, l'horloge de la commande est celle de dev). `--club` borne la tâche au club du scénario : les autres
 * clubs de la stack ne sont jamais touchés.
 */
final class QuittedSeasonContext extends BaseContext
{
    use SeasonCalendarDayTrait;
    use SmallClubFixtureTrait;

    private const string PAUL_EMAIL_DOMAIN = '@smoke.fr';

    private const string NORD_ADDRESS = '12 rue du Nord, 69100 Villeurbanne';

    private string $currentSeasonId = '';

    private string $nextSeasonId = '';

    private string $paulEmail = '';

    private string $paulPhone = '';

    private string $scheduleId = '';

    /** @var list<string> identifiants des séances de Paul dans le planning de la saison quittée, avant la nuit */
    private array $paulSessionsBefore = [];

    #[Given('un petit club dont l\'offre complète règle aussi la saison suivante')]
    public function unPetitClubDontLOffreCompleteRegleLaSaisonSuivante(): void
    {
        $this->buildSmallClub();
        $this->runConsole(['php', 'bin/console', 'app:clubs:set-plan', '--club=' . $this->smallClubId, '--plan=complete', '--tier=palier-1', '--paid-season=next']);
        $this->currentSeasonId = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM season WHERE club_id=\'%s\'', $this->smallClubId), admin: true);
        if ('' === $this->currentSeasonId) {
            throw new RuntimeException('le petit club n\'a pas de saison en cours');
        }
    }

    /** Le geste de l'étape Coachs : un coach neuf, son téléphone, son e-mail, puis son affectation à l'équipe. */
    #[Given('/^le coach « (?P<coach>[^»]+) » des « (?P<team>[^»]+) », avec un téléphone et un e-mail$/u')]
    public function leCoachAvecUnTelephoneEtUnEmail(string $coach, string $team): void
    {
        $this->paulEmail = strtolower($coach . '.' . $this->smallClubAra) . self::PAUL_EMAIL_DOMAIN;
        $this->paulPhone = '06' . str_pad((string) (crc32($this->smallClubAra) % 100000000), 8, '0', \STR_PAD_LEFT);
        $created = $this->apiPost('coaches', ['firstName' => $coach, 'lastName' => 'Martin', 'email' => $this->paulEmail, 'phone' => $this->paulPhone], $this->smallClubToken);
        $id = $created['json']['id'] ?? null;
        if (!\in_array($created['status'], [200, 201], true) || !\is_string($id)) {
            throw new RuntimeException(\sprintf('créer le coach %s a répondu %d (201 attendu) : %s', $coach, $created['status'], json_encode($created['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->smallClubCoachIds[$coach] = $id;
        $this->assignSmallClubCoach($coach, $team);
    }

    /** Le geste « Associer à sa salle FFBB » de l'étape Gymnases : adresse et position (`VenueIdentityEditor.tsx::confirmAssociate`). */
    #[Given('/^le « (?P<venue>[^»]+) » avec son adresse et sa position$/u')]
    public function leGymnaseAvecSonAdresse(string $venue): void
    {
        $linked = $this->apiPut(\sprintf('venues/%s', $this->smallClubVenueIds[$venue]), [
            'name' => $venue,
            'source' => 'manual',
            'externalRef' => 'SALLE-TEST-NORD',
            'address' => self::NORD_ADDRESS,
            'latitude' => '45.7700000',
            'longitude' => '4.8800000',
        ], $this->smallClubToken);
        if (200 !== $linked['status']) {
            throw new RuntimeException(\sprintf('donner son adresse au %s a répondu %d (200 attendu) : %s', $venue, $linked['status'], json_encode($linked['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** La fenêtre des trajets : une durée saisie à la main (`POST /api/venue_travel_times`). */
    #[Given('/^le trajet entre le « (?P<a>[^»]+) » et le « (?P<b>[^»]+) » saisi à (?P<minutes>\d+) minutes en voiture$/u')]
    public function leTrajetSaisi(string $a, string $b, string $minutes): void
    {
        $created = $this->apiPost('venue_travel_times', [
            'venueAId' => $this->smallClubVenueIds[$a],
            'venueBId' => $this->smallClubVenueIds[$b],
            'drivingMinutes' => (int) $minutes,
        ], $this->smallClubToken);
        if (201 !== $created['status']) {
            throw new RuntimeException(\sprintf('saisir le trajet %s – %s a répondu %d (201 attendu) : %s', $a, $b, $created['status'], json_encode($created['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Given('le planning de saison généré et validé')]
    public function lePlanningDeSaisonGenereEtValide(): void
    {
        $this->scheduleId = $this->generateAndValidateSmallClubSocle();
        $this->paulSessionsBefore = $this->sessionsOf('Paul');
        if ([] === $this->paulSessionsBefore) {
            throw new RuntimeException('témoin : le planning généré devrait placer « Paul » sur les séances de son équipe');
        }
    }

    #[Given('/^la saison suivante préparée le (?P<day>.+)$/u')]
    public function laSaisonSuivantePreparee(string $day): void
    {
        $this->pinDevClock($this->seasonDay($day), $this->smallClubToken);
        $prepared = $this->apiPost(\sprintf('seasons/%s/transition', $this->currentSeasonId), [], $this->smallClubToken);
        $seasonId = $prepared['json']['seasonId'] ?? null;
        if (201 !== $prepared['status'] || !\is_string($seasonId) || '' === $seasonId) {
            throw new RuntimeException(\sprintf('préparer la saison suivante a répondu %d (201 attendu) : %s', $prepared['status'], json_encode($prepared['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->nextSeasonId = $seasonId;
    }

    /**
     * La nuit du jour dit, à 03:00 : l'horloge de dev se fige, puis `app:seasons:purge` tourne sans `--date`, comme le
     * cron. Le support ajoute `--no-grace` (effacer aussitôt) ou `--dry-run` (compter sans écrire).
     */
    #[When('/^la saison suivante a commencé depuis (?P<days>\d+) jours et que (?P<passage>la tâche de nuit passe|le support passe la purge sans délai de grâce|le support passe la purge à blanc)$/u')]
    public function laTacheDeNuitPasse(string $days, string $passage): void
    {
        $start = $this->dbalScalar(\sprintf('SELECT start_date AS behatval FROM season WHERE id=\'%s\'', $this->nextSeasonId), admin: true);
        if ('' === $start) {
            throw new RuntimeException('la saison suivante n\'a pas de date de début');
        }
        $night = new DateTimeImmutable($start)->modify(\sprintf('+%d days', (int) $days))->format('Y-m-d');
        $pinned = $this->apiPost('dev/clock', ['at' => $night . 'T03:00:00'], $this->smallClubToken);
        if (200 !== $pinned['status']) {
            throw new RuntimeException(\sprintf('impossible de figer l\'horloge de dev au %s à 03:00 (HTTP %d)', $night, $pinned['status']));
        }

        $command = ['php', 'bin/console', 'app:seasons:purge', '--club=' . $this->smallClubId];
        if ('le support passe la purge sans délai de grâce' === $passage) {
            $command[] = '--no-grace';
        }
        if ('le support passe la purge à blanc' === $passage) {
            $command[] = '--dry-run';
        }
        $this->runConsole($command);
    }

    #[Then('/^dans la saison quittée « (?P<coach>[^»]+) » et le « (?P<venue>[^»]+) » portent toujours leur nom$/u')]
    public function portentToujoursLeurNom(string $coach, string $venue): void
    {
        $paul = $this->coachOfSeason($coach, $this->currentSeasonId);
        if ('Martin' !== ($paul['lastName'] ?? null)) {
            throw new RuntimeException(\sprintf('dans la saison quittée, « %s » a perdu son nom : %s', $coach, json_encode($paul, \JSON_UNESCAPED_UNICODE)));
        }
        $this->venueOfSeason($venue, $this->currentSeasonId);
    }

    #[Then('/^dans la saison quittée « (?P<coach>[^»]+) » (?P<contacts>garde son téléphone et son e-mail|n\'a plus ni téléphone ni e-mail) et le « (?P<venue>[^»]+) » (?P<address>garde son adresse et sa position|n\'a plus ni adresse ni position)$/u')]
    public function lesContactsDeLaSaisonQuittee(string $coach, string $contacts, string $venue, string $address): void
    {
        $paul = $this->coachOfSeason($coach, $this->currentSeasonId);
        $expectedContacts = 'garde son téléphone et son e-mail' === $contacts ? [$this->paulPhone, $this->paulEmail] : [null, null];
        $actualContacts = [$paul['phone'] ?? null, $paul['email'] ?? null];
        if ($expectedContacts !== $actualContacts) {
            throw new RuntimeException(\sprintf('dans la saison quittée, « %s » %s : téléphone et e-mail lus %s', $coach, $contacts, json_encode($actualContacts, \JSON_UNESCAPED_UNICODE)));
        }

        $nord = $this->venueOfSeason($venue, $this->currentSeasonId);
        $actualPlace = [$nord['address'] ?? null, null === ($nord['latitude'] ?? null) ? null : (float) $nord['latitude'], null === ($nord['longitude'] ?? null) ? null : (float) $nord['longitude']];
        $expectedPlace = 'garde son adresse et sa position' === $address ? [self::NORD_ADDRESS, 45.77, 4.88] : [null, null, null];
        if ($expectedPlace !== $actualPlace) {
            throw new RuntimeException(\sprintf('dans la saison quittée, le « %s » %s : adresse et position lues %s', $venue, $address, json_encode($actualPlace, \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('/^dans la saison suivante « (?P<coach>[^»]+) » a son téléphone et son e-mail, le « (?P<venue>[^»]+) » son adresse et sa position$/u')]
    public function laSaisonSuivanteGardeTout(string $coach, string $venue): void
    {
        $paul = $this->coachOfSeason($coach, $this->nextSeasonId);
        if ([$this->paulPhone, $this->paulEmail] !== [$paul['phone'] ?? null, $paul['email'] ?? null]) {
            throw new RuntimeException(\sprintf('dans la saison suivante, « %s » a perdu son téléphone ou son e-mail : %s', $coach, json_encode($paul, \JSON_UNESCAPED_UNICODE)));
        }
        $nord = $this->venueOfSeason($venue, $this->nextSeasonId);
        if (self::NORD_ADDRESS !== ($nord['address'] ?? null) || null === ($nord['latitude'] ?? null) || null === ($nord['longitude'] ?? null)) {
            throw new RuntimeException(\sprintf('dans la saison suivante, le « %s » a perdu son adresse ou sa position : %s', $venue, json_encode($nord, \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Les séances du planning, lues comme l'écran les lit, désignent toujours la ligne de Paul, qui porte toujours son prénom. */
    #[Then('/^le planning de la saison quittée nomme toujours « (?P<coach>[^»]+) » sur ses séances$/u')]
    public function lePlanningNommeToujours(string $coach): void
    {
        $after = $this->sessionsOf($coach);
        sort($after);
        $before = $this->paulSessionsBefore;
        sort($before);
        if ($before !== $after) {
            throw new RuntimeException(\sprintf('le planning de la saison quittée ne nomme plus « %s » sur les mêmes séances : %d avant, %d après', $coach, \count($before), \count($after)));
        }
    }

    #[Then('/^le temps de trajet Nord–Sud de la saison quittée vaut toujours (?P<minutes>\d+) minutes en voiture$/u')]
    public function leTempsDeTrajetVautToujours(string $minutes): void
    {
        $listed = $this->apiGet('venue_travel_times', $this->smallClubToken, ['X-Season-Id' => $this->currentSeasonId]);
        $nord = $this->smallClubVenueIds['Gymnase Nord'];
        $sud = $this->smallClubVenueIds['Gymnase Sud'];
        foreach (\is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [] as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $pair = [$row['venueAId'] ?? null, $row['venueBId'] ?? null];
            if (\in_array($nord, $pair, true) && \in_array($sud, $pair, true)) {
                if ((int) $minutes !== ($row['drivingMinutes'] ?? null)) {
                    throw new RuntimeException(\sprintf('le trajet Nord–Sud de la saison quittée vaut %s minutes (%s attendues)', json_encode($row['drivingMinutes'] ?? null), $minutes));
                }

                return;
            }
        }

        throw new RuntimeException(\sprintf('le trajet Nord–Sud de la saison quittée a disparu (HTTP %d)', $listed['status']));
    }

    /** Ce que lit l'écran « Structure du club » pour son bandeau : `GET /api/me`, `seasons[].contactsCleared` de la saison quittée. */
    #[Then('/^la saison quittée (?P<announce>annonce|n\'annonce pas) que ses contacts ne sont plus conservés$/u')]
    public function laSaisonQuitteeAnnonce(string $announce): void
    {
        $me = $this->apiGet('me', $this->smallClubToken);
        foreach (\is_array($me['json']['seasons'] ?? null) ? $me['json']['seasons'] : [] as $season) {
            if (\is_array($season) && $this->currentSeasonId === ($season['id'] ?? null)) {
                $cleared = $season['contactsCleared'] ?? null;
                if (!\is_bool($cleared)) {
                    throw new RuntimeException(\sprintf('/api/me ne dit pas si la saison quittée est vidée (contactsCleared absent) : %s', json_encode($season, \JSON_UNESCAPED_UNICODE)));
                }
                if (('annonce' === $announce) !== $cleared) {
                    throw new RuntimeException(\sprintf('la saison quittée devrait %s que ses contacts ne sont plus conservés ; contactsCleared = %s', $announce, json_encode($cleared)));
                }
                if (true !== ($season['isReadonly'] ?? null)) {
                    throw new RuntimeException('témoin : la saison quittée devrait être en lecture seule à cette date');
                }

                return;
            }
        }

        throw new RuntimeException(\sprintf('/api/me ne liste pas la saison quittée (HTTP %d)', $me['status']));
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        $this->releaseDevClock($this->smallClubToken);
        $this->teardownSmallClub();
    }

    /**
     * Les séances d'un coach dans le planning de la saison quittée, lues comme l'écran les lit : les séances de la
     * version (`schedule_slot_templates`) dont le coach est la ligne de ce prénom dans cette saison (`GET /api/coaches`).
     *
     * @return list<string>
     */
    private function sessionsOf(string $coach): array
    {
        $coachId = (string) $this->coachOfSeason($coach, $this->currentSeasonId)['id'];
        $slots = $this->apiGet(\sprintf('schedule_slot_templates?scheduleId=%s', $this->scheduleId), $this->smallClubToken, ['X-Season-Id' => $this->currentSeasonId]);
        if (200 !== $slots['status']) {
            throw new RuntimeException(\sprintf('lire les séances du planning de la saison quittée a répondu %d', $slots['status']));
        }
        $ids = [];
        foreach (\is_array($slots['json']['member'] ?? null) ? $slots['json']['member'] : [] as $slot) {
            if (\is_array($slot) && $coachId === ($slot['coachId'] ?? null) && \is_string($slot['id'] ?? null)) {
                $ids[] = $slot['id'];
            }
        }

        return $ids;
    }

    /**
     * Le coach d'une saison, lu comme l'écran le lit : `GET /api/coaches` dans cette saison (`X-Season-Id`).
     *
     * @return array<mixed>
     */
    private function coachOfSeason(string $firstName, string $seasonId): array
    {
        $listed = $this->apiGet('coaches', $this->smallClubToken, ['X-Season-Id' => $seasonId]);
        foreach (\is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [] as $member) {
            if (\is_array($member) && ($member['firstName'] ?? null) === $firstName && \is_string($member['id'] ?? null)) {
                return $member;
            }
        }

        throw new RuntimeException(\sprintf('aucun coach « %s » dans la saison %s (HTTP %d)', $firstName, $seasonId, $listed['status']));
    }

    /**
     * Le gymnase d'une saison, lu comme l'écran le lit : `GET /api/venues` dans cette saison (`X-Season-Id`).
     *
     * @return array<mixed>
     */
    private function venueOfSeason(string $name, string $seasonId): array
    {
        $listed = $this->apiGet('venues', $this->smallClubToken, ['X-Season-Id' => $seasonId]);
        foreach (\is_array($listed['json']['member'] ?? null) ? $listed['json']['member'] : [] as $member) {
            if (\is_array($member) && ($member['name'] ?? null) === $name && \is_string($member['id'] ?? null)) {
                return $member;
            }
        }

        throw new RuntimeException(\sprintf('aucun gymnase « %s » dans la saison %s (HTTP %d)', $name, $seasonId, $listed['status']));
    }
}
