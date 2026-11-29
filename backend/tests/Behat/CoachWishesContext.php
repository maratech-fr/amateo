<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * Sollicitation des vœux d'entraîneurs de bout en bout, sur la stack qui tourne.
 *
 * Reproduit ce que faisait le smoke « coach-wishes » — le SEUL chemin d'écriture
 * /api non authentifié : une période HOLIDAY + une campagne (semaines × équipes ×
 * échéance) forgent un jeton EN CLAIR par entraîneur ; send-links exerce le rail
 * d'e-mail ; la page PUBLIQUE se pré-remplit depuis le jeton nu (aucun JWT) ; une
 * soumission dans le périmètre du jeton persiste un vœu que le gestionnaire relit.
 *
 * ⚠ Les appels publics ne posent JAMAIS de Bearer : le jeton dans l'URL EST
 * l'identité. Autosuffisant : crée son entraîneur/période/campagne, nettoie tout.
 */
final class CoachWishesContext extends BaseContext
{
    private const string USER_EMAIL = 'dev-bccl@amateo.local';

    private const string COACH_FIRST_NAME = 'Smoke';

    private string $token = '';

    private string $teamId = '';

    private string $partnerTeamId = '';

    private string $coachId = '';

    private string $entryId = '';

    private string $campaignId = '';

    private string $wishToken = '';

    private string $monday = '';

    private int $sent = 0;

    private string $publicFirstName = '';

    private int $submissionStatus = 0;

    private string $holidayPlanId = '';

    private int $transferConverted = 0;

    /** `cold_changed_at` du planning de saison à l'entrée du scénario (`aucune` = nulle ; un tiret seul serait lu comme une ligne de séparation par `dbalScalar`), pointée par le scénario puis remise. */
    private string $coldChangedAtEntry = '';

    /** L'entrée de calendrier dont la saison a reçu la date pointée (vide : rien à remettre). */
    private string $coldChangedPlanSeasonOfEntry = '';

    #[Given('le club de démonstration et son gestionnaire connecté')]
    public function leClubEtSonGestionnaireConnecte(): void
    {
        $this->token = $this->mintToken(self::USER_EMAIL);

        $teams = $this->apiGet('teams?itemsPerPage=1', $this->token);
        $teamId = $this->members($teams['json'])[0]['id'] ?? null;
        if (!\is_string($teamId) || '' === $teamId) {
            throw new RuntimeException('le club de démonstration n\'a aucune équipe — la base est-elle seedée ?');
        }
        $this->teamId = $teamId;
    }

    #[Given('un entraîneur rattaché à une équipe')]
    public function unEntraineurRattacheAUneEquipe(): void
    {
        $suffix = (string) time() . random_int(100, 999);
        $coach = $this->apiPost('coaches', [
            'firstName' => self::COACH_FIRST_NAME,
            'lastName' => 'Coach',
            'email' => 'smoke-coach-' . $suffix . '@smoke.fr',
            'isActive' => true,
        ], $this->token);
        $this->coachId = $this->idOf($coach, 'entraîneur');

        $link = $this->apiPost('team_coaches', ['teamId' => $this->teamId, 'coachId' => $this->coachId, 'role' => 'MAIN'], $this->token);
        if (201 !== $link['status']) {
            throw new RuntimeException(\sprintf('le rattachement de l\'entraîneur à l\'équipe a répondu %d (201 attendu)', $link['status']));
        }
    }

    #[Given('une période de vacances à venir')]
    public function unePeriodeDeVacances(): void
    {
        // Une période HOLIDAY (les campagnes sont réservées aux vacances)
        // démarrant un lundi futur.
        $this->monday = date('Y-m-d', (int) strtotime('next monday +28 days'));
        $end = date('Y-m-d', (int) strtotime($this->monday . ' +13 days'));

        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period',
            'periodType' => 'holiday',
            'title' => 'Vacances vœux fonctionnel',
            'startDate' => $this->monday,
            'endDate' => $end,
        ], $this->token);
        $this->entryId = $this->idOf($entry, 'période de vacances');
    }

    #[Given('une deuxième équipe pour la mutualisation')]
    public function uneDeuxiemeEquipePourLaMutualisation(): void
    {
        $teams = $this->apiGet('teams?itemsPerPage=5', $this->token);
        foreach ($this->members($teams['json']) as $team) {
            $id = $team['id'] ?? null;
            if (\is_string($id) && '' !== $id && $id !== $this->teamId) {
                $this->partnerTeamId = $id;

                return;
            }
        }
        throw new RuntimeException('le club de démonstration n\'a pas de deuxième équipe pour la mutualisation');
    }

    #[When('le gestionnaire ouvre une campagne de vœux et envoie les liens')]
    public function leGestionnaireOuvreLaCampagne(): void
    {
        $this->openCampaignAndSendLinks([$this->teamId]);
    }

    #[When('le gestionnaire ouvre une campagne couvrant l\'équipe et sa partenaire et envoie les liens')]
    public function leGestionnaireOuvreLaCampagneAvecPartenaire(): void
    {
        $this->openCampaignAndSendLinks([$this->teamId, $this->partnerTeamId]);
    }

    #[Then('au moins un lien de sollicitation est envoyé')]
    public function auMoinsUnLienEnvoye(): void
    {
        if ($this->sent < 1) {
            throw new RuntimeException(\sprintf('aucun lien envoyé (envois : %d)', $this->sent));
        }
    }

    #[Then('la page publique du lien reconnaît l\'entraîneur sans qu\'il se connecte')]
    public function laPagePubliqueReconnaitLEntraineur(): void
    {
        // Appel PUBLIC : aucun Bearer — le jeton dans l'URL EST l'identité.
        $public = $this->publicGet(\sprintf('coach-wishes/public/%s', $this->wishToken));
        if (200 !== $public['status']) {
            throw new RuntimeException(\sprintf('la page publique a répondu %d (200 attendu)', $public['status']));
        }
        $firstName = $public['json']['coachFirstName'] ?? null;
        $this->publicFirstName = \is_string($firstName) ? $firstName : '';

        if (self::COACH_FIRST_NAME !== $this->publicFirstName) {
            throw new RuntimeException(\sprintf('la page publique n\'a pas reconnu l\'entraîneur (prénom obtenu « %s »)', $this->publicFirstName));
        }
    }

    #[Then('l\'entraîneur soumet ses vœux depuis cette page sans se connecter')]
    public function lEntraineurSoumetSesVoeux(): void
    {
        // Soumission PUBLIQUE : 2 séances souhaitées, mercredi indisponible, mardi souhaité
        // (P4-312, informatif). Toujours sans Bearer.
        $submission = $this->publicPost(\sprintf('coach-wishes/public/%s', $this->wishToken), [
            'submissions' => [[
                'teamId' => $this->teamId,
                'weekStart' => $this->monday,
                'slotsWanted' => 2,
                'unavailableDays' => [3],
                'staffUnavailability' => [['coachId' => $this->coachId, 'days' => [4]]],
                'wishedDays' => [2],
                'comment' => 'smoke',
            ]],
        ]);
        $this->submissionStatus = $submission['status'];

        if (200 !== $this->submissionStatus) {
            throw new RuntimeException(\sprintf('la soumission publique a répondu %d (200 attendu)', $this->submissionStatus));
        }
    }

    #[Then('le vœu soumis remonte côté gestionnaire')]
    public function leVoeuRemonteCoteGestionnaire(): void
    {
        $wishes = $this->apiGet(\sprintf('coach_wishes?calendarEntryId=%s', $this->entryId), $this->token);

        foreach ($this->members($wishes['json']) as $wish) {
            $unavailable = $wish['unavailableDays'] ?? [];
            if (($wish['teamId'] ?? null) === $this->teamId
                && 2 === ($wish['slotsWanted'] ?? null)
                && \is_array($unavailable) && \in_array(3, $unavailable, true)) {
                return;
            }
        }

        throw new RuntimeException('le vœu soumis est introuvable côté gestionnaire');
    }

    #[Then('le vœu soumis ne porte aucune mention de modification du planning de saison')]
    public function leVoeuNePorteAucuneMention(): void
    {
        if (false !== ($this->submittedWish()['answeredBeforeSocleChange'] ?? null)) {
            throw new RuntimeException('un vœu donné après la dernière validation du planning de saison ne porte pas la mention (answeredBeforeSocleChange faux attendu)');
        }
    }

    /**
     * Le froid du planning de saison change et se valide après la réponse de l'entraîneur. Le geste réel (« Valider ces
     * modifications », ou valider une version au froid changé) est joué par `valider-des-modifications-sans-regenerer`
     * et `chaque-planning-vit-dans-sa-bulle` : ici, sur le club de démonstration partagé, on POINTE sa trace, la date de la
     * dernière validation qui a changé du froid, sans détruire ses plannings de période. Le nettoyage la remet.
     */
    #[When('une modification du froid du planning de saison est validée après la réponse')]
    public function uneModificationDuFroidEstValideeApresLaReponse(): void
    {
        $this->coldChangedAtEntry = $this->dbalScalar(
            'SELECT COALESCE(p.cold_changed_at::text, \'aucune\') AS behatval FROM schedule_plan p JOIN coach_wish w ON w.season_id = p.season_id'
            . \sprintf(' WHERE w.calendar_entry_id = \'%s\' AND w.team_id = \'%s\' AND p.type = \'SEASON\' LIMIT 1', $this->entryId, $this->teamId),
            admin: true,
        );
        if ('' === $this->coldChangedAtEntry) {
            throw new RuntimeException('le planning de saison du vœu est introuvable (la colonne cold_changed_at existe-t-elle ?)');
        }
        $this->dbalExec(
            'UPDATE schedule_plan p SET cold_changed_at = now() + interval \'1 second\' FROM coach_wish w'
            . \sprintf(' WHERE w.season_id = p.season_id AND w.calendar_entry_id = \'%s\' AND w.team_id = \'%s\' AND p.type = \'SEASON\'', $this->entryId, $this->teamId),
            admin: true,
        );
        $this->coldChangedPlanSeasonOfEntry = $this->entryId;
    }

    #[Then('le vœu soumis porte la mention « réponse donnée avant la modification du planning de saison »')]
    public function leVoeuPorteLaMention(): void
    {
        if (true !== ($this->submittedWish()['answeredBeforeSocleChange'] ?? null)) {
            throw new RuntimeException('un vœu donné avant la dernière validation du froid porte la mention (answeredBeforeSocleChange vrai attendu)');
        }
    }

    #[Then('l\'absence déclarée pour l\'entraîneur remonte côté gestionnaire')]
    public function lAbsenceDeclareeRemonteCoteGestionnaire(): void
    {
        $wishes = $this->apiGet(\sprintf('coach_wishes?calendarEntryId=%s', $this->entryId), $this->token);
        foreach ($this->members($wishes['json']) as $wish) {
            if (($wish['teamId'] ?? null) === $this->teamId
                && ($wish['staffUnavailability'] ?? null) === [['coachId' => $this->coachId, 'days' => [4]]]) {
                return;
            }
        }

        throw new RuntimeException('l\'absence déclarée pour l\'entraîneur est introuvable côté gestionnaire');
    }

    #[Then('le jour souhaité par l\'entraîneur remonte côté gestionnaire')]
    public function leJourSouhaiteRemonteCoteGestionnaire(): void
    {
        // P4-312 — le jour SOUHAITÉ (mardi = 2) remonte, en plus des indisponibilités.
        $wishes = $this->apiGet(\sprintf('coach_wishes?calendarEntryId=%s', $this->entryId), $this->token);

        foreach ($this->members($wishes['json']) as $wish) {
            $wished = $wish['wishedDays'] ?? [];
            if (($wish['teamId'] ?? null) === $this->teamId
                && \is_array($wished) && \in_array(2, $wished, true)) {
                return;
            }
        }

        throw new RuntimeException('le jour souhaité par l\'entraîneur est introuvable côté gestionnaire');
    }

    #[When('l\'entraîneur déclare une mutualisation avec la deuxième équipe sans se connecter')]
    public function lEntraineurDeclareUneMutualisation(): void
    {
        // Soumission PUBLIQUE (aucun Bearer) : l'entraîneur mutualise 1 séance de son équipe
        // avec la deuxième équipe de la campagne.
        $submission = $this->publicPost(\sprintf('coach-wishes/public/%s', $this->wishToken), [
            'submissions' => [],
            'mutualizations' => [[
                'teamId' => $this->teamId,
                'partnerTeamIds' => [$this->partnerTeamId],
                'sharedSlots' => 1,
            ]],
        ]);
        if (200 !== $submission['status']) {
            throw new RuntimeException(\sprintf('la soumission de mutualisation a répondu %d (200 attendu)', $submission['status']));
        }
    }

    #[Then('la mutualisation déclarée remonte côté gestionnaire')]
    public function laMutualisationRemonteCoteGestionnaire(): void
    {
        $rows = $this->apiGet(\sprintf('coach_wish_mutualizations?calendarEntryId=%s', $this->entryId), $this->token);

        foreach ($this->members($rows['json']) as $row) {
            $partners = $row['partnerTeamIds'] ?? [];
            if (($row['teamId'] ?? null) === $this->teamId
                && \is_array($partners) && \in_array($this->partnerTeamId, $partners, true)) {
                return;
            }
        }

        throw new RuntimeException('la mutualisation déclarée est introuvable côté gestionnaire');
    }

    /**
     * Nettoyage dans l'ordre du smoke (`trap cleanup`) : campagne, période, puis
     * entraîneur. Quoi qu'il arrive (succès, échec, exception).
     */
    #[AfterScenario]
    public function nettoyer(): void
    {
        if ('' === $this->token) {
            return;
        }

        // La date de la dernière validation qui a changé du froid, pointée par le scénario : remise avant que l'entrée parte.
        if ('' !== $this->coldChangedPlanSeasonOfEntry && '' !== $this->coldChangedAtEntry) {
            $this->dbalExec(
                \sprintf('UPDATE schedule_plan p SET cold_changed_at = %s FROM calendar_entry e', 'aucune' === $this->coldChangedAtEntry ? 'NULL' : \sprintf('\'%s\'', $this->coldChangedAtEntry))
                . \sprintf(' WHERE e.season_id = p.season_id AND e.id = \'%s\' AND p.type = \'SEASON\'', $this->coldChangedPlanSeasonOfEntry),
                admin: true,
            );
        }

        // La campagne (et ses tokens) partent avec la période mère : supprimer l'entrée
        // de calendrier cascade sur la campagne ancrée (cf. CoachWishCampaignApiTest
        // ::testDeletingTheMotherEntryCascadesToCampaignAndTokens).
        if ('' !== $this->entryId) {
            $this->apiDelete(\sprintf('calendar_entries/%s', $this->entryId), $this->token);
        }
        if ('' !== $this->coachId) {
            $this->apiDelete(\sprintf('coaches/%s', $this->coachId), $this->token);
        }
    }

    #[When('le gestionnaire transfère les doléances au planning')]
    public function leGestionnaireTransfereAuPlanning(): void
    {
        // P2-63 PR 5 — le gestionnaire coche les doléances et les convertit en masse. On
        // ramasse les doléances de la période, on les transfère toutes.
        $wishes = $this->apiGet(\sprintf('coach_wishes?calendarEntryId=%s', $this->entryId), $this->token);
        $ids = [];
        foreach ($this->members($wishes['json']) as $wish) {
            $id = $wish['id'] ?? null;
            if (\is_string($id) && '' !== $id) {
                $ids[] = $id;
            }
        }
        if ([] === $ids) {
            throw new RuntimeException('aucune doléance à transférer');
        }

        $response = $this->apiPost('coach-wishes/transfer', ['wishIds' => $ids], $this->token);
        $this->submissionStatus = $response['status'];
        $converted = $response['json']['converted'] ?? null;
        $this->transferConverted = \is_int($converted) ? $converted : 0;
    }

    #[Then('le planning de la semaine reflète la doléance transférée')]
    public function lePlanningRefleteLaDoleanceTransferee(): void
    {
        if (200 !== $this->submissionStatus) {
            throw new RuntimeException(\sprintf('le transfert a répondu %d (200 attendu)', $this->submissionStatus));
        }
        if ($this->transferConverted < 1) {
            throw new RuntimeException(\sprintf('le transfert n\'a converti aucune doléance (converties : %d)', $this->transferConverted));
        }
        if ('' === $this->holidayPlanId) {
            throw new RuntimeException('le plan de vacances n\'a pas été résolu');
        }

        // F — l'équipe de la doléance est active sur le plan avec la trace « via doléances ».
        $overrides = $this->apiGet(\sprintf('team_period_overrides?schedulePlanId=%s', $this->holidayPlanId), $this->token);
        foreach ($this->members($overrides['json']) as $override) {
            if (($override['teamId'] ?? null) === $this->teamId
                && true === ($override['isActive'] ?? null)
                && 'coach_wish' === ($override['source'] ?? null)) {
                // Q7 — la doléance transférée est passée « traité ».
                $wishes = $this->apiGet(\sprintf('coach_wishes?calendarEntryId=%s', $this->entryId), $this->token);
                foreach ($this->members($wishes['json']) as $wish) {
                    if (($wish['teamId'] ?? null) === $this->teamId && true === ($wish['done'] ?? null)) {
                        return;
                    }
                }
                throw new RuntimeException('la doléance transférée n\'est pas passée « traité »');
            }
        }

        throw new RuntimeException('le plan ne reflète pas la doléance transférée (override « via doléances » introuvable)');
    }

    #[When('le gestionnaire tente d\'ouvrir une campagne sans planning de vacances')]
    public function leGestionnaireTenteSansPlanning(): void
    {
        // P2-63 PR 4 (Q8) — aucune `schedule_plans` créée sur la période : la collecte doit
        // être refusée. On consigne le statut pour l'assertion.
        $deadline = date('Y-m-d', (int) strtotime($this->monday . ' -3 days'));
        $attempt = $this->apiPost('coach_wish_campaigns', [
            'calendarEntryId' => $this->entryId,
            'deadline' => $deadline,
            'weeks' => [$this->monday],
            'teamIds' => [$this->teamId],
        ], $this->token);
        $this->submissionStatus = $attempt['status'];
    }

    #[Then('la collecte est refusée tant qu\'aucun planning n\'existe')]
    public function laCollecteEstRefuseeSansPlanning(): void
    {
        if (422 !== $this->submissionStatus) {
            throw new RuntimeException(\sprintf('la collecte sans planning a répondu %d (422 attendu)', $this->submissionStatus));
        }
    }

    #[Then('une fois le planning des vacances créé, la campagne s\'ouvre')]
    public function uneFoisLePlanningCreeLaCampagneSOuvre(): void
    {
        $this->createHolidayPlanning();
        $deadline = date('Y-m-d', (int) strtotime($this->monday . ' -3 days'));
        $campaign = $this->apiPost('coach_wish_campaigns', [
            'calendarEntryId' => $this->entryId,
            'deadline' => $deadline,
            'weeks' => [$this->monday],
            'teamIds' => [$this->teamId],
        ], $this->token);
        if (201 !== $campaign['status']) {
            throw new RuntimeException(\sprintf('la collecte APRÈS planning a répondu %d (201 attendu)', $campaign['status']));
        }
        $this->campaignId = $this->idOf($campaign, 'campagne');
    }

    /**
     * « Adapter » la période (ADR-0002) : POST schedule_plans crée le planning de vacances. La
     * période n'étant pas découpée, c'est un plan de BLOC ancré au lundi de la période.
     */
    private function createHolidayPlanning(): void
    {
        $plan = $this->apiPost('schedule_plans', ['calendarEntryId' => $this->entryId], $this->token);
        if (!\in_array($plan['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('la création du planning de vacances a répondu %d (201 attendu)', $plan['status']));
        }
        $planId = $plan['json']['id'] ?? null;
        $this->holidayPlanId = \is_string($planId) ? $planId : '';
    }

    /**
     * @param list<string> $teamIds
     */
    private function openCampaignAndSendLinks(array $teamIds): void
    {
        // P2-63 PR 4 (Q8) — la collecte n'existe qu'après la naissance du planning : on crée
        // d'abord le planning de vacances, sinon la garde dérivée refuse la campagne (422).
        $this->createHolidayPlanning();
        $deadline = date('Y-m-d', (int) strtotime($this->monday . ' -3 days'));
        $campaign = $this->apiPost('coach_wish_campaigns', [
            'calendarEntryId' => $this->entryId,
            'deadline' => $deadline,
            'weeks' => [$this->monday],
            'teamIds' => $teamIds,
        ], $this->token);
        $this->campaignId = $this->idOf($campaign, 'campagne');

        // L'équipe du club de démonstration a déjà son principal : le gestionnaire désigne
        // l'entraîneur du scénario comme destinataire (un seul destinataire par équipe).
        $chosen = $this->apiPost(\sprintf('coach_wish_campaigns/%s/recipient', $this->campaignId), ['teamId' => $this->teamId, 'coachId' => $this->coachId], $this->token);
        if (200 !== $chosen['status']) {
            throw new RuntimeException(\sprintf('le choix du destinataire a répondu %d (200 attendu)', $chosen['status']));
        }
        $campaign = ['status' => $chosen['status'], 'json' => $this->asArray($chosen['json']['campaign'] ?? [])];

        foreach ($this->asArray($campaign['json']['coaches'] ?? []) as $entry) {
            if (\is_array($entry) && ($entry['coachId'] ?? null) === $this->coachId) {
                $token = $entry['token'] ?? null;
                if (\is_string($token) && '' !== $token) {
                    $this->wishToken = $token;
                }

                break;
            }
        }
        if ('' === $this->wishToken) {
            throw new RuntimeException('aucun jeton forgé pour l\'entraîneur sollicité');
        }

        $links = $this->apiPost(\sprintf('coach_wish_campaigns/%s/send-links', $this->campaignId), [], $this->token);
        $sent = $links['json']['sent'] ?? null;
        $this->sent = \is_int($sent) ? $sent : (int) $sent;
    }

    /**
     * @param array{status: int, json: array<mixed>} $response
     */
    private function idOf(array $response, string $what): string
    {
        $id = $response['json']['id'] ?? null;
        if (!\is_string($id) || '' === $id) {
            throw new RuntimeException(\sprintf('création %s sans identifiant en retour (HTTP %d)', $what, $response['status']));
        }

        return $id;
    }

    /**
     * @param mixed $value
     *
     * @return array<mixed>
     */
    private function asArray($value): array
    {
        return \is_array($value) ? $value : [];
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

    /**
     * Le vœu de l'équipe de l'entraîneur, tel que le gestionnaire le lit (`GET /api/coach_wishes`).
     *
     * @return array<mixed>
     */
    private function submittedWish(): array
    {
        $wishes = $this->apiGet(\sprintf('coach_wishes?calendarEntryId=%s', $this->entryId), $this->token);
        foreach ($this->members($wishes['json']) as $wish) {
            if (($wish['teamId'] ?? null) === $this->teamId) {
                return $wish;
            }
        }

        throw new RuntimeException('le vœu soumis est introuvable côté gestionnaire');
    }
}
