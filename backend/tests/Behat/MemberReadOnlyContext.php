<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * Promesse : un membre sans rôle de gestion LIT le planning en vigueur et les matchs, et EXPORTE le
 * planning (le tableur part au gymnase). Le versant « il n'écrit rien » est prouvé, geste par geste
 * et motif compris, par `un-club-ne-voit-jamais-un-autre-club.feature` ({@see TenantIsolationContext}).
 *
 * Le membre est SEMÉ (compte + adhésion `member`) sur le club de démonstration partagé, qui n'est
 * jamais modifié : lectures et export tableur sont sans effet de bord
 * (`Security/MemberReadsAreSideEffectFreeTest`). Retiré en fin de scénario.
 *
 * Lot 6, PR 6 (ligne 24b du plan, avenant) : le téléphone et l'e-mail d'un coach sont lus par le
 * gestionnaire ET le Membre, écrits par le gestionnaire seul. Le coach « Paul » naît par le geste
 * du gestionnaire (`POST /api/coaches`), il est retiré en fin de scénario (suppression confirmée,
 * puis sa fiche). Le refus du Membre est aussi dans le balayage `Security/MemberWriteSweepTest`
 * (`PUT /api/coaches/{id}`, 403) : ici, sur le même geste, on prouve en plus que les contacts
 * n'ont pas bougé (axe « auth et adhésions », second angle voulu).
 */
final class MemberReadOnlyContext extends BaseContext
{
    private const string MANAGER_EMAIL = 'dev-bccl@amateo.local';

    private string $managerToken = '';

    private string $coachId = '';

    private string $coachPhone = '';

    private string $coachEmail = '';

    private string $clubId = '';

    private string $socleId = '';

    private string $memberUserId = '';

    private string $memberToken = '';

    /** @var array{status: int, json: array<mixed>} */
    private array $read = ['status' => 0, 'json' => []];

    private int $exportStatus = 0;

    private string $exportBytes = '';

    #[Given('le club de démonstration, son planning de saison en vigueur, et l\'un de ses membres sans rôle de gestion')]
    public function leClubEtUnMembre(): void
    {
        $manager = $this->mintToken(self::MANAGER_EMAIL);
        $this->managerToken = $manager;
        $club = $this->apiGet('me', $manager)['json']['club'] ?? null;
        $this->clubId = \is_array($club) && \is_string($club['id'] ?? null) ? $club['id'] : '';
        if ('' === $this->clubId) {
            throw new RuntimeException('aucun club pour le gestionnaire de démonstration — la base est-elle seedée ?');
        }
        $this->socleId = $this->dbalScalar(\sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' AND chosen_schedule_id IS NOT NULL', $this->clubId), admin: true);
        if ('' === $this->socleId) {
            throw new RuntimeException('le club de démonstration n\'a pas de planning de saison en vigueur — la base est-elle seedée ?');
        }

        $this->memberUserId = $this->uuid();
        $email = 'membre-lecteur-' . substr(md5(uniqid('', true)), 0, 8) . '@fonctionnel.test';
        $this->dbalExec(\sprintf(
            'INSERT INTO app_user (id, created_at, updated_at, email, password_hash, first_name, last_name) VALUES (\'%s\', now(), now(), \'%s\', \'$2y$13$abcdefghijklmnopqrstuv\', \'Membre\', \'Lecteur\')',
            $this->memberUserId,
            $email,
        ), admin: true);
        $this->dbalExec(\sprintf(
            'INSERT INTO club_user (id, created_at, updated_at, club_id, user_id, role, joined_at, is_active) VALUES (\'%s\', now(), now(), \'%s\', \'%s\', \'member\', now(), true)',
            $this->uuid(),
            $this->clubId,
            $this->memberUserId,
        ), admin: true);
        $this->memberToken = $this->mintToken($email);
    }

    #[When('ce membre consulte les plannings du club')]
    public function ceMembreConsulteLesPlannings(): void
    {
        $this->read = $this->apiGet('schedules', $this->memberToken);
    }

    #[Then('il y trouve le planning en vigueur, avec ses séances')]
    public function ilYTrouveLePlanningEnVigueur(): void
    {
        $ids = array_map(static fn (array $s): mixed => $s['id'] ?? null, $this->members($this->read['json']));
        if (200 !== $this->read['status'] || !\in_array($this->socleId, $ids, true)) {
            throw new RuntimeException(\sprintf('la liste des plannings servie au membre (HTTP %d) ne contient pas le planning en vigueur', $this->read['status']));
        }
        $slots = $this->apiGet(\sprintf('schedule_slot_templates?scheduleId=%s', $this->socleId), $this->memberToken);
        $withTeam = array_filter($this->members($slots['json']), static fn (array $slot): bool => \is_string($slot['teamId'] ?? null) && '' !== $slot['teamId']);
        if (200 !== $slots['status'] || [] === $withTeam) {
            throw new RuntimeException(\sprintf('les séances du planning en vigueur ne sont pas servies au membre (HTTP %d, %d séance(s))', $slots['status'], \count($withTeam)));
        }
    }

    #[When('ce membre consulte les matchs du club')]
    public function ceMembreConsulteLesMatchs(): void
    {
        $this->read = $this->apiGet('fixtures', $this->memberToken);
    }

    #[Then('la liste des matchs lui est servie')]
    public function laListeDesMatchsLuiEstServie(): void
    {
        if (200 !== $this->read['status'] || !\array_key_exists('member', $this->read['json'])) {
            throw new RuntimeException(\sprintf('la liste des matchs n\'est pas servie au membre (HTTP %d)', $this->read['status']));
        }
    }

    #[When('ce membre exporte le planning en vigueur en tableur')]
    public function ceMembreExporte(): void
    {
        $response = $this->client->request('POST', \sprintf('schedules/%s/export-xlsx', $this->socleId), [
            'headers' => ['Authorization' => 'Bearer ' . $this->memberToken],
            'json' => (object) [],
        ]);
        $this->exportStatus = $response->getStatusCode();
        $this->exportBytes = $response->getContent(false);
    }

    #[Then('il repart avec un classeur Excel non vide')]
    public function ilRepartAvecUnClasseur(): void
    {
        // Un .xlsx est une archive ZIP : signature « PK ».
        if (200 !== $this->exportStatus || !str_starts_with($this->exportBytes, 'PK')) {
            throw new RuntimeException(\sprintf('l\'export tableur du membre a répondu %d sans classeur Excel', $this->exportStatus));
        }
    }

    #[When('le gestionnaire saisit le téléphone et l\'e-mail du coach « Paul »')]
    public function leGestionnaireSaisitLesContactsDePaul(): void
    {
        $suffix = substr(md5(uniqid('', true)), 0, 8);
        $this->coachPhone = \sprintf('06 12 34 %02d %02d', random_int(0, 99), random_int(0, 99));
        $this->coachEmail = \sprintf('paul.%s@exemple.test', $suffix);
        $created = $this->apiPost('coaches', [
            'firstName' => 'Paul',
            'lastName' => 'Contact-' . $suffix,
            'email' => $this->coachEmail,
            'phone' => $this->coachPhone,
            'isActive' => true,
        ], $this->managerToken);
        $id = $created['json']['id'] ?? null;
        if (!\in_array($created['status'], [200, 201], true) || !\is_string($id) || '' === $id) {
            throw new RuntimeException(\sprintf('le gestionnaire n\'a pas pu créer « Paul » avec ses contacts (HTTP %d) : %s', $created['status'], json_encode($created['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->coachId = $id;
    }

    #[Then('ce membre lit le téléphone et l\'e-mail de « Paul »')]
    public function ceMembreLitLesContactsDePaul(): void
    {
        $read = $this->apiGet(\sprintf('coaches/%s', $this->coachId), $this->memberToken);
        $phone = $read['json']['phone'] ?? null;
        $email = $read['json']['email'] ?? null;
        if (200 !== $read['status'] || $this->coachPhone !== $phone || $this->coachEmail !== $email) {
            throw new RuntimeException(\sprintf('le membre (HTTP %d) lit téléphone « %s » et e-mail « %s », attendus « %s » et « %s »', $read['status'], \is_string($phone) ? $phone : 'absent', \is_string($email) ? $email : 'absent', $this->coachPhone, $this->coachEmail));
        }
    }

    #[Then('/^sa tentative de les modifier est refusée : « (?P<message>.+) »$/u')]
    public function saTentativeEstRefusee(string $message): void
    {
        $write = $this->apiPut(\sprintf('coaches/%s', $this->coachId), [
            'firstName' => 'Paul',
            'phone' => '07 00 00 00 00',
            'email' => 'autre.adresse@exemple.test',
        ], $this->memberToken);
        $violations = $write['json']['violations'] ?? null;
        $served = \is_array($violations) && \is_array($violations[0] ?? null) && \is_string($violations[0]['message'] ?? null)
            ? $violations[0]['message']
            : (\is_string($write['json']['detail'] ?? null) ? $write['json']['detail'] : (\is_string($write['json']['error'] ?? null) ? $write['json']['error'] : ''));
        if (403 !== $write['status'] || $message !== $served) {
            throw new RuntimeException(\sprintf('la modification des contacts par le membre a répondu %d « %s » (attendu 403 « %s »)', $write['status'], $served, $message));
        }
    }

    #[Then('le téléphone et l\'e-mail de « Paul » n\'ont pas changé')]
    public function lesContactsDePaulNOntPasChange(): void
    {
        $read = $this->apiGet(\sprintf('coaches/%s', $this->coachId), $this->managerToken);
        $phone = $read['json']['phone'] ?? null;
        $email = $read['json']['email'] ?? null;
        if (200 !== $read['status'] || $this->coachPhone !== $phone || $this->coachEmail !== $email) {
            throw new RuntimeException(\sprintf('« Paul » porte le téléphone « %s » et l\'e-mail « %s » (attendus « %s » et « %s »)', \is_string($phone) ? $phone : 'absent', \is_string($email) ? $email : 'absent', $this->coachPhone, $this->coachEmail));
        }
    }

    /** Un PUT partiel : un champ absent du corps reste tel quel (ici, ni téléphone ni e-mail). */
    #[When('le gestionnaire modifie « Paul » sans envoyer ses contacts')]
    public function leGestionnaireModifiePaulSansSesContacts(): void
    {
        $put = $this->apiPut(\sprintf('coaches/%s', $this->coachId), ['firstName' => 'Paul', 'isEmployee' => true], $this->managerToken);
        if (200 !== $put['status']) {
            throw new RuntimeException(\sprintf('la modification de « Paul » sans contacts a répondu %d : %s', $put['status'], json_encode($put['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /**
     * Lot 6, PR 6 — vider un contact, c'est l'envoyer à `null` : le geste de l'écran quand le gestionnaire efface le
     * champ (`PeopleEditor`, `phone.trim() || null`). Deux PUT, un champ chacun, comme deux champs vidés l'un après
     * l'autre ; le champ que le PUT n'envoie pas reste tel quel (étape précédente).
     */
    #[When('le gestionnaire vide le téléphone de « Paul », puis son e-mail')]
    public function leGestionnaireVideLesContactsDePaul(): void
    {
        foreach (['phone', 'email'] as $field) {
            $put = $this->apiPut(\sprintf('coaches/%s', $this->coachId), ['firstName' => 'Paul', $field => null], $this->managerToken);
            if (200 !== $put['status']) {
                throw new RuntimeException(\sprintf('vider « %s » de « Paul » a répondu %d : %s', $field, $put['status'], json_encode($put['json'], \JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    #[Then('« Paul » n\'a plus ni téléphone ni e-mail')]
    public function paulNAPlusDeContacts(): void
    {
        $read = $this->apiGet(\sprintf('coaches/%s', $this->coachId), $this->managerToken);
        $phone = $read['json']['phone'] ?? null;
        $email = $read['json']['email'] ?? null;
        if (200 !== $read['status'] || (null !== $phone && '' !== $phone) || (null !== $email && '' !== $email)) {
            throw new RuntimeException(\sprintf('après les avoir vidés, « Paul » porte encore le téléphone « %s » et l\'e-mail « %s »', \is_string($phone) ? $phone : 'aucun', \is_string($email) ? $email : 'aucun'));
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        if ('' !== $this->coachId) {
            // La fiche de la personne survit au coach (lot 3) : lue avant, effacée après, pour ne laisser aucun contact au club de démonstration.
            $personId = $this->dbalScalar(\sprintf('SELECT person_id AS behatval FROM coach WHERE id=\'%s\'', $this->coachId), admin: true);
            $this->apiDeleteConfirmed('coaches', $this->coachId, $this->managerToken);
            if ('' !== $personId) {
                $this->dbalExec(\sprintf('DELETE FROM person WHERE id=\'%s\' AND NOT EXISTS (SELECT 1 FROM coach WHERE person_id=\'%s\')', $personId, $personId), admin: true);
            }
        }
        if ('' !== $this->memberUserId) {
            $this->dbalExec(\sprintf('DELETE FROM club_user WHERE user_id=\'%s\'', $this->memberUserId), admin: true);
            $this->dbalExec(\sprintf('DELETE FROM app_user WHERE id=\'%s\'', $this->memberUserId), admin: true);
        }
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

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
