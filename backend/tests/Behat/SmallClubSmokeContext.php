<?php

declare(strict_types=1);

namespace App\Tests\Behat;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;

/**
 * Smoke de la MAISON DU DÉCOR ({@see SmallClubFixtureTrait}) : prouve qu'un petit club
 * réaliste bâti PAR L'API (11 équipes / 3 gymnases, palier 60 s) génère et valide son
 * planning de saison. C'est la fondation réutilisée par les enchaînements P3/P1/P7 ; ce
 * smoke garantit qu'elle tient debout seule, et mesure la durée du solve.
 *
 * Second scénario : l'état de référence ({@see ReferenceState}) rend le club sauvegardé à
 * l'identique (mêmes identifiants), efface ce qu'un scénario a changé, reprend le planning
 * validé sans le régénérer, et la fin de scénario ne laisse aucun petit club en base.
 */
final class SmallClubSmokeContext extends BaseContext
{
    use SmallClubFixtureTrait;

    private string $scheduleId = '';

    #[Given('un petit club réaliste bâti par l\'API : 11 équipes, 3 gymnases, un coach sur deux équipes')]
    public function unPetitClubRealiste(): void
    {
        $this->buildSmallClubThroughApi();
    }

    #[Given('un petit club bâti par l\'API puis sauvegardé comme état de référence')]
    public function unPetitClubSauvegarde(): void
    {
        $this->fabricateSmallClubReference();
        if (!ReferenceState::shared()->has(ReferenceStateName::Nu)) {
            throw new RuntimeException('le petit club bâti par l\'API devait être sauvegardé comme état « nu »');
        }
    }

    #[When('un petit club est repris de l\'état de référence')]
    public function unPetitClubEstRepris(): void
    {
        $this->buildSmallClub();
        $this->assertResumedFrom(ReferenceStateName::Nu);
    }

    #[Then('il porte 11 équipes, 3 gymnases de 12 créneaux et Camille sur SM1 et U13M1')]
    public function ilPorteLeDecor(): void
    {
        $this->assertTeamCount(11);
        $slots = $this->dbalScalar(\sprintf(
            'SELECT string_agg(n::text, \',\' ORDER BY name) AS behatval FROM ('
            . ' SELECT v.name, count(s.id) AS n FROM venue v LEFT JOIN venue_training_slot s ON s.venue_id = v.id'
            . ' WHERE v.club_id=\'%s\' GROUP BY v.name) q',
            $this->smallClubId,
        ), admin: true);
        if ('12,12,12' !== $slots) {
            throw new RuntimeException(\sprintf('3 gymnases de 12 créneaux attendus, créneaux par gymnase : « %s »', $slots));
        }
        $camille = $this->dbalScalar(\sprintf(
            'SELECT string_agg(t.name, \',\' ORDER BY t.name) AS behatval FROM team_coach tc'
            . ' JOIN coach c ON c.id = tc.coach_id JOIN team t ON t.id = tc.team_id'
            . ' WHERE tc.club_id=\'%s\' AND c.first_name=\'Camille\'',
            $this->smallClubId,
        ), admin: true);
        if ('SM1,U13M1' !== $camille) {
            throw new RuntimeException(\sprintf('Camille devait coacher SM1 et U13M1, elle coache : « %s »', $camille));
        }
    }

    #[When('je supprime l\'équipe Loisir puis qu\'un petit club est repris')]
    public function jeSupprimeLoisirPuisLeClubEstRepris(): void
    {
        $deleted = $this->apiDelete(\sprintf('teams/%s', $this->smallClubTeamIds['Loisir']), $this->smallClubToken);
        if (!\in_array($deleted['status'], [200, 204], true)) {
            throw new RuntimeException(\sprintf('suppression de l\'équipe Loisir refusée (HTTP %d)', $deleted['status']));
        }
        // Témoin positif : la suppression a bien porté, sinon « de nouveau 11 » ne prouverait rien.
        $this->assertTeamCount(10);
        $this->unPetitClubEstRepris();
    }

    #[Then('il a de nouveau ses 11 équipes')]
    public function ilADeNouveauSesOnzeEquipes(): void
    {
        $this->assertTeamCount(11);
    }

    #[When('son planning de saison est généré, validé, puis sauvegardé à son tour')]
    public function sonPlanningEstSauvegarde(): void
    {
        $this->scheduleId = $this->fabricateSmallClubSocleReference();
        if (!ReferenceState::shared()->has(ReferenceStateName::Valide)) {
            throw new RuntimeException('le planning validé devait être sauvegardé comme état « valide »');
        }
    }

    #[When('un petit club puis son planning de saison sont repris de l\'état de référence')]
    public function unPetitClubEtSonPlanningSontRepris(): void
    {
        $this->buildSmallClub();
        $this->assertResumedFrom(ReferenceStateName::Nu);
        $this->scheduleId = $this->generateAndValidateSmallClubSocle();
        $this->assertResumedFrom(ReferenceStateName::Valide);
        $saved = ReferenceState::shared()->recalled(ReferenceStateName::Valide)['scheduleId'] ?? '';
        if ($saved !== $this->scheduleId) {
            throw new RuntimeException(\sprintf('le planning devait être repris de l\'état « valide » (%s), obtenu %s : une génération réelle a eu lieu', $saved, $this->scheduleId));
        }
    }

    #[Then('ce planning est en vigueur et chaque équipe y a son nombre de séances')]
    public function cePlanningEstEnVigueurEtComplet(): void
    {
        $this->leSocleEstEnVigueur();
        foreach ($this->smallClubTeamPlan() as $name => $plan) {
            $sessions = (int) $this->dbalScalar(\sprintf(
                'SELECT count(*) AS behatval FROM schedule_slot_template WHERE schedule_id=\'%s\' AND team_id=\'%s\'',
                $this->scheduleId,
                $this->smallClubTeamIds[$name],
            ), admin: true);
            if ($plan['sessionsPerWeek'] !== $sessions) {
                throw new RuntimeException(\sprintf('« %s » devait avoir %d séances dans le planning repris, il en a %d', $name, $plan['sessionsPerWeek'], $sessions));
            }
        }
    }

    #[Then('une fois le scénario fini, aucun petit club ne reste en base')]
    public function aucunPetitClubNeReste(): void
    {
        // La fin de scénario jouée ici (le hook la rejoue sans effet) : la base est rendue.
        $this->teardownSmallClub();
        $left = $this->dbalScalar('SELECT count(*) AS behatval FROM club WHERE name LIKE \'Petit club réaliste %\'', admin: true);
        if ('0' !== $left) {
            throw new RuntimeException(\sprintf('%s petit(s) club(s) reste(nt) en base après la fin du scénario', $left));
        }
    }

    #[When('je génère et valide le planning de saison du petit club')]
    public function jeGenereEtValide(): void
    {
        $this->scheduleId = $this->generateAndValidateSmallClubSocle();
    }

    #[Then('la génération aboutit et le socle du petit club est en vigueur')]
    public function leSocleEstEnVigueur(): void
    {
        if (!$this->smallClubSocleIsChosen($this->scheduleId)) {
            throw new RuntimeException('le socle de saison généré n\'est pas devenu la version en vigueur');
        }
    }

    #[AfterScenario]
    public function nettoyer(): void
    {
        $this->teardownSmallClub();
    }

    /** Le club en base est celui que l'état donné a mémorisé (mêmes identifiants), pas un club rebâti. */
    private function assertResumedFrom(ReferenceStateName $state): void
    {
        $saved = ReferenceState::shared()->recalled($state)['clubId'];
        if ($saved !== $this->smallClubId) {
            throw new RuntimeException(\sprintf('le petit club devait être repris de l\'état « %s » (club %s), obtenu le club %s', $state->value, $saved, $this->smallClubId));
        }
    }

    private function assertTeamCount(int $expected): void
    {
        $count = (int) $this->dbalScalar(\sprintf('SELECT count(*) AS behatval FROM team WHERE club_id=\'%s\'', $this->smallClubId), admin: true);
        if ($expected !== $count) {
            throw new RuntimeException(\sprintf('%d équipes attendues pour le petit club, %d en base', $expected, $count));
        }
    }
}
