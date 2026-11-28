<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Place;
use App\Entity\PriorityTier;
use App\Entity\Reservation;
use App\Entity\Season;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\Gender;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Service\ParcImport\ParcImportGate;
use App\Service\ParcImport\TeamNameInterpreter;
use App\Service\SchedulePlanProvisioner;
use App\Service\SeasonResolver;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\CrossStack\ParcImportReservationSemanticsGateTest;
use App\Tests\Integration\Plans\PlanCompositionTest;
use App\Tests\Integration\Service\FfbbExcelImporterTest;
use App\Tests\SeasonPlanOf;
use App\Tests\Support\SubscribesClub;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Lot correctif import IA (« G2 ») PR1 — l'IMPORT RÉEL transactionnel `POST /api/clubs/{id}/parc-import`,
 * RECALÉ sur le format `parc-v2`. Le gestionnaire a analysé son parc (dry-run {@see ParcImportAnalyzeTest}),
 * ajusté l'aperçu puis clique « Importer » ; le serveur bascule en écriture TOUT-OU-RIEN les lignes
 * DÉRIVÉES des cases qu'il a cochées.
 *
 * Ce qui change vs parc-v1 (jamais déployé) : le `payload` est un parc-v2 (`{format, gymnases?, cases[]}`),
 * et l'appli DÉRIVE des cases les équipes (genre/catégorie par {@see TeamNameInterpreter}),
 * les gymnases, les créneaux, les blocs mutualisés (label = `groupe`) et les réservations. Le CONTRAT de
 * décisions est inchangé : `decisions = [{section, index, coche, cibleId?, corrections?}]` sur les sections
 * DÉRIVÉES ; seules les lignes cochées sont écrites.
 *
 * Contrat (défini ici, implémenté par NEO) :
 *  - MÊME gate que l'analyse (patron {@see ParcImportGate}) : 404 non-membre,
 *    403 non-gestionnaire, 409 socle EN VIGUEUR (geste d'ONBOARDING), 429 limiteur, bornes ≤ 500 cases.
 *  - Ordre d'écriture : gymnases → équipes → créneaux → blocs → réservations ; une ligne cochée invalide
 *    AU MOMENT DE L'ÉCRITURE (chevauchement, Σ bloc, capacité, cap payant) → 422 nommant la ligne, RIEN écrit.
 *  - `cibleId` d'un AUTRE club/saison → 422, RIEN écrit (patron A1/A10).
 *  - La `duree` d'une case est TRANSPORTÉE au créneau créé ; un bloc mutualisé porte le `groupe` en LABEL.
 *  - Une section `coachs` d'un vieux chatbot est IGNORÉE en silence (coachs retirés du format, D11).
 *  - Idempotence : rejouer le même import ne crée AUCUN doublon.
 *  - Réponse 200 : `{recap:{<section>:{crees,apparies,misAJour,ignores}}}` ; 422 : `{errors:[…]}`.
 *
 * La SÉMANTIQUE de bout en bout (case parc-v2 → dérivation → réservation HARD → vrai moteur) est le NR
 * BLOQUANT {@see ParcImportReservationSemanticsGateTest} ; ici on prouve le CÂBLAGE, la dérivation, la
 * transaction tout-ou-rien, le périmètre tenant, l'idempotence et le retrait des coachs.
 *
 * ⚠ Limiteur Redis keyé PAR UTILISATEUR : chaque test crée sa propre identité — aucun FLUSHALL, aucune
 * fuite entre suites (mémoire backend-test-gotchas). APP_ENV=test.
 */
#[Group('integration')]
final class ParcImportExecuteTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesPeopleAndPlacesTrait;
    use SubscribesClub;
    use TenantGucTrait;
    /** La date d'`updated_at` posée au décor d'un groupe : tout `touch()` la dépasse. */
    private const string BLOCK_PAST_UPDATE = '2020-01-01 00:00:00+00';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private User $user;

    private Season $season;

    private string $token;

    /**
     * Un `corrections.tierId` de TYPE aberrant (jamais un id de rang valide) : chaque forme doit être
     * refusée 422 AVANT persist, jamais repliée en silence sur la suggestion.
     *
     * @return iterable<string, array{0: mixed}>
     */
    public static function aberrantTierIdProvider(): iterable
    {
        yield 'un flottant (5.5) n\'est pas un id de rang' => [5.5];
        yield 'un entier négatif (-1) n\'est pas un id de rang' => [-1];
        yield 'une chaîne non numérique (« abc ») n\'est pas un id de rang' => ['abc'];
    }

    // ───────────────────────── Plafond de séances par jour relevé par l'import ─────────────────────────

    /**
     * Cases du lundi d'une équipe → plafond relevé et lignes `dailyCaps` : le nombre de cases deux à deux disjointes du jour le plus
     * chargé (deux cases qui se touchent comptent 2), borné à 4 (`capped` au-delà) ; deux cases qui se chevauchent donnent `overlap`.
     *
     * @return iterable<string, array{list<array{0: string, 1: int}>, int, list<string>}>
     */
    public static function mondayCases(): iterable
    {
        yield 'deux cases disjointes' => [[['09:00', 90], ['18:00', 90]], 2, ['raised']];
        yield 'deux cases collées' => [[['18:00', 90], ['19:30', 90]], 2, ['raised']];
        yield 'deux cases qui se chevauchent' => [[['18:00', 90], ['18:30', 90]], 1, ['overlap']];
        yield 'disjointe + chevauchement' => [[['09:00', 90], ['18:00', 90], ['18:30', 90]], 2, ['raised', 'overlap']];
        yield 'cinq cases' => [[['08:00', 90], ['10:00', 90], ['12:00', 90], ['14:00', 90], ['18:00', 90]], 4, ['capped']];
    }

    // ───────────────────────────── Gate (domaine sensible) ─────────────────────────────

    public function testNonManagerIsRefusedWithoutWriting(): void
    {
        $this->scopeGucToClub($this->club->getId());
        $before = $this->rowCount('team');

        [$status] = $this->import($this->oneTeamCaseParc(), [['section' => 'equipes', 'index' => 0, 'coche' => true]], token: $this->viewerToken());

        self::assertSame(403, $status, 'un membre non gestionnaire ne peut pas importer');
        self::assertSame($before, $this->rowCount('team'), 'un refus 403 n\'écrit rien');
    }

    /**
     * Planning lifecycle (lot 5, PR 5, ligne 31 du plan) : socle EN VIGUEUR → l'import est permis, ce qu'il écrit attend
     * la validation, le planning validé reste en vigueur. Jumeau Behat, cité : `l-import-du-parc-en-un-geste.feature`,
     * « Un parc s'importe aussi quand le planning de saison est en vigueur, qui le reste ».
     */
    public function testImportAcceptedWhileTheSeasonPlanIsInForce(): void
    {
        $inForce = $this->settleSeasonPlan($this->season);
        $this->scopeGucToClub($this->club->getId());
        $before = $this->rowCount('team');

        [$status] = $this->import($this->oneTeamCaseParc(), [['section' => 'equipes', 'index' => 0, 'coche' => true]]);

        self::assertSame(200, $status, 'socle en vigueur → l\'import passe');
        self::assertSame($before + 1, $this->rowCount('team'), 'l\'équipe du parc est créée');
        self::assertSame($inForce->getId(), $this->chosenPlanVersion($this->season), 'le planning de saison en vigueur n\'a pas bougé');
    }

    // ───────────────────────── Dérivation d'une case → entités (promesse centrale) ─────────────────────────

    public function testADerivedCaseCreatesVenueTeamSlotAndTransportsItsDuration(): void
    {
        // UNE CASE « SM1 lundi 18:00, 75 min » dans un gymnase neuf. L'appli DÉRIVE : le gymnase, l'équipe
        // SM1 (genre M / seniors déduits du nom), le créneau et sa réservation. La DURÉE de la case (75)
        // est TRANSPORTÉE au créneau. Toutes les lignes dérivées sont cochées.
        $this->scopeGucToClub($this->club->getId());
        $venuesBefore = $this->rowCount('venue');
        $teamsBefore = $this->rowCount('team');
        $slotsBefore = $this->rowCount('venue_training_slot');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 75, 'equipes' => ['SM1']],
        ]);
        $decisions = [
            ['section' => 'gymnases', 'index' => 0, 'coche' => true],
            ['section' => 'equipes', 'index' => 0, 'coche' => true],
            ['section' => 'creneaux', 'index' => 0, 'coche' => true],
            ['section' => 'reservations', 'index' => 0, 'coche' => true],
        ];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(200, $status);

        self::assertSame($venuesBefore + 1, $this->rowCount('venue'), 'le gymnase dérivé est créé');
        self::assertSame($teamsBefore + 1, $this->rowCount('team'), 'l\'équipe dérivée est créée');
        self::assertSame($slotsBefore + 1, $this->rowCount('venue_training_slot'), 'le créneau dérivé est créé');

        $team = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SM1']);
        self::assertInstanceOf(Team::class, $team);
        self::assertSame(Gender::M, $team->getGender(), 'le genre est déduit du nom « SM1 »');

        $venue = $this->em->getRepository(Venue::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'Palais Neuf']);
        self::assertInstanceOf(Venue::class, $venue);
        // Lot 3, PR 4 : le gymnase créé est l'usage d'un lieu neuf du club, sans adresse (le fichier n'en porte pas).
        $place = $this->em->find(Place::class, $venue->getPlaceId());
        self::assertInstanceOf(Place::class, $place, 'le gymnase dérivé reçoit son lieu');
        self::assertSame([$this->club->getId(), null, null, null], [$place->getClubId(), $place->getAddress(), $place->getLatitude(), $place->getLongitude()], 'un lieu du club, sans adresse ni position');
        $slot = $this->em->getRepository(VenueTrainingSlot::class)->findOneBy(['clubId' => $this->club->getId(), 'venueId' => $venue->getId()]);
        self::assertInstanceOf(VenueTrainingSlot::class, $slot);
        self::assertSame(75, $slot->getDurationMinutes(), 'la durée de la case est transportée au créneau');
        self::assertSame(1, $slot->getDayOfWeek());
        self::assertSame('18:00', $slot->getStartTime()->format('H:i'));
    }

    /**
     * Lot 4, PR 3b (ligne 26 du plan) : un import qui ne crée qu'un gymnase — l'équipe de la case existe déjà — lui
     * pose sa ligne dans chaque plan de période de la saison, décochée dans ceux déjà nés (chantier « bulle », PR 1,
     * ADR-0008). C'est le seul cas où aucune équipe créée n'appelle la
     * porte des lignes après lui ; le balayage {@see PlanCompositionTest::testEveryVenueCreatorCallsTheDoor} voit
     * l'appel, pas qu'il est atteint.
     */
    public function testAVenueCreatedAloneByTheImportGetsItsLineInEveryPeriodPlan(): void
    {
        $this->makeTeam('SM1', sessionsPerWeek: 2);
        $this->scopeGucToClub($this->club->getId());
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Noël')
            ->setStartDate(new DateTimeImmutable('2026-12-21'))->setEndDate(new DateTimeImmutable('2026-12-27'));
        $this->em->persist($entry);
        $this->em->flush();
        $holiday = self::getContainer()->get(SchedulePlanProvisioner::class)->provisionPeriodPlan($entry->getId());
        self::assertIsString($holiday);
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        [$status] = $this->import($parc, [['section' => 'gymnases', 'index' => 0, 'coche' => true]]);
        self::assertSame(200, $status);

        self::assertSame($teamsBefore, $this->rowCount('team'), 'témoin : aucune équipe créée');
        $venue = $this->em->getRepository(Venue::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'Palais Neuf']);
        self::assertInstanceOf(Venue::class, $venue, 'le gymnase dérivé est créé');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM plan_venue WHERE schedule_plan_id = ? AND venue_id = ? AND NOT participates AND NOT closure_lifted AND day_overrides IS NULL',
            [$holiday, $venue->getId()],
        ), 'le gymnase créé a sa ligne dans les vacances déjà nées, décochée');
    }

    public function testUncheckedDerivedLineIsNotWritten(): void
    {
        // Cochage : deux cases, deux équipes dérivées, une seule cochée. L'autre équipe n'est PAS écrite.
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
            ['gymnase' => 'Palais Neuf', 'jour' => 2, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SF1']],
        ]);
        $decisions = [
            ['section' => 'equipes', 'index' => 0, 'coche' => true],
            ['section' => 'equipes', 'index' => 1, 'coche' => false],
        ];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(200, $status);

        self::assertSame($teamsBefore + 1, $this->rowCount('team'), 'seule l\'équipe cochée est écrite');
        self::assertNotNull($this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SM1']));
        self::assertNull($this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SF1']), 'la ligne décochée n\'est jamais créée');
    }

    public function testACreatedTeamHonorsTheCorrectedSessionsCount(): void
    {
        // Retours fondateur 2026-10-26 — le champ « Séances » d'une ligne « Créer » voyage dans
        // `corrections.seances` ; l'équipe CRÉÉE naît avec ce nombre, jamais le défaut. FILET VERT (pas
        // un rouge inventé) : {@see ParcImportExecutor::sessionsOf} (backend/src/Service/ParcImport/
        // ParcImportExecutor.php:909-918) lit DÉJÀ `corrections.seances` à la création (précédence sur
        // le `seances` dérivé). Ce test CITE et VERROUILLE cet honneur à la création — le jumeau front
        // est « 2b — ligne Créer » (ParcImportModal.test.tsx).
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['seances' => 3]]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'une création avec corrections.seances s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));

        $team = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SM1']);
        self::assertInstanceOf(Team::class, $team);
        self::assertSame(3, self::getContainer()->get(PlanComposition::class)->socleLinesOf([$team->getId()])[$team->getId()]->getSessionsPerWeek(), 'l\'équipe créée porte le nombre de séances corrigé (3), jamais le défaut');
    }

    // ───────────────────────── PR2 (D9) — rang/genre/entente d'une équipe CRÉÉE (corrections) ─────────────────────────
    // Refonte import IA PR2 : l'aperçu porte sur une ligne équipe « Créer » des SUGGESTIONS (rang,
    // genre, entente) que le gestionnaire ajuste ; l'executor honore `corrections.{tierId, genre, ctc}`
    // à la CRÉATION SEULEMENT. Le genre est OBLIGATOIRE (§0 point 1 AMENDÉ, « plus MIXTE ») : une
    // création sans genre connu (ni dérivé, ni corrigé) refuse l'import. Abus : tierId/genre forgés →
    // 422 AVANT persist. L'invariant « appariée = séances seules » interdit que ces corrections
    // touchent une équipe appariée. Aperçu jumeau (suggestions servies) : {@see ParcImportAnalyzeTest}.

    public function testACreatedTeamHonorsCorrectionsForTierGenderAndCtc(): void
    {
        // Ligne « Créer » : le gestionnaire force le rang A, CORRIGE le genre (de M dérivé vers F) et
        // coche l'entente. L'équipe créée porte les TROIS. ROUGE aujourd'hui : l'executor fige le rang
        // à 5 en dur, lit le genre DÉRIVÉ (M) et n'a pas d'entente. Rangs résolus PAR LABEL (jamais un
        // id en dur).
        $this->seedPriorityTiers();
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['tierId' => $this->tierIdForLabel('A'), 'genre' => 'F', 'ctc' => true]]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'une création avec corrections rang/genre/entente s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));

        $team = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SM1']);
        self::assertInstanceOf(Team::class, $team);
        self::assertSame($this->tierIdForLabel('A'), $team->getPriorityTierId(), 'le rang corrigé (A) est appliqué, jamais le 5 en dur');
        self::assertSame(Gender::F, $team->getGender(), 'le genre CORRIGÉ (F) l\'emporte sur le genre dérivé du nom (M)');
        self::assertTrue($team->getIsCtc(), 'l\'entente cochée à la création naît true');
    }

    public function testACreatedTeamHonorsTheCtcPartnerAtCreation(): void
    {
        // Refonte PR2 (D9) — une équipe CRÉÉE en entente (ctc=true) naît avec le CLUB PARTENAIRE saisi
        // (corrections.ctcPartner), tel qu'il voyage depuis le champ « club partenaire » de l'étape
        // Ententes. VERROUILLE l'honneur du partenaire à la création (falsifiable : si l'executor
        // oubliait corrections.ctcPartner, le partenaire resterait null → rouge). Jumeau front : « étape
        // Ententes » ({@see ParcImportModal.test.tsx}) ; jumeau rang/genre/entente :
        // testACreatedTeamHonorsCorrectionsForTierGenderAndCtc.
        $this->seedPriorityTiers();
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['genre' => 'M', 'ctc' => true, 'ctcPartner' => 'Basket Club Partenaire']]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'une création en entente avec partenaire s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));

        $team = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SM1']);
        self::assertInstanceOf(Team::class, $team);
        self::assertTrue($team->getIsCtc(), 'l\'équipe créée est bien en entente');
        self::assertSame('Basket Club Partenaire', $team->getCtcPartner(), 'le club partenaire saisi est honoré à la création');
    }

    public function testTheCtcPartnerIsIgnoredOnAnAppariedTeam(): void
    {
        // Invariant « appariée = séances seules » étendu au club partenaire : sur une équipe EXISTANTE
        // (appariée), corrections.ctcPartner est IGNORÉ — l'import ne touche JAMAIS l'entente de
        // l'existant (ni le drapeau ctc, ni le partenaire). Filet qui VERROUILLE l'invariant
        // (falsifiable : s'il fuyait au branche appariée, le partenaire changerait → rouge). Jumeau de la
        // CRÉATION : testACreatedTeamHonorsTheCtcPartnerAtCreation.
        $this->seedPriorityTiers();
        $existing = $this->makeTeam('SM1', sessionsPerWeek: 2); // ctcPartner null, hors entente
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['ctc' => true, 'ctcPartner' => 'Club Intrus', 'seances' => 3]]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'un appariement avec corrections s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));

        $this->em->clear();
        $reloaded = $this->em->getRepository(Team::class)->find($existing->getId());
        self::assertInstanceOf(Team::class, $reloaded);
        self::assertNull($reloaded->getCtcPartner(), 'appariée : le club partenaire ne bouge PAS (corrections.ctcPartner ignorée)');
        self::assertFalse($reloaded->getIsCtc(), 'appariée : l\'entente ne bouge PAS (corrections.ctc ignorée)');
        self::assertSame(3, self::getContainer()->get(PlanComposition::class)->socleLinesOf([$reloaded->getId()])[$reloaded->getId()]->getSessionsPerWeek(), 'SEULES les séances bougent sur une appariée');
    }

    public function testACreatedTeamWithoutAKnownGenderIsRefusedNamingTheLineWritingNothing(): void
    {
        // §0 point 1 AMENDÉ — genre OBLIGATOIRE. Une ligne « Créer » dont le nom ne porte AUCUN
        // marqueur de genre (« Loisir Détente ») et qui n'a PAS de `corrections.genre` ne doit jamais
        // créer une équipe sans genre en silence : 422 nommant la ligne équipe, RIEN écrit. ROUGE
        // aujourd'hui : le dériveur replie en MIXTE et l'équipe naît (200).
        $this->seedPriorityTiers();
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['Loisir Détente']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true]]; // aucune corrections.genre

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'une création sans genre connu est refusée (genre obligatoire)');
        self::assertStringContainsString('équipe', implode(' ', $body['errors'] ?? []), 'le 422 nomme la ligne équipe fautive');
        self::assertSame($teamsBefore, $this->rowCount('team'), 'tout-ou-rien : aucune équipe sans genre créée');
    }

    public function testCorrectionsTierGenderAndCtcAreIgnoredOnAnAppariedTeamOnlySessionsMove(): void
    {
        // Invariant « appariée = séances seules » : sur une équipe EXISTANTE (appariée), les corrections
        // rang/genre/entente sont IGNORÉES — seules les séances bougent. Un `corrections` hostile/erroné
        // ne doit JAMAIS re-rank, re-genrer ou mettre en entente une équipe déjà en base. Filet VERT
        // qui VERROUILLE l'invariant (falsifiable : s'il fuyait au branche appariée, rang/genre/entente
        // changeraient → rouge). Jumeau de la CRÉATION : testACreatedTeamHonorsCorrectionsForTierGenderAndCtc.
        $this->seedPriorityTiers();
        $existing = $this->makeTeam('SM1', sessionsPerWeek: 2); // rang 3, genre null, hors entente
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['tierId' => $this->tierIdForLabel('S'), 'genre' => 'F', 'ctc' => true, 'seances' => 4]]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'un appariement avec corrections s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));

        $this->em->clear();
        $reloaded = $this->em->getRepository(Team::class)->find($existing->getId());
        self::assertInstanceOf(Team::class, $reloaded);
        self::assertSame(3, $reloaded->getPriorityTierId(), 'appariée : le rang ne bouge PAS (corrections.tierId ignorée)');
        self::assertNull($reloaded->getGender(), 'appariée : le genre ne bouge PAS (corrections.genre ignorée)');
        self::assertFalse($reloaded->getIsCtc(), 'appariée : l\'entente ne bouge PAS (corrections.ctc ignorée)');
        self::assertSame(4, self::getContainer()->get(PlanComposition::class)->socleLinesOf([$reloaded->getId()])[$reloaded->getId()]->getSessionsPerWeek(), 'SEULES les séances bougent sur une appariée');
    }

    public function testACreatedTeamWithAForgedTierIdIsRefusedBeforePersist(): void
    {
        // Abus — un `corrections.tierId` inconnu (forgé) ne doit jamais devenir un rang en base :
        // 422 AVANT tout persist, rien écrit. ROUGE aujourd'hui : l'executor ne valide pas le tierId
        // des corrections (rang figé à 5 en dur).
        $this->seedPriorityTiers();
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['tierId' => 999999, 'genre' => 'M']]];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'un tierId forgé est refusé');
        self::assertSame($teamsBefore, $this->rowCount('team'), 'rien écrit avec un tierId forgé (tout-ou-rien)');
    }

    public function testACreatedTeamWithAGenderOutsideTheEnumIsRefusedBeforePersist(): void
    {
        // Abus — un `corrections.genre` hors enum (« Z ») ne doit jamais devenir un genre en base :
        // 422 AVANT tout persist, rien écrit. ROUGE aujourd'hui : l'executor ignore corrections.genre
        // (lit le genre dérivé) et ne valide rien.
        $this->seedPriorityTiers();
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['genre' => 'Z']]];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'un genre hors enum est refusé');
        self::assertSame($teamsBefore, $this->rowCount('team'), 'rien écrit avec un genre forgé (tout-ou-rien)');
    }

    public function testACreatedTeamWithAnOverlongCtcPartnerIsRefusedNamingTheLineWritingNothing(): void
    {
        // Revue sécurité PR2 — le club partenaire d'une entente est un varchar(120) ({@see Team::$ctcPartner}).
        // Un `corrections.ctcPartner` > 120 caractères ne doit jamais atteindre la colonne : 422 nommant la
        // ligne équipe, RIEN écrit (tout-ou-rien). ROUGE aujourd'hui : l'executor pose le partenaire sans le
        // borner ({@see ParcImportExecutor} branche création) → la base tronque/explose (PostgreSQL 22001,
        // 500). Jumeau front (défense de surface, maxLength 120) : « étape Ententes » ({@see ParcImportModal.test.tsx}).
        $this->seedPriorityTiers();
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['genre' => 'M', 'ctc' => true, 'ctcPartner' => str_repeat('é', 121)]]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'un club partenaire > 120 caractères est refusé (jamais un 500 de troncature)');
        self::assertStringContainsString('équipe', implode(' ', $body['errors'] ?? []), 'le 422 nomme la ligne équipe fautive');
        self::assertSame($teamsBefore, $this->rowCount('team'), 'tout-ou-rien : aucune équipe créée avec un partenaire trop long');
    }

    #[DataProvider('aberrantTierIdProvider')]
    public function testACreatedTeamWithAnAberrantTierIdTypeIsRefusedBeforePersist(mixed $tierId): void
    {
        // Abus — un `corrections.tierId` qui n'est PAS un id de rang entier non négatif (flottant,
        // négatif, chaîne non numérique) ne doit jamais devenir un rang en base : 422 AVANT tout persist,
        // rien écrit. ROUGE aujourd'hui pour le flottant et la chaîne : {@see ParcImportExecutor::createdTeamTierId}
        // n'accepte que `int`/chaîne de chiffres et REPLIE SILENCIEUSEMENT toute autre forme sur la
        // suggestion de rang (l'équipe naît avec un rang deviné, 200) — une valeur forgée doit être
        // REJETÉE, pas devinée. Le genre est fourni pour isoler la cause (seul le tierId est fautif).
        $this->seedPriorityTiers();
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['tierId' => $tierId, 'genre' => 'M']]];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'un tierId de type aberrant est refusé avant persist');
        self::assertSame($teamsBefore, $this->rowCount('team'), 'rien écrit avec un tierId aberrant (tout-ou-rien)');
    }

    // ───────────────────────── Bloc mutualisé : label = groupe (promesse « CEC ») ─────────────────────────

    public function testACaseWithAGroupeCreatesABlockLabelledByThatGroupe(): void
    {
        // Une case parc-v2 portant deux équipes ET un `groupe` « CEC » (3 groupes CEC au BCCL, le
        // mercredi) : l'appli crée un SharedTrainingBlock de mutualisation dont le LABEL est « CEC »
        // — le groupe nomme le bloc, il n'est JAMAIS une équipe à créer.
        $u9m1 = $this->makeTeam('U9M1', sessionsPerWeek: 1);
        $u11f2 = $this->makeTeam('U11F2', sessionsPerWeek: 1);
        $venue = $this->makeVenue('Gymnase Mateo', canSplit: true);
        $this->makeSlot($venue->getId(), 3, '16:00', capacity: 2);
        $this->scopeGucToClub($this->club->getId());
        $blocksBefore = $this->rowCount('shared_training_block');
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Gymnase Mateo', 'jour' => 3, 'debut' => '16:00', 'duree' => 90, 'equipes' => ['U9M1', 'U11F2'], 'groupe' => 'CEC'],
        ]);
        $decisions = [['section' => 'mutualisations', 'index' => 0, 'coche' => true]];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(200, $status);

        self::assertSame($blocksBefore + 1, $this->rowCount('shared_training_block'), 'le bloc mutualisé est créé');
        self::assertSame($teamsBefore, $this->rowCount('team'), '« CEC » n\'est jamais créée comme équipe — c\'est le label du groupe');

        $block = $this->em->getRepository(SharedTrainingBlock::class)->findOneBy(['clubId' => $this->club->getId()], ['createdAt' => 'DESC']);
        self::assertInstanceOf(SharedTrainingBlock::class, $block);
        self::assertSame('CEC', $block->getLabel(), 'le groupe de la case nomme le bloc mutualisé');

        // Les deux membres existants sont rattachés, aucun 3e membre « CEC ».
        $members = $this->em->getRepository(SharedTrainingBlockTeam::class)->findBy(['clubId' => $this->club->getId(), 'blockId' => $block->getId()]);
        $memberTeamIds = array_map(static fn (SharedTrainingBlockTeam $m): string => $m->getTeamId(), $members);
        self::assertContains($u9m1->getId(), $memberTeamIds);
        self::assertContains($u11f2->getId(), $memberTeamIds);
        self::assertCount(2, $members, 'le bloc regroupe exactement les deux équipes de la case');
    }

    /**
     * Promesse fondateur 2026-10-30 : l'import ne crée pas un groupe à 1 séance commune sur des équipes
     * déjà réservées ensemble sur deux cases (le rejeu « déjà posée » saute la garde de plafond).
     */
    public function testImportNeverCreatesABlockWithFewerSessionsThanItsReservedCases(): void
    {
        $a = $this->makeTeam('U9M1', sessionsPerWeek: 3);
        $b = $this->makeTeam('U11F2', sessionsPerWeek: 3);
        $venue = $this->makeVenue('Gymnase Platane', canSplit: true);
        $this->makeSlot($venue->getId(), 3, '16:00', capacity: 2);
        $this->makeSlot($venue->getId(), 4, '16:00', capacity: 2);
        $this->scopeGucToClub($this->club->getId());
        foreach ([$a, $b] as $team) {
            foreach ([3, 4] as $day) {
                $this->em->persist((new Reservation)
                    ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
                    ->setTeamId($team->getId())->setVenueId($venue->getId())->setDayOfWeek($day)
                    ->setStartTime(new DateTimeImmutable('1970-01-01 16:00:00'))->setDurationMinutes(90));
            }
        }
        $this->em->flush();

        $parc = $this->parcWithCases([
            ['gymnase' => 'Gymnase Platane', 'jour' => 3, 'debut' => '16:00', 'duree' => 90, 'equipes' => ['U9M1', 'U11F2'], 'groupe' => 'Groupe X'],
        ]);
        $blocksBefore = $this->rowCount('shared_training_block');
        $reservationsBefore = $this->rowCount('reservation');

        [$status] = $this->import($parc, [['section' => 'mutualisations', 'index' => 0, 'coche' => true]]);

        self::assertSame(422, $status, 'plus de cases déjà réservées que de séances communes : l\'import refuse');
        self::assertSame($blocksBefore, $this->rowCount('shared_training_block'), 'tout-ou-rien : aucun bloc écrit');
        self::assertSame($reservationsBefore, $this->rowCount('reservation'), 'tout-ou-rien : aucune réservation écrite');
    }

    public function testACorrectedGroupeOverridesTheBlockLabel(): void
    {
        // Lot correctif import IA « G2 » PR2 (D8, requalification du groupe) — le gestionnaire voit le
        // `groupe` DÉRIVÉ de la case (« CEC ») à l'aperçu et le CORRIGE (« Section Loisirs ») avant
        // d'importer. Le libellé corrigé voyage dans `corrections.groupe` de la décision (canal des
        // corrections, comme `seances`/`jour`/`debut`/`duree`) et nomme le bloc — le `groupe` brut de
        // la case ne doit JAMAIS l'emporter sur la correction. Le `payload` collé reste intact
        // (le serveur réécrit depuis la source + les corrections, jamais depuis l'aperçu reconstruit).
        $this->makeTeam('U9M1', sessionsPerWeek: 1);
        $this->makeTeam('U11F2', sessionsPerWeek: 1);
        $venue = $this->makeVenue('Gymnase Mateo', canSplit: true);
        $this->makeSlot($venue->getId(), 3, '16:00', capacity: 2);
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Gymnase Mateo', 'jour' => 3, 'debut' => '16:00', 'duree' => 90, 'equipes' => ['U9M1', 'U11F2'], 'groupe' => 'CEC'],
        ]);
        $decisions = [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['groupe' => 'Section Loisirs']]];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(200, $status);

        $block = $this->em->getRepository(SharedTrainingBlock::class)->findOneBy(['clubId' => $this->club->getId()], ['createdAt' => 'DESC']);
        self::assertInstanceOf(SharedTrainingBlock::class, $block);
        self::assertSame('Section Loisirs', $block->getLabel(), 'le groupe CORRIGÉ nomme le bloc, jamais le groupe brut de la case');
    }

    // ───────────────────────── Renommage d'un groupe au réimport : seul un nom SAISI remplace ─────────────────────────
    // Promesse : un nom saisi à la main renomme le groupe existant ; un nom lu dans le fichier collé ne
    // l'écrase jamais. Jumeaux : l'amorce du champ et l'envoi conditionnel dans ParcImportModal.test.tsx
    // (« renommage au réimport »), le `blocLabel` servi dans ParcImportAnalyzeTest.

    /** Promesse : un nom saisi renomme le groupe existant, sans en créer un autre, et le récap le compte « mis à jour ». */
    public function testAHandTypedGroupeRenamesTheExistingBlock(): void
    {
        $block = $this->seedExistingBlock('CEC');
        $blocksBefore = $this->rowCount('shared_training_block');

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('CEC')]),
            [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['groupe' => 'Loisirs']]],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        $reloaded = $this->reloadBlock($block->getId());
        self::assertSame('Loisirs', $reloaded->getLabel(), 'le nom saisi remplace celui du groupe');
        self::assertTrue($this->wasTouched($reloaded), 'un renommage avance updatedAt');
        self::assertSame(1, $body['recap']['mutualisations']['misAJour'], 'le récap compte un groupe mis à jour');
        self::assertSame(0, $body['recap']['mutualisations']['apparies'], 'un groupe renommé n\'est pas compté deux fois');
        self::assertSame($blocksBefore, $this->rowCount('shared_training_block'), 'aucun groupe neuf');
    }

    /** Promesse : le nom lu dans le fichier n'écrase jamais celui d'un groupe existant. */
    public function testAGroupeReadFromTheFileNeverOverwritesTheExistingBlock(): void
    {
        $block = $this->seedExistingBlock('Loisirs');

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('CEC')]),
            [['section' => 'mutualisations', 'index' => 0, 'coche' => true]],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        $reloaded = $this->reloadBlock($block->getId());
        self::assertSame('Loisirs', $reloaded->getLabel(), 'le nom du fichier n\'écrase pas');
        self::assertFalse($this->wasTouched($reloaded), 'rien n\'a changé : updatedAt reste');
        self::assertSame(1, $body['recap']['mutualisations']['apparies']);
        self::assertSame(0, $body['recap']['mutualisations']['misAJour']);
    }

    /** Promesse : saisir le nom que le groupe porte déjà (espaces autour compris) n'est pas une mise à jour. */
    public function testATypedGroupeIdenticalToTheExistingLabelIsNotAnUpdate(): void
    {
        $block = $this->seedExistingBlock('Loisirs');

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('CEC')]),
            [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['groupe' => '  Loisirs ']]],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        $reloaded = $this->reloadBlock($block->getId());
        self::assertSame('Loisirs', $reloaded->getLabel());
        self::assertFalse($this->wasTouched($reloaded), 'même nom : updatedAt reste');
        self::assertSame(1, $body['recap']['mutualisations']['apparies']);
        self::assertSame(0, $body['recap']['mutualisations']['misAJour']);
    }

    /** Promesse (règle 1) : deux cases d'un même groupe, noms de fichier différents, rien de saisi : le groupe garde le nom de la 1ʳᵉ. */
    public function testTwoCasesWithDifferentFileNamesKeepTheFirstName(): void
    {
        $this->seedGroupTeamsAndVenue();

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('Premier', 3), $this->groupCase('Second', 4)]),
            [
                ['section' => 'mutualisations', 'index' => 0, 'coche' => true],
                ['section' => 'mutualisations', 'index' => 1, 'coche' => true],
            ],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame('Premier', $this->onlyBlockOfTheClub()->getLabel(), 'la 2ᵉ case ne renomme pas par son nom de fichier');
        self::assertSame(['crees' => 1, 'apparies' => 1, 'misAJour' => 0], $this->blockCounters($body));
    }

    /** Promesse (règle 2) : un nom saisi sur la seule 2ᵉ case gagne sur le nom de fichier de la 1ʳᵉ, à la création. */
    public function testANameTypedOnTheSecondCaseWinsAtCreation(): void
    {
        $this->seedGroupTeamsAndVenue();

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('Premier', 3), $this->groupCase('Second', 4)]),
            [
                ['section' => 'mutualisations', 'index' => 0, 'coche' => true],
                ['section' => 'mutualisations', 'index' => 1, 'coche' => true, 'corrections' => ['groupe' => 'Saisi']],
            ],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame('Saisi', $this->onlyBlockOfTheClub()->getLabel());
        self::assertSame(['crees' => 1, 'apparies' => 0, 'misAJour' => 1], $this->blockCounters($body));
    }

    /** Promesse (règle 2) : un nom saisi sur la 1ʳᵉ case n'est pas défait par le nom de fichier de la 2ᵉ. */
    public function testANameTypedOnTheFirstCaseSurvivesTheFileNameOfTheSecond(): void
    {
        $this->seedGroupTeamsAndVenue();

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('Premier', 3), $this->groupCase('Second', 4)]),
            [
                ['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['groupe' => 'Saisi']],
                ['section' => 'mutualisations', 'index' => 1, 'coche' => true],
            ],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame('Saisi', $this->onlyBlockOfTheClub()->getLabel());
        self::assertSame(['crees' => 1, 'apparies' => 1, 'misAJour' => 0], $this->blockCounters($body));
    }

    /** Promesse (règle 2) : un nom saisi sur une seule case renomme un groupe existant, l'autre case restant un simple rattachement. */
    public function testANameTypedOnOneCaseRenamesAnExistingBlock(): void
    {
        $block = $this->seedExistingBlock('Ancien', commonSessions: 2);

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('Premier', 3), $this->groupCase('Second', 4)]),
            [
                ['section' => 'mutualisations', 'index' => 0, 'coche' => true],
                ['section' => 'mutualisations', 'index' => 1, 'coche' => true, 'corrections' => ['groupe' => 'Saisi']],
            ],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame('Saisi', $this->reloadBlock($block->getId())->getLabel());
        self::assertSame(['crees' => 0, 'apparies' => 1, 'misAJour' => 1], $this->blockCounters($body));
    }

    /** Promesse (règle 3) : deux noms saisis différents sur un même groupe : la dernière ligne l'emporte. */
    public function testTwoDifferentTypedNamesLetTheLastLineWin(): void
    {
        $this->seedGroupTeamsAndVenue();

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('Premier', 3), $this->groupCase('Second', 4)]),
            [
                ['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['groupe' => 'Un']],
                ['section' => 'mutualisations', 'index' => 1, 'coche' => true, 'corrections' => ['groupe' => 'Deux']],
            ],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame('Deux', $this->onlyBlockOfTheClub()->getLabel());
        self::assertSame(['crees' => 1, 'apparies' => 0, 'misAJour' => 1], $this->blockCounters($body));
    }

    /** Promesse : un nom saisi trop long est borné à la colonne avant d'être écrit. */
    public function testAnOverlongTypedNameIsBoundedBeforeRenaming(): void
    {
        $block = $this->seedExistingBlock('CEC');

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('CEC')]),
            [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['groupe' => str_repeat('é', 300)]]],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame(str_repeat('é', SharedTrainingBlock::LABEL_MAX_LENGTH), $this->reloadBlock($block->getId())->getLabel());
        self::assertSame(1, $body['recap']['mutualisations']['misAJour']);
    }

    /** Promesse : la comparaison se fait APRÈS le bornage : un nom trop long dont le début est le nom actuel ne change rien. */
    public function testAnOverlongTypedNameEqualToTheLabelOnceBoundedIsNotAnUpdate(): void
    {
        $label = str_repeat('é', SharedTrainingBlock::LABEL_MAX_LENGTH);
        $block = $this->seedExistingBlock($label);

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('CEC')]),
            [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['groupe' => str_repeat('é', 300)]]],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertFalse($this->wasTouched($this->reloadBlock($block->getId())), 'même nom une fois borné : updatedAt reste');
        self::assertSame(1, $body['recap']['mutualisations']['apparies']);
        self::assertSame(0, $body['recap']['mutualisations']['misAJour']);
    }

    /**
     * Promesse d'abus : un gestionnaire d'un AUTRE club ne renomme pas un groupe de ce club, rien d'écrit.
     * Deux refus distincts, car le premier masquerait le second : avec la saison de ce club, la garde de
     * saison (403) ; avec SA propre saison, l'adhésion du gate (404, comme un club inconnu).
     */
    public function testAManagerOfAnotherClubCannotRenameABlock(): void
    {
        $block = $this->seedExistingBlock('CEC');
        $outsider = $this->managerOfAnotherClub();
        $parc = $this->parcWithCases([$this->groupCase('CEC')]);
        $decisions = [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'cibleId' => $block->getId(), 'corrections' => ['groupe' => 'Piraté']]];

        [$withThisSeason] = $this->import($parc, $decisions, token: $outsider['token']);
        self::assertSame(403, $withThisSeason, 'la saison d\'un autre club est refusée');

        [$withOwnSeason] = $this->import($parc, $decisions, token: $outsider['token'], seasonId: $outsider['seasonId']);
        self::assertSame(404, $withOwnSeason, 'le gate répond comme à un club inconnu');

        // Lecture SQL : le filtre Doctrine est resté posé sur le club de l'appelant par sa dernière requête.
        $this->scopeGucToClub($this->club->getId());
        self::assertSame('CEC', $this->em->getConnection()->fetchOne('SELECT label FROM shared_training_block WHERE id = :id', ['id' => $block->getId()]), 'rien n\'est renommé');
    }

    /** Promesse d'abus : un membre non gestionnaire du club ne renomme pas un groupe (403, rien d'écrit). */
    public function testAViewerCannotRenameABlock(): void
    {
        $block = $this->seedExistingBlock('CEC');
        $viewerToken = $this->viewerToken();

        [$status] = $this->import(
            $this->parcWithCases([$this->groupCase('CEC')]),
            [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['groupe' => 'Piraté']]],
            token: $viewerToken,
        );

        self::assertSame(403, $status);
        self::assertSame('CEC', $this->reloadBlock($block->getId())->getLabel());
    }

    /**
     * Promesse d'abus (tenant) : un `cibleId` forgé visant le groupe d'un AUTRE club ne le renomme jamais :
     * le bloc se retrouve par les équipes du club courant, jamais par `cibleId`. Jumeau de refus :
     * {@see testAMutualisationCorrectionWithATeamFromAnotherClubIsRefusedWritingNothing}.
     */
    public function testAForgedCibleIdNeverRenamesTheBlockOfAnotherClub(): void
    {
        $foreign = $this->seedForeignClubWithBlock('Étranger');
        $this->seedExistingBlock('CEC');

        [$status, $body] = $this->import(
            $this->parcWithCases([$this->groupCase('CEC')]),
            [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'cibleId' => $foreign['blockId'], 'corrections' => ['groupe' => 'Piraté']]],
        );

        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        $this->scopeGucToClub($foreign['clubId']);
        self::assertSame('Étranger', $this->em->getConnection()->fetchOne('SELECT label FROM shared_training_block WHERE id = :id', ['id' => $foreign['blockId']]), 'le groupe de l\'autre club ne bouge pas');
        $this->scopeGucToClub($this->club->getId());
    }

    // ───────────────────────── Coachs retirés (D11) ─────────────────────────

    public function testAStaleCoachsSectionFromAnOldChatbotIsIgnoredSilently(): void
    {
        // parc-v2 ne porte PLUS de coachs (D11). Un vieux chatbot qui en émet une section : IGNORÉE en
        // SILENCE — aucun coach créé, aucune erreur, l'import de la case réussit quand même.
        $this->scopeGucToClub($this->club->getId());
        $coachesBefore = $this->rowCount('coach');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $parc['coachs'] = [['nom' => 'Alice Martin', 'equipe' => 'SM1']]; // section morte d'un ancien chatbot

        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true]];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'une section coachs morte ne fait pas échouer l\'import');
        self::assertSame($coachesBefore, $this->rowCount('coach'), 'aucun coach n\'est créé — le format ne les porte plus');
    }

    // ───────────────────────── Tout-ou-rien & tenant (domaine sensible) ─────────────────────────

    public function testAnInvalidCheckedLineRollsBackEverythingAndNamesTheLine(): void
    {
        // Deux cases du MÊME gymnase le MÊME jour se chevauchent (18:00-19:30 et 19:00-20:30). La garde
        // de chevauchement MORD à l'écriture : RIEN n'est écrit (tout-ou-rien), le 422 nomme la ligne.
        $venue = $this->makeVenue('Palais Neuf');
        $this->scopeGucToClub($this->club->getId());
        $slotsBefore = $this->rowCount('venue_training_slot');
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 2, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
            ['gymnase' => 'Palais Neuf', 'jour' => 2, 'debut' => '19:00', 'duree' => 90, 'equipes' => ['SF1']],
        ]);
        $decisions = [
            ['section' => 'equipes', 'index' => 0, 'coche' => true],
            ['section' => 'equipes', 'index' => 1, 'coche' => true],
            ['section' => 'creneaux', 'index' => 0, 'coche' => true, 'cibleId' => $venue->getId()],
            ['section' => 'creneaux', 'index' => 1, 'coche' => true, 'cibleId' => $venue->getId()],
        ];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'une ligne cochée qui viole une garde refuse l\'import');
        self::assertNotEmpty($body['errors'] ?? [], 'le 422 nomme la ligne fautive');

        self::assertSame($slotsBefore, $this->rowCount('venue_training_slot'), 'tout-ou-rien : aucun créneau écrit');
        self::assertSame($teamsBefore, $this->rowCount('team'), 'tout-ou-rien : aucune équipe écrite non plus');
    }

    public function testCibleIdFromAnotherClubIsRefusedWithoutWriting(): void
    {
        // Patron A1 — un `cibleId` d'un AUTRE club ne doit JAMAIS être écrit : re-vérification tenant
        // côté serveur, 422, RIEN écrit.
        $foreign = $this->seedForeignClubWithVenue('Palais Étranger');
        $this->scopeGucToClub($this->club->getId());
        $reservationsBefore = $this->rowCount('reservation');
        $venuesBefore = $this->rowCount('venue');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais', 'jour' => 2, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        // Le gestionnaire ré-apparie la ligne gymnase à une cible d'un AUTRE club (hostile / erreur).
        $decisions = [
            ['section' => 'gymnases', 'index' => 0, 'coche' => true, 'cibleId' => $foreign['venueId']],
            ['section' => 'equipes', 'index' => 0, 'coche' => true],
            ['section' => 'reservations', 'index' => 0, 'coche' => true],
        ];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'un cibleId hors tenant est refusé');
        self::assertSame($reservationsBefore, $this->rowCount('reservation'), 'rien n\'est écrit avec une cible hors tenant');
        self::assertSame($venuesBefore, $this->rowCount('venue'), 'aucun gymnase écrit non plus (tout-ou-rien)');
    }

    // ───────────────────────── Idempotence (domaine sensible) ─────────────────────────

    public function testReplayingTheSameImportCreatesNoDuplicate(): void
    {
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 2, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
        ]);
        $decisions = [
            ['section' => 'gymnases', 'index' => 0, 'coche' => true],
            ['section' => 'equipes', 'index' => 0, 'coche' => true],
            ['section' => 'creneaux', 'index' => 0, 'coche' => true],
            ['section' => 'reservations', 'index' => 0, 'coche' => true],
        ];

        [$first] = $this->import($parc, $decisions);
        self::assertSame(200, $first);

        $this->scopeGucToClub($this->club->getId());
        $venues = $this->rowCount('venue');
        $teams = $this->rowCount('team');
        $reservations = $this->rowCount('reservation');

        [$second] = $this->import($parc, $decisions);
        self::assertSame(200, $second);

        self::assertSame($venues, $this->rowCount('venue'), 'aucun gymnase en double');
        self::assertSame($teams, $this->rowCount('team'), 'aucune équipe en double');
        self::assertSame($reservations, $this->rowCount('reservation'), 'aucune réservation en double');
    }

    public function testImportingAWholeRealChatbotParcSucceeds(): void
    {
        // Preuve de bout en bout sur une sortie RÉELLE : rillieux-gpt (18 cases, gymnases omis). Toutes
        // les lignes dérivées « à créer » cochées — l'import entier aboutit en une transaction.
        $this->scopeGucToClub($this->club->getId());
        $parc = $this->fixtureParc('rillieux-gpt.json');

        [$status, $body] = $this->importAllCreatable($parc);

        self::assertSame(200, $status, 'un parc réel entier s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertGreaterThan(0, $this->rowCount('team'), 'des équipes sont dérivées et créées');
    }

    // ───────────────────────── Gymnase de la réservation de groupe (P4-363) ─────────────────────────

    public function testGroupReservationUsesDecisionVenueId(): void
    {
        // Le gymnase de la réservation de groupe d'une mutualisation est choisi par le NOUVEAU champ
        // `venueId` de la décision (sélecteur de gymnase sur la ligne), JAMAIS par le `cibleId`
        // (réservé au BLOC apparié). Le nom de la case pointe « Gymnase A » mais le gestionnaire a
        // choisi « Gymnase B » : la réservation de groupe naît sur B, jamais sur A.
        $this->makeTeam('U9M1', sessionsPerWeek: 2);
        $this->makeTeam('U11F2', sessionsPerWeek: 2);
        $venueA = $this->makeVenue('Gymnase A', canSplit: true);
        $venueB = $this->makeVenue('Gymnase B', canSplit: true);
        $this->makeSlot($venueA->getId(), 3, '16:00', capacity: 2);
        $this->makeSlot($venueB->getId(), 3, '16:00', capacity: 2);
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Gymnase A', 'jour' => 3, 'debut' => '16:00', 'duree' => 90, 'equipes' => ['U9M1', 'U11F2'], 'groupe' => 'CEC'],
        ]);
        $decisions = [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'venueId' => $venueB->getId()]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));

        self::assertSame(2, $this->reservationCountOnVenue($venueB->getId()), 'la réservation de groupe naît sur le gymnase CHOISI (venueId)');
        self::assertSame(0, $this->reservationCountOnVenue($venueA->getId()), 'jamais sur le gymnase du nom de la case quand un venueId est choisi');
    }

    public function testAppariedMutualisationReimportSucceeds(): void
    {
        // BUG RÉEL — réimporter une mutualisation APPARIÉE à un bloc existant : la décision porte le
        // `cibleId` du BLOC (ce que l'aperçu émet pour un appariement). Aujourd'hui l'executor lit ce
        // `cibleId` comme un GYMNASE (`ownedVenue`) → 422 « Gymnase introuvable pour cet appariement ».
        // Le réimport idempotent doit ABOUTIR (le gymnase se résout par le nom de la case, le `cibleId`
        // ne désigne QUE le bloc).
        $this->makeTeam('U9M1', sessionsPerWeek: 2);
        $this->makeTeam('U11F2', sessionsPerWeek: 2);
        $venue = $this->makeVenue('Gymnase Mateo', canSplit: true);
        $this->makeSlot($venue->getId(), 3, '16:00', capacity: 2);
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Gymnase Mateo', 'jour' => 3, 'debut' => '16:00', 'duree' => 90, 'equipes' => ['U9M1', 'U11F2'], 'groupe' => 'CEC'],
        ]);

        // 1er import (à créer, cibleId null) : le bloc et sa réservation de groupe naissent.
        [$first] = $this->import($parc, [['section' => 'mutualisations', 'index' => 0, 'coche' => true]]);
        self::assertSame(200, $first);

        $block = $this->em->getRepository(SharedTrainingBlock::class)->findOneBy(['clubId' => $this->club->getId()], ['createdAt' => 'DESC']);
        self::assertInstanceOf(SharedTrainingBlock::class, $block);

        // Réimport : l'aperçu apparie désormais la ligne au bloc existant → `cibleId` = id du BLOC.
        $this->scopeGucToClub($this->club->getId());
        [$second, $body] = $this->import($parc, [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'cibleId' => $block->getId()]]);
        self::assertSame(200, $second, 'réimporter une mutualisation appariée ne doit pas 422 « Gymnase introuvable » : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
    }

    public function testGroupReservationVenueIdFromAnotherClubIsRefusedWithoutWriting(): void
    {
        // Patron A1 étendu au nouveau canal `venueId` : un gymnase d'un AUTRE club ne doit JAMAIS
        // être écrit — re-vérification tenant côté serveur, 422, RIEN écrit (tout-ou-rien).
        $this->makeTeam('U9M1', sessionsPerWeek: 2);
        $this->makeTeam('U11F2', sessionsPerWeek: 2);
        $venue = $this->makeVenue('Gymnase Mateo', canSplit: true);
        $this->makeSlot($venue->getId(), 3, '16:00', capacity: 2);
        $foreign = $this->seedForeignClubWithVenue('Palais Étranger');
        $this->scopeGucToClub($this->club->getId());
        $reservationsBefore = $this->rowCount('reservation');
        $blocksBefore = $this->rowCount('shared_training_block');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Gymnase Mateo', 'jour' => 3, 'debut' => '16:00', 'duree' => 90, 'equipes' => ['U9M1', 'U11F2'], 'groupe' => 'CEC'],
        ]);
        $decisions = [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'venueId' => $foreign['venueId']]];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'un venueId hors tenant est refusé');
        self::assertSame($reservationsBefore, $this->rowCount('reservation'), 'rien écrit avec un gymnase hors tenant');
        self::assertSame($blocksBefore, $this->rowCount('shared_training_block'), 'aucun bloc écrit non plus (tout-ou-rien)');
    }

    public function testBlankGroupReservationVenueIdFallsBackToNameResolution(): void
    {
        // Narrowing du nouveau canal : un `venueId` vide (ou non-chaîne) vaut `null` — la réservation
        // de groupe retombe sur la résolution par le NOM de la case, comme avant le sélecteur.
        $this->makeTeam('U9M1', sessionsPerWeek: 2);
        $this->makeTeam('U11F2', sessionsPerWeek: 2);
        $venue = $this->makeVenue('Gymnase Mateo', canSplit: true);
        $this->makeSlot($venue->getId(), 3, '16:00', capacity: 2);
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Gymnase Mateo', 'jour' => 3, 'debut' => '16:00', 'duree' => 90, 'equipes' => ['U9M1', 'U11F2'], 'groupe' => 'CEC'],
        ]);
        $decisions = [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'venueId' => '']];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'un venueId vide n\'empêche pas l\'import : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame(2, $this->reservationCountOnVenue($venue->getId()), 'venueId vide → résolution par le nom de la case');
    }

    // ───────────────────────── PR1 — appariement ambigu : refus sans choix, apparié avec choix (D5) ─────────────────────────
    // L'aperçu refondu sert une ligne « ambigu » (≥ 2 candidats). Côté écriture, une telle ligne
    // COCHÉE sans cible choisie ne doit JAMAIS créer un doublon en silence : refus 422 nommant la
    // ligne, RIEN écrit. Tranchée (cibleId = un candidat), elle s'importe en APPARIEMENT, séances seules.
    // Aperçu jumeau : {@see ParcImportAnalyzeTest::testAnAmbiguousTeamLabelIsServedAsAmbiguWithItsCandidates}.

    public function testACheckedTeamLineWithAnAmbiguousLabelAndNoChoiceIsRefusedWritingNothing(): void
    {
        // « Armond » tombe dans le seuil flou de « Armand » ET « Armund » → ambigu. Cochée SANS cible,
        // la ligne est REFUSÉE (422 nommant l'équipe), rien écrit — avant PR1, l'import créait « Armond »
        // en 3e équipe en silence.
        $this->makeTeam('Armand', sessionsPerWeek: 2);
        $this->makeTeam('Armund', sessionsPerWeek: 2);
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['Armond']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'un libellé ambigu coché sans choix est refusé');
        self::assertStringContainsString('équipe', implode(' ', $body['errors'] ?? []), 'le 422 nomme la ligne équipe fautive');
        self::assertSame($teamsBefore, $this->rowCount('team'), 'rien écrit : aucun doublon « Armond » créé');
    }

    public function testAnAmbiguousTeamLineResolvedToAChosenCandidateImportsAsAMatchMovingOnlySessions(): void
    {
        // Le gestionnaire TRANCHE : il choisit « Armand » parmi les candidats (cibleId) et corrige les
        // séances. La ligne s'importe en APPARIEMENT — aucune création, SEULES les séances bougent.
        $armand = $this->makeTeam('Armand', sessionsPerWeek: 2);
        $this->makeTeam('Armund', sessionsPerWeek: 2);
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['Armond']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'cibleId' => $armand->getId(), 'corrections' => ['seances' => 3]]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'un ambigu tranché s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame($teamsBefore, $this->rowCount('team'), 'appariement : aucune équipe créée');

        $this->em->clear();
        $reloaded = $this->em->getRepository(Team::class)->find($armand->getId());
        self::assertInstanceOf(Team::class, $reloaded);
        self::assertSame(3, self::getContainer()->get(PlanComposition::class)->socleLinesOf([$reloaded->getId()])[$reloaded->getId()]->getSessionsPerWeek(), 'seules les séances de l\'équipe choisie bougent');
    }

    public function testACibleIdFromAnotherClubOnAnAmbiguousTeamLineIsRefusedWritingNothing(): void
    {
        // Abus (patron A1 étendu à la ligne équipe) — sur une ligne ambiguë, un cibleId pointant
        // l'équipe d'un AUTRE club ne doit JAMAIS être écrit : re-vérification tenant (ownedTeam),
        // 422, rien écrit.
        $this->makeTeam('Armand', sessionsPerWeek: 2);
        $this->makeTeam('Armund', sessionsPerWeek: 2);
        $foreign = $this->seedForeignClubWithTeam('Armand');
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['Armond']],
        ]);
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'cibleId' => $foreign['teamId']]];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'un cibleId d\'équipe hors tenant est refusé');
        self::assertSame($teamsBefore, $this->rowCount('team'), 'rien écrit avec une cible hors tenant');
    }

    // ───────────────────────── Écart au plan (contrat NEO, 3a) — « Créer » explicite sur un ambigu ─────────────────────────
    // L'aperçu refusait un libellé AMBIGU coché sans cible (doublon silencieux interdit). Il manque le
    // geste symétrique : le gestionnaire ASSUME la création (« Créer « X » » dans le sélecteur). Signal
    // de création EXPLICITE nommé `creer: true` (top-level de la décision, frère de `coche`/`cibleId`) :
    // il lève le refus d'ambiguïté et crée l'entité. Pour les ÉQUIPES la garde d'ambiguïté existe déjà
    // (→ ce test est ROUGE tant que NEO n'honore pas `creer`) ; pour les GYMNASES NEO doit AUSSI poser la
    // garde (refus sans signal), sans quoi `creer` serait un no-op silencieux.

    public function testACheckedTeamLineWithAnAmbiguousLabelAndAnExplicitCreateDecisionCreatesANewTeam(): void
    {
        // « Armond » est ambigu (seuil flou de « Armand » ET « Armund »). Décoché/sans cible il serait
        // refusé (cf. testACheckedTeamLineWithAnAmbiguousLabelAndNoChoiceIsRefusedWritingNothing). Le
        // gestionnaire a choisi « Créer « Armond » » → `creer: true` : l'équipe est CRÉÉE (3e équipe),
        // jamais fondue dans un candidat, sans 422.
        $this->makeTeam('Armand', sessionsPerWeek: 2);
        $this->makeTeam('Armund', sessionsPerWeek: 2);
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['Armond']],
        ]);
        // PR2 — « Armond » ne porte aucun marqueur de genre : la création explicite exige un genre
        // (obligatoire). On tranche MIXTE ; le test porte sur « Créer » explicite, pas sur le genre.
        $decisions = [['section' => 'equipes', 'index' => 0, 'coche' => true, 'creer' => true, 'corrections' => ['genre' => 'MIXTE']]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'un ambigu avec « Créer » explicite s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame($teamsBefore + 1, $this->rowCount('team'), '« Créer » explicite crée la nouvelle équipe');
        self::assertNotNull(
            $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'Armond']),
            'l\'équipe « Armond » naît telle quelle (jamais appariée à un candidat)',
        );
    }

    public function testACheckedGymnaseLineWithAnAmbiguousLabelAndNoChoiceIsRefusedWritingNothing(): void
    {
        // Symétrie gymnase du refus d'ambiguïté : « Mateo » tombe dans le seuil flou de « Mateo Un » ET
        // « Mateo Deux » (deux candidats) → coché SANS cible ni signal, il ne doit JAMAIS créer un
        // doublon en silence (422, RIEN écrit). ROUGE aujourd'hui : l'executor n'a aucune garde
        // d'ambiguïté côté gymnases, il crée « Mateo » en silence (NEO doit poser `labelIsVenueAmbiguous`).
        $this->makeVenue('Mateo Un');
        $this->makeVenue('Mateo Deux');
        $this->scopeGucToClub($this->club->getId());
        $venuesBefore = $this->rowCount('venue');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Mateo', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => []],
        ]);
        $decisions = [['section' => 'gymnases', 'index' => 0, 'coche' => true]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'un gymnase ambigu coché sans choix est refusé');
        self::assertNotEmpty($body['errors'] ?? [], 'le 422 nomme la ligne gymnase fautive');
        self::assertSame($venuesBefore, $this->rowCount('venue'), 'rien écrit : aucun doublon « Mateo » créé');
    }

    public function testACheckedGymnaseLineWithAnAmbiguousLabelAndAnExplicitCreateDecisionCreatesANewVenue(): void
    {
        // L'échappatoire assumée côté gymnase : « Mateo » ambigu, mais le gestionnaire a choisi
        // « Créer « Mateo » » → `creer: true` crée le gymnase, sans 422. Jumeau de falsification de
        // testACheckedGymnaseLineWithAnAmbiguousLabelAndNoChoiceIsRefusedWritingNothing (sans la garde
        // d'ambiguïté que NEO pose, ce test est vert vacuement ; il PINCE l'échappatoire une fois la
        // garde en place — une garde trop zélée qui refuserait aussi `creer` le ferait ROUGIR).
        $this->makeVenue('Mateo Un');
        $this->makeVenue('Mateo Deux');
        $this->scopeGucToClub($this->club->getId());
        $venuesBefore = $this->rowCount('venue');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Mateo', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => []],
        ]);
        $decisions = [['section' => 'gymnases', 'index' => 0, 'coche' => true, 'creer' => true]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'un gymnase ambigu avec « Créer » explicite s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame($venuesBefore + 1, $this->rowCount('venue'), '« Créer » explicite crée le nouveau gymnase');
        self::assertNotNull(
            $this->em->getRepository(Venue::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'Mateo']),
            'le gymnase « Mateo » naît tel quel (jamais apparié à un candidat)',
        );
    }

    // ───────────────────────── Abus — noms hostiles & bornes du contrôleur d'exécution ─────────────────────────

    public function testHostileFormulaNamesAreNeutralizedBeforeBeingWritten(): void
    {
        // Abus export XLSX — un nom qui COMMENCE par =/+/-/@ (ou tab/CRLF) deviendrait une FORMULE
        // vivante à l'ouverture de l'export. L'import NEUTRALISE le préfixe avant d'écrire : l'équipe
        // ET le gymnase créés portent le nom DÉSAMORCÉ, jamais le littéral hostile.
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => '+Gymnase Piège', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['=SOMME(A1:A2)']],
        ]);
        // PR2 — le nom neutralisé « SOMME(A1:A2) » ne porte aucun marqueur de genre : la création
        // exige un genre (obligatoire). On tranche MIXTE à l'aperçu ; le test porte sur la NEUTRALISATION,
        // pas sur le genre.
        $decisions = [
            ['section' => 'gymnases', 'index' => 0, 'coche' => true],
            ['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['genre' => 'MIXTE']],
        ];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));

        self::assertNull($this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => '=SOMME(A1:A2)']), 'jamais le littéral hostile comme équipe');
        self::assertNotNull($this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SOMME(A1:A2)']), 'l\'équipe désamorcée est stockée');
        self::assertNull($this->em->getRepository(Venue::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => '+Gymnase Piège']), 'jamais le littéral hostile comme gymnase');
        self::assertNotNull($this->em->getRepository(Venue::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'Gymnase Piège']), 'le gymnase désamorcé est stocké');
    }

    public function testAnOversizedExecutionBodyIsRefusedBeforeParsing(): void
    {
        // Abus (parité avec l'analyse) — un corps d'IMPORT > 256 Ko est refusé (413) AVANT tout parse,
        // rien écrit.
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');

        $huge = str_repeat('x', 256 * 1024 + 1);
        $body = '{"payload":{"format":"parc-v2","gymnases":[],"cases":[],"pad":"' . $huge . '"},"decisions":[]}';

        [$status] = $this->importRaw($body);
        self::assertSame(413, $status, 'un corps d\'import > 256 Ko doit être refusé (413)');
        self::assertSame($teamsBefore, $this->rowCount('team'), 'rien écrit');
    }

    public function testExecutionRefuses501CasesAtTheBound(): void
    {
        // Abus (parité avec l'analyse) — 501 cases à l'import dépasse la borne (≤ 500) → 422 nommé.
        $this->scopeGucToClub($this->club->getId());

        $cases = array_map(
            static fn (int $i): array => ['gymnase' => 'MATEO', 'jour' => (($i % 5) + 1), 'debut' => '18:00', 'duree' => 90, 'equipes' => ['E' . $i]],
            range(1, 501),
        );
        $parc = ['format' => 'parc-v2', 'gymnases' => [['nom' => 'MATEO']], 'cases' => $cases];

        [$status] = $this->import($parc, []);
        self::assertSame(422, $status, '501 cases à l\'import doit être refusé (borne ≤ 500)');
    }

    // ───────────────────────── PR A (incident d'un club pilote) — redéfinir les équipes d'une séance commune (corrections.equipes) ─────────────────────────
    // Incident d'un club pilote 2026-10-29 : la case « SF1 + SM shooting » cite « SM shooting » (en fait le NOM du
    // groupe, lu comme une équipe). Le gestionnaire redéfinit la composition réelle via le nouveau
    // canal `corrections.equipes` d'une décision de séance commune : une liste ≥ 2 d'entrées, chacune
    // un UUID d'équipe EXISTANTE du club OU `import:<index>` vers une ligne Équipes gardée (créée dans
    // ce run). Il est honoré à l'import : le bloc est créé avec sa réservation de groupe. ROUGE
    // aujourd'hui : {@see ParcImportExecutor::importBlocks} résout les membres depuis `entry['equipes']`
    // SEULEMENT → « SM shooting » introuvable → 422 (le défaut de l'incident).

    public function testAMutualisationCorrectedWithTeamUuidsCreatesTheBlockWithItsGroupReservation(): void
    {
        $sf1 = $this->makeTeam('SF1', sessionsPerWeek: 2);
        $sm1 = $this->makeTeam('SM1', sessionsPerWeek: 2);
        $sm2 = $this->makeTeam('SM2', sessionsPerWeek: 2);
        $venue = $this->makeVenue('Léon Jouhaux', canSplit: true);
        $this->makeSlot($venue->getId(), 1, '20:30', capacity: 3);
        $this->scopeGucToClub($this->club->getId());
        $blocksBefore = $this->rowCount('shared_training_block');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Léon Jouhaux', 'jour' => 1, 'debut' => '20:30', 'duree' => 90, 'equipes' => ['SF1', 'SM shooting'], 'groupe' => 'SM Shooting'],
        ]);
        // La composition réelle redéfinie à la main (SF1 + SM1 + SM2) remplace les équipes lues de la case.
        $decisions = [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['equipes' => [$sf1->getId(), $sm1->getId(), $sm2->getId()]]]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'une séance commune à composition corrigée s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));
        self::assertSame($blocksBefore + 1, $this->rowCount('shared_training_block'), 'le bloc de la composition corrigée est créé');

        $block = $this->em->getRepository(SharedTrainingBlock::class)->findOneBy(['clubId' => $this->club->getId()], ['createdAt' => 'DESC']);
        self::assertInstanceOf(SharedTrainingBlock::class, $block);
        self::assertSame('SM Shooting', $block->getLabel(), 'le groupe de la case nomme le bloc');

        $memberIds = array_map(
            static fn (SharedTrainingBlockTeam $m): string => $m->getTeamId(),
            $this->em->getRepository(SharedTrainingBlockTeam::class)->findBy(['clubId' => $this->club->getId(), 'blockId' => $block->getId()]),
        );
        self::assertEqualsCanonicalizing([$sf1->getId(), $sm1->getId(), $sm2->getId()], $memberIds, 'le bloc regroupe EXACTEMENT les 3 équipes corrigées, jamais « SM shooting »');
        self::assertSame(3, $this->reservationCountOnVenue($venue->getId()), 'la réservation de groupe des 3 membres est posée');
    }

    public function testAMutualisationCorrectionCanReferenceAKeptTeamLineByImportIndex(): void
    {
        // Jumeau du test ci-dessus avec des membres CRÉÉS dans le même import : SF1 existe, SM1 & SM2
        // naissent de leurs propres cases (lignes Équipes 0 et 1 gardées) et sont référencées par
        // `import:0` / `import:1`. Le bloc regroupe les trois. ROUGE aujourd'hui (canal inexistant).
        $sf1 = $this->makeTeam('SF1', sessionsPerWeek: 2);
        $venue = $this->makeVenue('Léon Jouhaux', canSplit: true);
        $this->makeSlot($venue->getId(), 1, '20:30', capacity: 3);
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'MATEO', 'jour' => 2, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],                                               // ligne Équipes 0
            ['gymnase' => 'MATEO', 'jour' => 3, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM2']],                                               // ligne Équipes 1
            ['gymnase' => 'Léon Jouhaux', 'jour' => 1, 'debut' => '20:30', 'duree' => 90, 'equipes' => ['SF1', 'SM shooting'], 'groupe' => 'SM Shooting'], // séance commune 0
        ]);
        $decisions = [
            ['section' => 'equipes', 'index' => 0, 'coche' => true], // crée SM1 (genre M dérivé)
            ['section' => 'equipes', 'index' => 1, 'coche' => true], // crée SM2
            ['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['equipes' => [$sf1->getId(), 'import:0', 'import:1']]],
        ];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'une composition référençant des lignes Équipes gardées s\'importe : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));

        $sm1 = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SM1']);
        $sm2 = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SM2']);
        self::assertInstanceOf(Team::class, $sm1);
        self::assertInstanceOf(Team::class, $sm2);

        $block = $this->em->getRepository(SharedTrainingBlock::class)->findOneBy(['clubId' => $this->club->getId()], ['createdAt' => 'DESC']);
        self::assertInstanceOf(SharedTrainingBlock::class, $block);
        $memberIds = array_map(
            static fn (SharedTrainingBlockTeam $m): string => $m->getTeamId(),
            $this->em->getRepository(SharedTrainingBlockTeam::class)->findBy(['clubId' => $this->club->getId(), 'blockId' => $block->getId()]),
        );
        self::assertEqualsCanonicalizing([$sf1->getId(), $sm1->getId(), $sm2->getId()], $memberIds, '`import:<index>` résout vers les équipes créées dans ce run');
    }

    // ───────────────────────── PR A — NR TENANT (axe §7.1) sur le canal corrections.equipes ─────────────────────────

    public function testAMutualisationCorrectionWithATeamFromAnotherClubIsRefusedWritingNothing(): void
    {
        // Axe §7.1 (tenant isolation) — patron A1 étendu au nouveau canal `corrections.equipes` : un
        // UUID d'équipe d'un AUTRE club ne doit JAMAIS entrer dans un bloc. La garde est `ownedTeam`
        // ({@see ParcImportExecutor::ownedTeam}, :740-748) : 422, RIEN écrit. ROUGE AUJOURD'HUI pour la
        // BONNE raison : le canal n'existe pas, donc `corrections.equipes` est ignoré et l'import
        // RÉUSSIT en résolvant les équipes de la case (SF1 + SM1 existantes) → un bloc EST écrit (200).
        // ⚠ Falsification à jouer APRÈS implémentation (option A) : désactiver `ownedTeam` doit faire
        // ROUGIR ce test (l'équipe étrangère entrerait alors dans un bloc). FALSIFIÉ par NEO 2026-10-30 :
        // garde tenant de `ownedTeam` neutralisée → ce test ROUGIT (200 au lieu de 422, le bloc naît avec
        // l'équipe étrangère) ; garde restaurée → VERT. La garde est donc atteinte et efficace. Patron des NR existants :
        // testCibleIdFromAnotherClubIsRefusedWithoutWriting (:540-563), testACibleIdFromAnotherClubOnAnAmbiguousTeamLine (:763-782).
        $sf1 = $this->makeTeam('SF1', sessionsPerWeek: 2);
        $this->makeTeam('SM1', sessionsPerWeek: 2);
        $foreign = $this->seedForeignClubWithTeam('Étrangère');
        $venue = $this->makeVenue('Léon Jouhaux', canSplit: true);
        $this->makeSlot($venue->getId(), 1, '20:30', capacity: 2);
        $this->scopeGucToClub($this->club->getId());
        $blocksBefore = $this->rowCount('shared_training_block');
        $reservationsBefore = $this->rowCount('reservation');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Léon Jouhaux', 'jour' => 1, 'debut' => '20:30', 'duree' => 90, 'equipes' => ['SF1', 'SM1'], 'groupe' => 'SM Shooting'],
        ]);
        $decisions = [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['equipes' => [$foreign['teamId'], $sf1->getId()]]]];

        [$status] = $this->import($parc, $decisions);
        self::assertSame(422, $status, 'une composition corrigée citant une équipe hors tenant est refusée');
        self::assertSame($blocksBefore, $this->rowCount('shared_training_block'), 'rien écrit : aucun bloc avec une équipe étrangère');
        self::assertSame($reservationsBefore, $this->rowCount('reservation'), 'aucune réservation écrite non plus (tout-ou-rien)');
    }

    // ───────────────────────── PR A — abus du canal corrections.equipes ─────────────────────────

    public function testInvalidTeamCorrectionsAreRefusedWritingNothing(): void
    {
        // Abus — une composition corrigée invalide ne doit JAMAIS écrire : (a) moins de 2 entrées ;
        // (b) un id forgé (aucune équipe) ; (c) un `import:<index>` hors bornes. Chacune → 422, rien
        // écrit. ROUGE aujourd'hui : le canal n'existe pas, `corrections.equipes` est ignoré et l'import
        // RÉUSSIT (200) en créant le bloc des équipes de la case.
        $sf1 = $this->makeTeam('SF1', sessionsPerWeek: 2);
        $this->makeTeam('SM1', sessionsPerWeek: 2);
        $venue = $this->makeVenue('Léon Jouhaux', canSplit: true);
        $this->makeSlot($venue->getId(), 1, '20:30', capacity: 2);
        $this->scopeGucToClub($this->club->getId());
        $blocksBefore = $this->rowCount('shared_training_block');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Léon Jouhaux', 'jour' => 1, 'debut' => '20:30', 'duree' => 90, 'equipes' => ['SF1', 'SM1'], 'groupe' => 'SM Shooting'],
        ]);

        $invalidCompositions = [
            'moins de 2 entrées' => [$sf1->getId()],
            'un id forgé (aucune équipe)' => [$sf1->getId(), $this->uuid()],
            'un import:<index> hors bornes' => [$sf1->getId(), 'import:99'],
        ];

        foreach ($invalidCompositions as $why => $equipes) {
            $this->scopeGucToClub($this->club->getId());
            $decisions = [['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['equipes' => $equipes]]];
            [$status] = $this->import($parc, $decisions);
            self::assertSame(422, $status, \sprintf('composition « %s » refusée', $why));
            self::assertSame($blocksBefore, $this->rowCount('shared_training_block'), \sprintf('composition « %s » : rien écrit', $why));
        }
    }

    // ───────────────────────── PR A (D4 + D7) — 422 de résolution AGRÉGÉ, « séance commune » ─────────────────────────
    // Le refus de RÉSOLUTION (équipe/gymnase introuvable des lignes cochées, toutes sections) agrège
    // TOUTES les fautes en UNE passe AVANT toute écriture, chaque message nommant l'équipe ET la case.
    // (Les gardes d'ÉCRITURE — occupation, cap, chevauchement — restent fail-fast, non agrégées.)
    // Et le libellé « séance commune n°X » remplace « mutualisation n°X » (les CLÉS du contrat restent
    // `mutualisations`). Deux angles VOULUS du même domaine sensible (pipeline d'import) : l'agrégation
    // (testTheResolutionRefusalAggregatesFaultsAcrossSectionsNamingTeamAndCase) ⇄ le nommage des lignes
    // (testSeanceCommuneFaultNamesItsLineNeverByNumber, testReservationFaultNamesItsLineNeverByNumber,
    // E3). Jumeau ANALYSE : ParcImportAnalyzeTest.

    public function testTheResolutionRefusalAggregatesFaultsAcrossSectionsNamingTeamAndCase(): void
    {
        // SF1 existe ; « SM shooting » (cité par la séance commune) et « U13M1 » (cité par une
        // réservation) sont IGNORÉS à l'étape Équipes (lignes non cochées) → introuvables à l'écriture.
        // DEUX fautes, deux sections → `errors` à 2 entrées, chacune nommant équipe + case ; rien écrit.
        // (La case 0 est une séance commune : elle ne dérive AUCUNE réservation ; la seule réservation
        // dérivée est celle de la case 1, « U13M1 », à l'index 0.)
        $this->makeTeam('SF1', sessionsPerWeek: 2);
        $venue = $this->makeVenue('Léon Jouhaux', canSplit: true);
        $this->makeSlot($venue->getId(), 1, '20:30', capacity: 2);
        $this->scopeGucToClub($this->club->getId());
        $teamsBefore = $this->rowCount('team');
        $blocksBefore = $this->rowCount('shared_training_block');
        $reservationsBefore = $this->rowCount('reservation');

        $parc = $this->parcWithCases([
            ['gymnase' => 'Léon Jouhaux', 'jour' => 1, 'debut' => '20:30', 'duree' => 90, 'equipes' => ['SF1', 'SM shooting'], 'groupe' => 'SM Shooting'],
            ['gymnase' => 'MATEO', 'jour' => 2, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['U13M1']],
        ]);
        // On coche la séance commune ET la réservation, mais PAS les équipes (« SM shooting »/« U13M1 »
        // restent ignorées → introuvables à l'écriture).
        $decisions = [
            ['section' => 'mutualisations', 'index' => 0, 'coche' => true],
            ['section' => 'reservations', 'index' => 0, 'coche' => true],
        ];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(422, $status);
        $errors = $body['errors'] ?? [];
        self::assertCount(2, $errors, 'les fautes de résolution des deux sections sont agrégées en UNE passe');
        $joined = implode(' || ', $errors);
        self::assertStringContainsString('SM shooting', $joined, 'une faute nomme l\'équipe de la séance commune');
        self::assertStringContainsString('U13M1', $joined, 'l\'autre faute nomme l\'équipe de la réservation');
        // E3 — chaque faute agrégée NOMME sa ligne (type + case + gymnase), jamais « n°X ».
        self::assertStringNotContainsString('n°', $joined, 'E3 : plus jamais « n°X » dans un message agrégé');
        self::assertStringContainsString('Séance commune', $joined, 'E3 : la faute de bloc se nomme « Séance commune … »');
        self::assertStringContainsString('Réservation', $joined, 'E3 : la faute de réservation se nomme « Réservation … »');
        self::assertStringContainsString('Léon Jouhaux', $joined, 'E3 : le gymnase de la case est nommé');

        self::assertSame($teamsBefore, $this->rowCount('team'), 'tout-ou-rien : aucune équipe écrite');
        self::assertSame($blocksBefore, $this->rowCount('shared_training_block'), 'tout-ou-rien : aucun bloc écrit');
        self::assertSame($reservationsBefore, $this->rowCount('reservation'), 'tout-ou-rien : aucune réservation écrite');
    }

    public function testSeanceCommuneFaultNamesItsLineNeverByNumber(): void
    {
        // E3 (ex-D7, ADAPTÉ — je suis propriétaire de ce test) — une faute de séance commune se NOMME
        // « Séance commune SF1 + SM shooting · lundi 20:30 · Léon Jouhaux », jamais « séance commune n°X »
        // ni « Mutualisation n°X ». Heure au format HH:MM. Les CLÉS du contrat (`mutualisations`) ne
        // changent pas. ROUGE sur fc13679db : {@see ParcImportExecutor::fail} préfixe encore « %s n°%d ».
        $this->makeTeam('SF1', sessionsPerWeek: 2);
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Léon Jouhaux', 'jour' => 1, 'debut' => '20:30', 'duree' => 90, 'equipes' => ['SF1', 'SM shooting'], 'groupe' => 'SM Shooting'],
        ]);
        $decisions = [['section' => 'mutualisations', 'index' => 0, 'coche' => true]]; // « SM shooting » non cochée → introuvable

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(422, $status);
        $joined = implode(' || ', $body['errors'] ?? []);
        self::assertStringContainsString('Séance commune', $joined, 'E3 : la ligne se nomme « Séance commune … »');
        self::assertStringContainsString('SM shooting', $joined, 'le message NOMME l\'équipe en cause (dans la composition)');
        self::assertStringContainsString('Léon Jouhaux', $joined, 'E3 : le gymnase de la case est nommé');
        self::assertStringContainsString('20:30', $joined, 'E3 : l\'heure est au format HH:MM');
        self::assertStringNotContainsString('n°', $joined, 'E3 : plus jamais « n°X » dans un message serveur');
    }

    public function testReservationFaultNamesItsLineNeverByNumber(): void
    {
        // E3 — une faute de réservation (équipe introuvable) se NOMME « Réservation U13M1 · … · Léon
        // Jouhaux », jamais « réservation n°X ». ROUGE sur fc13679db : {@see ParcImportExecutor::fail}.
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'Léon Jouhaux', 'jour' => 2, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['U13M1']],
        ]);
        // « U13M1 » non cochée à l'étape Équipes → introuvable à l'écriture de SA réservation (cochée).
        $decisions = [['section' => 'reservations', 'index' => 0, 'coche' => true]];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(422, $status);
        $joined = implode(' || ', $body['errors'] ?? []);
        self::assertStringContainsString('Réservation', $joined, 'E3 : la ligne se nomme « Réservation … »');
        self::assertStringContainsString('U13M1', $joined, 'E3 : l\'équipe est nommée');
        self::assertStringContainsString('Léon Jouhaux', $joined, 'E3 : le gymnase est nommé');
        self::assertStringContainsString('18:00', $joined, 'E3 : l\'heure est au format HH:MM');
        self::assertStringNotContainsString('n°', $joined, 'E3 : plus jamais « n°X » dans un message serveur');
    }

    // ───────────────────────── PR A lot 2 (E1 import) — corrections.equipes recompte les séances ─────────────────────────

    public function testCompositionCorrectionRecomputesCreatedTeamSessionsAtImport(): void
    {
        // E1 — SF1 existe ; SM1/SM2 naissent de leurs cases individuelles ET sont ajoutées à la séance
        // commune par `corrections.equipes`. Leurs séances DOIVENT être recomptées (1 indiv + 1 commune
        // = 2) : sans ça, nées à 1 séance, la garde de budget individuel refuse leur réservation
        // individuelle (ReservationGroupOccupancy « uniquement en groupe ») → 422 (le défaut de l'essai
        // fondateur). ROUGE sur fc13679db : pas de recompte → 422, ou sessionsPerWeek=1.
        $this->seedPriorityTiers();
        $sf1 = $this->makeTeam('SF1', sessionsPerWeek: 2);
        $mateo = $this->makeVenue('MATEO', canSplit: false);
        $jouhaux = $this->makeVenue('Léon Jouhaux', canSplit: true);
        $this->makeSlot($mateo->getId(), 2, '18:00', capacity: 1);
        $this->makeSlot($mateo->getId(), 3, '18:00', capacity: 1);
        $this->makeSlot($jouhaux->getId(), 1, '20:30', capacity: 3);
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'MATEO', 'jour' => 2, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],                                                    // Équipes 0 + réservation 0
            ['gymnase' => 'MATEO', 'jour' => 3, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM2']],                                                    // Équipes 1 + réservation 1
            ['gymnase' => 'Léon Jouhaux', 'jour' => 1, 'debut' => '20:30', 'duree' => 90, 'equipes' => ['SF1', 'SM shooting'], 'groupe' => 'SM Shooting'],  // SM shooting = Équipes 3 ; séance commune 0
        ]);
        $decisions = [
            ['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['genre' => 'M']], // crée SM1
            ['section' => 'equipes', 'index' => 1, 'coche' => true, 'corrections' => ['genre' => 'M']], // crée SM2
            ['section' => 'equipes', 'index' => 3, 'coche' => false],                                   // ignore « SM shooting »
            ['section' => 'reservations', 'index' => 0, 'coche' => true],
            ['section' => 'reservations', 'index' => 1, 'coche' => true],
            ['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['equipes' => [$sf1->getId(), 'import:0', 'import:1']]],
        ];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'les équipes ajoutées recomptées, l\'import aboutit : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));

        $sm1 = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SM1']);
        $sm2 = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SM2']);
        self::assertInstanceOf(Team::class, $sm1);
        self::assertInstanceOf(Team::class, $sm2);
        self::assertSame(2, self::getContainer()->get(PlanComposition::class)->socleLinesOf([$sm1->getId()])[$sm1->getId()]->getSessionsPerWeek(), 'SM1 recomptée : 1 individuelle + 1 commune');
        self::assertSame(2, self::getContainer()->get(PlanComposition::class)->socleLinesOf([$sm2->getId()])[$sm2->getId()]->getSessionsPerWeek(), 'SM2 recomptée : 2 séances');
    }

    public function testHandCorrectedSessionsSurviveTheRecompute(): void
    {
        // E1 (garde VERTE, pas un rouge) — une valeur `corrections.seances` posée à la main l'emporte
        // sur le recompte. {@see ParcImportExecutor::sessionsOf} (backend/src/Service/ParcImport/
        // ParcImportExecutor.php) honore DÉJÀ cette précédence : SM1 créée avec seances=5 malgré son
        // ajout à la séance commune. VERT aujourd'hui ET après le recompte E1 (le recompte ne doit pas
        // écraser 5). Verrou, documenté comme tel.
        $this->seedPriorityTiers();
        $sf1 = $this->makeTeam('SF1', sessionsPerWeek: 2);
        $jouhaux = $this->makeVenue('Léon Jouhaux', canSplit: true);
        $this->makeSlot($jouhaux->getId(), 1, '20:30', capacity: 3);
        $this->makeVenue('MATEO', canSplit: false);
        $this->scopeGucToClub($this->club->getId());

        $parc = $this->parcWithCases([
            ['gymnase' => 'MATEO', 'jour' => 2, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']],
            ['gymnase' => 'Léon Jouhaux', 'jour' => 1, 'debut' => '20:30', 'duree' => 90, 'equipes' => ['SF1', 'SM shooting'], 'groupe' => 'SM Shooting'],
        ]);
        $decisions = [
            ['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['genre' => 'M', 'seances' => 5]], // SM1, séances forcées 5
            ['section' => 'equipes', 'index' => 2, 'coche' => false],                                                   // ignore « SM shooting »
            ['section' => 'mutualisations', 'index' => 0, 'coche' => true, 'corrections' => ['equipes' => [$sf1->getId(), 'import:0']]],
        ];

        [$status, $body] = $this->import($parc, $decisions);
        self::assertSame(200, $status, 'import : ' . json_encode($body['errors'] ?? [], \JSON_UNESCAPED_UNICODE));

        $sm1 = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => 'SM1']);
        self::assertInstanceOf(Team::class, $sm1);
        self::assertSame(5, self::getContainer()->get(PlanComposition::class)->socleLinesOf([$sm1->getId()])[$sm1->getId()]->getSessionsPerWeek(), 'la valeur corrigée à la main (5) n\'est jamais écrasée par le recompte');
    }

    /** L'import relève le plafond d'après les cases de l'équipe et le dit, ligne par ligne, dans `dailyCaps`. */
    #[DataProvider('mondayCases')]
    public function testMondayCasesRaiseTheDailyCapAndSayIt(array $cases, int $expectedCap, array $expectedOutcomes): void
    {
        [$status, $body] = $this->importAllCreatable($this->mondayParc($cases, ['SM1']));

        self::assertSame(200, $status, (string) json_encode($body, \JSON_UNESCAPED_UNICODE));
        self::assertSame($expectedCap, $this->capOf('SM1'));
        $lines = $this->dailyCapLinesOf($body, 'SM1');
        self::assertSame($expectedOutcomes, array_column($lines, 'outcome'));
        foreach ($lines as $line) {
            self::assertSame(1, $line['day'], 'le lundi');
            self::assertSame($expectedCap, $line['maxSessionsPerDay']);
        }
        if (\in_array('capped', $expectedOutcomes, true)) {
            self::assertSame(5, $lines[0]['count'], '5 cases le lundi');
        }
    }

    /**
     * Réimporter le même parc ne relève plus rien : les réservations déjà présentes, laissées décochées, n'annoncent
     * rien (seules les lignes cochées comptent, décision fondateur 2026-11-17) ; cochées, elles redisent `overlap`
     * sans `raised`. Jumeau Behat de la ligne décochée : `features/l-import-du-parc-en-un-geste.feature`.
     */
    public function testReimportingTheSameParcRaisesNothingAndRestatesTheStates(): void
    {
        $parc = $this->mondayParc([['09:00', 90], ['18:00', 90], ['18:30', 90]], ['SM1']);
        [$first, $body] = $this->importAllCreatable($parc);
        self::assertSame(200, $first);
        self::assertSame(['raised', 'overlap'], array_column($this->dailyCapLinesOf($body, 'SM1'), 'outcome'));

        // Une seule analyse (limiteur) : au réimport aucune réservation n'est « à créer », les laisser décochées
        // revient à retirer leurs décisions.
        $everyReservationChecked = $this->decisionsFromAnalysis($parc, checkEveryReservation: true);
        $reservationsUnchecked = array_values(array_filter($everyReservationChecked, static fn (array $d): bool => 'reservations' !== $d['section']));
        self::assertSame(3, \count($everyReservationChecked) - \count($reservationsUnchecked), 'les trois réservations du lundi');

        [$second, $again] = $this->import($parc, $reservationsUnchecked);

        self::assertSame(200, $second);
        self::assertSame([], $this->dailyCapLinesOf($again, 'SM1'), 'réservations déjà présentes décochées : rien d\'annoncé');
        self::assertSame(2, $this->capOf('SM1'));

        [$third, $checked] = $this->import($parc, $everyReservationChecked);

        self::assertSame(200, $third);
        self::assertSame(['overlap'], array_column($this->dailyCapLinesOf($checked, 'SM1'), 'outcome'), 'cochées : l\'état est redit, rien n\'est relevé');
        self::assertSame(2, $this->capOf('SM1'));
    }

    /** L'import ne baisse jamais un plafond : une équipe appariée à 3 garde 3 devant deux cases ; à 1, elle est relevée à 2. */
    public function testAnAppariedTeamIsRaisedButNeverLowered(): void
    {
        $three = $this->makeTeam('SM1', sessionsPerWeek: 4);
        self::getContainer()->get(PlanComposition::class)->socleLinesOf([$three->getId()])[$three->getId()]->setMaxSessionsPerDay(3);
        $this->makeTeam('SM2', sessionsPerWeek: 4);
        $this->em->flush();

        // Chaque équipe dans son gymnase : deux équipes sur la même case seraient une case partagée sans
        // groupe, que l'import signale au lieu de l'écrire (rien ne serait relevé).
        $cases = [];
        foreach (['SM1' => 'Palais Neuf', 'SM2' => 'Salle Est'] as $team => $gym) {
            foreach (['09:00', '18:00'] as $start) {
                $cases[] = ['gymnase' => $gym, 'jour' => 1, 'debut' => $start, 'duree' => 90, 'equipes' => [$team]];
            }
        }
        [$status, $body] = $this->importAllCreatable($this->parcWithCases($cases));

        self::assertSame(200, $status, (string) json_encode($body, \JSON_UNESCAPED_UNICODE));
        self::assertSame(3, $this->capOf('SM1'), 'jamais baissé');
        self::assertSame([], $this->dailyCapLinesOf($body, 'SM1'));
        self::assertSame(2, $this->capOf('SM2'), 'appariée, relevée');
        self::assertSame(['raised'], array_column($this->dailyCapLinesOf($body, 'SM2'), 'outcome'));
    }

    /** Un doublé saisi à la main (réservations déjà en base, hors du parc) ne compte pas : seule compte une case du parc soumis. */
    public function testAHandTypedDoubleIsNotCounted(): void
    {
        $team = $this->makeTeam('SM1', sessionsPerWeek: 3);
        $venue = $this->makeVenue('Salle à la main');
        foreach (['09:00', '12:00'] as $start) {
            $this->makeSlot($venue->getId(), 1, $start);
            $this->em->persist((new Reservation)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))->setTeamId($team->getId())
                ->setVenueId($venue->getId())->setDayOfWeek(1)->setStartTime(new DateTimeImmutable($start))->setDurationMinutes(90));
        }
        $this->em->flush();

        [$status, $body] = $this->importAllCreatable($this->mondayParc([['18:00', 90]], ['SM1']));

        self::assertSame(200, $status, (string) json_encode($body, \JSON_UNESCAPED_UNICODE));
        self::assertSame(1, $this->capOf('SM1'));
        self::assertSame([], $this->dailyCapLinesOf($body, 'SM1'));
    }

    /** Une case de groupe compte pour chacun de ses membres : deux cases de groupe le lundi relèvent les deux équipes. */
    public function testAGroupCaseCountsForEachMember(): void
    {
        $this->makeTeam('U9M1', sessionsPerWeek: 2);
        $this->makeTeam('U11F2', sessionsPerWeek: 2);
        $parc = $this->parcWithCases([
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '09:00', 'duree' => 90, 'equipes' => ['U9M1', 'U11F2'], 'groupe' => 'CEC'],
            ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['U9M1', 'U11F2'], 'groupe' => 'CEC'],
        ]);

        [$status, $body] = $this->importAllCreatable($parc);

        self::assertSame(200, $status, (string) json_encode($body, \JSON_UNESCAPED_UNICODE));
        self::assertSame(2, $this->capOf('U9M1'));
        self::assertSame(2, $this->capOf('U11F2'));
    }

    /**
     * NR isolation entre clubs : l'import n'écrit jamais l'équipe d'un AUTRE club. Ni par une cible forgée (refus, rien d'écrit),
     * ni par homonymie (la ligne crée l'équipe de CE club, relevée, l'autre reste à 1).
     */
    public function testDailyCapRaiseNeverTouchesAnotherClubTeam(): void
    {
        $foreign = $this->seedForeignClubWithTeam('SM1');
        $parc = $this->mondayParc([['09:00', 90], ['18:00', 90]], ['SM1']);

        [$forged] = $this->import($parc, [
            ['section' => 'equipes', 'index' => 0, 'coche' => true, 'cibleId' => $foreign['teamId']],
            ['section' => 'reservations', 'index' => 0, 'coche' => true],
            ['section' => 'reservations', 'index' => 1, 'coche' => true],
        ]);
        self::assertSame(422, $forged, 'une cible d\'un autre club est refusée');
        self::assertSame(1, $this->foreignCapOf($foreign), 'cible forgée : l\'équipe de l\'autre club n\'est pas relevée');

        [$status, $body] = $this->importAllCreatable($parc);
        self::assertSame(200, $status, (string) json_encode($body, \JSON_UNESCAPED_UNICODE));
        self::assertSame(2, $this->capOf('SM1'), 'l\'homonyme de ce club est créé et relevé');
        self::assertSame(1, $this->foreignCapOf($foreign), 'homonymie : l\'équipe de l\'autre club reste à 1');
    }

    /**
     * Une cible d'équipe d'une AUTRE SAISON du même club est refusée comme un id inexistant (même 422, même
     * message : pas d'oracle) et l'équipe de l'autre saison n'est jamais relevée. Jumeau : la cible d'un autre
     * club, {@see testDailyCapRaiseNeverTouchesAnotherClubTeam}.
     */
    public function testACibleIdFromAnotherSeasonOfTheSameClubIsRefusedLikeAnUnknownId(): void
    {
        $previousSeason = (new Season)
            ->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-07-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))
            ->setStatus(SeasonStatus::ARCHIVED)->setTransitionData([]);
        $this->em->persist($previousSeason);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $previousSeason->getId());
        SeasonPlanOf::id(self::getContainer(), $previousSeason->getId());
        $oldTeam = (new Team)
            ->setClubId($this->club->getId())->setSeasonId($previousSeason->getId())
            ->setSportCategoryId($this->uuid())->setPriorityTierId(3)
            ->setName('SM1')->setIsActive(true);
        $this->em->persist($oldTeam);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($oldTeam->getSeasonId(), [$oldTeam->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();
        $oldTeamId = $oldTeam->getId();
        $teamsBefore = $this->rowCount('team');

        $parc = $this->mondayParc([['09:00', 90], ['18:00', 90]], ['SM1']);
        // Le reste du parc s'importerait : sans la garde de saison, l'équipe de l'autre saison serait relevée.
        $decisionsTargeting = static fn (string $cibleId): array => [
            ['section' => 'gymnases', 'index' => 0, 'coche' => true],
            ['section' => 'equipes', 'index' => 0, 'coche' => true, 'cibleId' => $cibleId],
            ['section' => 'creneaux', 'index' => 0, 'coche' => true],
            ['section' => 'creneaux', 'index' => 1, 'coche' => true],
            ['section' => 'reservations', 'index' => 0, 'coche' => true],
            ['section' => 'reservations', 'index' => 1, 'coche' => true],
        ];

        [$otherSeason, $otherSeasonBody] = $this->import($parc, $decisionsTargeting($oldTeamId));
        [$unknown, $unknownBody] = $this->import($parc, $decisionsTargeting($this->uuid()));

        self::assertSame(422, $otherSeason, 'une équipe d\'une autre saison du club est refusée : ' . json_encode($otherSeasonBody, \JSON_UNESCAPED_UNICODE));
        self::assertStringContainsString('Équipe introuvable', implode(' ', $otherSeasonBody['errors'] ?? []));
        self::assertSame([$unknown, $unknownBody], [$otherSeason, $otherSeasonBody], 'même réponse qu\'un id inexistant : pas d\'oracle');
        self::assertSame($teamsBefore, $this->rowCount('team'), 'rien écrit');

        $this->em->clear();
        $reloaded = $this->em->getRepository(Team::class)->find($oldTeamId);
        self::assertInstanceOf(Team::class, $reloaded);
        self::assertSame(1, self::getContainer()->get(PlanComposition::class)->socleValuesOfSeason($reloaded->getSeasonId())[$reloaded->getId()]['maxSessionsPerDay'] ?? null, 'l\'équipe de l\'autre saison n\'est pas relevée');
        self::assertSame(2, self::getContainer()->get(PlanComposition::class)->socleValuesOfSeason($reloaded->getSeasonId())[$reloaded->getId()]['sessionsPerWeek'] ?? null, 'ni ses séances');
    }

    // ───────────────────────── Cap payant (grille 20 / 34 / 35+) ─────────────────────────

    /**
     * Offre Club : à 33/34 l'import crée la 34ᵉ équipe ; à 34/34 il refuse la 35ᵉ en 422 nommant
     * le cap Club et Grand club, sans rien écrire.
     */
    public function testAClubOfferImportsTheThirtyFourthTeamThenRefusesTheThirtyFifth(): void
    {
        $this->giveClubOffer();
        for ($i = 1; $i <= 33; ++$i) {
            $this->makeTeam(\sprintf('Existante %02d', $i), 2);
        }
        $this->scopeGucToClub($this->club->getId());

        [$status, $body] = $this->import(
            $this->parcWithCases([['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']]]),
            [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['genre' => 'M']]],
        );
        self::assertSame(200, $status, 'à 33/34, l\'offre Club crée la 34ᵉ équipe : ' . json_encode($body, \JSON_UNESCAPED_UNICODE));
        $this->scopeGucToClub($this->club->getId());
        self::assertSame(34, $this->rowCount('team'));

        [$status, $body] = $this->import(
            $this->parcWithCases([['gymnase' => 'Palais Neuf', 'jour' => 2, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SF1']]]),
            [['section' => 'equipes', 'index' => 0, 'coche' => true, 'corrections' => ['genre' => 'F']]],
        );
        self::assertSame(422, $status, 'à 34/34, la 35ᵉ équipe est refusée');
        $message = (string) json_encode($body, \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Votre palier permet 34 équipes — le palier suivant retire la limite.', $message, 'le refus dit le plafond du palier 2 et que le suivant n\'a pas de limite');
        $this->scopeGucToClub($this->club->getId());
        self::assertSame(34, $this->rowCount('team'), 'le refus n\'écrit rien');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $hasher = $container->get('security.user_password_hasher');

        $uid = uniqid('', true);

        $this->club = (new Club)
            ->setName('Parc Exec Club ' . $uid)->setSlug('parc-exec-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);

        $this->user = new User;
        $this->user->setEmail('parcexec' . $uid . '@test.com');
        $this->user->setFirstName('Parc');
        $this->user->setLastName('Exec');
        $this->user->setPasswordHash($hasher->hashPassword($this->user, 'Password123!'));
        $this->em->persist($this->user);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());

        $cu = new ClubUser;
        $cu->setClubId($this->club->getId())->setUserId($this->user->getId())->setRole('admin')->setIsActive(true);
        $this->em->persist($cu);

        $this->season = new Season;
        $this->season->setClubId($this->club->getId())->setName('2026-2027')
            ->setStartDate(new DateTimeImmutable('2026-07-01'))->setEndDate(new DateTimeImmutable('2027-06-30'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($this->season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());

        $this->provisionSeasonPlan($this->season);

        $this->token = $container->get(JWTTokenManagerInterface::class)->create($this->user);
    }

    /**
     * Un parc-v2 vide recevable — chaque test remplit ses cases.
     *
     * @return array<string, mixed>
     */
    private function emptyParc(): array
    {
        return ['format' => 'parc-v2', 'gymnases' => [], 'cases' => []];
    }

    /**
     * @param list<array<string, mixed>> $cases
     *
     * @return array<string, mixed>
     */
    private function parcWithCases(array $cases): array
    {
        $parc = $this->emptyParc();
        $parc['cases'] = $cases;
        $gyms = [];
        foreach ($cases as $case) {
            $gyms[(string) $case['gymnase']] = true;
        }
        $parc['gymnases'] = array_map(static fn (string $nom): array => ['nom' => $nom], array_keys($gyms));

        return $parc;
    }

    /**
     * @return array<string, mixed>
     */
    private function oneTeamCaseParc(): array
    {
        return $this->parcWithCases([['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => '18:00', 'duree' => 90, 'equipes' => ['SM1']]]);
    }

    /**
     * Charge une sortie de chatbot réelle (fixtures/parc) comme payload parc-v2.
     *
     * @return array<string, mixed>
     */
    private function fixtureParc(string $name): array
    {
        $raw = (string) file_get_contents(__DIR__ . '/../../Fixtures/parc/' . $name);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded, 'le fixture ' . $name . ' doit décoder en objet');

        return $decoded;
    }

    /**
     * POST `{payload, decisions}` sur l'endpoint d'import.
     *
     * @param array<string, mixed>       $parc
     * @param list<array<string, mixed>> $decisions
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function import(array $parc, array $decisions, ?string $token = null, ?string $seasonId = null): array
    {
        $body = (string) json_encode(['payload' => $parc, 'decisions' => $decisions], \JSON_THROW_ON_ERROR);
        $this->client->request(
            'POST',
            '/api/clubs/' . $this->club->getId() . '/parc-import',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->token), 'CONTENT_TYPE' => 'application/json', 'HTTP_X_SEASON_ID' => $seasonId ?? $this->season->getId()],
            $body,
        );
        $response = $this->client->getResponse();
        $decoded = json_decode((string) $response->getContent(), true);

        return [$response->getStatusCode(), \is_array($decoded) ? $decoded : []];
    }

    /**
     * POST d'un corps BRUT sur l'endpoint d'import (pour les bornes octets : le contrôleur refuse le
     * corps AVANT tout parse).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function importRaw(string $body): array
    {
        $this->client->request(
            'POST',
            '/api/clubs/' . $this->club->getId() . '/parc-import',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token, 'CONTENT_TYPE' => 'application/json', 'HTTP_X_SEASON_ID' => $this->season->getId()],
            $body,
        );
        $response = $this->client->getResponse();
        $decoded = json_decode((string) $response->getContent(), true);

        return [$response->getStatusCode(), \is_array($decoded) ? $decoded : []];
    }

    /**
     * Analyse d'abord le parc pour connaître les lignes dérivées, coche toutes celles « à créer », puis
     * importe — le geste réel du gestionnaire sur un parc entièrement neuf.
     *
     * @param array<string, mixed> $parc
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function importAllCreatable(array $parc): array
    {
        return $this->import($parc, $this->decisionsFromAnalysis($parc));
    }

    /**
     * Décisions tirées de l'analyse HTTP : toutes les lignes « à créer » cochées ; `$checkEveryReservation` coche
     * aussi les réservations déjà présentes (réimport où le gestionnaire recoche tout). Un appel au limiteur
     * `parc_import` (5 par 15 min en test).
     *
     * @param array<string, mixed> $parc
     *
     * @return list<array<string, mixed>>
     */
    private function decisionsFromAnalysis(array $parc, bool $checkEveryReservation = false): array
    {
        // On passe par l'analyse HTTP pour obtenir les statuts dérivés et cocher les « à créer ».
        $this->client->request(
            'POST',
            '/api/clubs/' . $this->club->getId() . '/parc-import/analyze',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token, 'CONTENT_TYPE' => 'application/json', 'HTTP_X_SEASON_ID' => $this->season->getId()],
            (string) json_encode($parc, \JSON_THROW_ON_ERROR),
        );
        $analyze = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($analyze);

        $decisions = [];
        foreach ((array) ($analyze['sections'] ?? []) as $section => $lines) {
            foreach (\is_array($lines) ? $lines : [] as $i => $line) {
                if (!\is_array($line)) {
                    continue;
                }
                $everyReservation = $checkEveryReservation && 'reservations' === $section;
                if (!$everyReservation && 'aCreer' !== ($line['statut'] ?? null)) {
                    continue;
                }
                $decision = ['section' => $section, 'index' => $i, 'coche' => true];
                // PR2 — le genre est OBLIGATOIRE à la création d'une équipe : on tranche l'aperçu comme
                // le gestionnaire (le genre suggéré s'il y en a un, sinon MIXTE à défaut de motif clair).
                if ('equipes' === $section) {
                    $genre = \is_string($line['suggestedGender'] ?? null) ? $line['suggestedGender'] : 'MIXTE';
                    $decision['corrections'] = ['genre' => $genre];
                }
                $decisions[] = $decision;
            }
        }

        return $decisions;
    }

    /**
     * Un parc dont chaque case du lundi, au même gymnase neuf, porte les équipes données.
     *
     * @param list<array{0: string, 1: int}> $cases début et durée
     * @param list<string>                   $teams
     *
     * @return array<string, mixed>
     */
    private function mondayParc(array $cases, array $teams): array
    {
        $parcCases = [];
        foreach ($cases as [$start, $duration]) {
            foreach ($teams as $team) {
                $parcCases[] = ['gymnase' => 'Palais Neuf', 'jour' => 1, 'debut' => $start, 'duree' => $duration, 'equipes' => [$team]];
            }
        }

        return $this->parcWithCases($parcCases);
    }

    /** Le plafond de séances par jour de l'équipe de CE club qui porte ce nom. */
    private function capOf(string $teamName): int
    {
        $this->scopeGucToClub($this->club->getId());
        $this->em->clear();
        $team = $this->em->getRepository(Team::class)->findOneBy(['clubId' => $this->club->getId(), 'name' => $teamName]);
        self::assertInstanceOf(Team::class, $team, $teamName . ' existe');

        return self::getContainer()->get(PlanComposition::class)->socleLinesOf([$team->getId()])[$team->getId()]->getMaxSessionsPerDay();
    }

    /** @param array{teamId: string, clubId: string} $foreign */
    private function foreignCapOf(array $foreign): int
    {
        // Lecture SQL sous le GUC de l'autre club : le filtre Doctrine reste réglé sur le club de la dernière requête.
        $this->scopeGucToClub($foreign['clubId']);
        $cap = $this->em->getConnection()->fetchOne('SELECT l.max_sessions_per_day FROM plan_team l JOIN schedule_plan p ON p.id = l.schedule_plan_id AND p.type = \'SEASON\' WHERE l.team_id = ?', [$foreign['teamId']]);
        $this->scopeGucToClub($this->club->getId());
        self::assertNotFalse($cap, 'l\'équipe de l\'autre club existe toujours');

        return (int) $cap;
    }

    /**
     * Les lignes `dailyCaps` de la réponse qui nomment cette équipe.
     *
     * @param array<string, mixed> $body
     *
     * @return list<array<string, mixed>>
     */
    private function dailyCapLinesOf(array $body, string $teamName): array
    {
        self::assertArrayHasKey('dailyCaps', $body, 'la réponse d\'exécution porte `dailyCaps`');
        self::assertIsArray($body['dailyCaps']);

        return array_values(array_filter($body['dailyCaps'], static fn (mixed $line): bool => \is_array($line) && $teamName === ($line['teamName'] ?? null)));
    }

    private function makeVenue(string $name, bool $canSplit = false): Venue
    {
        $this->scopeGucToClub($this->club->getId());
        $venue = $this->newVenue($this->club->getId(), $this->season->getId(), $name)->setIsActive(true)->setCanSplit($canSplit);
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    private function makeSlot(string $venueId, int $day, string $start, int $capacity = 1): void
    {
        $this->scopeGucToClub($this->club->getId());
        $slot = (new VenueTrainingSlot)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))->setVenueId($venueId)
            ->setDayOfWeek($day)->setStartTime(new DateTimeImmutable($start))->setDurationMinutes(90)->setCapacity($capacity);
        $this->em->persist($slot);
        $this->em->flush();
    }

    private function makeTeam(string $name, int $sessionsPerWeek): Team
    {
        $this->scopeGucToClub($this->club->getId());
        $team = (new Team)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSportCategoryId($this->uuid())->setPriorityTierId(3)
            ->setName($name)->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => $sessionsPerWeek]]);
        $this->em->flush();

        return $team;
    }

    /**
     * Un club TIERS avec un gymnase — pour prouver qu'un `cibleId` hors tenant est refusé.
     *
     * @return array{venueId: string}
     */
    private function seedForeignClubWithVenue(string $venueName): array
    {
        $uid = uniqid('', true);
        $otherClub = (new Club)
            ->setName('Autre ' . $uid)->setSlug('autre-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($otherClub);
        $this->em->flush();

        $this->scopeGucToClub($otherClub->getId());
        $otherSeason = (new Season)
            ->setClubId($otherClub->getId())->setName('2026-2027')
            ->setStartDate(new DateTimeImmutable('2026-07-01'))->setEndDate(new DateTimeImmutable('2027-06-30'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($otherSeason);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $otherSeason->getId());

        $venue = $this->newVenue($otherClub->getId(), $otherSeason->getId(), $venueName)->setIsActive(true);
        $this->em->persist($venue);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());

        return ['venueId' => $venue->getId()];
    }

    /**
     * Un club TIERS avec une équipe — pour prouver qu'un `cibleId` d'équipe hors tenant est refusé.
     *
     * @return array{teamId: string, clubId: string}
     */
    private function seedForeignClubWithTeam(string $teamName): array
    {
        $uid = uniqid('', true);
        $otherClub = (new Club)
            ->setName('Autre ' . $uid)->setSlug('autre-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($otherClub);
        $this->em->flush();

        $this->scopeGucToClub($otherClub->getId());
        $otherSeason = (new Season)
            ->setClubId($otherClub->getId())->setName('2026-2027')
            ->setStartDate(new DateTimeImmutable('2026-07-01'))->setEndDate(new DateTimeImmutable('2027-06-30'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($otherSeason);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $otherSeason->getId());

        $team = (new Team)
            ->setClubId($otherClub->getId())->setSeasonId($otherSeason->getId())
            ->setSportCategoryId($this->uuid())->setPriorityTierId(3)
            ->setName($teamName)->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());

        return ['teamId' => $team->getId(), 'clubId' => $otherClub->getId()];
    }

    /**
     * Les deux équipes et le gymnase (créneaux mercredi et jeudi) qu'un groupe mutualisé occupe.
     *
     * @return list<Team>
     */
    private function seedGroupTeamsAndVenue(): array
    {
        $teams = [$this->makeTeam('U9M1', sessionsPerWeek: 3), $this->makeTeam('U11F2', sessionsPerWeek: 3)];
        $venue = $this->makeVenue('Gymnase Mateo', canSplit: true);
        $this->makeSlot($venue->getId(), 3, '16:00', capacity: 2);
        $this->makeSlot($venue->getId(), 4, '16:00', capacity: 2);

        return $teams;
    }

    /**
     * Un groupe du socle déjà en base, `updated_at` reculé par pointage SQL pour que tout `touch()` se voie.
     */
    private function seedExistingBlock(?string $label, int $commonSessions = 1): SharedTrainingBlock
    {
        $teams = $this->seedGroupTeamsAndVenue();
        $this->scopeGucToClub($this->club->getId());
        $block = (new SharedTrainingBlock)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))->setCommonSessions($commonSessions)->setLabel($label);
        $this->em->persist($block);
        foreach ($teams as $team) {
            $this->em->persist((new SharedTrainingBlockTeam)
                ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
                ->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))->setBlockId($block->getId())->setTeamId($team->getId()));
        }
        $this->em->flush();
        $this->em->getConnection()->executeStatement(
            'UPDATE shared_training_block SET updated_at = :past WHERE id = :id',
            ['past' => self::BLOCK_PAST_UPDATE, 'id' => $block->getId()],
        );
        $this->em->clear();

        return $block;
    }

    /**
     * La case parc-v2 du groupe de `seedGroupTeamsAndVenue`.
     *
     * @return array<string, mixed>
     */
    private function groupCase(string $groupe, int $day = 3): array
    {
        return ['gymnase' => 'Gymnase Mateo', 'jour' => $day, 'debut' => '16:00', 'duree' => 90, 'equipes' => ['U9M1', 'U11F2'], 'groupe' => $groupe];
    }

    private function reloadBlock(string $blockId): SharedTrainingBlock
    {
        $this->scopeGucToClub($this->club->getId());
        $this->em->clear();
        $block = $this->em->getRepository(SharedTrainingBlock::class)->find($blockId);
        self::assertInstanceOf(SharedTrainingBlock::class, $block);

        return $block;
    }

    private function onlyBlockOfTheClub(): SharedTrainingBlock
    {
        $this->scopeGucToClub($this->club->getId());
        $this->em->clear();
        $blocks = $this->em->getRepository(SharedTrainingBlock::class)->findBy(['clubId' => $this->club->getId()]);
        self::assertCount(1, $blocks, 'les cases d\'un même groupe ne font qu\'un seul groupe');

        return $blocks[0];
    }

    private function wasTouched(SharedTrainingBlock $block): bool
    {
        return $block->getUpdatedAt() > new DateTimeImmutable(self::BLOCK_PAST_UPDATE);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{crees: int, apparies: int, misAJour: int}
     */
    private function blockCounters(array $body): array
    {
        $recap = $body['recap']['mutualisations'];

        return ['crees' => $recap['crees'], 'apparies' => $recap['apparies'], 'misAJour' => $recap['misAJour']];
    }

    /**
     * Un gestionnaire d'un AUTRE club : un vrai compte, membre admin chez lui avec sa saison, étranger ici.
     *
     * @return array{token: string, seasonId: string}
     */
    private function managerOfAnotherClub(): array
    {
        $container = self::getContainer();
        $uid = uniqid('', true);
        $otherClub = (new Club)
            ->setName('Autre ' . $uid)->setSlug('autre-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($otherClub);
        $outsider = new User;
        $outsider->setEmail('outsider' . $uid . '@test.com');
        $outsider->setFirstName('Out');
        $outsider->setLastName('Sider');
        $outsider->setPasswordHash($container->get('security.user_password_hasher')->hashPassword($outsider, 'Password123!'));
        $this->em->persist($outsider);
        $this->em->flush();

        $this->scopeGucToClub($otherClub->getId());
        $this->em->persist((new ClubUser)->setClubId($otherClub->getId())->setUserId($outsider->getId())->setRole('admin')->setIsActive(true));
        $otherSeason = (new Season)
            ->setClubId($otherClub->getId())->setName('2026-2027')
            ->setStartDate(new DateTimeImmutable('2026-07-01'))->setEndDate(new DateTimeImmutable('2027-06-30'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($otherSeason);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $otherSeason->getId());
        $seasonId = $otherSeason->getId();
        $this->scopeGucToClub($this->club->getId());

        return ['token' => $container->get(JWTTokenManagerInterface::class)->create($outsider), 'seasonId' => $seasonId];
    }

    /**
     * Un club TIERS avec un groupe du socle : la cible d'un `cibleId` forgé.
     *
     * @return array{clubId: string, blockId: string}
     */
    private function seedForeignClubWithBlock(string $label): array
    {
        $uid = uniqid('', true);
        $otherClub = (new Club)
            ->setName('Autre ' . $uid)->setSlug('autre-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($otherClub);
        $this->em->flush();

        $this->scopeGucToClub($otherClub->getId());
        $otherSeason = (new Season)
            ->setClubId($otherClub->getId())->setName('2026-2027')
            ->setStartDate(new DateTimeImmutable('2026-07-01'))->setEndDate(new DateTimeImmutable('2027-06-30'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($otherSeason);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $otherSeason->getId());

        $block = (new SharedTrainingBlock)
            ->setClubId($otherClub->getId())->setSeasonId($otherSeason->getId())
            ->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $otherSeason->getId()))->setCommonSessions(1)->setLabel($label);
        $this->em->persist($block);
        $this->em->flush();
        $this->scopeGucToClub($this->club->getId());

        return ['clubId' => $otherClub->getId(), 'blockId' => $block->getId()];
    }

    private function viewerToken(): string
    {
        $container = self::getContainer();
        $hasher = $container->get('security.user_password_hasher');
        $uid = uniqid('', true);

        $viewer = new User;
        $viewer->setEmail('viewer' . $uid . '@test.com');
        $viewer->setFirstName('View');
        $viewer->setLastName('Only');
        $viewer->setPasswordHash($hasher->hashPassword($viewer, 'Password123!'));
        $this->em->persist($viewer);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());
        $cu = new ClubUser;
        $cu->setClubId($this->club->getId())->setUserId($viewer->getId())->setRole('member')->setIsActive(true);
        $this->em->persist($cu);
        $this->em->flush();

        return $container->get(JWTTokenManagerInterface::class)->create($viewer);
    }

    /** Pose l'offre complète au palier 2 (34 équipes), réglée pour la saison du test. */
    private function giveClubOffer(): void
    {
        $this->subscribeClub($this->club->getId(), SeasonResolver::seasonYear($this->season->getStartDate()), 'complete', 'palier-2');
    }

    private function rowCount(string $table): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE club_id = :c',
            ['c' => $this->club->getId()],
        );
    }

    private function reservationCountOnVenue(string $venueId): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM reservation WHERE club_id = :c AND venue_id = :v',
            ['c' => $this->club->getId(), 'v' => $venueId],
        );
    }

    private function uuid(): string
    {
        return \sprintf(
            '%04x%04x-%04x-4%03x-8%03x-%04x%04x%04x',
            random_int(0, 0xFFFF),
            random_int(0, 0xFFFF),
            random_int(0, 0xFFFF),
            random_int(0, 0xFFF),
            random_int(0, 0xFFF),
            random_int(0, 0xFFFF),
            random_int(0, 0xFFFF),
            random_int(0, 0xFFFF),
        );
    }

    /**
     * Les 5 rangs de référence (mapping canonique label→id), idempotents : `priority_tier` est GLOBAL.
     * Patron {@see FfbbExcelImporterTest::seedPriorityTiers}.
     */
    private function seedPriorityTiers(): void
    {
        foreach ([[1, 'S', 'Elite'], [2, 'A', 'Régional+'], [3, 'B', 'Régional'], [4, 'C', 'Départemental'], [5, 'D', 'Loisir']] as [$id, $label, $name]) {
            if ($this->em->getRepository(PriorityTier::class)->find($id) instanceof PriorityTier) {
                continue;
            }
            $tier = (new PriorityTier)->setId($id)->setLabel($label)->setName($name)
                ->setColor('#000000')->setOrToolsWeight(1)->setDefaultMinSessions(1);
            $this->em->persist($tier);
        }
        $this->em->flush();
    }

    private function tierIdForLabel(string $label): int
    {
        $tier = $this->em->getRepository(PriorityTier::class)->findOneBy(['label' => $label]);
        self::assertInstanceOf(PriorityTier::class, $tier, \sprintf('le rang « %s » doit être seedé', $label));

        return $tier->getId();
    }
}
