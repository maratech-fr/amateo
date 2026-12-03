<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use App\Plans\LoadFeasibility;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * « Valider ces modifications », sans régénérer (lot conception 5, PR 6), sur la stack qui tourne, moteur réel.
 *
 * Prouve : le geste fait valoir sur le planning en vigueur un changement fait hors du planning (le coach principal),
 * sans déplacer aucune séance ni faire naître de version ; les séances que tenait l'ancien coach principal sont tenues
 * par le nouveau, que les conflits de personne du planning en vigueur comptent ; le froid changé ne supprime aucun
 * planning de période, et l'annonce n'en nomme aucun (ADR-0008) ; rien n'attend plus ; « Retravailler » juste après donne une copie de
 * travail à jour. Avant confirmation, le contrôle d'incohérences dit ce que le changement casse sur le planning en
 * vigueur (règle cassée, séances manquantes) et laisse valider ; l'annonce nomme le coach qui tiendra les séances d'une
 * équipe dont le coach principal change, ou dit que plus personne ne les tient. Une version de travail supprimée rend
 * la main à la précédente (le planning en vigueur, ou la version née de « Retravailler ») ; tant qu'une version de
 * travail est ouverte, « Ne pas retravailler » est refusé ; valider une version de travail non régénérée prend la
 * modification qui attend : la copie née de « Retravailler » la porte déjà, sa fenêtre n'annonce aucun changement de
 * coach, aucune séance ne bouge. Lot 12 : « Ne pas retravailler » vaut pour un planning de période validé (marque
 * éteinte, séances alignées, deux fois de suite) ; « Retravailler » sans le geste donne une copie alignée où
 * « Régénérer » reste offert.
 *
 * Décor : `SmallClubFixtureTrait` (11 équipes, 3 gymnases, palier 60 s), plus un coach, Eden, principal des U13F1, et
 * deux réservations au même moment, lundi 18:00 : U13M1 au Gymnase Centre, U13F1 au Gymnase Nord. Le socle est généré
 * et validé ; confier les U13M1 à Eden la met à deux endroits à la fois. Purge canonique en fin de scénario.
 *
 * Les cas nombreux du contrôle (table des séances touchées, découpage par 50, refus et délai du moteur) :
 * `Integration/Plans/InForceCoherenceTest` ; ce que le geste écrit, colonne par colonne :
 * `Security/LoadedVersionIsTheOnlyEditableTest`. Le planning de saison en vigueur ne se recharge pas pour annuler la
 * modification qui attend (409 `load_blocked`, rien d'écrit), et valider la version de travail éteint sa marque « à
 * revoir ». Ce que la validation d'une version de travail écrit, et le
 * refus de « Ne pas retravailler », au niveau du dessous : `Security/StructureDecidesPlanningFollowsTest` (6) et (7),
 * `Api/ApplyPendingChangesGuardsTest`.
 */
final class PendingChangesApplyContext extends BaseContext
{
    use SmallClubFixtureTrait;

    private string $planId = '';

    private string $inForceId = '';

    private string $futureEntryId = '';

    /** Le coach qui tenait les U13M1 dans le planning en vigueur (Camille), et celui qui les reprend. */
    private string $formerCoachId = '';

    private string $successorCoachId = '';

    /** @var array<mixed> la dernière annonce lue (`GET /api/schedule_plans/{id}/pending-impact`) */
    private array $impact = [];

    /** Les séances du planning en vigueur avant le geste : `id|équipe|gymnase|jour|heure|durée|verrou`, triées. */
    private string $sessionsBefore = '';

    private string $versionsBefore = '';

    private string $workCopyId = '';

    /** Les places des séances du planning en vigueur, sans identifiant ni coach, relevées avant de valider la version de travail. */
    private string $placesBefore = '';

    /** Lot 12 : le planning de période à venir, sa version en vigueur, sa copie de travail et ses places relevées avant le geste. */
    private string $futurePlanId = '';

    private string $periodInForceId = '';

    private string $periodWorkCopyId = '';

    private string $periodPlacesBefore = '';

    /** Le coach libre qui reprend les U13M1 d'Eden, au second changement. */
    private string $freeCoachId = '';

    /** @var array{status: int, json: array<mixed>} la réponse à « Charger » la version en vigueur du planning de saison */
    private array $reloadInForce = ['status' => 0, 'json' => []];

    #[Given('un petit club dont le planning de saison est en vigueur, Eden coach principal des U13F1')]
    public function unPetitClubAvecEden(): void
    {
        $this->buildSmallClub();
        $eden = $this->apiPost('coaches', ['firstName' => 'Eden'], $this->smallClubToken);
        if (!\in_array($eden['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création du coach Eden refusée (HTTP %d)', $eden['status']));
        }
        $this->smallClubCoachIds['Eden'] = $this->smallClubStringField($eden['json'], 'id');
        $this->assignSmallClubCoach('Eden', 'U13F1');
        foreach ([['U13M1', 'Gymnase Centre'], ['U13F1', 'Gymnase Nord']] as [$team, $venue]) {
            $reserved = $this->apiPost('reservations', [
                'teamId' => $this->smallClubTeamIds[$team], 'venueId' => $this->smallClubVenueIds[$venue],
                'dayOfWeek' => 1, 'startTime' => '18:00', 'durationMinutes' => 90, 'schedulePlanId' => $this->seasonPlanIdFor($this->smallClubToken),
            ], $this->smallClubToken);
            if (!\in_array($reserved['status'], [200, 201], true)) {
                throw new RuntimeException(\sprintf('réservation de %s refusée (HTTP %d) — %s', $team, $reserved['status'], json_encode($reserved['json'], \JSON_UNESCAPED_UNICODE)));
            }
        }
        $this->inForceId = $this->generateAndValidateSmallClubSocle();
        $this->planId = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE club_id=\'%s\' AND type=\'SEASON\' LIMIT 1', $this->smallClubId), admin: true);
        $pending = $this->apiGet(\sprintf('schedule_plans/%s/pending-changes', $this->planId), $this->smallClubToken)['json'];
        if (false !== ($pending['pending'] ?? null) || false !== ($pending['hasWorkVersion'] ?? null) || [] !== ($pending['changes'] ?? null) || !\array_key_exists('review', $pending) || null !== $pending['review']) {
            throw new RuntimeException(\sprintf('témoin : rien ne devrait attendre la validation avant la modification ; lu : %s', json_encode($pending, \JSON_UNESCAPED_UNICODE)));
        }

        foreach (['U13M1', 'U13F1'] as $team) {
            $atMonday = $this->dbalScalar(
                \sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\' AND day_of_week=1 AND start_time=\'18:00\'', $this->inForceId, $this->smallClubTeamIds[$team]),
                admin: true,
            );
            if ('1' !== $atMonday) {
                throw new RuntimeException(\sprintf('témoin : la séance réservée des %s devrait être au planning en vigueur, lundi 18:00', $team));
            }
        }
    }

    /**
     * Lot 12 (ligne 10 et §7 bis du plan) : la période à venir reçoit une version, transcrite du planning de saison
     * (aucun solve), puis validée — c'est le planning en vigueur de la période, où Camille tient encore les séances
     * des U13M1. Seule une période générée se marque : cette version la rend marquable.
     */
    #[Given('un planning de période à venir, avec sa version validée')]
    public function unPlanningDePeriodeAVenirAvecSaVersionValidee(): void
    {
        $start = $this->smallClubFutureMonday(105);
        $this->futureEntryId = $this->createSmallClubClosureEntry($start, date('Y-m-d', (int) strtotime($start . ' +4 days')), 'Fermeture à venir (valider ces modifications)');
        $this->futurePlanId = $this->openSmallClubPeriodPlan($this->futureEntryId);
        $this->periodInForceId = $this->transcribeSmallClubSocleToPlan($this->futurePlanId);
        $this->validateSmallClubSchedule($this->periodInForceId);
        $pointer = $this->dbalScalar(\sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE id=\'%s\'', $this->futurePlanId), admin: true);
        if ($pointer !== $this->periodInForceId) {
            throw new RuntimeException('témoin : la version transcrite devrait être le planning en vigueur de la période à venir');
        }
        $holders = $this->holdersOfU13m1($this->periodInForceId);
        if ($holders !== $this->smallClubCoachIds['Camille']) {
            throw new RuntimeException(\sprintf('témoin : Camille devrait tenir les séances des U13M1 de la période à venir ; lu : %s', $holders));
        }
    }

    /** Lot 12, PR 2 (ligne 7 du plan) : le coach principal changé marque, dès l'écriture, le planning de saison et la période générée où l'équipe est cochée. */
    #[Then('le planning de saison et le planning de période à venir sont à revoir')]
    public function lesDeuxPlanningsSontARevoir(): void
    {
        foreach (['planning de saison' => $this->planId, 'planning de période à venir' => $this->futurePlanId] as $label => $planId) {
            $plan = $this->apiGet(\sprintf('schedule_plans/%s', $planId), $this->smallClubToken);
            if (true !== ($plan['json']['structureChanged'] ?? null)) {
                throw new RuntimeException(\sprintf('le %s devrait être « à revoir » dès le changement de coach (HTTP %d, structureChanged = %s)', $label, $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
            }
        }
    }

    #[Given('/^(?P<modification>le coach principal des U13M1 confié à Eden|le coach principal des U13M1 confié à un coach libre|le coach principal des U13M1 retiré|les U13M1 passés à 3 séances), sans valider$/u')]
    public function uneModificationSansValider(string $modification): void
    {
        if ('les U13M1 passés à 3 séances' === $modification) {
            $this->writeU13m1SessionsPerWeek(3);

            return;
        }

        if ('le coach principal des U13M1 retiré' === $modification) {
            $this->successorCoachId = '';
        } elseif ('le coach principal des U13M1 confié à Eden' === $modification) {
            $this->successorCoachId = $this->smallClubCoachIds['Eden'];
        } else {
            $free = $this->apiPost('coaches', ['firstName' => 'Fred'], $this->smallClubToken);
            if (!\in_array($free['status'], [200, 201], true)) {
                throw new RuntimeException(\sprintf('création du coach libre refusée (HTTP %d)', $free['status']));
            }
            $this->successorCoachId = $this->smallClubStringField($free['json'], 'id');
        }
        $this->formerCoachId = $this->smallClubCoachIds['Camille'];
        $link = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM team_coach WHERE team_id=\'%s\' AND coach_id=\'%s\' AND role=\'MAIN\'', $this->smallClubTeamIds['U13M1'], $this->formerCoachId),
            admin: true,
        );
        if ('' === $link) {
            throw new RuntimeException('témoin : Camille devrait être le coach principal des U13M1');
        }
        $removed = $this->apiDelete(\sprintf('team_coaches/%s', $link), $this->smallClubToken);
        if (204 !== $removed['status']) {
            throw new RuntimeException(\sprintf('retirer le coach principal des U13M1 a répondu %d (204 attendu)', $removed['status']));
        }
        if ('' === $this->successorCoachId) {
            return;
        }
        $posted = $this->apiPost('team_coaches', ['teamId' => $this->smallClubTeamIds['U13M1'], 'coachId' => $this->successorCoachId, 'role' => 'MAIN'], $this->smallClubToken);
        if (!\in_array($posted['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('confier les U13M1 au nouveau coach principal a répondu %d', $posted['status']));
        }
        if ($this->placedConflictsName($this->successorCoachId)) {
            throw new RuntimeException('témoin : sans validation, les conflits du planning en vigueur ne comptent pas encore le nouveau coach des U13M1');
        }
    }

    #[When('je demande ce que change « Valider ces modifications »')]
    public function jeDemandeCeQueChangeValiderCesModifications(): void
    {
        $impact = $this->apiGet(\sprintf('schedule_plans/%s/pending-impact', $this->planId), $this->smallClubToken);
        if (200 !== $impact['status'] || !\is_string($impact['json']['changesToken'] ?? null)) {
            throw new RuntimeException(\sprintf('l\'annonce de « Valider ces modifications » a répondu %d, sans jeton de liste ? corps : %s', $impact['status'], mb_substr((string) json_encode($impact['json'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 400)));
        }
        $this->impact = $impact['json'];
    }

    /** Le coach principal changé est du froid, et pourtant l'annonce ne porte plus aucune liste de plannings de période (ADR-0008). */
    #[Then('l\'annonce ne nomme aucun planning de période')]
    public function lAnnonceNeNommeAucunPlanningDePeriode(): void
    {
        foreach (['destroyedPeriodPlans', 'keptPeriodPlans', 'keptWishes'] as $retired) {
            if (\array_key_exists($retired, $this->impact)) {
                throw new RuntimeException(\sprintf('l\'annonce ne nomme plus aucun planning de période : « %s » servi (%s)', $retired, json_encode($this->impact[$retired], \JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    #[When('je valide ces modifications')]
    public function jeValideCesModifications(): void
    {
        $this->sessionsBefore = $this->inForceSessions();
        $this->versionsBefore = $this->versionCount();
        $this->confirmApply();
    }

    #[Then('les séances du planning en vigueur sont à la même place, et aucune version n\'est née')]
    public function lesSeancesSontALaMemePlace(): void
    {
        if ($this->sessionsBefore !== $this->inForceSessions()) {
            throw new RuntimeException('valider ces modifications ne déplace, n\'ajoute, ne retire ni ne verrouille aucune séance du planning en vigueur');
        }
        if ($this->versionsBefore !== $this->versionCount()) {
            throw new RuntimeException(\sprintf('aucune version ne naît du geste : %s avant, %s après', $this->versionsBefore, $this->versionCount()));
        }
        $pointer = $this->dbalScalar(\sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE id=\'%s\'', $this->planId), admin: true);
        if ($pointer !== $this->inForceId) {
            throw new RuntimeException('le planning en vigueur reste la même version');
        }
    }

    #[Then('les séances des U13M1 sont tenues par Eden, que les conflits du planning en vigueur comptent')]
    public function lesSeancesDesU13m1SontTenuesParEden(): void
    {
        $holders = $this->dbalScalar(
            \sprintf('SELECT string_agg(DISTINCT COALESCE(coach_id::text, \'aucun\'), \',\') AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'', $this->inForceId, $this->smallClubTeamIds['U13M1']),
            admin: true,
        );
        if ($holders !== $this->successorCoachId) {
            throw new RuntimeException(\sprintf('les séances des U13M1 que tenait Camille devraient nommer Eden ; lu : %s', $holders));
        }
        if (!$this->placedConflictsName($this->successorCoachId)) {
            throw new RuntimeException('Eden tient les U13M1 et les U13F1 lundi à 18:00 dans deux gymnases : les conflits du planning en vigueur devraient la compter');
        }
    }

    #[Then('le planning de période à venir subsiste')]
    public function lePlanningDePeriodeAVenirSubsiste(): void
    {
        $count = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule_plan WHERE calendar_entry_id=\'%s\'', $this->futureEntryId), admin: true);
        if ('1' !== $count) {
            throw new RuntimeException(\sprintf('valider ces modifications ne supprime aucun planning de période : %s plan(s) trouvé(s) pour la période à venir, 1 attendu', $count));
        }
    }

    /**
     * Lot 12, PR 2 (§7 bis) : « Valider ces modifications » sur le planning de saison éteint sa marque ; la période à venir,
     * marquée dès l'écriture, l'est encore : elle attend son propre geste.
     */
    #[Then('le planning de période à venir, où jouent les U13M1, est encore à revoir, pas le planning de saison')]
    public function lePlanningDePeriodeAVenirEstARevoir(): void
    {
        $futurePlanId = $this->dbalScalar(\sprintf('SELECT id AS behatval FROM schedule_plan WHERE calendar_entry_id=\'%s\'', $this->futureEntryId), admin: true);
        $plays = $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM plan_team WHERE schedule_plan_id=\'%s\' AND team_id=\'%s\' AND participates', $futurePlanId, $this->smallClubTeamIds['U13M1']), admin: true);
        if ('1' !== $plays) {
            throw new RuntimeException('témoin : les U13M1 devraient être cochés dans le planning de période à venir');
        }
        foreach ([$futurePlanId => true, $this->planId => false] as $planId => $expected) {
            $plan = $this->apiGet(\sprintf('schedule_plans/%s', $planId), $this->smallClubToken);
            if ($expected !== ($plan['json']['structureChanged'] ?? null)) {
                throw new RuntimeException(\sprintf('le %s devrait %s « à revoir » (HTTP %d, structureChanged = %s)', $expected ? 'planning de période à venir' : 'planning de saison', $expected ? 'être' : 'ne pas être', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
            }
        }
    }

    #[Then('rien n\'attend plus la validation')]
    public function rienNAttendPlusLaValidation(): void
    {
        $pending = $this->apiGet(\sprintf('schedule_plans/%s/pending-changes', $this->planId), $this->smallClubToken);
        if (200 !== $pending['status'] || false !== ($pending['json']['pending'] ?? null) || !\array_key_exists('review', $pending['json']) || null !== $pending['json']['review']) {
            throw new RuntimeException(\sprintf('après le geste, rien ne devrait attendre la validation (ni copie, ni marque) ; lu : %s', json_encode($pending['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Lot 12 (ligne 12 du plan) : valider la version de travail éteint aussi la marque « à revoir » du planning de saison. */
    #[Then('rien n\'attend plus la validation, et le planning de saison n\'est plus à revoir')]
    public function rienNAttendPlusEtLeSocleNEstPlusARevoir(): void
    {
        $this->rienNAttendPlusLaValidation();
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->planId), $this->smallClubToken);
        if (false !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('le planning de saison ne devrait plus être « à revoir » (HTTP %d, structureChanged = %s)', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    #[When('je tente de recharger le planning en vigueur')]
    public function jeTenteDeRechargerLePlanningEnVigueur(): void
    {
        $this->reloadInForce = $this->apiPost(\sprintf('schedules/%s/load', $this->inForceId), [], $this->smallClubToken);
    }

    /**
     * La structure décide, le planning suit : « Charger » la version en vigueur du planning de saison n'annule pas la
     * modification (409 `load_blocked`, motif de `LoadFeasibility`) ; le refus n'écrit rien, le coach principal reste
     * celui posé et la modification attend toujours, sans version de travail.
     */
    #[Then('c\'est refusé : le planning en vigueur ne se recharge pas, et la modification attend toujours')]
    public function cEstRefuseLePlanningEnVigueurNeSeRechargePas(): void
    {
        $refusal = $this->reloadInForce;
        if (409 !== $refusal['status'] || 'load_blocked' !== ($refusal['json']['code'] ?? null) || LoadFeasibility::IN_FORCE_SEASON_MESSAGE !== ($refusal['json']['error'] ?? null)) {
            throw new RuntimeException(\sprintf('recharger le planning en vigueur devrait être refusé (409 load_blocked, planning en vigueur) ; lu %d — corps : %s', $refusal['status'], json_encode($refusal['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $main = $this->dbalScalar(
            \sprintf('SELECT COALESCE(string_agg(coach_id::text, \',\'), \'\') AS behatval FROM team_coach WHERE team_id=\'%s\' AND role=\'MAIN\'', $this->smallClubTeamIds['U13M1']),
            admin: true,
        );
        if ($main !== $this->successorCoachId) {
            throw new RuntimeException(\sprintf('le refus ne doit rien écrire : le coach principal des U13M1 devrait rester « %s » ; lu : « %s »', $this->successorCoachId, $main));
        }
        $this->assertLoaded($this->inForceId, 'le planning en vigueur');
        $this->assertPending(hasWorkVersion: false);
    }

    #[When('je retravaille le planning de saison')]
    public function jeRetravailleLePlanningDeSaison(): void
    {
        $reworked = $this->apiPost(\sprintf('schedules/%s/rework', $this->inForceId), [], $this->smallClubToken);
        if (201 !== $reworked['status']) {
            throw new RuntimeException(\sprintf('retravailler a répondu %d (201 attendu) — corps : %s', $reworked['status'], json_encode($reworked['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->workCopyId = $this->smallClubStringField($reworked['json'], 'id');
    }

    #[Then('la copie de travail est à jour')]
    public function laCopieDeTravailEstAJour(): void
    {
        $version = $this->apiGet(\sprintf('schedules/%s', $this->workCopyId), $this->smallClubToken);
        $current = $this->apiGet(\sprintf('schedule_plans/%s/structure-hash', $this->planId), $this->smallClubToken);
        $snapshotHash = $version['json']['snapshotHash'] ?? null;
        $currentHash = $current['json']['currentStructureHash'] ?? null;
        if (!\is_string($snapshotHash) || $snapshotHash !== $currentHash) {
            throw new RuntimeException(\sprintf('retravailler juste après le geste donne une copie à jour (empreinte de la copie = celle du plan) ; lu : %s contre %s', json_encode($snapshotHash), json_encode($currentHash)));
        }
    }

    #[When('je retravaille le planning de période à venir')]
    public function jeRetravailleLePlanningDePeriodeAVenir(): void
    {
        $reworked = $this->apiPost(\sprintf('schedules/%s/rework', $this->periodInForceId), [], $this->smallClubToken);
        if (201 !== $reworked['status']) {
            throw new RuntimeException(\sprintf('retravailler le planning de période à venir a répondu %d (201 attendu) — corps : %s', $reworked['status'], json_encode($reworked['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->periodWorkCopyId = $this->smallClubStringField($reworked['json'], 'id');
    }

    /**
     * Lot 12, lignes 11 et 11 bis du plan : « Retravailler » alors que la structure a changé sans le geste « Ne pas
     * retravailler » fait naître une copie qui tient déjà les séances de l'ancien coach principal par le nouveau
     * (`SessionCoaches::align`), et « Régénérer » y reste offert : son empreinte n'est pas celle du plan (l'écran compare
     * les deux, `usePlanningData.ts`). Le cas inverse (geste puis « Retravailler » : copie à jour) est l'étape « la copie de
     * travail est à jour ».
     */
    #[Then('/^la copie de travail (?P<planning>du planning de saison|du planning de période à venir) tient les séances des U13M1 par (?P<coach>Eden|le coach libre), et « Régénérer » y est actif$/u')]
    public function laCopieDeTravailTientLesSeancesParLeNouveauCoach(string $planning, string $coach): void
    {
        [$copyId, $planId] = 'du planning de saison' === $planning ? [$this->workCopyId, $this->planId] : [$this->periodWorkCopyId, $this->futurePlanId];
        $expected = 'Eden' === $coach ? $this->smallClubCoachIds['Eden'] : $this->freeCoachId;
        $holders = $this->holdersOfU13m1($copyId);
        if ($holders !== $expected) {
            throw new RuntimeException(\sprintf('la copie de travail %s devrait tenir les séances des U13M1 par %s ; lu : %s', $planning, $coach, $holders));
        }
        $snapshotHash = $this->apiGet(\sprintf('schedules/%s', $copyId), $this->smallClubToken)['json']['snapshotHash'] ?? null;
        $currentHash = $this->apiGet(\sprintf('schedule_plans/%s/structure-hash', $planId), $this->smallClubToken)['json']['currentStructureHash'] ?? null;
        if (!\is_string($snapshotHash) || !\is_string($currentHash) || $snapshotHash === $currentHash) {
            throw new RuntimeException(\sprintf('« Régénérer » devrait rester offert sur la copie %s : son empreinte diffère de celle du plan ; lu : %s contre %s', $planning, json_encode($snapshotHash), json_encode($currentHash)));
        }
    }

    #[When('je supprime la copie de travail du planning de période à venir')]
    public function jeSupprimeLaCopieDeTravailDeLaPeriode(): void
    {
        $this->deleteVersion($this->periodWorkCopyId, 'la copie de travail du planning de période à venir');
    }

    /** Lot 12, ligne 10 du plan : « Ne pas retravailler le planning » sur un planning de période validé, l'annonce lue puis confirmée. */
    #[When('je ne retravaille pas le planning de période à venir')]
    public function jeNeRetravaillePasLePlanningDePeriodeAVenir(): void
    {
        $this->periodPlacesBefore = $this->sessionPlaces($this->periodInForceId);
        $impact = $this->apiGet(\sprintf('schedule_plans/%s/pending-impact', $this->futurePlanId), $this->smallClubToken);
        if (200 !== $impact['status'] || !\is_string($impact['json']['changesToken'] ?? null)) {
            throw new RuntimeException(\sprintf('l\'annonce de « Ne pas retravailler » sur la période a répondu %d, sans jeton de liste ? corps : %s', $impact['status'], mb_substr((string) json_encode($impact['json'], \JSON_UNESCAPED_UNICODE), 0, 400)));
        }
        $applied = $this->apiPost(\sprintf('schedule_plans/%s/apply-pending-changes', $this->futurePlanId), ['confirmChanges' => $impact['json']['changesToken']], $this->smallClubToken);
        if (200 !== $applied['status'] || ($applied['json']['id'] ?? null) !== $this->periodInForceId) {
            throw new RuntimeException(\sprintf('« Ne pas retravailler » sur la période a répondu %d (200 et sa version en vigueur attendus) — corps : %s', $applied['status'], mb_substr((string) json_encode($applied['json'], \JSON_UNESCAPED_UNICODE), 0, 400)));
        }
    }

    /**
     * Lot 12, ligne 10 du plan : le geste confie au nouveau coach principal les séances que tenait l'ancien, sans
     * déplacer ni déverrouiller aucune séance (la transcription les a verrouillées), et éteint « à revoir » ; un second
     * changement de coach, après un premier geste, se fait valoir de même.
     */
    #[Then('/^les séances du planning de période à venir sont à la même place, celles des U13M1 tenues par (?P<coach>Eden|le coach libre), et il n\'est plus à revoir$/u')]
    public function lesSeancesDeLaPeriodeSontTenuesParLeNouveauCoach(string $coach): void
    {
        if ($this->periodPlacesBefore !== $this->sessionPlaces($this->periodInForceId)) {
            throw new RuntimeException('« Ne pas retravailler » ne déplace, n\'ajoute, ne retire ni ne déverrouille aucune séance de la période');
        }
        $expected = 'Eden' === $coach ? $this->smallClubCoachIds['Eden'] : $this->freeCoachId;
        $holders = $this->holdersOfU13m1($this->periodInForceId);
        if ($holders !== $expected) {
            throw new RuntimeException(\sprintf('les séances des U13M1 de la période devraient être tenues par %s ; lu : %s', $coach, $holders));
        }
        $plan = $this->apiGet(\sprintf('schedule_plans/%s', $this->futurePlanId), $this->smallClubToken);
        if (false !== ($plan['json']['structureChanged'] ?? null)) {
            throw new RuntimeException(\sprintf('après le geste, la période ne devrait plus être « à revoir » (HTTP %d, structureChanged = %s)', $plan['status'], json_encode($plan['json']['structureChanged'] ?? null)));
        }
    }

    #[When('le coach principal des U13M1 passe d\'Eden à un coach libre')]
    public function leCoachPrincipalDesU13m1PasseDEdenAUnCoachLibre(): void
    {
        $link = $this->dbalScalar(
            \sprintf('SELECT id AS behatval FROM team_coach WHERE team_id=\'%s\' AND coach_id=\'%s\' AND role=\'MAIN\'', $this->smallClubTeamIds['U13M1'], $this->smallClubCoachIds['Eden']),
            admin: true,
        );
        if ('' === $link) {
            throw new RuntimeException('témoin : Eden devrait être le coach principal des U13M1');
        }
        $removed = $this->apiDelete(\sprintf('team_coaches/%s', $link), $this->smallClubToken);
        if (204 !== $removed['status']) {
            throw new RuntimeException(\sprintf('retirer Eden des U13M1 a répondu %d (204 attendu)', $removed['status']));
        }
        $free = $this->apiPost('coaches', ['firstName' => 'Gaby'], $this->smallClubToken);
        if (!\in_array($free['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('création du coach libre refusée (HTTP %d)', $free['status']));
        }
        $this->freeCoachId = $this->smallClubStringField($free['json'], 'id');
        $posted = $this->apiPost('team_coaches', ['teamId' => $this->smallClubTeamIds['U13M1'], 'coachId' => $this->freeCoachId, 'role' => 'MAIN'], $this->smallClubToken);
        if (!\in_array($posted['status'], [200, 201], true)) {
            throw new RuntimeException(\sprintf('confier les U13M1 au coach libre a répondu %d', $posted['status']));
        }
    }

    #[When('je supprime la version de travail')]
    public function jeSupprimeLaVersionDeTravail(): void
    {
        $this->deleteVersion($this->workCopyId, 'la version de travail');
    }

    /**
     * Supprimée, la seule version de travail rend la main au planning en vigueur (la version chargée, ★, de la maison
     * `SchedulePlanProvisioner::lockSourceScheduleIdOfPlan`) ; la modification attend toujours, sans version de travail :
     * le bandeau du planning en vigueur offre de nouveau ses deux choix.
     */
    #[Then('le planning en vigueur est de nouveau la version chargée, et la modification attend toujours')]
    public function lEnVigueurEstDeNouveauLaVersionChargee(): void
    {
        $this->assertLoaded($this->inForceId, 'le planning en vigueur');
        $this->assertPending(hasWorkVersion: false);
    }

    #[When('une nouvelle version est générée, puis supprimée')]
    public function uneNouvelleVersionEstGenereePuisSupprimee(): void
    {
        $generated = $this->generateSmallClubSeason();
        $this->assertLoaded($generated, 'témoin : la version générée');
        $this->deleteVersion($generated, 'la version générée');
    }

    /** Deux versions de travail, la plus récente supprimée : la main revient à la précédente, une version de travail reste ouverte. */
    #[Then('la version née de « Retravailler » est de nouveau la version chargée, et une version de travail est ouverte')]
    public function laVersionNeeDeRetravaillerEstChargee(): void
    {
        $this->assertLoaded($this->workCopyId, 'la version née de « Retravailler »');
        $this->assertPending(hasWorkVersion: true);
    }

    #[Then('« Ne pas retravailler le planning » est refusé : une version de travail est ouverte')]
    public function nePasRetravaillerEstRefuse(): void
    {
        $before = $this->inForceSessions();
        $this->jeDemandeCeQueChangeValiderCesModifications();
        $refused = $this->apiPost(\sprintf('schedule_plans/%s/apply-pending-changes', $this->planId), ['confirmChanges' => $this->impact['changesToken'] ?? null], $this->smallClubToken);
        if (409 !== $refused['status'] || 'work_version_open' !== ($refused['json']['code'] ?? null)) {
            throw new RuntimeException(\sprintf('« Ne pas retravailler » avec une version de travail ouverte devrait répondre 409 work_version_open ; lu : %d — %s', $refused['status'], json_encode($refused['json'], \JSON_UNESCAPED_UNICODE)));
        }
        if ($before !== $this->inForceSessions()) {
            throw new RuntimeException('le refus ne touche à aucune séance du planning en vigueur');
        }
    }

    #[When('je demande ce que change la validation de la version de travail')]
    public function jeDemandeCeQueChangeLaValidationDeLaVersionDeTravail(): void
    {
        $this->placesBefore = $this->sessionPlaces($this->inForceId);
        $impact = $this->apiGet(\sprintf('schedules/%s/validate-impact', $this->workCopyId), $this->smallClubToken);
        if (200 !== $impact['status'] || !\is_string($impact['json']['changesToken'] ?? null)) {
            throw new RuntimeException(\sprintf('l\'annonce de la validation a répondu %d, sans jeton de liste ? corps : %s', $impact['status'], json_encode($impact['json'], \JSON_UNESCAPED_UNICODE)));
        }
        $this->impact = $impact['json'];
    }

    /**
     * Lot 12 (lignes 10 et 11 du plan) : la version née de « Retravailler » pendant qu'un changement de coach attend est
     * déjà alignée (`SessionCoaches::align`) ; la fenêtre de validation, qui annonce ce qu'`align` écrirait encore
     * (`coachChanges` = `gapOf(version)`), n'en nomme donc aucun. Le libellé n'est pas lu.
     */
    #[Then('/^la fenêtre de validation ne nomme aucun changement de coach : la version de travail tient déjà les séances des U13M1 par (?P<coach>le coach libre|personne)$/u')]
    public function laFenetreDeValidationNeNommeAucunChangementDeCoach(string $coach): void
    {
        if ([] !== ($this->impact['coachChanges'] ?? null)) {
            throw new RuntimeException(\sprintf('la fenêtre de validation ne devrait nommer aucun changement de coach ; lu : %s', json_encode($this->impact['coachChanges'] ?? null, \JSON_UNESCAPED_UNICODE)));
        }
        $expected = 'personne' === $coach ? 'aucun' : $this->successorCoachId;
        $holders = $this->holdersOfU13m1($this->workCopyId);
        if ($holders !== $expected) {
            throw new RuntimeException(\sprintf('la version de travail devrait déjà tenir les séances des U13M1 par %s ; lu : %s', $coach, $holders));
        }
    }

    #[When('je valide la version de travail')]
    public function jeValideLaVersionDeTravail(): void
    {
        $validated = $this->apiPost(\sprintf('schedules/%s/validate', $this->workCopyId), ['confirmChanges' => $this->impact['changesToken'] ?? null], $this->smallClubToken);
        if (200 !== $validated['status']) {
            throw new RuntimeException(\sprintf('valider la version de travail a répondu %d (200 attendu) — corps : %s', $validated['status'], json_encode($validated['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    #[Then('/^les séances de la version validée sont à la même place qu\'au planning en vigueur, celles des U13M1 tenues par (?P<coach>le coach libre|personne)$/u')]
    public function lesSeancesDeLaVersionValideeSontALaMemePlace(string $coach): void
    {
        $pointer = $this->dbalScalar(\sprintf('SELECT chosen_schedule_id AS behatval FROM schedule_plan WHERE id=\'%s\'', $this->planId), admin: true);
        if ($pointer !== $this->workCopyId) {
            throw new RuntimeException('témoin : la version de travail est le planning en vigueur');
        }
        if ($this->placesBefore !== $this->sessionPlaces($this->workCopyId)) {
            throw new RuntimeException('valider la version de travail ne déplace, n\'ajoute, ne retire ni ne verrouille aucune séance');
        }
        $holders = $this->dbalScalar(
            \sprintf('SELECT string_agg(DISTINCT COALESCE(coach_id::text, \'aucun\'), \',\') AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'', $this->workCopyId, $this->smallClubTeamIds['U13M1']),
            admin: true,
        );
        $expected = 'personne' === $coach ? 'aucun' : $this->successorCoachId;
        if ($holders !== $expected) {
            throw new RuntimeException(\sprintf('les séances des U13M1 devraient être tenues par %s ; lu : %s', $coach, $holders));
        }
    }

    #[Then('/^le contrôle annonce (?P<annonce>aucune incohérence|une incohérence sur la séance des U13M1 au même moment qu\'Eden, qui nomme sa règle|1 séance manquante pour les U13M1)$/u')]
    public function leControleAnnonce(string $annonce): void
    {
        $incoherences = array_values(array_filter(\is_array($this->impact['incoherences'] ?? null) ? $this->impact['incoherences'] : [], 'is_array'));
        $missing = array_values(array_filter(\is_array($this->impact['missingSessions'] ?? null) ? $this->impact['missingSessions'] : [], 'is_array'));
        $read = json_encode(['incoherences' => $incoherences, 'missingSessions' => $missing, 'checkInconclusive' => $this->impact['checkInconclusive'] ?? null], \JSON_UNESCAPED_UNICODE);
        if (false !== ($this->impact['checkInconclusive'] ?? null)) {
            throw new RuntimeException(\sprintf('le contrôle devrait conclure ; lu : %s', $read));
        }
        $u13m1 = $this->smallClubTeamIds['U13M1'];
        $ok = match ($annonce) {
            'aucune incohérence' => [] === $incoherences && [] === $missing,
            '1 séance manquante pour les U13M1' => [] === $incoherences && 1 === \count($missing) && $u13m1 === ($missing[0]['teamId'] ?? null) && 1 === ($missing[0]['count'] ?? null),
            default => [] !== array_filter($incoherences, fn (array $i): bool => $u13m1 === ($i['teamId'] ?? null) && 1 === ($i['dayOfWeek'] ?? null) && '18:00' === substr((string) ($i['startTime'] ?? ''), 0, 5)
                && \is_string($i['slotId'] ?? null) && \is_string($i['rule'] ?? null) && '' !== $i['rule'])
                && [] === array_filter($incoherences, static fn (array $i): bool => 1 !== ($i['dayOfWeek'] ?? null) || '18:00' !== substr((string) ($i['startTime'] ?? ''), 0, 5)),
        };
        if (!$ok) {
            throw new RuntimeException(\sprintf('le contrôle devrait annoncer « %s » ; lu : %s', $annonce, $read));
        }
    }

    /**
     * L'équipe dont le coach principal change est annoncée avec le coach qui tiendra ses séances (`coachChanges`), ou
     * `coachId` nul quand plus personne ne les tient — dans l'annonce, et dans le refus `changes_to_confirm` du geste
     * sans jeton (même maison, `ValidationImpact::served`). Lot 12 (ligne 29 du plan) : chaque ligne compte les séances
     * qui changent de coach (`sessions`), celles que l'ancien coach principal tient au planning en vigueur. Le libellé
     * n'est pas lu.
     */
    #[Then('/^l\'annonce (?P<coach>dit que les séances des U13M1 seront tenues par Eden|dit que les séances des U13M1 seront tenues par le coach libre|dit que les U13M1 n\'auront plus de coach principal|ne nomme aucun changement de coach)$/u')]
    public function lAnnonceDitQuiTiendraLesSeances(string $coach): void
    {
        $refused = $this->apiPost(\sprintf('schedule_plans/%s/apply-pending-changes', $this->planId), [], $this->smallClubToken);
        if (409 !== $refused['status'] || 'changes_to_confirm' !== ($refused['json']['code'] ?? null)) {
            throw new RuntimeException(\sprintf('valider ces modifications sans jeton devrait répondre 409 changes_to_confirm ; lu : %d', $refused['status']));
        }
        $u13m1 = $this->smallClubTeamIds['U13M1'];
        $sessions = '' === $this->formerCoachId ? 0 : $this->sessionsOfTheFormerCoach($this->inForceId);
        if ('ne nomme aucun changement de coach' !== $coach && $sessions < 1) {
            throw new RuntimeException('témoin : Camille devrait tenir au moins une séance des U13M1 au planning en vigueur');
        }
        $expected = match ($coach) {
            'ne nomme aucun changement de coach' => [],
            'dit que les U13M1 n\'auront plus de coach principal' => [[$u13m1, null, $sessions]],
            default => [[$u13m1, $this->successorCoachId, $sessions]],
        };
        foreach (['l\'annonce' => $this->impact, 'le refus sans jeton' => $refused['json']] as $where => $body) {
            $read = array_map(
                static fn (mixed $change): array => \is_array($change) ? [$change['teamId'] ?? null, $change['coachId'] ?? null, $change['sessions'] ?? 'absent'] : [],
                \is_array($body['coachChanges'] ?? null) ? $body['coachChanges'] : ['absent'],
            );
            if ($expected !== $read) {
                throw new RuntimeException(\sprintf('%s : attendu « l\'annonce %s » ; lu : %s', $where, $coach, json_encode($body['coachChanges'] ?? null, \JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    #[Then('la validation reste possible')]
    public function laValidationRestePossible(): void
    {
        $this->confirmApply();
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        $this->teardownSmallClub();
    }

    private function confirmApply(): void
    {
        $applied = $this->apiPost(\sprintf('schedule_plans/%s/apply-pending-changes', $this->planId), ['confirmChanges' => $this->impact['changesToken'] ?? null], $this->smallClubToken);
        if (200 !== $applied['status'] || ($applied['json']['id'] ?? null) !== $this->inForceId) {
            throw new RuntimeException(\sprintf('valider ces modifications, confirmé sur la liste annoncée, a répondu %d (200 et la version en vigueur attendus) — corps : %s', $applied['status'], mb_substr((string) json_encode($applied['json'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 400)));
        }
    }

    private function writeU13m1SessionsPerWeek(int $sessions): void
    {
        $teamId = $this->smallClubTeamIds['U13M1'];
        $current = $this->apiGet(\sprintf('teams/%s', $teamId), $this->smallClubToken)['json'];
        $written = $this->apiPut(\sprintf('teams/%s', $teamId), [
            'name' => $current['name'] ?? 'U13M1',
            'sportCategoryId' => $current['sportCategoryId'] ?? null,
            'priorityTierId' => $current['priorityTierId'] ?? null,
            'sessionsPerWeek' => $sessions,
            'level' => $current['level'] ?? null,
            'gender' => $current['gender'] ?? null,
            'maxSessionsPerDay' => $current['maxSessionsPerDay'] ?? null,
        ], $this->smallClubToken);
        if (200 !== $written['status']) {
            throw new RuntimeException(\sprintf('passer les U13M1 à %d séances a répondu %d — corps : %s', $sessions, $written['status'], json_encode($written['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Vrai si les conflits de personne du planning en vigueur (`GET /api/training/placed-conflicts`) nomment ce coach. */
    private function placedConflictsName(string $coachId): bool
    {
        $conflicts = $this->apiGet('training/placed-conflicts', $this->smallClubToken);
        if (200 !== $conflicts['status']) {
            throw new RuntimeException(\sprintf('lire les conflits du planning en vigueur a répondu %d', $conflicts['status']));
        }
        foreach (\is_array($conflicts['json']['conflicts'] ?? null) ? $conflicts['json']['conflicts'] : [] as $conflict) {
            if (\is_array($conflict) && $coachId === ($conflict['personId'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function inForceSessions(): string
    {
        return $this->dbalScalar(
            \sprintf(
                'SELECT string_agg(id || \'|\' || team_id || \'|\' || venue_id || \'|\' || day_of_week || \'|\' || to_char(start_time, \'HH24:MI\') || \'|\' || duration_minutes || \'|\' || lock_level, \';\' ORDER BY id) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\'',
                $this->inForceId,
            ),
            admin: true,
        );
    }

    /** La place de chaque séance de la version, sans son identifiant ni son coach : `équipe|gymnase|jour|heure|durée|verrou`, triées. */
    private function sessionPlaces(string $versionId): string
    {
        return $this->dbalScalar(
            \sprintf(
                'SELECT string_agg(s.place, \';\' ORDER BY s.place) AS behatval FROM (SELECT team_id || \'|\' || venue_id || \'|\' || day_of_week || \'|\' || to_char(start_time, \'HH24:MI\') || \'|\' || duration_minutes || \'|\' || lock_level AS place FROM schedule_slot_template WHERE schedule_id=\'%s\') s',
                $versionId,
            ),
            admin: true,
        );
    }

    private function deleteVersion(string $versionId, string $what): void
    {
        $deleted = $this->apiDelete(\sprintf('schedules/%s', $versionId), $this->smallClubToken);
        if (204 !== $deleted['status']) {
            throw new RuntimeException(\sprintf('supprimer %s a répondu %d (204 attendu) — corps : %s', $what, $deleted['status'], json_encode($deleted['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** La version porte l'étoile (★, `isLiveContext`) : c'est la version chargée du planning de saison. */
    private function assertLoaded(string $versionId, string $what): void
    {
        $version = $this->apiGet(\sprintf('schedules/%s', $versionId), $this->smallClubToken);
        if (200 !== $version['status'] || true !== ($version['json']['isLiveContext'] ?? null)) {
            throw new RuntimeException(\sprintf('%s devrait être la version chargée (HTTP %d, isLiveContext = %s)', $what, $version['status'], json_encode($version['json']['isLiveContext'] ?? null)));
        }
    }

    /**
     * Lot 12, PR 2 : la copie ne porte plus la structure. Sans version de travail, le changement de coach principal
     * attend par la marque (`review: structure`) et « Ne pas retravailler » est offert (`canApply`) ; avec une version
     * de travail ouverte, c'est elle qui attend (`pending`) et « Ne pas retravailler » ne l'est pas — la marque, elle,
     * s'éteint dès qu'une version est générée, même supprimée ensuite.
     */
    private function assertPending(bool $hasWorkVersion): void
    {
        $pending = $this->apiGet(\sprintf('schedule_plans/%s/pending-changes', $this->planId), $this->smallClubToken);
        $json = $pending['json'];
        $waits = $hasWorkVersion
            ? true === ($json['pending'] ?? null) && true === ($json['hasWorkVersion'] ?? null) && false === ($json['canApply'] ?? null)
            : 'structure' === ($json['review'] ?? null) && false === ($json['hasWorkVersion'] ?? null) && true === ($json['canApply'] ?? null);
        if (200 !== $pending['status'] || !$waits) {
            throw new RuntimeException(\sprintf('la modification devrait attendre, %s version de travail ouverte ; lu : %s', $hasWorkVersion ? 'une' : 'sans', json_encode($pending['json'], \JSON_UNESCAPED_UNICODE)));
        }
    }

    /** Les coachs inscrits sur les séances des U13M1 d'une version, distincts (`aucun` pour une séance sans coach). */
    private function holdersOfU13m1(string $versionId): string
    {
        return $this->dbalScalar(
            \sprintf('SELECT string_agg(DISTINCT COALESCE(coach_id::text, \'aucun\'), \',\') AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'', $versionId, $this->smallClubTeamIds['U13M1']),
            admin: true,
        );
    }

    /** Le nombre de séances des U13M1 qu'une version inscrit à l'ancien coach principal (Camille). */
    private function sessionsOfTheFormerCoach(string $versionId): int
    {
        return (int) $this->dbalScalar(
            \sprintf('SELECT COUNT(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\' AND coach_id=\'%s\'', $versionId, $this->smallClubTeamIds['U13M1'], $this->formerCoachId),
            admin: true,
        );
    }

    private function versionCount(): string
    {
        return $this->dbalScalar(\sprintf('SELECT COUNT(*) AS behatval FROM schedule WHERE schedule_plan_id=\'%s\'', $this->planId), admin: true);
    }
}
