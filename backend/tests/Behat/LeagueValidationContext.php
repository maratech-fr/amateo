<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use App\Controller\CompetitionEntryDeadlinesController;
use App\Matches\FederalFollowUp;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

/**
 * Un championnat COMMENCÉ passe seul ses domiciles datés « validé ligue » (à l'écran : « Déjà
 * dans FBI »), de bout en bout sur la stack qui tourne : un club en cours de saison importe des
 * domiciles déjà datés (heure + gymnase), apparie le libellé de salle, PUIS le démarrage du
 * championnat (échéance passée, ou premier match joué) fait basculer ses domiciles — au dépôt,
 * ou à la lecture d'un gestionnaire entre deux dépôts. Aucun geste en lot. Un domicile sans
 * heure n'est pas validé mais il est nommé à traiter, et relire ne bascule plus rien. On
 * possède TOUTES les ressources (équipe + gymnase + division jetables) et on restaure en fin
 * de scénario.
 *
 * ⚠ La division jetable N'EST PAS appariée à la fédération : poser son échéance n'écrit
 * QUE la valeur club (`Competition.entryDeadline`), jamais la table partagée entre tous
 * les clubs ({@see CompetitionEntryDeadlinesController}).
 */
final class LeagueValidationContext extends BaseContext
{
    private const string USER_EMAIL = 'dev-bccl@amateo.local';

    private const string DIVISION = 'BEHAT LEAGUE D';

    /** Division au LIBELLÉ amical (typée CHAMPIONSHIP côté import, reconnue amicale au nom). */
    private const string AMICAL_DIVISION = 'Amical M';

    private const string REF_DATED = 'BHL-2001';

    private const string REF_NO_HOUR = 'BHL-2002';

    /** Un domicile de championnat daté DANS LE PASSÉ (premier match joué, sans échéance). */
    private const string REF_PAST = 'BHL-2003';

    /** Un amical daté dans le passé (se valide seul au balayage). */
    private const string REF_AMICAL = 'BHL-2004';

    /** Une date de match bien dans le passé (samedi) : « premier match joué ». */
    private const string PAST_DATE = '2020-09-19';

    private const string VENUE_NAME = 'GYM BEHAT';

    /** L'heure du match posé à la main, dans l'accès match du samedi (14:00–18:00). */
    private const string MANUAL_KICKOFF = '15:30';

    private string $token = '';

    private string $clubId = '';

    private string $clubName = '';

    private bool $pointerSetBySelf = false;

    private string $teamId = '';

    private string $venueId = '';

    private string $competitionId = '';

    private string $amicalCompetitionId = '';

    private string $matchWindowId = '';

    private string $matchDate = '';

    /** Combien la dernière lecture gestionnaire a fait passer « validé ligue » (`swept`). */
    private int $lastSwept = -1;

    /** Le match posé à la main : un amical sans compétition, ou un domicile du championnat déposé (lot 7, PR 6b). */
    private string $manualFixtureId = '';

    /** Le compte « à saisir dans FBI » du club avant que le match soit posé à la main. */
    private int $toEnterBefore = -1;

    #[Given('le club de démonstration, connecté, dont le planning de saison est en vigueur')]
    public function leClubConnecte(): void
    {
        $this->token = $this->mintToken(self::USER_EMAIL);

        $me = $this->apiGet('me', $this->token);
        $club = $me['json']['club'] ?? null;
        $clubId = \is_array($club) ? ($club['id'] ?? null) : null;
        $clubName = \is_array($club) ? ($club['name'] ?? null) : null;
        if (!\is_string($clubId) || '' === $clubId || !\is_string($clubName) || '' === $clubName) {
            throw new RuntimeException('aucun club pour le gestionnaire de démonstration — la base est-elle seedée ?');
        }
        $this->clubId = $clubId;
        $this->clubName = $clubName;

        // Le module matchs est gardé par un planning de saison EN VIGUEUR (SocleGuard).
        $chosen = $this->dbalScalar(
            \sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->clubId),
            admin: true,
        );
        if ('' === $chosen) {
            $completed = $this->dbalScalar(
                \sprintf('SELECT id AS behatval FROM schedule WHERE club_id=\'%s\' AND status=\'COMPLETED\' ORDER BY created_at DESC LIMIT 1', $this->clubId),
                admin: true,
            );
            if ('' === $completed) {
                throw new RuntimeException('aucun planning de saison COMPLETED — la base est-elle seedée ?');
            }
            $this->dbalExec(
                \sprintf('UPDATE schedule_plan SET chosen_schedule_id=\'%s\' WHERE club_id=\'%s\' AND type=\'SEASON\'', $completed, $this->clubId),
                admin: true,
            );
            $this->pointerSetBySelf = true;
        }

        // Un samedi FUTUR (14 mars 2099) : « validé ligue » n'a AUCUNE condition de
        // date — un domicile futur portant heure + gymnase est enregistré côté
        // fédération tout autant. Un samedi lève l'ambiguïté de l'accès match posé plus bas.
        $this->matchDate = '2099-03-14';
    }

    #[Given('une équipe jetable et un gymnase jetable « GYM BEHAT »')]
    public function uneEquipeEtGymnaseJetables(): void
    {
        $categories = $this->apiGet('sport_categories', $this->token);
        $category = $this->members($categories['json'])[0]['id'] ?? null;
        if (!\is_string($category) || '' === $category) {
            throw new RuntimeException('aucune catégorie sportive pour bâtir une équipe jetable');
        }
        $this->teamId = $this->createdId($this->apiPost('teams', ['name' => 'League Jetable', 'sportCategoryId' => $category, 'priorityTierId' => 1], $this->token), 'équipe');
        $this->venueId = $this->createdId($this->apiPost('venues', ['name' => self::VENUE_NAME, 'source' => 'manual'], $this->token), 'gymnase');
    }

    #[Given('un accès match le samedi sur « GYM BEHAT »')]
    public function unAccesMatchSurGymBehat(): void
    {
        $dayOfWeek = (int) new DateTimeImmutable($this->matchDate)->format('N');
        $this->matchWindowId = $this->createdId(
            $this->apiPost('venue_match_windows', ['venueId' => $this->venueId, 'dayOfWeek' => $dayOfWeek, 'startTime' => '14:00', 'endTime' => '18:00'], $this->token),
            'accès match',
        );
    }

    #[When('je dépose un fichier FBI avec un domicile daté à « GYM BEHAT » et un domicile sans heure')]
    public function jeDeposeUnFichierDateEtSansHeure(): void
    {
        // Deux domiciles au même gymnase : l'un porte une heure (15:30), l'autre non.
        $this->deposit([
            [self::DIVISION, self::REF_DATED, $this->clubName, 'Adversaire A', $this->fbiDate($this->matchDate), '15:30', self::VENUE_NAME],
            [self::DIVISION, self::REF_NO_HOUR, $this->clubName, 'Adversaire B', $this->fbiDate($this->matchDate), '', self::VENUE_NAME],
        ], [['division' => self::DIVISION, 'teamId' => $this->teamId]]);

        $this->competitionId = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM competition WHERE club_id=\'%s\' AND name=\'%s\' LIMIT 1', $this->clubId, self::DIVISION),
            admin: true,
        );
    }

    #[When('j\'apparie le libellé « GYM BEHAT » au gymnase jetable')]
    #[Given('le libellé « GYM BEHAT » est déjà apparié au gymnase jetable')]
    public function jApparieLeLibelle(): void
    {
        // Backfill : les domiciles NON PLACÉS de ce libellé reçoivent le gymnase, tout
        // en RESTANT à placer (UNPLACED) — c'est ce qui les rend « validables ligue ».
        $result = $this->apiPost(\sprintf('venues/%s/external-labels', $this->venueId), ['label' => self::VENUE_NAME], $this->token);
        if (200 !== $result['status']) {
            throw new RuntimeException(\sprintf('l\'appariement du libellé a répondu %d (200 attendu)', $result['status']));
        }
    }

    #[When('je dépose un fichier FBI avec un domicile daté dans le passé à « GYM BEHAT »')]
    public function jeDeposeUnDomicilePasse(): void
    {
        // Un seul domicile de championnat, daté DANS LE PASSÉ, aucune échéance renseignée :
        // c'est le PREMIER MATCH JOUÉ qui fait démarrer le championnat.
        $this->deposit([
            [self::DIVISION, self::REF_PAST, $this->clubName, 'Adversaire A', $this->fbiDate(self::PAST_DATE), '15:30', self::VENUE_NAME],
        ], [['division' => self::DIVISION, 'teamId' => $this->teamId]]);

        $this->competitionId = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM competition WHERE club_id=\'%s\' AND name=\'%s\' LIMIT 1', $this->clubId, self::DIVISION),
            admin: true,
        );
    }

    #[When('je dépose un fichier FBI avec un amical passé à « GYM BEHAT »')]
    public function jeDeposeUnAmicalPasse(): void
    {
        // Une division au LIBELLÉ amical (« Amical M »), datée dans le passé : l'import la
        // type CHAMPIONSHIP, mais elle est reconnue amicale au nom (jamais candidate au lot).
        $this->deposit([
            [self::AMICAL_DIVISION, self::REF_AMICAL, $this->clubName, 'Adversaire A', $this->fbiDate(self::PAST_DATE), '15:30', self::VENUE_NAME],
        ], [['division' => self::AMICAL_DIVISION, 'teamId' => $this->teamId]]);

        $this->amicalCompetitionId = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM competition WHERE club_id=\'%s\' AND name=\'%s\' LIMIT 1', $this->clubId, self::AMICAL_DIVISION),
            admin: true,
        );
    }

    #[When('un gestionnaire ouvre la vue « validé ligue »')]
    public function unGestionnaireOuvreLaVue(): void
    {
        // Une simple LECTURE par un gestionnaire balaie les amicaux passés PUIS les domiciles
        // datés des championnats commencés ; `swept` dit combien elle en a fait passer.
        $result = $this->apiGet('fixtures/league-validation', $this->token);
        if (200 !== $result['status']) {
            throw new RuntimeException(\sprintf('la lecture « validé ligue » a répondu %d (200 attendu)', $result['status']));
        }
        $this->lastSwept = \is_int($result['json']['swept'] ?? null) ? $result['json']['swept'] : -1;
    }

    #[Then('l\'amical passé est « validé ligue »')]
    public function lAmicalPasseEstValide(): void
    {
        $this->assertStatusOf(self::REF_AMICAL, 'VALIDATED');
    }

    /** Lot 7, PR 6b : un amical venu du fichier FBI est d'une compétition FBI, il garde tout son suivi. */
    #[Then('l\'amical passé est suivi par la fédération')]
    public function lAmicalPasseEstSuivi(): void
    {
        $this->assertTracked($this->fixtureIdOf(self::REF_AMICAL), true);
    }

    #[When('je pose à la main un amical à domicile à « GYM BEHAT », sans compétition')]
    public function jePoseUnAmicalALaMain(): void
    {
        $this->poseByHand(null);
    }

    #[When('je pose à la main un domicile à « GYM BEHAT » dans le championnat déposé')]
    public function jePoseUnDomicileDansLeChampionnat(): void
    {
        if ('' === $this->competitionId) {
            throw new RuntimeException('aucun championnat déposé — le dépôt FBI a-t-il eu lieu ?');
        }
        $this->poseByHand($this->competitionId);
    }

    #[Then('le match posé à la main est suivi par la fédération')]
    public function leMatchPoseEstSuivi(): void
    {
        $this->assertTracked($this->manualFixtureId, true);
    }

    #[Then('le match posé à la main n\'est pas suivi par la fédération')]
    public function leMatchPoseNEstPasSuivi(): void
    {
        $this->assertTracked($this->manualFixtureId, false);
    }

    #[Then('il compte parmi les matchs à saisir dans FBI')]
    public function ilComptePourASaisir(): void
    {
        $toEnter = $this->toEnterCount();
        if ($this->toEnterBefore + 1 !== $toEnter) {
            throw new RuntimeException(\sprintf('« à saisir dans FBI » vaut %d, %d attendu (%d avant la pose)', $toEnter, $this->toEnterBefore + 1, $this->toEnterBefore));
        }
    }

    #[Then('il ne compte pas parmi les matchs à saisir dans FBI')]
    public function ilNeComptePasPourASaisir(): void
    {
        $toEnter = $this->toEnterCount();
        if ($this->toEnterBefore !== $toEnter) {
            throw new RuntimeException(\sprintf('« à saisir dans FBI » vaut %d, %d attendu (le compte d\'avant la pose)', $toEnter, $this->toEnterBefore));
        }
    }

    #[When('la date du match posé à la main est révolue')]
    public function laDateDuMatchPoseEstRevolue(): void
    {
        // Pointage : le temps passe, le match est joué.
        $this->dbalExec(\sprintf('UPDATE fixture SET match_date=\'%s\' WHERE id=\'%s\'', self::PAST_DATE, $this->manualFixtureId), admin: true);
    }

    #[When('je marque « saisi » le match posé à la main')]
    public function jeMarqueSaisi(): void
    {
        $this->putManual(['venueId' => $this->venueId, 'kickoffTime' => self::MANUAL_KICKOFF, 'status' => 'SUBMITTED'], 'marquer « saisi »');
    }

    #[When('je remets « à placer » le match posé à la main')]
    public function jeRemetsAPlacer(): void
    {
        // Le geste de l'écran : statut « à placer », gymnase et heure vidés ensemble.
        $this->putManual(['venueId' => '', 'kickoffTime' => '', 'status' => 'UNPLACED'], 'remettre « à placer »');
    }

    #[When('je replace le match posé à la main à « GYM BEHAT »')]
    public function jeReplace(): void
    {
        $this->putManual(['venueId' => $this->venueId, 'kickoffTime' => self::MANUAL_KICKOFF, 'status' => 'PLACED'], 'replacer');
    }

    #[Then('le match posé à la main est « Placé »')]
    public function leMatchPoseEstPlace(): void
    {
        $this->assertServedStatus($this->manualFixtureId, 'PLACED');
    }

    #[Then('le match posé à la main est « saisi »')]
    public function leMatchPoseEstSaisi(): void
    {
        $this->assertServedStatus($this->manualFixtureId, 'SUBMITTED');
    }

    #[Then('le match posé à la main est « à placer »')]
    public function leMatchPoseEstAPlacer(): void
    {
        // Le stade servi se calcule (lot 7, PR 6b) : un suivi resté « saisi » servirait SUBMITTED.
        $this->assertServedStatus($this->manualFixtureId, 'UNPLACED');
    }

    #[Given('l\'échéance de saisie du championnat est déjà passée')]
    public function lEcheanceDejaPassee(): void
    {
        // Une échéance BIEN dans le passé : le championnat est échu, la validation ouverte.
        $this->setDeadline('2020-09-10');
    }

    #[Given('l\'échéance de saisie du championnat n\'est pas encore passée')]
    public function lEcheancePasEncorePassee(): void
    {
        // Une échéance loin dans le futur : le championnat n'est pas échu, rien n'est proposé.
        $this->setDeadline('2099-12-31');
    }

    #[Then('le domicile sans heure est nommé parmi les rencontres à traiter')]
    public function leDomicileSansHeureEstNomme(): void
    {
        $noHourId = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM fixture WHERE club_id=\'%s\' AND external_ref=\'%s\' LIMIT 1', $this->clubId, self::REF_NO_HOUR),
            admin: true,
        );
        $result = $this->apiGet('fixtures/league-validation', $this->token);
        $toTreat = \is_array($result['json']['toTreat'] ?? null) ? $result['json']['toTreat'] : [];
        foreach ($toTreat as $entry) {
            if (\is_array($entry) && ($entry['fixtureId'] ?? null) === $noHourId) {
                if ('NO_KICKOFF' !== ($entry['reason'] ?? null)) {
                    throw new RuntimeException(\sprintf('le domicile sans heure est nommé avec la raison « %s » au lieu de NO_KICKOFF', (string) ($entry['reason'] ?? '')));
                }

                return;
            }
        }
        throw new RuntimeException('le domicile sans heure n\'est PAS nommé parmi les rencontres à traiter');
    }

    #[Then('plus aucune rencontre n\'est validable « validé ligue »')]
    #[Then('aucune rencontre n\'est validable « validé ligue »')]
    public function plusAucuneRencontreValidable(): void
    {
        $this->assertCount(0);
    }

    #[Then('1 rencontre a basculé « validé ligue »')]
    public function uneRencontreABascule(): void
    {
        if (1 !== $this->lastSwept) {
            throw new RuntimeException(\sprintf('%d rencontre(s) basculée(s) par la lecture au lieu de 1', $this->lastSwept));
        }
    }

    #[Then('la rencontre datée est « validé ligue »')]
    public function laRencontreDateeEstValidee(): void
    {
        $this->assertStatusOf(self::REF_DATED, 'VALIDATED');
    }

    #[Then('le domicile passé est « validé ligue »')]
    public function leDomicilePasseEstValide(): void
    {
        $this->assertStatusOf(self::REF_PAST, 'VALIDATED');
    }

    #[Then('le domicile sans heure est resté « à placer »')]
    public function leDomicileSansHeureEstReste(): void
    {
        $this->assertStatusOf(self::REF_NO_HOUR, 'UNPLACED');
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        if ('' === $this->token) {
            return;
        }
        foreach ([self::REF_DATED, self::REF_NO_HOUR, self::REF_PAST, self::REF_AMICAL] as $ref) {
            $id = $this->dbalScalar(
                \sprintf('SELECT id AS behatval FROM fixture WHERE club_id=\'%s\' AND external_ref=\'%s\' LIMIT 1', $this->clubId, $ref),
                admin: true,
            );
            if ('' !== $id) {
                $this->apiDelete(\sprintf('fixtures/%s', $id), $this->token);
            }
        }
        if ('' !== $this->manualFixtureId) {
            $this->apiDelete(\sprintf('fixtures/%s', $this->manualFixtureId), $this->token);
        }
        // Les deux compétitions (championnat + amical) sont portées par la même équipe
        // jetable : elles partent avec elle (cascade teams → competitions), les matchs
        // ayant été supprimés juste au-dessus (l'équipe n'est alors plus engagée).
        if ('' !== $this->matchWindowId) {
            $this->apiDelete(\sprintf('venue_match_windows/%s', $this->matchWindowId), $this->token);
        }
        if ('' !== $this->teamId) {
            $this->apiDeleteConfirmed('teams', $this->teamId, $this->token);
        }
        if ('' !== $this->venueId) {
            $this->apiDeleteConfirmed('venues', $this->venueId, $this->token);
        }
        if ($this->pointerSetBySelf && '' !== $this->clubId) {
            $this->dbalExec(
                \sprintf('UPDATE schedule_plan SET chosen_schedule_id=NULL WHERE club_id=\'%s\' AND type=\'SEASON\'', $this->clubId),
                admin: true,
            );
        }
    }

    /** Le compte « à saisir dans FBI » du club, lu comme l'accueil des matchs le lit. */
    private function toEnterCount(): int
    {
        $result = $this->apiGet('matches/deadline-outlook', $this->token);
        $toEnter = $result['json']['fbiTodo']['toEnter'] ?? null;
        if (200 !== $result['status'] || !\is_int($toEnter)) {
            throw new RuntimeException(\sprintf('l\'accueil des matchs a répondu %d sans compte « à saisir »', $result['status']));
        }

        return $toEnter;
    }

    private function setDeadline(string $date): void
    {
        if ('' === $this->competitionId) {
            throw new RuntimeException('aucune compétition à échéancer — le dépôt FBI a-t-il eu lieu ?');
        }
        // Division NON appariée → écrit seulement la valeur CLUB, jamais la table partagée.
        $result = $this->apiPost('competitions/entry-deadlines', ['competitionIds' => [$this->competitionId], 'deadline' => $date], $this->token);
        if (200 !== $result['status']) {
            throw new RuntimeException(\sprintf('poser l\'échéance de saisie a répondu %d (200 attendu)', $result['status']));
        }
    }

    private function assertCount(int $expected): void
    {
        $result = $this->apiGet('fixtures/league-validation', $this->token);
        if (200 !== $result['status']) {
            throw new RuntimeException(\sprintf('la lecture des validables ligue a répondu %d (200 attendu)', $result['status']));
        }
        $count = $result['json']['totalValidatable'] ?? null;
        if ($count !== $expected) {
            throw new RuntimeException(\sprintf('%s rencontre(s) validable(s) au lieu de %d', \is_int($count) ? (string) $count : 'inconnu', $expected));
        }
    }

    /**
     * Le stade SERVI par l'API, jamais la colonne : depuis la PR 6b du lot 7, « saisi » et « validé » vivent dans le
     * suivi fédéral et le stade se calcule ({@see FederalFollowUp::stageOf}).
     */
    private function assertStatusOf(string $ref, string $expected): void
    {
        $this->assertServedStatus($this->fixtureIdOf($ref), $expected, $ref);
    }

    private function assertServedStatus(string $fixtureId, string $expected, ?string $label = null): void
    {
        $result = $this->apiGet(\sprintf('fixtures/%s', $fixtureId), $this->token);
        $status = $result['json']['status'] ?? null;
        if ($status !== $expected) {
            throw new RuntimeException(\sprintf('statut servi « %s » au lieu de « %s » pour la rencontre %s (HTTP %d)', \is_string($status) ? $status : 'inconnu', $expected, $label ?? $fixtureId, $result['status']));
        }
    }

    /** `fbiTracked` servi par `GET /api/fixtures/{id}` : la compétition du match est-elle de source FBI ? */
    private function assertTracked(string $fixtureId, bool $expected): void
    {
        $result = $this->apiGet(\sprintf('fixtures/%s', $fixtureId), $this->token);
        $tracked = $result['json']['fbiTracked'] ?? null;
        if ($tracked !== $expected) {
            throw new RuntimeException(\sprintf('fbiTracked servi « %s » au lieu de « %s » pour le match %s (HTTP %d)', var_export($tracked, true), var_export($expected, true), $fixtureId, $result['status']));
        }
    }

    private function fixtureIdOf(string $ref): string
    {
        $id = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM fixture WHERE club_id=\'%s\' AND external_ref=\'%s\' LIMIT 1', $this->clubId, $ref),
            admin: true,
        );
        if ('' === $id) {
            throw new RuntimeException(\sprintf('aucune rencontre %s pour le club — le dépôt FBI a-t-il eu lieu ?', $ref));
        }

        return $id;
    }

    /**
     * Crée un domicile à la main, puis le place à « GYM BEHAT » le samedi à 15:30 : sans compétition, il est rangé dans
     * « Amicaux ». Le compte « à saisir » d'avant la pose est relu en premier (la lecture balaie d'abord, il est stable).
     */
    private function poseByHand(?string $competitionId): void
    {
        $this->toEnterBefore = $this->toEnterCount();
        $body = ['teamId' => $this->teamId, 'matchDate' => $this->matchDate, 'homeAway' => 'HOME', 'opponentLabel' => 'Match posé à la main'];
        if (null !== $competitionId) {
            $body['competitionId'] = $competitionId;
            // Décor : un match FBI ne se crée pas par l'API. Le championnat déposé repasse un instant hors FBI le temps
            // de créer le match, puis redevient FBI : le match est alors d'un championnat FBI, sans venir du fichier.
            $this->dbalExec(\sprintf('UPDATE competition SET source = \'MANUAL\' WHERE id = \'%s\'', $competitionId), admin: true);
        }
        $this->manualFixtureId = $this->createdId($this->apiPost('fixtures', $body, $this->token), 'match posé à la main');
        if (null !== $competitionId) {
            $this->dbalExec(\sprintf('UPDATE competition SET source = \'FBI\' WHERE id = \'%s\'', $competitionId), admin: true);
        }
        $this->putManual(['venueId' => $this->venueId, 'kickoffTime' => self::MANUAL_KICKOFF, 'status' => 'PLACED'], 'placer à la main');
    }

    /**
     * Le corps complet que l'écran renvoie à chaque geste, compétition du match comprise (C54 du plan du lot 7).
     *
     * @param array<string, string> $change
     */
    private function putManual(array $change, string $gesture): void
    {
        $current = $this->apiGet(\sprintf('fixtures/%s', $this->manualFixtureId), $this->token)['json'];
        $result = $this->apiPut(\sprintf('fixtures/%s', $this->manualFixtureId), $change + [
            'teamId' => $this->teamId,
            'competitionId' => \is_string($current['competitionId'] ?? null) ? $current['competitionId'] : '',
            'matchDate' => \is_string($current['matchDate'] ?? null) ? substr($current['matchDate'], 0, 10) : $this->matchDate,
            'homeAway' => 'HOME',
            'opponentLabel' => 'Match posé à la main',
        ], $this->token);
        if (200 !== $result['status']) {
            throw new RuntimeException(\sprintf('%s a répondu %d (200 attendu) : %s', $gesture, $result['status'], json_encode($result['json'], \JSON_THROW_ON_ERROR)));
        }
    }

    private function fbiDate(string $iso): string
    {
        return date('d/m/Y', (int) strtotime($iso));
    }

    /**
     * Dépose un fichier FBI multipart, exactement comme le dialog d'import.
     *
     * @param list<list<string>>                                 $rows     lignes de données (sans en-tête)
     * @param list<array{division: string, teamId: string}>|null $mappings
     */
    private function deposit(array $rows, ?array $mappings): void
    {
        $path = $this->writeXlsx($rows);

        $parts = ['file' => DataPart::fromPath($path)];
        if (null !== $mappings) {
            $parts['mappings'] = json_encode($mappings, \JSON_THROW_ON_ERROR);
            // Chantier A — « pas de salle appariée, pas d'import » : tout domicile du décor
            // joue à « GYM BEHAT », on apparie donc ce libellé au gymnase jetable DANS le
            // dépôt qui crée les rencontres. L'ancienne étape « j'apparie » (POST external-labels)
            // reste ensuite idempotente ; la promesse de rattrapage « validé ligue » est inchangée
            // (le domicile naît avec son gymnase, UNPLACED, donc validable quand l'échéance tombe).
            $parts['venueMappings'] = json_encode([['label' => self::VENUE_NAME, 'venueId' => $this->venueId]], \JSON_THROW_ON_ERROR);
        }
        $form = new FormDataPart($parts);

        $response = $this->client->request('POST', 'fixtures/import', [
            'headers' => array_merge(['Authorization' => 'Bearer ' . $this->token], $form->getPreparedHeaders()->toArray()),
            'body' => $form->bodyToIterable(),
        ]);
        $status = $response->getStatusCode();
        @unlink($path);
        if (200 !== $status) {
            throw new RuntimeException(\sprintf('le dépôt FBI a répondu %d (200 attendu) : %s', $status, $response->getContent(false)));
        }
    }

    /**
     * @param list<list<string>> $rows
     */
    private function writeXlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray(
            [['Division', 'N° de match ', 'Equipe 1', 'Equipe 2', 'Date de rencontre', 'Heure', 'Salle'], ...$rows],
            null,
            'A1',
        );
        $path = tempnam(sys_get_temp_dir(), 'bhl') . '.xlsx';
        new Xlsx($spreadsheet)->save($path);

        return $path;
    }

    /**
     * @param array{status: int, json: array<mixed>} $response
     */
    private function createdId(array $response, string $what): string
    {
        if (!\in_array($response['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création %s refusée (HTTP %d)', $what, $response['status']));
        }
        $id = $response['json']['id'] ?? null;
        if (!\is_string($id) || '' === $id) {
            throw new RuntimeException(\sprintf('création %s sans identifiant en retour', $what));
        }

        return $id;
    }

    /**
     * @param array<mixed> $json
     *
     * @return list<array<string, mixed>>
     */
    private function members(array $json): array
    {
        $members = $json['member'] ?? $json;

        return array_values(array_filter(\is_array($members) ? $members : [], 'is_array'));
    }
}
