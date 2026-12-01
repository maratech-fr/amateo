<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * « Garder ses créneaux de saison » garde les créneaux du jour de la demande (chantier « bulle », PR 3b, ligne 33 du
 * plan, décision du fondateur du 2026-11-28), sur le PETIT CLUB jetable ({@see SmallClubFixtureTrait}).
 *
 * Décor par les gestes réels : les U15M1 ont deux créneaux réservés dans le planning de saison, mardi et mercredi à
 * 18:00 au Gymnase Nord (la réservation gagne : la génération les y place), le planning est validé ; des vacances de
 * février naissent ; le coach des U15M1 (Alex) répond à la collecte par le lien public en demandant à garder ses
 * créneaux, le gestionnaire transfère la doléance. Puis le planning de saison passe le mardi au jeudi (la réservation du
 * mardi part, une réservation du jeudi naît), régénéré et validé. La génération des vacances place les U15M1 le mardi :
 * la règle a retenu les créneaux du jour du transfert ; transférée de nouveau, elle retient ceux du nouveau jour, le
 * jeudi. Le verdict se lit sur les séances de la version des vacances : une séance des U15M1 au Gymnase Nord, ce jour-là,
 * à 18:00.
 */
final class KeepSeasonSlotsContext extends BaseContext
{
    use SmallClubFixtureTrait;

    private const array DAYS = ['lundi' => 1, 'mardi' => 2, 'mercredi' => 3, 'jeudi' => 4];

    private string $holidayEntryId = '';

    private string $holidayPlanId = '';

    private string $monday = '';

    private string $wishId = '';

    private string $tuesdayReservationId = '';

    private string $holidayVersionId = '';

    #[Given('/^les U15 le mardi à 18:00 dans le planning de saison en vigueur, et des vacances de février$/u')]
    public function lesU15LeMardiEtDesVacances(): void
    {
        $this->buildSmallClub();
        $this->tuesdayReservationId = $this->reserveU15At(self::DAYS['mardi']);
        $this->reserveU15At(self::DAYS['mercredi']);
        $socle = $this->generateAndValidateSmallClubSocle();
        if (!$this->u15HasSessionAt($socle, self::DAYS['mardi'])) {
            throw new RuntimeException('décor : le planning de saison en vigueur devrait placer les U15M1 le mardi à 18:00 au Gymnase Nord');
        }

        $this->monday = $this->smallClubFutureMonday(35, 5);
        $entry = $this->apiPost('calendar_entries', [
            'kind' => 'period', 'periodType' => 'holiday', 'title' => 'Vacances de février (garder ses créneaux)',
            'startDate' => $this->monday, 'endDate' => date('Y-m-d', (int) strtotime($this->monday . ' +4 days')),
        ], $this->smallClubToken);
        $this->holidayEntryId = $this->smallClubStringField($entry['json'], 'id');
        $this->holidayPlanId = $this->openSmallClubPeriodPlan($this->holidayEntryId);
    }

    /** La collecte des vacances, la réponse du coach par le lien public (aucun Bearer), le transfert par le gestionnaire. */
    #[Given('la doléance de leur coach, qui demande à garder ses créneaux, transférée au planning des vacances')]
    public function laDoleanceTransferee(): void
    {
        $teamId = $this->smallClubTeamIds['U15M1'];
        $coachId = $this->smallClubCoachIds['Alex'];
        $campaign = $this->apiPost('coach_wish_campaigns', [
            'calendarEntryId' => $this->holidayEntryId,
            'deadline' => date('Y-m-d', (int) strtotime($this->monday . ' -3 days')),
            'weeks' => [$this->monday],
            'teamIds' => [$teamId],
        ], $this->smallClubToken);
        $campaignId = $this->smallClubStringField($campaign['json'], 'id');
        $chosen = $this->apiPost(\sprintf('coach_wish_campaigns/%s/recipient', $campaignId), ['teamId' => $teamId, 'coachId' => $coachId], $this->smallClubToken);
        if (200 !== $chosen['status']) {
            throw new RuntimeException(\sprintf('le choix du destinataire a répondu %d (200 attendu)', $chosen['status']));
        }
        $wishToken = '';
        $coaches = $chosen['json']['campaign']['coaches'] ?? [];
        foreach (\is_array($coaches) ? $coaches : [] as $coach) {
            if (\is_array($coach) && $coachId === ($coach['coachId'] ?? null) && \is_string($coach['token'] ?? null)) {
                $wishToken = $coach['token'];
            }
        }
        if ('' === $wishToken) {
            throw new RuntimeException('aucun jeton forgé pour le coach des U15M1');
        }
        $submitted = $this->publicPost(\sprintf('coach-wishes/public/%s', $wishToken), [
            'submissions' => [['teamId' => $teamId, 'weekStart' => $this->monday, 'slotsWanted' => 2, 'keepSeasonSlots' => true]],
        ]);
        if (200 !== $submitted['status']) {
            throw new RuntimeException(\sprintf('la réponse du coach par le lien public a répondu %d (200 attendu)', $submitted['status']));
        }
        $wishes = $this->apiGet(\sprintf('coach_wishes?calendarEntryId=%s', $this->holidayEntryId), $this->smallClubToken);
        foreach (\is_array($wishes['json']['member'] ?? null) ? $wishes['json']['member'] : [] as $wish) {
            if (\is_array($wish) && $teamId === ($wish['teamId'] ?? null) && \is_string($wish['id'] ?? null)) {
                $this->wishId = $wish['id'];
            }
        }
        if ('' === $this->wishId) {
            throw new RuntimeException('la doléance du coach des U15M1 ne remonte pas côté gestionnaire');
        }
        $this->transferTheWish();
    }

    #[When('/^le planning de saison passe les U15 au jeudi à 18:00 et que je le valide$/u')]
    public function leSoclePasseLesU15AuJeudi(): void
    {
        $deleted = $this->apiDelete(\sprintf('reservations/%s', $this->tuesdayReservationId), $this->smallClubToken);
        if (204 !== $deleted['status']) {
            throw new RuntimeException(\sprintf('retirer la réservation du mardi a répondu %d (204 attendu)', $deleted['status']));
        }
        $this->reserveU15At(self::DAYS['jeudi']);
        $socle = $this->generateAndValidateSmallClubSocle();
        if (!$this->u15HasSessionAt($socle, self::DAYS['jeudi']) || $this->u15HasSessionAt($socle, self::DAYS['mardi'])) {
            throw new RuntimeException('décor : le planning de saison validé devrait placer les U15M1 le jeudi à 18:00, plus le mardi');
        }
    }

    #[When('/^(?:que )?(?P<geste>je génère les vacances|je transfère de nouveau la doléance puis je génère)$/u')]
    public function queJeGenere(string $geste): void
    {
        if ('je génère les vacances' !== $geste) {
            $this->transferTheWish();
        }
        $version = $this->generateSmallClubPeriodVersion($this->holidayPlanId);
        if ('COMPLETED' !== $version['status']) {
            throw new RuntimeException(\sprintf('la génération des vacances de février n\'a pas abouti (statut « %s »)', $version['status']));
        }
        $this->holidayVersionId = $version['id'];
    }

    #[Then('/^la génération des vacances de février place les U15 le (?P<jour>mardi|jeudi) à 18:00$/u')]
    public function laGenerationPlaceLesU15(string $jour): void
    {
        $sessions = $this->dbalScalar(
            \sprintf(
                'SELECT COALESCE(string_agg(day_of_week || \' \' || to_char(start_time, \'HH24:MI\') || \' \' || COALESCE(v.name, \'?\'), \', \' ORDER BY day_of_week, start_time), \'aucune\') AS behatval'
                . ' FROM schedule_slot_template s LEFT JOIN venue v ON v.id = s.venue_id WHERE s.schedule_id=\'%s\' AND s.team_id=\'%s\'',
                $this->holidayVersionId,
                $this->smallClubTeamIds['U15M1'],
            ),
            admin: true,
        );
        if (!$this->u15HasSessionAt($this->holidayVersionId, self::DAYS[$jour])) {
            throw new RuntimeException(\sprintf('la génération des vacances devrait placer les U15M1 le %s à 18:00 au Gymnase Nord ; séances des U15M1 : %s', $jour, $sessions));
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        $this->teardownSmallClub();
    }

    private function transferTheWish(): void
    {
        $transferred = $this->apiPost('coach-wishes/transfer', ['wishIds' => [$this->wishId]], $this->smallClubToken);
        if (200 !== $transferred['status'] || (int) ($transferred['json']['converted'] ?? 0) < 1) {
            throw new RuntimeException(\sprintf('le transfert de la doléance a répondu %d (200 et une doléance convertie attendus) — corps : %s', $transferred['status'], json_encode($transferred['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Une réservation des U15M1 dans le planning de saison, à 18:00 au Gymnase Nord, ce jour-là ; rend son identifiant. */
    private function reserveU15At(int $day): string
    {
        $reservation = $this->apiPost('reservations', [
            'teamId' => $this->smallClubTeamIds['U15M1'], 'venueId' => $this->smallClubVenueIds['Gymnase Nord'],
            'dayOfWeek' => $day, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
        ], $this->smallClubToken);
        if (!\in_array($reservation['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('la réservation des U15M1 a été refusée (HTTP %d) — %s', $reservation['status'], json_encode($reservation['json'], \JSON_UNESCAPED_UNICODE)));
        }

        return $this->smallClubStringField($reservation['json'], 'id');
    }

    private function u15HasSessionAt(string $scheduleId, int $day): bool
    {
        return '0' !== $this->dbalScalar(
            \sprintf(
                'SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\' AND venue_id=\'%s\' AND day_of_week=%d AND start_time=\'18:00:00\'',
                $scheduleId,
                $this->smallClubTeamIds['U15M1'],
                $this->smallClubVenueIds['Gymnase Nord'],
                $day,
            ),
            admin: true,
        );
    }
}
