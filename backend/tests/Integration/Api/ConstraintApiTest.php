<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Constraint;
use App\Entity\PriorityTier;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\Gender;
use App\Enum\RuleIntensity;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Tests\ComposesPlanConstraintsTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[Group('integration')]
final class ConstraintApiTest extends WebTestCase
{
    use ComposesPlanConstraintsTrait;
    use CreatesPeopleAndPlacesTrait;
    use ProvisionsPeriodPlanTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private UserPasswordHasherInterface $passwordHasher;

    private Club $club;

    private User $user;

    private Season $season;

    /** @return iterable<string, array{string, string}> */
    public static function invalidEnumValues(): iterable
    {
        yield 'family' => ['family', 'DAYS'];
        yield 'scope' => ['scope', 'CLUBS'];
        yield 'ruleType' => ['ruleType', 'HARDER'];
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function familySwitchesAroundSeasonSlots(): iterable
    {
        yield 'une règle permanente vers « garder ses créneaux »' => ['DAY', 'SEASON_SLOTS', false];
        yield 'une règle datée vers « garder ses créneaux »' => ['DAY', 'SEASON_SLOTS', true];
        yield '« garder ses créneaux » vers une autre famille' => ['SEASON_SLOTS', 'DAY', true];
    }

    public function testCreateConstraint(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $client->request('POST', '/api/constraints', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'No Saturday Practice',
            'description' => 'Teams cannot practice on Saturdays',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [6]],
            'isActive' => true,
            'sortOrder' => 1,
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(201);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertArrayHasKey('id', $data);
        self::assertSame('No Saturday Practice', $data['name']);
        self::assertSame('CLUB', $data['scope']);
        self::assertSame('DAY', $data['family']);
        self::assertSame('HARD', $data['ruleType']);
        self::assertSame(['forbiddenDays' => [6]], $data['config']);
        self::assertTrue($data['isActive']);
        self::assertSame(1, $data['sortOrder']);
    }

    /**
     * AUD-BCK-12 — axe *constraint semantics* : une valeur d'enum fautive est REFUSÉE,
     * jamais silencieusement corrigée.
     *
     * Le finding annonçait un repli silencieux (`family` fautif → TIME) atteignable par
     * l'API. Mesure faite, il ne l'est pas : `ConstraintInput` porte `Assert\Choice` sur
     * les trois champs et le validateur rend 422 avant le processeur. Ce test épingle la
     * garantie qui compte — celle du bord — plutôt que le détail d'implémentation qui la
     * rend vraie.
     *
     * ⚑ Ce qui serait perdu sans elle : « DAYS » deviendrait une contrainte TIME,
     * enregistrée et envoyée au solveur. Le gestionnaire poserait une règle de JOUR et
     * obtiendrait une règle d'HEURE — honorée, cohérente, et fausse. C'est le motif
     * « déclaré ≠ effectif » que SEC-13 a tué sur `config`.
     *
     * ⚠ Ce test tourne dans `backend-tests`, PAS dans le job `blocking-tests` (§4) : il
     * bloque le merge via le contexte requis « Backend Tests (suite + couverture) », mais ne gate pas
     * `build-docker` et son verdict tombe après celui du gate.
     */
    #[DataProvider('invalidEnumValues')]
    public function testAnInvalidEnumValueIsRefusedNeverSilentlyCoerced(string $field, string $value): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $payload = [
            'name' => 'Typo',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [6]],
            'isActive' => true,
            'sortOrder' => 1,
        ];
        $payload[$field] = $value;

        $client->request('POST', '/api/constraints', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode($payload, \JSON_THROW_ON_ERROR));

        self::assertSame(422, $client->getResponse()->getStatusCode(), \sprintf(
            'Une valeur « %s » sur %s doit être REFUSÉE. Si elle passe, elle a été corrigée en silence : '
            . 'la contrainte enregistrée ne sera pas celle que le gestionnaire a demandée.',
            $value,
            $field,
        ));
        self::assertStringContainsString($field, (string) $client->getResponse()->getContent(), 'La réponse doit NOMMER le champ fautif — sans quoi la typo se corrige à l\'aveugle.');
    }

    /**
     * Axe *constraint semantics* — le cran `BONUS` a été retiré du produit : il n'a jamais eu de
     * sémantique propre (ni poids, ni branche moteur) et n'est plus une valeur d'enum.
     *
     * ⚑ Le comportement d'AVANT : `ruleType: "BONUS"` était accepté à l'écriture puis normalisé en
     * silence en `PREFERRED` par le moteur. Le gestionnaire posait un cran qui n'existait pas et en
     * obtenait un autre, sans le savoir. Désormais la valeur est refusée à la SOURCE : un 422 qui
     * nomme le champ fautif, jamais une transformation muette.
     *
     * Falsifiable : remettre le case `BONUS` dans `RuleIntensity` fait repasser cette écriture
     * en 201 (le `Assert\Choice` dérivé de `values()` l'admet de nouveau) — le test rougit ; le
     * retirer le rend vert.
     *
     * ⚠ Comme sa sœur ci-dessus, ce test tourne dans `backend-tests`, PAS dans `blocking-tests` (§4).
     */
    public function testBonusRuleTypeIsRefusedSinceItWasRemovedFromTheProduct(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $client->request('POST', '/api/constraints', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Cran retiré',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'BONUS',
            'config' => ['forbiddenDays' => [6]],
            'isActive' => true,
            'sortOrder' => 1,
        ], \JSON_THROW_ON_ERROR));

        self::assertSame(422, $client->getResponse()->getStatusCode(), 'Un ruleType « BONUS » — cran retiré du produit — doit être REFUSÉ, jamais accepté puis normalisé en silence.');
        self::assertStringContainsString('ruleType', (string) $client->getResponse()->getContent(), 'La réponse doit NOMMER le champ fautif.');
    }

    /**
     * Axe *constraint semantics* — « on ne verrouille que les créneaux » : le cran `LOCK` a été
     * retiré des CONTRAINTES de bout en bout (ALIGN-18). Il n'est plus une valeur d'enum.
     *
     * ⚑ Le comportement d'AVANT : `ruleType: "LOCK"` était accepté à l'écriture puis traité
     * exactement comme `HARD` par le moteur (mapping silencieux). Le gestionnaire posait un cran
     * « verrouillé » qui n'existait plus et obtenait un dur, sans le savoir. Désormais la valeur
     * est refusée à la SOURCE : un 422 qui nomme le champ fautif, jamais une normalisation muette.
     *
     * Falsifiable : remettre le case `LOCK` dans `RuleIntensity` fait repasser cette écriture
     * en 201 (le `Assert\Choice` dérivé de `values()` l'admet de nouveau) — le test rougit ; le
     * retirer le rend vert.
     *
     * ⚠ Contrairement à sa sœur `testBonusRuleTypeIsRefused…`, ce test est BLOQUANT : il est listé
     * comme step nommé du job `blocking-tests` (ci.yml, `docs/testing/blocking-tests.md`) et porte
     * donc `#[Group('phase1')]` au niveau de la méthode.
     */
    #[Group('phase1')]
    public function testLockRuleTypeIsRefused(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $client->request('POST', '/api/constraints', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Cran verrouillé retiré',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'LOCK',
            'config' => ['forbiddenDays' => [6]],
            'isActive' => true,
            'sortOrder' => 1,
        ], \JSON_THROW_ON_ERROR));

        self::assertSame(422, $client->getResponse()->getStatusCode(), 'Un ruleType « LOCK » — cran retiré des contraintes — doit être REFUSÉ, jamais accepté puis traité comme HARD en silence.');
        self::assertStringContainsString('ruleType', (string) $client->getResponse()->getContent(), 'La réponse doit NOMMER le champ fautif.');
    }

    /**
     * AUD-BCK-13 — un gymnase inconnu dans le `config` est REFUSÉ à l'écriture.
     *
     * ⚑ Mesuré côté moteur avant d'écrire le correctif : un `forcedVenueId` qui ne
     * correspond à aucun gymnase fait forcer à 0 TOUTES les affectations de l'équipe
     * (« quand un gymnase est imposé, tous les autres sont fixés à 0 » — et aucun n'est
     * celui-là). Le solve rend `completed` avec **zéro créneau**, l'équipe absente.
     *
     * ⚠ Et le diagnostic désigne les mauvaises causes : « déjà occupés par des équipes plus
     * prioritaires, ou en conflit avec ses contraintes (coach indisponible, gymnase fermé,
     * jour interdit) ». Quatre pistes, toutes fausses. Le gestionnaire chercherait une
     * indisponibilité qui n'existe pas.
     *
     * Le refus à l'écriture supprime l'état plutôt que d'espérer qu'un diagnostic le
     * rattrape — d'autant que celui-ci, ici, ment.
     */
    public function testAConstraintCannotImposeAVenueThatDoesNotExist(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $client->request('POST', '/api/constraints', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Impose un gymnase fantôme',
            'scope' => 'TEAM',
            'scopeTargetId' => '11111111-1111-4111-8111-111111111111',
            'family' => 'FACILITY',
            'ruleType' => 'HARD',
            'config' => ['forcedVenueId' => '00000000-0000-4000-8000-000000000000'],
            'isActive' => true,
            'sortOrder' => 1,
        ], \JSON_THROW_ON_ERROR));

        self::assertSame(422, $client->getResponse()->getStatusCode(), 'Un gymnase inexistant doit être refusé : la contrainte rendrait l\'équipe impossible à placer, et le diagnostic du moteur accuserait autre chose.');
        self::assertStringContainsString('forcedVenueId', (string) $client->getResponse()->getContent(), 'La réponse doit NOMMER la clé fautive.');
    }

    /**
     * ALIGN-21 — une disponibilité de coach ciblée par GROUPE est refusée à l'écriture.
     *
     * La résolution de tag ne produit que des lignes d'ÉQUIPE
     * (`ScheduleConstraintBuilder::serializeUnifiedConstraints`) : une famille
     * `COACH_AVAILABILITY` ciblée par `targetTag` était acceptée (201) puis n'émettait
     * AUCUNE ligne moteur — le motif « déclaré ≠ effectif ». Le refus à la source NOMME
     * la clé fautive, jamais un 201 muet suivi d'un solve qui ignore la règle.
     */
    public function testACoachAvailabilityTargetedByTagIsRefused(): void
    {
        $status = $this->postConstraint([
            'name' => 'Indispo d\'un groupe de coachs',
            'scope' => 'COACH',
            'scopeTargetId' => '11111111-1111-4111-8111-111111111111',
            'family' => 'COACH_AVAILABILITY',
            'ruleType' => 'HARD',
            'config' => ['unavailableDays' => [5], 'targetTag' => 'JEUNE'],
        ]);

        self::assertSame(422, $status, 'Un ciblage par groupe sur une disponibilité de coach serait sans effet — il doit être refusé, jamais accepté en silence.');
        self::assertStringContainsString('targetTag', (string) $this->client->getResponse()->getContent(), 'La réponse doit NOMMER la clé fautive.');
    }

    /**
     * D1 — « préférer ce gymnase » (preferredVenueId) est TOUJOURS une préférence :
     * l'obligatoire, c'est « impose » (forcedVenueId). Une préférence de gymnase épinglée
     * HARD|LOCK est refusée à la SOURCE, à la création…
     */
    public function testAPreferredVenueCannotBeCreatedMandatory(): void
    {
        $venue = $this->createVenue();
        $status = $this->postConstraint([
            'name' => 'Préfère mais obligatoire',
            'scope' => 'TEAM',
            'scopeTargetId' => '11111111-1111-4111-8111-111111111111',
            'family' => 'FACILITY',
            'ruleType' => 'HARD',
            'config' => ['preferredVenueId' => $venue->getId()],
        ]);

        self::assertSame(422, $status);
        self::assertStringContainsString('préférence de gymnase', (string) $this->client->getResponse()->getContent());
    }

    /** …ET à la mise à jour qui BASCULE la règle d'une préférence de gymnase en HARD. */
    public function testChangingAPreferredVenueRuleToMandatoryIsRefused(): void
    {
        $venue = $this->createVenue();
        $constraint = $this->createFacilityConstraint(RuleIntensity::PREFERRED, ['preferredVenueId' => $venue->getId()]);

        $this->client->loginUser($this->user);
        // PUT = remplacement complet (le DTO exige name/scope/family/ruleType) : on renvoie
        // l'identité, on ne change QUE la règle → HARD sur une préférence de gymnase.
        $this->client->request('PUT', \sprintf('/api/constraints/%s', $constraint->getId()), [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Gymnase D1',
            'scope' => 'TEAM',
            'scopeTargetId' => '11111111-1111-4111-8111-111111111111',
            'family' => 'FACILITY',
            'ruleType' => 'HARD',
            'config' => ['preferredVenueId' => $venue->getId()],
        ], \JSON_THROW_ON_ERROR));

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('préférence de gymnase', (string) $this->client->getResponse()->getContent());
    }

    /** …ET à la mise à jour qui AJOUTE la clé preferredVenueId à une règle déjà HARD (impose). */
    public function testAddingAPreferredVenueKeyToAMandatoryRuleIsRefused(): void
    {
        $venue = $this->createVenue();
        $constraint = $this->createFacilityConstraint(RuleIntensity::HARD, ['forcedVenueId' => $venue->getId()]);

        $this->client->loginUser($this->user);
        // La règle reste HARD, mais le config bascule d'un « impose » (forcedVenueId) à une
        // « préférence » (preferredVenueId) : l'état final FACILITY+preferredVenueId+HARD est refusé.
        $this->client->request('PUT', \sprintf('/api/constraints/%s', $constraint->getId()), [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Gymnase D1',
            'scope' => 'TEAM',
            'scopeTargetId' => '11111111-1111-4111-8111-111111111111',
            'family' => 'FACILITY',
            'ruleType' => 'HARD',
            'config' => ['preferredVenueId' => $venue->getId()],
        ], \JSON_THROW_ON_ERROR));

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('préférence de gymnase', (string) $this->client->getResponse()->getContent());
    }

    /**
     * P2-29 — la NOUVELLE forme de ciblage (`targetTags` INTERSECTION, `excludeTags` UNION
     * soustraite) est acceptée à l'écriture quand elle désigne au moins une équipe.
     */
    public function testNewFormTargetTagsIsAcceptedWhenItResolves(): void
    {
        $this->createTeamWithGender('SM', Gender::M);

        $status = $this->postConstraint([
            'name' => 'Masculins · pas le dimanche',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'PREFERRED',
            'config' => ['targetTags' => ['MASCULINE'], 'forbiddenDays' => [7]],
        ]);

        self::assertSame(201, $status, 'un ciblage qui désigne une équipe passe');
    }

    /**
     * P2-29 D10 — un groupe INCONNU du club est refusé à l'écriture (nouvelle forme).
     */
    public function testUnknownTagInNewFormIsRefused(): void
    {
        $status = $this->postConstraint([
            'name' => 'Groupe fantôme',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'PREFERRED',
            'config' => ['targetTags' => ['CE_GROUPE_N_EXISTE_PAS'], 'forbiddenDays' => [7]],
        ]);

        self::assertSame(422, $status, 'un groupe inconnu doit être refusé');
        self::assertStringContainsString('CE_GROUPE_N_EXISTE_PAS', (string) $this->client->getResponse()->getContent());
    }

    /**
     * P2-29 D10 — une résolution VIDE contre la saison (ici une intersection de deux tags
     * qu'aucune équipe ne porte ensemble) est refusée, en nommant les groupes.
     */
    public function testEmptyIntersectionIsRefused(): void
    {
        $this->createTeamWithGender('SM', Gender::M);
        $this->createTeamWithGender('SF', Gender::F);

        $status = $this->postConstraint([
            'name' => 'À la fois masculin et féminin',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'PREFERRED',
            'config' => ['targetTags' => ['MASCULINE', 'FEMININE'], 'forbiddenDays' => [7]],
        ]);

        self::assertSame(422, $status, 'une intersection vide n\'a aucun effet → refus');
        self::assertStringContainsString('aucune équipe', (string) $this->client->getResponse()->getContent());
    }

    /**
     * P2-29 D7 — mélanger l'ancienne forme (`targetTag`) et la nouvelle (`targetTags`) est
     * refusé : jamais d'ambiguïté silencieuse sur la cible.
     */
    public function testMixingSingularAndPluralTagFormsIsRefused(): void
    {
        $status = $this->postConstraint([
            'name' => 'Mélange interdit',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'PREFERRED',
            'config' => ['targetTag' => 'MASCULINE', 'targetTags' => ['FEMININE'], 'forbiddenDays' => [7]],
        ]);

        self::assertSame(422, $status, 'targetTag + targetTags dans un même config → refus');
    }

    /**
     * P2-29 D10 — cibler ET exclure le même groupe se contredit : refus de forme.
     */
    public function testTargetingAndExcludingTheSameGroupIsRefused(): void
    {
        $status = $this->postConstraint([
            'name' => 'Ciblé et exclu',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'PREFERRED',
            'config' => ['targetTags' => ['MASCULINE', 'FEMININE'], 'excludeTags' => ['FEMININE'], 'forbiddenDays' => [7]],
        ]);

        self::assertSame(422, $status, 'un groupe à la fois ciblé et exclu → refus');
    }

    /**
     * P2-29 — RÉTRO-COMPAT stricte : le legacy `targetTag` (un seul tag) n'est PAS soumis à
     * la validation DB. Un tag inconnu y reste un NO-OP au build (jamais un 422 à l'écriture).
     */
    public function testLegacyTargetTagWithUnknownTagIsStillAccepted(): void
    {
        $status = $this->postConstraint([
            'name' => 'Ancienne forme, tag pas encore posé',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'PREFERRED',
            'config' => ['targetTag' => 'PAS_ENCORE_LA', 'forbiddenDays' => [7]],
        ]);

        self::assertSame(201, $status, 'le legacy targetTag garde son comportement — aucune validation DB');
    }

    public function testListConstraints(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $this->createConstraint('Constraint A', 'CLUB');
        $this->createConstraint('Constraint B', 'TEAM');

        $client->request('GET', '/api/constraints', [], [], [
        ]);

        self::assertResponseStatusCodeSame(200);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertArrayHasKey('member', $data);
        self::assertCount(2, $data['member']);
    }

    public function testGetConstraint(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $constraint = $this->createConstraint('Test Constraint', 'CLUB');

        $client->request('GET', \sprintf('/api/constraints/%s', $constraint->getId()), [], [], [
        ]);

        self::assertResponseStatusCodeSame(200);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame($constraint->getId(), $data['id']);
        self::assertSame('Test Constraint', $data['name']);
        self::assertSame('CLUB', $data['scope']);
    }

    public function testUpdateConstraint(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $constraint = $this->createConstraint('Original Name', 'CLUB');

        $client->request('PUT', \sprintf('/api/constraints/%s', $constraint->getId()), [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'name' => 'Updated Name',
            'description' => 'Updated description',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [6, 7]],
            'isActive' => false,
            'sortOrder' => 5,
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(200);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame('Updated Name', $data['name']);
        self::assertSame('Updated description', $data['description']);
        self::assertFalse($data['isActive']);
        self::assertSame(5, $data['sortOrder']);
        self::assertSame([6, 7], $data['config']['forbiddenDays']);
    }

    /**
     * Dater une contrainte (lot 4, PR 4, ligne 31 du plan ; P2-59, revue sécurité #814) : refusé, même texte, tant
     * qu'une période l'applique autrement que le défaut de sa nature — la coche d'une période deviendrait orpheline sur
     * une datée, état que le modèle FAIT/GENÈSE proscrit. Ici le gestionnaire l'a décochée pour une fermeture ; la règle
     * reste permanente et sa coche reste.
     */
    public function testDatingIsRefusedWhileAPeriodSetsTheRuleAgainstItsDefault(): void
    {
        $ruleId = $this->postClubRule('Permanente décochée');
        $closure = $this->periodPlanOf(CalendarEntryPeriodType::CLOSURE, '2026-02-02', '2026-02-08');
        $this->publishRuleSetting($closure, $ruleId, false);
        self::assertFalse($this->ruleLineRow($closure, $ruleId), 'témoin : la fermeture décoche la règle, contre le défaut');

        $this->dateRule($ruleId, 'Permanente décochée');

        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'dater une règle qu\'une période applique autrement que le défaut est refusé');
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Cette contrainte a des décochages par plan : retirez-les avant de la dater.', \is_array($body) ? ($body['violations'][0]['message'] ?? null) : null, 'même texte qu\'avant le lot');
        self::assertFalse($this->ruleLineRow($closure, $ruleId), 'la coche de la fermeture reste');
        self::assertNull($this->em->getConnection()->fetchOne('SELECT calendar_entry_id FROM "constraint" WHERE id = ?', [$ruleId]), 'la règle reste permanente');
    }

    /**
     * Dater une contrainte (lot 4, PR 4, ligne 31 du plan) : permis quand aucune période ne l'applique autrement que le
     * défaut de sa nature — une coche publiée égale au défaut n'est pas un écart ; ses lignes disparaissent de chaque
     * plan de période, une datée n'en porte aucune.
     */
    public function testDatingIsAcceptedWhenNoPeriodDeviatesAndItsLinesLeave(): void
    {
        $ruleId = $this->postClubRule('Permanente à dater');
        $closure = $this->periodPlanOf(CalendarEntryPeriodType::CLOSURE, '2026-02-02', '2026-02-08');
        $holiday = $this->periodPlanOf(CalendarEntryPeriodType::HOLIDAY, '2026-04-06', '2026-04-12');
        $this->publishRuleSetting($holiday, $ruleId, true);
        self::assertSame([true, true], [$this->ruleLineRow($closure, $ruleId), $this->ruleLineRow($holiday, $ruleId)], 'témoin : les deux périodes appliquent la règle de club, leur défaut');

        $this->dateRule($ruleId, 'Permanente à dater');

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('22222222-2222-4222-8222-222222222222', $data['calendarEntryId'] ?? null);
        self::assertSame(0, $this->ruleLineCountOf($ruleId), 'datée, la règle n\'a plus aucune ligne de période');
    }

    /**
     * Chantier « bulle », PR 3b (ADR-0008 décision 7) : une règle « garder ses créneaux de saison » est toujours datée —
     * sa photo ne vaut que pour la période qui l'a demandée ; sans entrée de calendrier, l'API la refuse, rien n'est écrit.
     */
    public function testASeasonSlotsRuleWithoutCalendarEntryIsRefused(): void
    {
        $team = $this->createTeamWithGender('U15', Gender::M);
        $before = $this->seasonSlotsRuleCount();

        $this->client->request('POST', '/api/constraints', [], [], $this->bearer(), json_encode([
            'name' => 'Garder les créneaux de saison',
            'scope' => 'TEAM',
            'scopeTargetId' => $team->getId(),
            'family' => 'SEASON_SLOTS',
            'ruleType' => 'PREFERRED',
        ], \JSON_THROW_ON_ERROR));

        self::assertSame(422, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame($before, $this->seasonSlotsRuleCount(), 'aucune règle « garder ses créneaux » permanente n\'est écrite');
    }

    /**
     * Chantier « bulle », PR 3b : un PUT ne fait passer aucune règle vers « garder ses créneaux de saison », ni l'en
     * faire sortir — la photo ne naît qu'à la création d'une règle datée ; la règle reste telle qu'elle était.
     */
    #[DataProvider('familySwitchesAroundSeasonSlots')]
    public function testAPutCannotSwitchARuleToOrFromSeasonSlots(string $from, string $to, bool $dated): void
    {
        $team = $this->createTeamWithGender('U15', Gender::M);
        $entryId = $this->calendarEntryId();
        $bodies = [
            'SEASON_SLOTS' => ['family' => 'SEASON_SLOTS', 'ruleType' => 'PREFERRED'],
            'DAY' => ['family' => 'DAY', 'ruleType' => 'HARD', 'config' => ['forbiddenDays' => [6]]],
        ];
        $common = ['name' => 'Règle U15', 'scope' => 'TEAM', 'scopeTargetId' => $team->getId()] + ($dated ? ['calendarEntryId' => $entryId] : []);

        $this->client->request('POST', '/api/constraints', [], [], $this->bearer(), json_encode($common + $bodies[$from], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $ruleId = json_decode((string) $this->client->getResponse()->getContent(), true)['id'] ?? null;
        self::assertIsString($ruleId);

        $this->client->request('PUT', '/api/constraints/' . $ruleId, [], [], $this->bearer(), json_encode($common + $bodies[$to], \JSON_THROW_ON_ERROR));

        self::assertSame(422, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame($from, $this->em->getConnection()->fetchOne('SELECT family FROM "constraint" WHERE id = ?', [$ruleId]), 'la règle garde sa famille');
    }

    public function testDeleteConstraint(): void
    {
        $client = $this->client;
        $client->loginUser($this->user);

        $constraint = $this->createConstraint('To Delete', 'CLUB');
        $constraintId = $constraint->getId();

        $client->request('DELETE', \sprintf('/api/constraints/%s', $constraintId), [], [], [
        ]);

        self::assertResponseStatusCodeSame(204);

        $deleted = $this->em->getRepository(Constraint::class)->find($constraintId);
        self::assertNull($deleted);
    }

    public function testUnauthorized(): void
    {
        $this->client->request('GET', '/api/constraints', [], [], [
        ]);

        self::assertResponseStatusCodeSame(401);
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->passwordHasher = $container->get('security.user_password_hasher');

        $this->club = $this->createClub();
        $this->user = $this->createUser();
        $this->createClubUser($this->club, $this->user);
        $this->season = $this->createSeason($this->club);
    }

    private function createClub(): Club
    {
        $club = new Club;
        $club->setName('Test Club ' . uniqid());
        $club->setSlug('test-club-' . uniqid());
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);

        $this->em->persist($club);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());

        return $club;
    }

    private function createUser(): User
    {
        $user = new User;
        $user->setEmail('test-' . uniqid() . '@example.com');
        $user->setFirstName('Test');
        $user->setLastName('User');
        $user->setPasswordHash($this->passwordHasher->hashPassword($user, 'Password123!'));

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function createClubUser(Club $club, User $user): void
    {
        $clubUser = new ClubUser;
        $clubUser->setClubId($club->getId());
        $clubUser->setUserId($user->getId());
        $clubUser->setRole('admin');
        $clubUser->setIsActive(true);

        $this->em->persist($clubUser);
        $this->em->flush();
    }

    private function createSeason(Club $club): Season
    {
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName('2025-2026');
        $season->setStartDate(new DateTimeImmutable('2025-09-01'));
        $season->setEndDate(new DateTimeImmutable('2026-06-30'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);

        $this->em->persist($season);
        SeasonPlanOf::id(self::getContainer(), $season->getId());
        $this->em->flush();

        return $season;
    }

    /**
     * POST /api/constraints avec un corps minimal ; renvoie le code HTTP.
     *
     * @param array<string, mixed> $body
     */
    private function postConstraint(array $body): int
    {
        $this->client->loginUser($this->user);
        $this->client->request('POST', '/api/constraints', [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode($body + ['isActive' => true, 'sortOrder' => 1], \JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * Une équipe dont le genre fait naître son tag système (MASCULINE/FEMININE), via le
     * listener de dérivation — on ne pose jamais les tags à la main.
     */
    private function createTeamWithGender(string $name, Gender $gender): Team
    {
        $this->scopeGucToClub($this->club->getId());

        $sport = new Sport;
        $sport->setName('Basketball');
        $sport->setSlug('cst-' . uniqid('', true));
        $sport->setIsActive(true);
        $this->em->persist($sport);
        $this->em->flush();

        $category = new SportCategory;
        $category->setClubId($this->club->getId());
        $category->setSportId($sport->getId());
        $category->setName('Cat ' . $name);
        $category->setIsCustom(false);
        $category->setSortOrder(0);
        $this->em->persist($category);

        $tier = $this->em->getRepository(PriorityTier::class)->find(1);
        if (!$tier instanceof PriorityTier) {
            $tier = new PriorityTier;
            $tier->setId(1);
            $tier->setLabel('S');
            $tier->setName('Senior');
            $tier->setColor('#FF0000');
            $tier->setOrToolsWeight(100);
            $tier->setDefaultMinSessions(2);
            $this->em->persist($tier);
        }
        $this->em->flush();

        $team = new Team;
        $team->setClubId($this->club->getId());
        $team->setSeasonId($this->season->getId());
        $team->setSportCategoryId($category->getId());
        $team->setPriorityTierId(1);
        $team->setName($name);
        $team->setGender($gender);
        $team->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 1]]);
        $this->em->flush();

        return $team;
    }

    private function createVenue(): Venue
    {
        $venue = $this->newVenue($this->club->getId(), $this->season->getId(), 'Gymnase D1 ' . uniqid('', true));
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createFacilityConstraint(RuleIntensity $rule, array $config): Constraint
    {
        $constraint = new Constraint;
        $constraint->setClubId($this->club->getId());
        $constraint->setSeasonId($this->season->getId());
        $constraint->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()));
        $constraint->setName('Gymnase D1');
        $constraint->setScope(ConstraintScope::TEAM);
        $constraint->setScopeTargetId('11111111-1111-4111-8111-111111111111');
        $constraint->setFamily(ConstraintFamily::FACILITY);
        $constraint->setRuleType($rule);
        $constraint->setConfig($config);
        $this->em->persist($constraint);
        $this->em->flush();

        return $constraint;
    }

    /**
     * Le gestionnaire, par son JWT : l'identité tient sur plusieurs requêtes, entre lesquelles le test écrit son décor.
     *
     * @return array<string, string>
     */
    private function bearer(): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user),
            'HTTP_X-Season-Id' => $this->season->getId(),
            'CONTENT_TYPE' => 'application/ld+json',
        ];
    }

    /** Une règle de saison de tout le club, créée par le geste du gestionnaire ; rend son identifiant. */
    private function postClubRule(string $name): string
    {
        $this->client->request('POST', '/api/constraints', [], [], $this->bearer(), json_encode([
            'name' => $name,
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [6]],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $id = json_decode((string) $this->client->getResponse()->getContent(), true)['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /** Une période et son plan, nés du geste ; rend le plan. */
    private function periodPlanOf(CalendarEntryPeriodType $type, string $start, string $end): string
    {
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType($type)->setTitle($type->value . ' ' . $start)
            ->setStartDate(new DateTimeImmutable($start))->setEndDate(new DateTimeImmutable($end));
        $this->em->persist($entry);

        return $this->planIdOf($entry);
    }

    /** Le geste de l'étape Règles d'une période : cocher ou décocher la règle pour ce plan. */
    private function publishRuleSetting(string $planId, string $ruleId, bool $applies): void
    {
        $this->client->request('POST', '/api/constraint_period_overrides', [], [], $this->bearer(), json_encode([
            'schedulePlanId' => $planId,
            'constraintId' => $ruleId,
            'isActive' => $applies,
        ], \JSON_THROW_ON_ERROR));
        self::assertContains($this->client->getResponse()->getStatusCode(), [200, 201], 'la coche se publie : ' . $this->client->getResponse()->getContent());
    }

    /** Le geste « dater » : rattacher la règle à une entrée de calendrier. */
    private function dateRule(string $ruleId, string $name): void
    {
        $this->client->request('PUT', \sprintf('/api/constraints/%s', $ruleId), [], [], $this->bearer(), json_encode([
            'name' => $name,
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [6]],
            'calendarEntryId' => '22222222-2222-4222-8222-222222222222',
        ], \JSON_THROW_ON_ERROR));
    }

    private function seasonSlotsRuleCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM "constraint" WHERE club_id = ? AND family = ?', [$this->club->getId(), 'SEASON_SLOTS']);
    }

    /** Une fermeture de la saison, à laquelle dater une règle ; rend son identifiant. */
    private function calendarEntryId(): string
    {
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::CLOSURE)->setTitle('Fermeture de mai')
            ->setStartDate(new DateTimeImmutable('2026-05-04'))->setEndDate(new DateTimeImmutable('2026-05-10'));
        $this->em->persist($entry);
        $this->em->flush();

        return $entry->getId();
    }

    private function createConstraint(string $name, string $scope): Constraint
    {
        $constraint = new Constraint;
        $constraint->setClubId($this->club->getId());
        $constraint->setSeasonId($this->season->getId());
        $constraint->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()));
        $constraint->setName($name);
        $constraint->setScope(ConstraintScope::from($scope));
        $constraint->setFamily(ConstraintFamily::DAY);
        $constraint->setRuleType(RuleIntensity::HARD);
        $constraint->setConfig(['forbiddenDays' => [6]]);

        if ('CLUB' !== $scope) {
            $constraint->setScopeTargetId('11111111-1111-1111-1111-111111111111');
        }

        $this->em->persist($constraint);
        $this->em->flush();

        return $constraint;
    }
}
