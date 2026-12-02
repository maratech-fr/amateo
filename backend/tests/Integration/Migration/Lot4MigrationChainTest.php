<?php

declare(strict_types=1);

namespace App\Tests\Integration\Migration;

use App\Entity\PlanTeamLink;
use App\Plans\PlanStates;
use App\Service\ImplicitRuleResolver;
use App\Tests\EngineRequestDecorTrait;
use App\Tests\EngineRequestPlanSettingsDecorTrait;
use App\Tests\EngineRequestRunnerTrait;
use App\Tests\EngineRequestTravelDecorTrait;
use App\Tests\Integration\EngineRequestReferenceTest;
use App\Tests\StoresTravelRuleTrait;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Promesse : les données d'un club écrites avant le lot 4, une fois toutes les migrations du lot jouées,
 * donnent au moteur les mêmes quinze demandes qu'avant (axe *chaîne de génération*, plan du lot 4 §4 PR 1). Le lot 9
 * (PR 1) y ajoute les demandes 23 et 24 : la section de base de `decor-avant.sql` qu'elles nomment, complétée des lignes
 * de `tests/Fixtures/lot-9/complements.sql` (« -- @reference <nom> @base <section> »), écrites dans le même schéma.
 *
 * Pour chaque référence de {@see EngineRequestReferenceTest} : une base neuve, copiée d'un modèle chargé
 * depuis le schéma figé d'avant le lot (`tests/Fixtures/lot-4/schema-avant.sql`, table des versions de
 * migration comprise), reçoit le décor de cette référence écrit en SQL dans ce schéma (`decor-avant.sql`,
 * une section par référence) ; `doctrine:migrations:migrate` y joue tout ce qui manque ; puis le code de la
 * tête compose la demande sur cette base, par le même rail que la référence, et la compare au même fichier.
 *
 * `LOT_MIGRATIONS` nomme les migrations que la chaîne doit jouer, ni plus ni moins : zéro en PR 1, une de
 * plus à chaque PR du lot. Une migration ajoutée sans être nommée ici, ou nommée sans être jouée, rougit.
 *
 * Pourquoi une base dédiée plutôt que la transaction annulée des autres tests de migration : celles du
 * lot n'ont pas de `down()`, et c'est la seule base qui porte les réglages de période à convertir (la copie
 * de production n'en a aucun en cours). Hors transaction de test (`SkipDatabaseRollback`) : la base du cas
 * est détruite à la fin de chaque cas, le modèle à la fin de la classe ; la base de test n'est pas touchée.
 *
 * Chantier « Les plannings dans leur bulle », PR 1 (ADR-0008) : la base migrée garde les lignes de période qu'elle
 * avait, cochées, alors que le décor neuf des références 12, 13 et 24 illustre « posé après la naissance, décoché ».
 * Pour ces trois cas, la chaîne compare donc à leur demande d'avant la PR 1, rangée à part
 * ({@see self::MIGRATED_REFERENCES}) ; tous les autres cas comparent au fichier de la référence.
 *
 * Chantier « bulle », PR 3b : chaque cas de référence joue, après la capture, la conversion des règles de période
 * (`app:plans:convert-period-rules`) ; la demande migrée ne change que pour la 24, qui perd la règle éteinte cochée (sa
 * copie naît décochée, une période n'émet que ses copies actives).
 *
 * Bloquant (step `Blocking suite` de `ci.yml`, `docs/testing/blocking-tests.md`) : le groupe `phase1` est requis.
 */
#[Group('phase1')]
#[Group('integration')]
#[SkipDatabaseRollback]
final class Lot4MigrationChainTest extends KernelTestCase
{
    use EngineRequestDecorTrait;
    use EngineRequestPlanSettingsDecorTrait;
    use EngineRequestRunnerTrait;
    use EngineRequestTravelDecorTrait;
    use StoresTravelRuleTrait;

    /**
     * Les migrations du lot 4 que la chaîne joue, dans l'ordre.
     *
     * PR 2 « le socle a son plan » : plan de saison créé s'il manque, posé sur les lignes à plan nul des six
     * familles, `NOT NULL` et clé en cascade vers le plan, pointeur de version chargée recopié sur le plan puis
     * `season.live_context_schedule_id` supprimée, photos converties, règles de bien-être des plans anciens
     * matérialisées ; s'annule si un compte diffère ou si une ligne portait déjà le plan de saison.
     *
     * PR 3a « les équipes d'un plan » : une ligne `plan_team` par (plan, équipe), socle compris ; supprime
     * `team_period_override`, `team.sessions_per_week`, `team.max_sessions_per_day` et
     * `schedule_plan.team_selection_initialized` ; photos converties ; s'annule si `lignes ≠ équipes × plans`.
     *
     * PR 3b « les gymnases d'une période » : une ligne `plan_venue` par (plan de période, gymnase), aucune au plan de
     * saison ; supprime `venue_period_override` ; s'annule si `lignes ≠ gymnases × plans de période`.
     *
     * PR 4 « les règles appliquées » : une ligne `plan_constraint` par (plan de période, contrainte permanente), aucune
     * au plan de saison ni pour une contrainte datée ; supprime `constraint_period_override` ; s'annule si
     * `lignes ≠ contraintes permanentes × plans de période`.
     *
     * Lot 5, PR 2 « une version copie tout le froid » : table `schedule_state` (une copie par version, clé en cascade
     * vers la version, RLS forcée) ; elle ne copie rien elle-même — la capture est la commande de conversion
     * (`app:plans:capture-version-states`), jouée par la procédure manuelle du lot.
     *
     * Lot 5, PR 3 « Charger : une seule définition » : suppression de la table des photos `schedule_structure_snapshot`,
     * sans retour (testTheChainDropsThePhotoTable).
     *
     * Lot 9, PR 2 « un seul vocabulaire d'intensité » : `MANDATORY` devient `HARD` sur les passerelles et le trajet,
     * copies des versions comprises ; cinq colonnes fermées par un CHECK ; s'annule sur une valeur hors liste
     * (testTheIntensityConversionRenamesMandatoryToHard, testTheIntensityConversionIsCancelledOnAWordOutsideTheList).
     *
     * Lot 9, PR 3 « le trajet rejoint les réglages de règles », irréversible : la ligne de trajet d'une saison devient la
     * ligne `travelTime` de son plan de saison, même identifiant ; chaque plan de période reçoit la sienne, aux valeurs
     * de sa saison ; copies converties ; table `venue_travel_rule_setting` supprimée ; s'annule si un plan de période ne
     * porte aucune ligne de bien-être, ou si un plan de période ne reçoit pas sa ligne
     * (testTheTravelConversionGivesEveryPlanItsTravelLine, testTheTravelConversionIsCancelled…).
     *
     * Chantier « bulle », PR 2 « la structure informe » : `schedule_plan.structure_changed_at`, nulle (aucun planning
     * n'est « à revoir » après la migration).
     *
     * Chantier « bulle », PR 3a « les règles et les passerelles rangées dans leur plan », réversible : `schedule_plan_id`
     * sur `constraint` et `team_link`, remplie du planning de saison de la saison (datées comprises), obligatoire, clé
     * composée (plan, club) en cascade vers le plan, indexée ; l'unicité d'une passerelle gagne le plan ; s'annule si une
     * saison porte une règle ou une passerelle sans planning de saison
     * (testTheConversionGivesEveryRuleAndLinkItsSeasonPlan, testTheRuleAndLinkConversionIsCancelledOnASeasonWithoutSeasonPlan).
     *
     * Chantier « bulle », PR 3b « chaque période porte ses règles », réversible : `copied_from_id` sur `constraint` et
     * `team_link`, nulle, unique par (plan, source). Elle ne copie rien elle-même : la copie des règles et des passerelles
     * dans chaque plan de période, et la photo des règles « garder ses créneaux de saison », sont la commande
     * `app:plans:convert-period-rules`, jouée par la procédure après la capture (testTheMigratedDecorGivesTheReferenceRequest ;
     * les cas de la commande : `BubbleRulesConversionTest`).
     *
     * Lot 9, PR 6 « jour de match et gymnase imposé : un seul porteur », irréversible : `team.match_day`,
     * `team.forced_venue_id` et `idx_team_forced_venue` supprimés, `forcedVenueId` retiré des copies ; s'annule si une
     * équipe porte un jour de match sans habitude de match de sa saison, ou un gymnase imposé en colonne
     * (testTheTeamFieldsConversionDropsBothColumns, testTheTeamFieldsConversionIsCancelledOnATeamOutsideTheExpected). Les
     * sections 7 et 8 du décor reçoivent l'habitude de SM1 par `complements.sql` (« -- @complete <section> ») : le plan
     * exige 0 équipe avec un jour de match sans habitude (mesure 1, §6), et la migration s'annule sinon ; le décor est mis
     * à ce niveau. Leur demande reste identique, `matchDay` 6 tiré de l'habitude.
     *
     * Lot 6, PR 3 « les clés étrangères », réversible : `UNIQUE (id, club_id)` sur `team`, `venue`, `coach`,
     * `constraint` ; une clé composée `(colonne, club_id) → cible (id, club_id)`, NO ACTION, par colonne déclarée vers
     * l'une d'elles (forme : `ForeignKeyMatchesDeclarationTest`) ; s'annule sur une ligne qui désigne un objet absent
     * ou d'un autre club, en nommant table et colonne (testTheForeignKeysMigrationIsCancelledOnARowOutsideItsClub). Les
     * demandes des références restent identiques (testTheMigratedDecorGivesTheReferenceRequest).
     *
     * Lot 6, PR 4 « le planning de saison a ses coches », réversible (annexe de la v4, point 6) : s'annule si une équipe
     * ou un gymnase a `is_active` faux (la mesure 1 du §6 en attend zéro) ; une ligne `plan_venue` par gymnase au
     * planning de saison, cochée, à l'identifiant calculé (`PlanVenue::socleLineId`, md5 de « plan_venue|<plan>|<gymnase> ») ;
     * les copies des versions du planning de saison reçoivent la même ligne au même identifiant et perdent la clé
     * `isActive` de leurs gymnases (`Lot6CopiesConversionTest`) ; s'annule si le compte diffère. Les colonnes `is_active`
     * restent, ni lues ni écrites ; leur suppression est la PR 10. Les demandes des références restent identiques
     * (testTheMigratedDecorGivesTheReferenceRequest) ; testTheSocleVenueConversionGivesEveryVenueItsCheckedLine,
     * testTheSocleVenueConversionIsCancelledOnAnInactiveTeamOrVenue, testTheSocleVenueConversionGoesDownAndUpAgain.
     *
     * Lot 6, PR 7a « la personne appartient à la saison », réversible (avenant, A6) : `coach` reprend prénom, nom,
     * e-mail, téléphone et genre depuis sa fiche (jointure sur `person_id` et le club) ; s'annule si un coach n'a pas sa
     * fiche ; la clé `fk_coach_person_club`, l'unicité `uniq_coach_season_person`, la colonne `person_id` et la table
     * `person` partent. Le retour rejoue la conversion du lot 3 : une fiche par coach, sans fusion. Les clés de la PR 3
     * vers `coach` restent (testTheForeignKeysMigrationGoesDownAndUpAgain) ; les demandes des références restent
     * identiques (testTheMigratedDecorGivesTheReferenceRequest) ; testTheCoachIdentityConversionGoesDownAndUpAgain,
     * testTheCoachIdentityConversionIsCancelledOnACoachWithoutItsRecord.
     *
     * Lot 6, PR 7b « le lieu et les trajets appartiennent à la saison », réversible (avenant, A6) : `venue` reprend
     * adresse, latitude et longitude depuis son lieu ; `venue_travel_time` naît (une ligne par saison où les deux lieux
     * d'un temps ont chacun leur gymnase, entre ces gymnases, couple rangé « plus petit identifiant de gymnase
     * d'abord », minutes et origines recopiées ; un lieu sans gymnase et ses temps disparaissent), sous RLS forcée, avec
     * ses deux clés composées vers `venue` (règle de la PR 3) ; `venue.place_id`, sa clé, son unicité, `place_travel_time`
     * et `place` partent. Le retour rejoue la conversion du lot 3 : un lieu par gymnase, un temps entre lieux par temps de
     * saison, sans fusion. Les demandes des références restent identiques à l'octet (références 9 et 10 :
     * testTheMigratedDecorGivesTheReferenceRequest) ; testTheVenuePlaceConversionGoesDownAndUpAgain.
     */
    private const array LOT_MIGRATIONS = ['DoctrineMigrations\Version20261127120000', 'DoctrineMigrations\Version20261128120000', 'DoctrineMigrations\Version20261129120000', 'DoctrineMigrations\Version20261130120000', 'DoctrineMigrations\Version20261201120000', 'DoctrineMigrations\Version20261202120000', 'DoctrineMigrations\Version20261203120000', 'DoctrineMigrations\Version20261204120000', 'DoctrineMigrations\Version20261205120000', 'DoctrineMigrations\Version20261206120000', self::INTENSITY_MIGRATION, self::TRAVEL_MIGRATION, self::STRUCTURE_MARK_MIGRATION, self::RULES_IN_THEIR_PLAN_MIGRATION, self::PERIOD_COPIES_MIGRATION, self::TEAM_FIELDS_MIGRATION, self::FOREIGN_KEYS_MIGRATION, self::SOCLE_VENUE_LINES_MIGRATION, self::COACH_IDENTITY_MIGRATION, self::VENUE_PLACE_MIGRATION, self::STRUCTURE_LINKS_MIGRATION];

    /**
     * Lot 11, PR 1 : la passerelle monte dans la structure (une ligne par couple et par saison), chaque planning reçoit sa
     * case (`plan_team_link`) ; les copies de période, le plan et l'origine de copie de la passerelle disparaissent.
     */
    private const string STRUCTURE_LINKS_MIGRATION = 'DoctrineMigrations\Version20261217120000';

    /** Lot 6, PR 7b : l'adresse et la position reviennent sur le gymnase, le temps de trajet sur la saison ; `place` et `place_travel_time` disparaissent. */
    private const string VENUE_PLACE_MIGRATION = 'DoctrineMigrations\Version20261216120000';

    /** Lot 6, PR 7a : le nom, l'e-mail, le téléphone et le genre reviennent sur la ligne du coach ; `person` disparaît. */
    private const string COACH_IDENTITY_MIGRATION = 'DoctrineMigrations\Version20261215120000';

    /** Les cinq colonnes d'identité, de `person` (avant) puis de `coach` (après). */
    private const array IDENTITY_COLUMNS = ['first_name', 'last_name', 'email', 'phone', 'gender'];

    /** Lot 6, PR 4 : la ligne de gymnase du planning de saison. */
    private const string SOCLE_VENUE_LINES_MIGRATION = 'DoctrineMigrations\Version20261214120000';

    /** Lot 9, PR 6 : le jour de match et le gymnase imposé quittent l'équipe. */
    private const string TEAM_FIELDS_MIGRATION = 'DoctrineMigrations\Version20261212120000';

    /** Lot 6, PR 3 : les clés étrangères vers équipe, gymnase, coach et contrainte. */
    private const string FOREIGN_KEYS_MIGRATION = 'DoctrineMigrations\Version20261213120000';

    /** Un coach d'équipe du décor 11 (`decor-avant.sql`) : coach 1 de l'équipe U13 F. */
    private const string DECOR_TEAM_COACH = '7c0a0000-0000-4000-8000-000000000001';

    /** Chantier « bulle », PR 2 : la marque « à revoir ». */
    private const string STRUCTURE_MARK_MIGRATION = 'DoctrineMigrations\Version20261209120000';

    /** Chantier « bulle », PR 3a : les règles et les passerelles rangées dans leur plan. */
    private const string RULES_IN_THEIR_PLAN_MIGRATION = 'DoctrineMigrations\Version20261210120000';

    /** Chantier « bulle », PR 3b : l'identifiant de la source d'une copie de règle ou de passerelle. */
    private const string PERIOD_COPIES_MIGRATION = 'DoctrineMigrations\Version20261211120000';

    /** Lot 9, PR 2 : la migration du vocabulaire unique. */
    private const string INTENSITY_MIGRATION = 'DoctrineMigrations\Version20261207120000';

    /** Lot 9, PR 3 : la migration de la règle de trajet vers les réglages de règles de chaque plan. */
    private const string TRAVEL_MIGRATION = 'DoctrineMigrations\Version20261208120000';

    /** La règle de trajet obligatoire (battement 10, défaut 15) des références 23 et 24 (`tests/Fixtures/lot-9/complements.sql`). */
    private const string ER_TRAVEL_RULE_23 = '7a7e5e70-0000-4000-8000-000000000023';

    /**
     * Les contraintes permanentes du décor des références 12 et 13 (`EngineRequestDecorTrait`,
     * `EngineRequestPlanSettingsDecorTrait`) : quatre de base (trois d'équipe, une de coach), puis une de club (12) ou
     * une d'équipe créée après la naissance de la fermeture (13).
     */
    private const array DECOR_RULES = [
        'équipe 1' => 'c0570000-0000-4000-8000-000000000001',
        'équipe 2' => 'c0570000-0000-4000-8000-000000000002',
        'équipe 3' => 'c0570000-0000-4000-8000-000000000003',
        'coach 4' => 'c0570000-0000-4000-8000-000000000004',
        'club 31' => 'c0570000-0000-4000-8000-000000000031',
        'équipe 42' => 'c0570000-0000-4000-8000-000000000042',
    ];

    /** Les gymnases du décor des références 12 et 13 (`EngineRequestDecorTrait`). */
    private const array DECOR_VENUES = [
        'Gymnase Nord' => 'be0e0000-0000-4000-8000-000000000001',
        'Gymnase Sud' => 'be0e0000-0000-4000-8000-000000000002',
    ];

    /** Les équipes du décor des références 12 et 13, par nom (`EngineRequestDecorTrait`). */
    private const array DECOR_TEAMS = [
        'U13 F' => '7ea00000-0000-4000-8000-000000000001',
        'U15 M' => '7ea00000-0000-4000-8000-000000000002',
        'SM1' => '7ea00000-0000-4000-8000-000000000003',
        'U17 M' => '7ea00000-0000-4000-8000-000000000031',
    ];

    /** Les six familles dont « plan nul » voulait dire « socle » avant le lot 4. */
    private const array SOCLE_TABLES = ['venue_training_slot', 'venue_occupancy', 'reservation', 'shared_training_block', 'shared_training_block_team', 'implicit_rule_setting'];

    /** Le club et la saison du décor des références (`EngineRequestDecorTrait`). */
    private const string DECOR_CLUB = 'c10b0000-0000-4000-8000-000000000001';

    private const string DECOR_SEASON = '5ea50000-0000-4000-8000-000000000001';

    /** La passerelle obligatoire U15 M → SM1 des références 23 et 24 (`tests/Fixtures/lot-9/complements.sql`). */
    private const string ER_LINK_23 = '11c00000-0000-4000-8000-000000000023';

    private const string SCHEMA_FILE = __DIR__ . '/../../Fixtures/lot-4/schema-avant.sql';

    private const string COMPLEMENTS_FILE = __DIR__ . '/../../Fixtures/lot-9/complements.sql';

    private const array DATABASE_VARIABLES = ['DATABASE_URL', 'DATABASE_ADMIN_URL'];

    /**
     * Les références dont la demande migrée diffère de celle du décor neuf : la base migrée garde ses lignes de période
     * cochées, le décor neuf pose U17 et la contrainte 42 après la naissance, décochées. Référence => fichier comparé.
     */
    private const array MIGRATED_REFERENCES = [
        'periode-12-vacances-reglages' => 'periode-12-vacances-reglages.migree',
        'periode-13-fermeture-reglages' => 'periode-13-fermeture-reglages.migree',
        'periode-24-vacances-regle-eteinte-cochee' => 'periode-24-vacances-regle-eteinte-cochee.migree',
    ];

    private static ?string $testDatabase = null;

    private static ?string $caseDatabase = null;

    /** @var array<string, string> les URL de la base de test, rendues à la fin de chaque cas */
    private array $testUrls = [];

    /** @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>}> */
    public static function references(): iterable
    {
        $nord = 'be0e0000-0000-4000-8000-000000000001';
        $cases = [];
        $cases[] = ['socle-1-premiere-generation-brouillon', 'generation', ['schedule' => self::ER_SOCLE_V1]];
        $cases[] = ['socle-2-regeneration-version-chargee-verrou', 'generation', ['schedule' => self::ER_SOCLE_V2, 'source' => self::ER_SOCLE_V1]];
        $cases[] = ['periode-3-generation-sur-place-verrou-garder-creneaux', 'generation', ['schedule' => self::ER_PERIOD_P1]];
        $cases[] = ['periode-4-comblement', 'generation', ['schedule' => self::ER_PERIOD_P2, 'fill' => self::ER_PERIOD_P1]];
        $cases[] = ['placement-5-club-entier', 'placement', []];
        $cases[] = ['placement-6-fenetre', 'placement', ['window' => ['from' => '2026-01-12', 'to' => '2026-01-18']]];
        $cases[] = ['socle-7-regles-de-groupe-et-jour-de-match', 'generation', ['schedule' => self::ER_SOCLE_V1]];
        $cases[] = ['periode-8-regle-de-groupe', 'generation', ['schedule' => self::ER_PERIOD_P1]];
        $cases[] = ['socle-9-trajets-saison-suivante', 'generation', ['schedule' => self::ER_NEXT_SOCLE_V1]];
        $cases[] = ['periode-10-trajets', 'generation', ['schedule' => self::ER_PERIOD_P1]];
        $cases[] = ['socle-11-socle-complet', 'generation', ['schedule' => self::ER_SOCLE_V1]];
        $cases[] = ['periode-12-vacances-reglages', 'generation', ['schedule' => self::ER_HOLIDAY_V1]];
        $cases[] = ['periode-13-fermeture-reglages', 'generation', ['schedule' => self::ER_CLOSURE_V1]];
        $cases[] = ['validation-14-deplacement-socle', 'validation', ['slot' => self::erId('5107', 2), 'target' => [1, '19:30', $nord]]];
        $cases[] = ['validation-15-deplacement-periode', 'validation', ['slot' => self::erId('5107', 12), 'target' => [1, '18:00', $nord]]];
        $cases[] = ['socle-23-trajet-passerelle-regle-eteinte', 'generation', ['schedule' => self::ER_SOCLE_V1]];
        $cases[] = ['periode-24-vacances-regle-eteinte-cochee', 'generation', ['schedule' => self::ER_HOLIDAY_V1]];

        foreach ($cases as $case) {
            yield $case[0] => $case;
        }
    }

    /** Le modèle : une base neuve chargée du schéma figé, copiée ensuite pour chaque cas. */
    public static function setUpBeforeClass(): void
    {
        $server = self::maintenanceConnection();
        $server->executeStatement(\sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', self::templateName()));
        $server->executeStatement(\sprintf('CREATE DATABASE %s', self::templateName()));
        $server->close();

        $template = self::ownerConnection(self::templateName());
        $template->executeStatement((string) file_get_contents(self::SCHEMA_FILE));
        $template->close();
    }

    public static function tearDownAfterClass(): void
    {
        $server = self::maintenanceConnection();
        $server->executeStatement(\sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', self::caseName()));
        $server->executeStatement(\sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', self::templateName()));
        $server->close();
    }

    private static function maintenanceConnection(): Connection
    {
        return self::ownerConnection('postgres');
    }

    private static function ownerConnection(string $database): Connection
    {
        $params = new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql'])->parse(self::withDatabase(self::variable('DATABASE_ADMIN_URL'), $database));

        return DriverManager::getConnection($params);
    }

    /** Le nom de la base de test, suffixé : la chaîne ne touche jamais la base de test elle-même. */
    private static function templateName(): string
    {
        return self::testDatabaseName() . '_lot4_avant';
    }

    private static function caseName(): string
    {
        return self::$caseDatabase ??= self::testDatabaseName() . '_lot4_cas';
    }

    /** Lu une fois, avant que l'URL ne soit branchée sur la base du cas. */
    private static function testDatabaseName(): string
    {
        if (null === self::$testDatabase) {
            $path = parse_url(self::variable('DATABASE_ADMIN_URL'), \PHP_URL_PATH);
            self::assertIsString($path);
            self::$testDatabase = ltrim($path, '/');
            self::assertMatchesRegularExpression('/^[a-z0-9_]+_test$/', self::$testDatabase, 'la chaîne ne tourne que sur une base de test');
        }

        return self::$testDatabase;
    }

    private static function withDatabase(string $url, string $database): string
    {
        $replaced = preg_replace('~/[^/?]+(\?.*)?$~', '/' . $database . '$1', $url);
        self::assertIsString($replaced);

        return $replaced;
    }

    private static function variable(string $name): string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);
        self::assertIsString($value, \sprintf('%s doit être posée', $name));

        return $value;
    }

    /**
     * @param 'generation'|'placement'|'validation' $rail
     * @param array<string, mixed>                  $arguments
     */
    #[DataProvider('references')]
    public function testTheMigratedDecorGivesTheReferenceRequest(string $reference, string $rail, array $arguments): void
    {
        $played = $this->migrate();
        self::assertSame(self::LOT_MIGRATIONS, $played, 'la chaîne joue exactement les migrations du lot');
        // Lot 5 : la procédure du lot capture la copie des versions gardées après les migrations (§6, étape 2).
        self::assertSame(0, $this->console(['command' => 'app:plans:capture-version-states']), 'la capture réussit');
        // Chantier « bulle », PR 3b : la procédure convertit ensuite les règles de période et prend la photo des règles
        // « garder ses créneaux de saison » (plan du chantier, §6, étape 3) ; la demande du jour de la conversion est
        // identique (références 3, 8, 10 en régime « garder »), la 24 perd la règle éteinte que le moteur ignorait.
        self::assertSame(0, $this->console(['command' => 'app:plans:convert-period-rules']), 'la conversion des règles de période réussit');
        self::assertSame(0, $this->console(['command' => 'app:plans:convert-period-rules', '--check' => true]), '--check rend 0 après la conversion');
        // Lot 11, PR 1 : la procédure convertit enfin les passerelles des copies de version en cases (plan §4, ordre de mise
        // en production). La migration a coché la case de chaque passerelle dans chaque planning (règle (b) : ces décors
        // n'ont jamais eu de copie de passerelle) : la demande est identique à l'octet (références 23 et 24 : U15 M → SM1).
        self::assertSame(0, $this->console(['command' => 'app:plans:convert-structure-links']), 'la conversion des passerelles réussit');
        self::assertSame(0, $this->console(['command' => 'app:plans:convert-structure-links', '--check' => true]), '--check des passerelles rend 0 après la conversion');

        $this->scopeGucToClub(self::ER_CLUB);
        $body = match ($rail) {
            'generation' => $this->runGeneration((string) $arguments['schedule'], $arguments['source'] ?? null, $arguments['fill'] ?? null)['body'],
            'placement' => $this->runPlacement($arguments['window'] ?? null),
            'validation' => $this->runMoveValidation((string) $arguments['slot'], $arguments['target']),
        };

        $this->assertReference(self::MIGRATED_REFERENCES[$reference] ?? $reference, $body);
    }

    /**
     * La conversion de la PR 2 : chaque ligne du socle des six familles reçoit le plan de saison de sa saison,
     * une ligne de période garde son plan, aucune ligne n'est perdue ; la colonne devient obligatoire, avec une
     * clé en cascade vers le plan ; le pointeur de version chargée du socle passe de la saison à son plan.
     * Trois décors : le socle complet (occupation, groupe mutualisé), des vacances (pointeur posé), une
     * fermeture (groupes de période).
     */
    #[TestWith(['socle-11-socle-complet'])]
    #[TestWith(['periode-12-vacances-reglages'])]
    #[TestWith(['periode-13-fermeture-reglages'])]
    public function testTheConversionGivesEverySocleRowItsSeasonPlan(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $rowsBefore = [];
        foreach (self::SOCLE_TABLES as $table) {
            $rowsBefore[$table] = $this->planOfEachRow($admin, $table);
        }
        $pointerBefore = $admin->fetchOne('SELECT live_context_schedule_id FROM season WHERE id = ?', [self::DECOR_SEASON]);
        self::assertNotSame([], $rowsBefore['venue_training_slot'], 'témoin : le décor a une grille de socle à convertir');

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        $seasonPlan = $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = ?', [self::DECOR_SEASON, 'SEASON']);
        self::assertIsString($seasonPlan, 'la saison a son plan de saison');
        foreach (self::SOCLE_TABLES as $table) {
            $expected = array_map(static fn (?string $plan): string => $plan ?? $seasonPlan, $rowsBefore[$table]);
            // Seules les lignes d'avant se comparent : la conversion en ajoute (règles de bien-être d'un plan ancien).
            self::assertSame($expected, array_intersect_key($this->planOfEachRow($admin, $table), $expected), \sprintf('%s : chaque ligne du socle porte le plan de saison, chaque ligne de période garde le sien, aucune ne manque', $table));
            self::assertSame('NO', $admin->fetchOne('SELECT is_nullable FROM information_schema.columns WHERE table_schema = \'public\' AND table_name = ? AND column_name = \'schedule_plan_id\'', [$table]), \sprintf('%s.schedule_plan_id est obligatoire', $table));
            self::assertSame(1, (int) $admin->fetchOne(
                'SELECT COUNT(*) FROM pg_constraint c JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)'
                . ' WHERE c.contype = \'f\' AND c.conrelid = (\'public.\' || ?)::regclass AND c.confrelid = \'public.schedule_plan\'::regclass'
                . ' AND a.attname = \'schedule_plan_id\' AND c.confdeltype = \'c\'',
                [$table],
            ), \sprintf('%s : une clé vers le plan, en cascade', $table));
        }

        self::assertFalse($this->columnExists($admin, 'season', 'live_context_schedule_id'), 'le pointeur de la saison est supprimé : un seul pointeur, sur le plan');
        self::assertSame(false === $pointerBefore ? null : $pointerBefore, $admin->fetchOne('SELECT lock_source_schedule_id FROM schedule_plan WHERE id = ?', [$seasonPlan]), 'la version chargée du socle est recopiée sur son plan');
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_index i WHERE i.indrelid = \'public.schedule_plan\'::regclass AND i.indisunique AND i.indpred IS NULL'
            . ' AND (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a WHERE a.attrelid = i.indrelid AND a.attnum = ANY (i.indkey::int2[])) = ARRAY[\'club_id\', \'id\']',
        ), 'schedule_plan porte l\'unicité (id, club_id) que les clés composées des tables à venir viseront');
    }

    /**
     * Une saison sans plan de saison (née avant les plans) en reçoit un à la conversion, et sa grille le porte.
     */
    #[TestWith(['socle-11-socle-complet'])]
    public function testTheConversionCreatesTheMissingSeasonPlan(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $orphanSeason = 'e1a50000-0000-4000-8000-000000000027';
        $orphanSlot = 'e1a50000-0000-4000-8000-0000000005a7';
        $admin->executeStatement(
            'INSERT INTO season SELECT * FROM json_populate_record(NULL::season, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'name\', \'2026-2027\', \'start_date\', \'2026-08-01\', \'end_date\', \'2027-07-15\', \'live_context_schedule_id\', NULL))::json FROM season s WHERE s.id = ?))',
            [$orphanSeason, self::DECOR_SEASON],
        );
        $admin->executeStatement(
            'INSERT INTO venue_training_slot SELECT * FROM json_populate_record(NULL::venue_training_slot, (SELECT (row_to_json(v)::jsonb || jsonb_build_object(\'id\', ?::text, \'season_id\', ?::text))::json FROM venue_training_slot v WHERE v.season_id = ? AND v.schedule_plan_id IS NULL LIMIT 1))',
            [$orphanSlot, $orphanSeason, self::DECOR_SEASON],
        );
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_plan WHERE season_id = ?', [$orphanSeason]), 'témoin : la saison ajoutée n\'a pas de plan');

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        $plans = $admin->fetchAllAssociative('SELECT id, club_id, type FROM schedule_plan WHERE season_id = ?', [$orphanSeason]);
        self::assertCount(1, $plans, 'la saison a un plan, un seul');
        self::assertSame(['club_id' => self::DECOR_CLUB, 'type' => 'SEASON'], ['club_id' => $plans[0]['club_id'], 'type' => $plans[0]['type']], 'c\'est le plan de saison du club');
        self::assertSame($plans[0]['id'], $admin->fetchOne('SELECT schedule_plan_id FROM venue_training_slot WHERE id = ?', [$orphanSlot]), 'la grille de cette saison porte ce plan');
    }

    /**
     * Lot 5, PR 3 (ligne 19 du plan) : la chaîne supprime la table des photos de structure, sans retour (aucun
     * `down()`), même quand elle porte des photos — la copie d'état (`schedule_state`) l'a remplacée. Les deux
     * conversions de photos des PR 2 et 3a ne sont plus vérifiées ici : leur résultat part avec la table, dans la
     * même mise en production, et rien ne le lit plus.
     */
    #[TestWith(['periode-12-vacances-reglages'])]
    public function testTheChainDropsThePhotoTable(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $admin->executeStatement(
            'INSERT INTO schedule_structure_snapshot (id, created_at, updated_at, club_id, season_id, schedule_id, data) VALUES (?, now(), now(), ?, ?, ?, ?)',
            ['f0700000-0000-4000-8000-0000000000aa', self::DECOR_CLUB, self::DECOR_SEASON, '5c4e0000-0000-4000-8000-000000000001', json_encode(['Team' => []], \JSON_THROW_ON_ERROR)],
        );
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_structure_snapshot'), 'témoin : avant la chaîne, la table porte une photo');

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        self::assertNull($admin->fetchOne('SELECT to_regclass(\'public.schedule_structure_snapshot\')'), 'la table des photos n\'existe plus');
    }

    /**
     * Lot 4, PR 3a (ligne 13 du plan) : la conversion donne une ligne `plan_team` à chaque couple (plan, équipe) de la
     * saison, socle compris. Le socle reçoit les valeurs de l'équipe ; un plan de période reçoit son exception si elle
     * existe, champ par champ, sinon la valeur du socle du jour. Table d'exception, colonnes de l'équipe et drapeau de
     * pré-sélection disparaissent ; la table porte son unicité, sa clé composée en cascade vers le plan et sa RLS.
     *
     * Ligne 20 du plan, deux plans de vacances de plus dans le décor, jamais ouverts (drapeau à faux) : celui qui a déjà
     * une version garde toutes ses équipes, pour ne pas changer un planning déjà fait ; celui qui n'en a aucune reçoit la
     * pré-sélection (les deux premiers rangs : SM1 rang 1, U15 M et U17 M rang 2 ; U13 F, rang 3, écartée).
     */
    #[TestWith(['periode-12-vacances-reglages'])]
    public function testTheConversionGivesEveryTeamALineInEveryPlan(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = ?', [self::DECOR_SEASON, 'SEASON']);
        $openedHoliday = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = ? AND team_selection_initialized', [self::DECOR_SEASON, 'HOLIDAY']);
        self::assertNotSame('', $openedHoliday, 'témoin : le décor a un plan de vacances déjà ouvert');
        [$withVersion, $withoutVersion] = $this->addTwoNeverOpenedHolidayPlans($admin, $openedHoliday);
        // Le référentiel des rangs, tel qu'en production (S, A, B, C, D) : le schéma figé l'a vide.
        $admin->executeStatement(
            'INSERT INTO priority_tier (id, version, created_at, updated_at, label, name, color, or_tools_weight, default_min_sessions)'
            . ' VALUES (1, 1, now(), now(), \'S\', \'Elite\', \'#FFD700\', 10000, 3), (2, 1, now(), now(), \'A\', \'Régional+\', \'#C0C0C0\', 1000, 2),'
            . ' (3, 1, now(), now(), \'B\', \'Régional\', \'#CD7F32\', 100, 2), (4, 1, now(), now(), \'C\', \'Départemental\', \'#3498DB\', 10, 2),'
            . ' (5, 1, now(), now(), \'D\', \'Loisir\', \'#95A5A6\', 1, 1) ON CONFLICT (id) DO NOTHING',
        );
        $teams = $admin->fetchAllAssociativeIndexed('SELECT id, sessions_per_week, max_sessions_per_day FROM team WHERE season_id = ? ORDER BY id', [self::DECOR_SEASON]);
        self::assertSame(array_values(self::DECOR_TEAMS), array_keys($teams), 'témoin : les quatre équipes du décor');
        $plans = (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_plan WHERE season_id = ?', [self::DECOR_SEASON]);
        self::assertSame(4, $plans, 'témoin : socle, vacances ouvertes, et les deux plans jamais ouverts');

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        self::assertSame(\count($teams) * $plans, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_team WHERE season_id = ?', [self::DECOR_SEASON]), 'une ligne par (plan, équipe), ni plus ni moins');
        self::assertSame(0, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM plan_team l JOIN schedule_plan p ON p.id = l.schedule_plan_id WHERE l.club_id <> p.club_id OR l.season_id <> p.season_id',
        ), 'chaque ligne porte le club et la saison de son plan');

        $socle = [];
        foreach ($teams as $id => $team) {
            $socle[$id] = [true, (int) $team['sessions_per_week'], (int) $team['max_sessions_per_day'], null];
        }
        self::assertSame($socle, $this->linesOf($admin, $seasonPlan), 'le socle reçoit les séances et le plafond de chaque équipe');

        $u13f = self::DECOR_TEAMS['U13 F'];
        $u15m = self::DECOR_TEAMS['U15 M'];
        $sm1 = self::DECOR_TEAMS['SM1'];
        $opened = $socle;
        $opened[$u13f][0] = false;   // exception : écartée, séances et plafond nuls → ceux du socle du jour
        $opened[$u15m][1] = 1;       // exception : 1 séance
        $opened[$sm1][2] = 2;        // exception : plafond 2
        self::assertSame($opened, $this->linesOf($admin, $openedHoliday), 'le plan de vacances ouvert garde ses exceptions champ par champ, le reste vaut le socle du jour (U17 M, créée après la naissance, participe)');

        self::assertSame($socle, $this->linesOf($admin, $withVersion), 'un plan de vacances jamais ouvert qui a déjà une version garde toutes ses équipes');

        $preselected = $socle;
        $preselected[$u13f][0] = false;
        self::assertSame($preselected, $this->linesOf($admin, $withoutVersion), 'un plan de vacances jamais ouvert, sans version, reçoit la pré-sélection : les deux premiers rangs');

        self::assertNull($admin->fetchOne('SELECT to_regclass(\'public.team_period_override\')'), 'la table d\'exception est supprimée');
        self::assertFalse($this->columnExists($admin, 'team', 'sessions_per_week'), 'les séances quittent l\'équipe');
        self::assertFalse($this->columnExists($admin, 'team', 'max_sessions_per_day'), 'le plafond quitte l\'équipe');
        self::assertFalse($this->columnExists($admin, 'schedule_plan', 'team_selection_initialized'), 'le drapeau de pré-sélection est supprimé');
        foreach (['participates', 'sessions_per_week', 'max_sessions_per_day'] as $column) {
            self::assertSame('NO', $admin->fetchOne('SELECT is_nullable FROM information_schema.columns WHERE table_schema = \'public\' AND table_name = \'plan_team\' AND column_name = ?', [$column]), \sprintf('plan_team.%s est obligatoire', $column));
        }
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_index i WHERE i.indrelid = \'public.plan_team\'::regclass AND i.indisunique AND i.indpred IS NULL'
            . ' AND (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a WHERE a.attrelid = i.indrelid AND a.attnum = ANY (i.indkey::int2[])) = ARRAY[\'schedule_plan_id\', \'team_id\']',
        ), 'une ligne par couple (plan, équipe)');
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_constraint c WHERE c.contype = \'f\' AND c.conrelid = \'public.plan_team\'::regclass'
            . ' AND c.confrelid = \'public.schedule_plan\'::regclass AND c.confdeltype = \'c\''
            . ' AND (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a WHERE a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)) = ARRAY[\'club_id\', \'schedule_plan_id\']',
        ), 'une clé composée (plan, club) vers le plan, en cascade : une ligne ne désigne jamais le plan d\'un autre club');
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_constraint c WHERE c.contype = \'f\' AND c.conrelid = \'public.plan_team\'::regclass'
            . ' AND c.confrelid = \'public.team\'::regclass AND c.confdeltype = \'a\''
            . ' AND (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a WHERE a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)) = ARRAY[\'club_id\', \'team_id\']',
        ), 'lot 6, PR 3 : une clé composée (équipe, club) vers l\'équipe, sans effacement — « Charger » ne supprime plus aucune équipe (PlanStates::UPDATED_ONLY), l\'écart E6 du lot 4 est levé');
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM pg_class WHERE oid = \'public.plan_team\'::regclass AND relrowsecurity AND relforcerowsecurity'), 'la RLS est active et forcée');
    }

    /**
     * Lot 4, PR 3a, décor faussé : deux exceptions pour le même couple (plan, équipe) — l'unicité retirée exprès —
     * donneraient deux lignes, ou une au hasard. La conversion s'annule : la table d'exception et les colonnes de
     * l'équipe restent, aucune ligne n'est écrite, la migration n'est pas enregistrée.
     */
    #[TestWith(['periode-12-vacances-reglages'])]
    public function testTheTeamConversionIsCancelledWhenTheCountWouldDiffer(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $admin->executeStatement('DROP INDEX uniq_team_period_override');
        $admin->executeStatement(
            'INSERT INTO team_period_override SELECT * FROM json_populate_record(NULL::team_period_override, (SELECT (row_to_json(o)::jsonb || jsonb_build_object(\'id\', ?::text, \'sessions_per_week\', 3))::json FROM team_period_override o WHERE o.team_id = ?))',
            ['d7e00000-0000-4000-8000-0000000000dd', self::DECOR_TEAMS['U15 M']],
        );
        self::assertSame(2, (int) $admin->fetchOne('SELECT COUNT(*) FROM team_period_override WHERE team_id = ?', [self::DECOR_TEAMS['U15 M']]), 'témoin : deux exceptions pour le même couple');

        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, 'la conversion refuse un décor qui donnerait un autre compte que équipes × plans : ' . $output);
        $recorded = array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
        self::assertNotContains('DoctrineMigrations\Version20261128120000', $recorded, 'la migration n\'est pas enregistrée');
        self::assertNotNull($admin->fetchOne('SELECT to_regclass(\'public.team_period_override\')'), 'la table d\'exception est toujours là');
        self::assertTrue($this->columnExists($admin, 'team', 'sessions_per_week'), 'les séances sont toujours sur l\'équipe');
        self::assertTrue($this->columnExists($admin, 'schedule_plan', 'team_selection_initialized'), 'le drapeau est toujours là');
        self::assertNull($admin->fetchOne('SELECT to_regclass(\'public.plan_team\')'), 'aucune ligne n\'est écrite');
    }

    /**
     * Lot 4, PR 3b (ligne 24 du plan) : la conversion donne une ligne `plan_venue` à chaque couple (plan de période,
     * gymnase) de la saison, aucune au plan de saison. Sans réglage, la ligne vaut le défaut (participe, fermeture non
     * levée, sans masque) ; « hors service » devient « ne participe pas », masque dormant conservé ; « grille
     * ressaisie » devient « effet de fermeture levé » ; le masque passe tel quel. La table d'exception disparaît ; la
     * table neuve porte son unicité, sa clé composée en cascade vers le plan, aucune clé vers le gymnase, et sa RLS.
     *
     * Décor 12 (vacances) : Gymnase Sud hors service, Gymnase Nord fermé le mercredi par le masque. Décor 13
     * (fermeture) : Gymnase Nord à grille ressaisie ; le test y ajoute le Gymnase Sud hors service avec un masque
     * (samedi ouvert), dormant.
     */
    #[TestWith(['periode-12-vacances-reglages'])]
    #[TestWith(['periode-13-fermeture-reglages'])]
    public function testTheConversionGivesEveryVenueALineInEveryPeriodPlan(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = ?', [self::DECOR_SEASON, 'SEASON']);
        $periodPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type <> ?', [self::DECOR_SEASON, 'SEASON']);
        self::assertNotSame('', $periodPlan, 'témoin : le décor a un plan de période');
        $nord = self::DECOR_VENUES['Gymnase Nord'];
        $sud = self::DECOR_VENUES['Gymnase Sud'];
        if ('periode-13-fermeture-reglages' === $decor) {
            $admin->executeStatement(
                'INSERT INTO venue_period_override (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, venue_id, mode, day_overrides)'
                . ' VALUES (?, 1, now(), now(), ?, ?, ?, ?, \'DISABLED\', \'{"6":"OPEN"}\')',
                ['dbe00000-0000-4000-8000-0000000000d1', self::DECOR_CLUB, self::DECOR_SEASON, $periodPlan, $sud],
            );
        }
        self::assertSame(array_values(self::DECOR_VENUES), array_map(strval(...), $admin->fetchFirstColumn('SELECT id FROM venue WHERE season_id = ? ORDER BY id', [self::DECOR_SEASON])), 'témoin : les deux gymnases du décor');
        self::assertSame(2, (int) $admin->fetchOne('SELECT COUNT(*) FROM venue_period_override WHERE schedule_plan_id = ?', [$periodPlan]), 'témoin : deux réglages de gymnase à convertir');

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        $expected = match ($decor) {
            'periode-12-vacances-reglages' => [$nord => [true, false, [3 => 'CLOSED']], $sud => [false, false, null]],
            default => [$nord => [true, true, null], $sud => [false, false, [6 => 'OPEN']]],
        };
        self::assertSame($expected, $this->venueLinesOf($admin, $periodPlan), 'chaque réglage de gymnase devient sa ligne, champ par champ');
        // Lot 6, PR 4 : la chaîne joue aussi la ligne de gymnase du planning de saison, cochée, au défaut.
        self::assertSame([$nord => [true, false, null], $sud => [true, false, null]], $this->venueLinesOf($admin, $seasonPlan), 'au planning de saison, une ligne cochée par gymnase (lot 6, PR 4)');
        self::assertSame(4, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_venue WHERE season_id = ?', [self::DECOR_SEASON]), 'une ligne par (plan, gymnase), planning de saison compris, ni plus ni moins');
        self::assertSame(0, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM plan_venue l JOIN schedule_plan p ON p.id = l.schedule_plan_id WHERE l.club_id <> p.club_id OR l.season_id <> p.season_id',
        ), 'chaque ligne porte le club et la saison de son plan');

        self::assertNull($admin->fetchOne('SELECT to_regclass(\'public.venue_period_override\')'), 'la table d\'exception est supprimée');
        foreach (['participates', 'closure_lifted'] as $column) {
            self::assertSame('NO', $admin->fetchOne('SELECT is_nullable FROM information_schema.columns WHERE table_schema = \'public\' AND table_name = \'plan_venue\' AND column_name = ?', [$column]), \sprintf('plan_venue.%s est obligatoire', $column));
        }
        self::assertSame('false', $admin->fetchOne('SELECT column_default FROM information_schema.columns WHERE table_schema = \'public\' AND table_name = \'plan_venue\' AND column_name = \'closure_lifted\''), 'l\'effet de fermeture n\'est pas levé par défaut');
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_index i WHERE i.indrelid = \'public.plan_venue\'::regclass AND i.indisunique AND i.indpred IS NULL'
            . ' AND (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a WHERE a.attrelid = i.indrelid AND a.attnum = ANY (i.indkey::int2[])) = ARRAY[\'schedule_plan_id\', \'venue_id\']',
        ), 'une ligne par couple (plan, gymnase)');
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_constraint c WHERE c.contype = \'f\' AND c.conrelid = \'public.plan_venue\'::regclass'
            . ' AND c.confrelid = \'public.schedule_plan\'::regclass AND c.confdeltype = \'c\''
            . ' AND (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a WHERE a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)) = ARRAY[\'club_id\', \'schedule_plan_id\']',
        ), 'une clé composée (plan, club) vers le plan, en cascade : une ligne ne désigne jamais le plan d\'un autre club');
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_constraint c WHERE c.contype = \'f\' AND c.conrelid = \'public.plan_venue\'::regclass'
            . ' AND c.confrelid = \'public.venue\'::regclass AND c.confdeltype = \'a\''
            . ' AND (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a WHERE a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)) = ARRAY[\'club_id\', \'venue_id\']',
        ), 'lot 6, PR 3 : une clé composée (gymnase, club) vers le gymnase, sans effacement — « Charger » ne supprime plus aucun gymnase (PlanStates::UPDATED_ONLY), l\'écart E6 du lot 4 est levé');
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM pg_class WHERE oid = \'public.plan_venue\'::regclass AND relrowsecurity AND relforcerowsecurity'), 'la RLS est active et forcée');
    }

    /**
     * Lot 4, PR 3b, décor faussé : deux réglages pour le même couple (plan, gymnase) — l'unicité retirée exprès —
     * donneraient deux lignes, ou une au hasard. La conversion s'annule : la table d'exception reste, aucune ligne
     * n'est écrite, la migration n'est pas enregistrée.
     */
    #[TestWith(['periode-12-vacances-reglages'])]
    public function testTheVenueConversionIsCancelledWhenTheCountWouldDiffer(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $admin->executeStatement('DROP INDEX uniq_venue_period_override');
        $admin->executeStatement(
            'INSERT INTO venue_period_override SELECT * FROM json_populate_record(NULL::venue_period_override, (SELECT (row_to_json(o)::jsonb || jsonb_build_object(\'id\', ?::text, \'mode\', \'BLANK\', \'day_overrides\', NULL))::json FROM venue_period_override o WHERE o.venue_id = ?))',
            ['dbe00000-0000-4000-8000-0000000000dd', self::DECOR_VENUES['Gymnase Nord']],
        );
        self::assertSame(2, (int) $admin->fetchOne('SELECT COUNT(*) FROM venue_period_override WHERE venue_id = ?', [self::DECOR_VENUES['Gymnase Nord']]), 'témoin : deux réglages pour le même couple');

        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, 'la conversion refuse un décor qui donnerait un autre compte que gymnases × plans de période : ' . $output);
        $recorded = array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
        self::assertNotContains('DoctrineMigrations\Version20261129120000', $recorded, 'la migration n\'est pas enregistrée');
        self::assertNotNull($admin->fetchOne('SELECT to_regclass(\'public.venue_period_override\')'), 'la table d\'exception est toujours là');
        self::assertNull($admin->fetchOne('SELECT to_regclass(\'public.plan_venue\')'), 'aucune ligne n\'est écrite');
    }

    /**
     * Lot 4, PR 4 (ligne 29 du plan) : la conversion donne une ligne `plan_constraint` à chaque couple (plan de période,
     * contrainte permanente) de la saison, aucune au plan de saison ni pour une contrainte datée. Une coche de période
     * devient la valeur de sa ligne ; sans coche, la ligne vaut le défaut de la nature (fermeture : tout s'applique ;
     * vacances : seules les règles de club). Une coche dont la contrainte n'existe plus ne donne aucune ligne. La table
     * d'exception disparaît ; la table neuve porte son unicité, sa clé composée en cascade vers le plan, aucune clé vers
     * la contrainte, et sa RLS.
     *
     * Décor 12 (vacances) : la règle d'équipe 2 cochée, la règle de club 31 décochée ; la règle datée 32 sans ligne.
     * Décor 13 (fermeture) : la règle d'équipe 1 décochée ; la règle d'équipe 42 créée après la naissance de la
     * fermeture s'applique ; la fermeture datée 41 sans ligne. Le test ajoute une coche orpheline.
     */
    #[TestWith(['periode-12-vacances-reglages'])]
    #[TestWith(['periode-13-fermeture-reglages'])]
    public function testTheConversionGivesEveryPermanentRuleALineInEveryPeriodPlan(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = ?', [self::DECOR_SEASON, 'SEASON']);
        $periodPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type <> ?', [self::DECOR_SEASON, 'SEASON']);
        self::assertNotSame('', $periodPlan, 'témoin : le décor a un plan de période');
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_plan WHERE season_id = ? AND type <> ?', [self::DECOR_SEASON, 'SEASON']), 'témoin : un seul plan de période');
        $permanent = array_map(strval(...), $admin->fetchFirstColumn('SELECT id FROM "constraint" WHERE season_id = ? AND calendar_entry_id IS NULL ORDER BY id', [self::DECOR_SEASON]));
        $dated = array_map(strval(...), $admin->fetchFirstColumn('SELECT id FROM "constraint" WHERE season_id = ? AND calendar_entry_id IS NOT NULL ORDER BY id', [self::DECOR_SEASON]));
        self::assertNotSame([], $dated, 'témoin : le décor a une contrainte datée, qui ne doit recevoir aucune ligne');
        $orphan = 'dc000000-0000-4000-8000-0000000000ff';
        $admin->executeStatement(
            'INSERT INTO constraint_period_override SELECT * FROM json_populate_record(NULL::constraint_period_override, (SELECT (row_to_json(o)::jsonb || jsonb_build_object(\'id\', ?::text, \'constraint_id\', ?::text))::json FROM constraint_period_override o WHERE o.schedule_plan_id = ? LIMIT 1))',
            [$orphan, 'c0570000-0000-4000-8000-0000000000ff', $periodPlan],
        );
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM constraint_period_override WHERE id = ?', [$orphan]), 'témoin : une coche orpheline, dont la contrainte n\'existe pas');

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        $rules = self::DECOR_RULES;
        $expected = match ($decor) {
            'periode-12-vacances-reglages' => [
                $rules['équipe 1'] => false, $rules['équipe 2'] => true, $rules['équipe 3'] => false, $rules['coach 4'] => false, $rules['club 31'] => false,
            ],
            default => [
                $rules['équipe 1'] => false, $rules['équipe 2'] => true, $rules['équipe 3'] => true, $rules['coach 4'] => true, $rules['équipe 42'] => true,
            ],
        };
        ksort($expected);
        self::assertSame(array_keys($expected), $permanent, 'témoin : les contraintes permanentes du décor');
        self::assertSame($expected, $this->ruleLinesOf($admin, $periodPlan), 'chaque coche devient sa ligne, le reste vaut le défaut de la nature');
        self::assertSame([], $this->ruleLinesOf($admin, $seasonPlan), 'aucune ligne de règle au plan de saison');
        self::assertSame(\count($permanent), (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_constraint WHERE season_id = ?', [self::DECOR_SEASON]), 'une ligne par (plan de période, contrainte permanente), ni plus ni moins : ni datée, ni orpheline');
        self::assertSame(0, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM plan_constraint l JOIN schedule_plan p ON p.id = l.schedule_plan_id WHERE l.club_id <> p.club_id OR l.season_id <> p.season_id',
        ), 'chaque ligne porte le club et la saison de son plan');

        self::assertNull($admin->fetchOne('SELECT to_regclass(\'public.constraint_period_override\')'), 'la table d\'exception est supprimée');
        self::assertSame('NO', $admin->fetchOne('SELECT is_nullable FROM information_schema.columns WHERE table_schema = \'public\' AND table_name = \'plan_constraint\' AND column_name = \'applies\''), 'plan_constraint.applies est obligatoire');
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_index i WHERE i.indrelid = \'public.plan_constraint\'::regclass AND i.indisunique AND i.indpred IS NULL'
            . ' AND (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a WHERE a.attrelid = i.indrelid AND a.attnum = ANY (i.indkey::int2[])) = ARRAY[\'constraint_id\', \'schedule_plan_id\']',
        ), 'une ligne par couple (plan, contrainte)');
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_constraint c WHERE c.contype = \'f\' AND c.conrelid = \'public.plan_constraint\'::regclass'
            . ' AND c.confrelid = \'public.schedule_plan\'::regclass AND c.confdeltype = \'c\''
            . ' AND (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a WHERE a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)) = ARRAY[\'club_id\', \'schedule_plan_id\']',
        ), 'une clé composée (plan, club) vers le plan, en cascade : une ligne ne désigne jamais le plan d\'un autre club');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM pg_constraint c WHERE c.contype = \'f\' AND c.conrelid = \'public.plan_constraint\'::regclass AND c.confrelid = \'public."constraint"\'::regclass'), 'pas de clé vers la contrainte : « Charger » efface puis réinsère les contraintes permanentes (E6)');
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM pg_class WHERE oid = \'public.plan_constraint\'::regclass AND relrowsecurity AND relforcerowsecurity'), 'la RLS est active et forcée');
    }

    /**
     * Lot 4, PR 4, décor faussé : deux coches pour le même couple (plan, contrainte) — l'unicité retirée exprès —
     * donneraient deux lignes, ou une au hasard. La conversion s'annule : la table d'exception reste, aucune ligne n'est
     * écrite, la migration n'est pas enregistrée.
     */
    #[TestWith(['periode-12-vacances-reglages'])]
    public function testTheRuleConversionIsCancelledWhenTheCountWouldDiffer(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $admin->executeStatement('DROP INDEX uniq_constraint_period_override');
        $admin->executeStatement(
            'INSERT INTO constraint_period_override SELECT * FROM json_populate_record(NULL::constraint_period_override, (SELECT (row_to_json(o)::jsonb || jsonb_build_object(\'id\', ?::text, \'is_active\', NOT o.is_active))::json FROM constraint_period_override o WHERE o.constraint_id = ?))',
            ['dc000000-0000-4000-8000-0000000000dd', self::DECOR_RULES['club 31']],
        );
        self::assertSame(2, (int) $admin->fetchOne('SELECT COUNT(*) FROM constraint_period_override WHERE constraint_id = ?', [self::DECOR_RULES['club 31']]), 'témoin : deux coches pour le même couple');

        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, 'la conversion refuse un décor qui donnerait un autre compte que contraintes permanentes × plans de période : ' . $output);
        $recorded = array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
        self::assertNotContains('DoctrineMigrations\Version20261130120000', $recorded, 'la migration n\'est pas enregistrée');
        self::assertNotNull($admin->fetchOne('SELECT to_regclass(\'public.constraint_period_override\')'), 'la table d\'exception est toujours là');
        self::assertNull($admin->fetchOne('SELECT to_regclass(\'public.plan_constraint\')'), 'aucune ligne n\'est écrite');
    }

    /**
     * Lot 5, PR 2 (ligne 9 du plan, §6) : après toutes les migrations, la table des copies existe sur son contrat (une
     * copie par version, clé en cascade vers la version, RLS forcée) et la migration n'a rien copié ; la commande de
     * conversion donne alors à chaque version validée ou chargée une copie — autant de copies que de versions validées
     * ou chargées — égale à l'état vivant de son plan, si bien qu'aucun plan n'est « en attente » ; `--check` rend 0.
     *
     * Décor 12 seul : c'est le décor figé qui porte une version validée (le socle) avec des plans de période ; le décor
     * 11 n'en porte aucune (pointeurs nuls) et `decor-avant.sql` ne se recapture jamais. La version chargée sans être
     * validée est prouvée par `Integration/Command/CaptureVersionStatesCommandTest`.
     */
    #[TestWith(['periode-12-vacances-reglages'])]
    public function testTheConversionGivesEveryKeptVersionItsCopy(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $keptSql = 'SELECT DISTINCT v FROM (SELECT chosen_schedule_id AS v FROM schedule_plan UNION SELECT lock_source_schedule_id FROM schedule_plan) k WHERE v IS NOT NULL ORDER BY v';

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM pg_class WHERE oid = \'public.schedule_state\'::regclass AND relrowsecurity AND relforcerowsecurity'), 'la RLS est active et forcée');
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_constraint c JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)'
            . ' WHERE c.contype = \'f\' AND c.conrelid = \'public.schedule_state\'::regclass AND c.confrelid = \'public.schedule\'::regclass'
            . ' AND a.attname = \'schedule_id\' AND c.confdeltype = \'c\'',
        ), 'une clé vers la version, en cascade : la copie part avec sa version');
        self::assertSame(1, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM pg_index i WHERE i.indrelid = \'public.schedule_state\'::regclass AND i.indisunique AND i.indpred IS NULL'
            . ' AND (SELECT array_agg(a.attname::text) FROM pg_attribute a WHERE a.attrelid = i.indrelid AND a.attnum = ANY (i.indkey::int2[])) = ARRAY[\'schedule_id\']',
        ), 'une copie par version');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_state'), 'la migration ne copie rien : la capture est l\'étape suivante de la procédure');
        $kept = array_map(strval(...), $admin->fetchFirstColumn($keptSql));
        self::assertNotSame([], $kept, 'témoin : le décor a une version validée ou chargée');

        self::assertSame(0, $this->console(['command' => 'app:plans:capture-version-states']), 'la capture réussit');

        self::assertSame($kept, array_map(strval(...), $admin->fetchFirstColumn('SELECT schedule_id FROM schedule_state ORDER BY schedule_id')), 'autant de copies que de versions validées ou chargées, une chacune');
        $this->scopeGucToClub(self::ER_CLUB);
        $states = self::getContainer()->get(PlanStates::class);
        foreach ($kept as $versionId) {
            $planId = (string) $admin->fetchOne('SELECT schedule_plan_id FROM schedule WHERE id = ?', [$versionId]);
            self::assertTrue($states->of($versionId)->changesTo($states->capture($planId))->isEmpty(), 'la copie est l\'état vivant : aucun plan n\'est « en attente » après la conversion');
        }
        self::assertSame(0, $this->console(['command' => 'app:plans:capture-version-states', '--check' => true]), '--check rend 0 après la capture');
    }

    /**
     * Décision du fondateur (2026-11-22) : un plan de vacances né avant les copies de règles de bien-être les
     * reçoit à la conversion, aux valeurs de la saison du moment, puis ne suit plus la saison.
     */
    #[TestWith(['periode-12-vacances-reglages'])]
    public function testAnOldHolidayPlanKeepsTheWellBeingRulesItHadAtConversion(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $holidayPlan = $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = ?', [self::DECOR_SEASON, 'HOLIDAY']);
        self::assertIsString($holidayPlan);
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM implicit_rule_setting WHERE schedule_plan_id = ?', [$holidayPlan]), 'témoin : le plan de vacances n\'a aucune règle de bien-être à lui, il suit la saison');

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        $this->scopeGucToClub(self::DECOR_CLUB);
        $resolver = self::getContainer()->get(ImplicitRuleResolver::class);
        $atConversion = $resolver->resolve(self::DECOR_CLUB, self::DECOR_SEASON);
        self::assertSame($atConversion, $resolver->resolveForPlan(self::DECOR_CLUB, self::DECOR_SEASON, $holidayPlan), 'à la conversion, les vacances ont les règles de la saison');
        self::assertGreaterThan(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM implicit_rule_setting WHERE schedule_plan_id = ?', [$holidayPlan]), 'les règles sont écrites sur le plan de vacances');

        $admin->executeStatement(
            'UPDATE implicit_rule_setting SET intensity = CASE WHEN intensity = \'HARD\' THEN \'OFF\' ELSE \'HARD\' END'
            . ' WHERE season_id = ? AND schedule_plan_id = (SELECT id FROM schedule_plan WHERE season_id = ? AND type = \'SEASON\')',
            [self::DECOR_SEASON, self::DECOR_SEASON],
        );
        $this->erEm()->clear();
        self::assertNotSame($atConversion, $resolver->resolve(self::DECOR_CLUB, self::DECOR_SEASON), 'témoin : les règles de la saison ont changé');
        self::assertSame($atConversion, $resolver->resolveForPlan(self::DECOR_CLUB, self::DECOR_SEASON, $holidayPlan), 'les vacances gardent les règles qu\'elles avaient à la conversion');
    }

    /**
     * Décor faussé : une ligne du socle porte déjà l'identifiant du plan de saison (la mesure 5 en attend
     * zéro). La conversion s'annule : rien n'est migré, la base reste celle d'avant.
     */
    #[TestWith(['socle-11-socle-complet'])]
    public function testTheConversionIsCancelledWhenASocleRowAlreadyCarriesTheSeasonPlan(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $admin->executeStatement(
            'UPDATE venue_training_slot SET schedule_plan_id = (SELECT id FROM schedule_plan WHERE season_id = ? AND type = \'SEASON\')'
            . ' WHERE id = (SELECT id FROM venue_training_slot WHERE season_id = ? AND schedule_plan_id IS NULL ORDER BY id LIMIT 1)',
            [self::DECOR_SEASON, self::DECOR_SEASON],
        );
        $nullBefore = (int) $admin->fetchOne('SELECT COUNT(*) FROM venue_training_slot WHERE schedule_plan_id IS NULL');
        self::assertGreaterThan(0, $nullBefore, 'témoin : il reste des lignes de socle à convertir');

        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, 'la conversion refuse un décor où une ligne porte déjà le plan de saison : ' . $output);
        self::assertSame([], array_values(array_intersect(self::LOT_MIGRATIONS, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')))), 'la migration n\'est pas enregistrée');
        self::assertTrue($this->columnExists($admin, 'season', 'live_context_schedule_id'), 'le pointeur de la saison est toujours là');
        self::assertSame($nullBefore, (int) $admin->fetchOne('SELECT COUNT(*) FROM venue_training_slot WHERE schedule_plan_id IS NULL'), 'aucune ligne n\'a été convertie');
    }

    /**
     * Lot 9, PR 2 (ligne 8 du plan) : la passerelle et le trajet obligatoires, rangés `MANDATORY` avant le lot, sont
     * rangés `HARD` après la chaîne ; une passerelle souhaitée reste `PREFERRED` ; plus aucune des cinq colonnes
     * d'intensité ne porte le mot du moteur. La demande, elle, ne bouge pas (cas 23 de
     * testTheMigratedDecorGivesTheReferenceRequest). Que la base refuse ensuite ces mots :
     * `Integration/RuleIntensityCheckTest`, sur la base de test migrée par la même chaîne.
     */
    #[TestWith(['socle-23-trajet-passerelle-regle-eteinte'])]
    public function testTheIntensityConversionRenamesMandatoryToHard(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $preferred = '11c00000-0000-4000-8000-0000000000b1';
        $admin->executeStatement(
            'INSERT INTO team_link SELECT * FROM json_populate_record(NULL::team_link, (SELECT (row_to_json(l)::jsonb || jsonb_build_object(\'id\', ?::text, \'team_a_id\', ?::text, \'training_intensity\', \'PREFERRED\'))::json FROM team_link l WHERE l.id = ?))',
            [$preferred, self::DECOR_TEAMS['U13 F'], self::ER_LINK_23],
        );
        self::assertSame(['MANDATORY', 'MANDATORY', 'PREFERRED'], [
            $admin->fetchOne('SELECT training_intensity FROM team_link WHERE id = ?', [self::ER_LINK_23]),
            $admin->fetchOne('SELECT intensity FROM venue_travel_rule_setting WHERE season_id = ?', [self::DECOR_SEASON]),
            $admin->fetchOne('SELECT training_intensity FROM team_link WHERE id = ?', [$preferred]),
        ], 'témoin : passerelle et trajet obligatoires rangés MANDATORY, une passerelle souhaitée');

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        self::assertSame('HARD', $admin->fetchOne('SELECT training_intensity FROM team_link WHERE id = ?', [self::ER_LINK_23]), 'la passerelle obligatoire est rangée HARD');
        // Depuis la PR 3, le trajet est la ligne `travelTime` des réglages de règles, même identifiant que l'ancienne ligne.
        self::assertSame('HARD', $admin->fetchOne('SELECT intensity FROM implicit_rule_setting WHERE id = ?', [self::ER_TRAVEL_RULE_23]), 'le trajet obligatoire est rangé HARD');
        self::assertSame('PREFERRED', $admin->fetchOne('SELECT training_intensity FROM team_link WHERE id = ?', [$preferred]), 'une passerelle souhaitée ne bouge pas');
        self::assertSame(0, (int) $admin->fetchOne(
            'SELECT (SELECT COUNT(*) FROM "constraint" WHERE rule_type = \'MANDATORY\') + (SELECT COUNT(*) FROM match_constraint WHERE rule_type = \'MANDATORY\')'
            . ' + (SELECT COUNT(*) FROM team_link WHERE training_intensity = \'MANDATORY\') + (SELECT COUNT(*) FROM implicit_rule_setting WHERE intensity = \'MANDATORY\')',
        ), 'plus aucune colonne d\'intensité ne range le mot du moteur');
    }

    /**
     * Lot 9, PR 3 (ligne 14 du plan) : la règle de trajet d'une saison devient la ligne `travelTime` de son plan de
     * saison, au même identifiant et aux mêmes valeurs ; chaque plan de période reçoit une ligne, une seule, aux valeurs
     * de sa saison (ses défauts si la saison n'en réglait aucune, et le plan de saison n'en reçoit alors aucune) ; la
     * table disparaît. Deux décors : un trajet obligatoire réglé (référence 24), aucun réglage (référence 12).
     *
     * @param array{intensity: string, toleranceMinutes: int, defaultMinutes: int}|null $seasonLine
     * @param array{intensity: string, toleranceMinutes: int, defaultMinutes: int}      $periodLine
     */
    #[TestWith(['periode-24-vacances-regle-eteinte-cochee', ['intensity' => 'HARD', 'toleranceMinutes' => 10, 'defaultMinutes' => 15], ['intensity' => 'HARD', 'toleranceMinutes' => 10, 'defaultMinutes' => 15]])]
    #[TestWith(['periode-12-vacances-reglages', null, ['intensity' => 'PREFERRED', 'toleranceMinutes' => 20, 'defaultMinutes' => 20]])]
    public function testTheTravelConversionGivesEveryPlanItsTravelLine(string $decor, ?array $seasonLine, array $periodLine): void
    {
        $admin = self::ownerConnection(self::caseName());
        $periodPlans = $admin->fetchFirstColumn('SELECT id FROM schedule_plan WHERE season_id = ? AND type <> \'SEASON\' ORDER BY id', [self::DECOR_SEASON]);
        self::assertNotSame([], $periodPlans, 'témoin : le décor a au moins un plan de période');
        self::assertSame(null === $seasonLine ? 0 : 1, (int) $admin->fetchOne('SELECT COUNT(*) FROM venue_travel_rule_setting WHERE season_id = ?', [self::DECOR_SEASON]), 'témoin : le réglage de trajet de la saison');

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = \'SEASON\'', [self::DECOR_SEASON]);
        self::assertSame($seasonLine, $this->storedTravelRule($admin, $seasonPlan), 'le plan de saison porte la règle de sa saison, ou aucune');
        if (null !== $seasonLine) {
            self::assertSame($seasonPlan, $admin->fetchOne('SELECT schedule_plan_id FROM implicit_rule_setting WHERE id = ? AND rule_key = \'travelTime\'', [self::ER_TRAVEL_RULE_23]), 'la ligne de la saison garde son identifiant, sur le plan de saison');
        }
        foreach ($periodPlans as $plan) {
            self::assertSame($periodLine, $this->storedTravelRule($admin, (string) $plan), \sprintf('le plan de période %s reçoit une ligne aux valeurs de sa saison', $plan));
        }
        self::assertSame(\count($periodPlans) + (null === $seasonLine ? 0 : 1), (int) $admin->fetchOne('SELECT COUNT(*) FROM implicit_rule_setting WHERE rule_key = \'travelTime\' AND season_id = ?', [self::DECOR_SEASON]), 'une ligne par plan de période, plus celle de la saison réglée');
        self::assertNull($admin->fetchOne('SELECT to_regclass(\'public.venue_travel_rule_setting\')'), 'la table du réglage de trajet par saison n\'existe plus');
    }

    /**
     * Lot 9, PR 3, décors faussés (ligne 14 du plan), joués entre la migration de la PR 2 et celle de la PR 3 : un plan
     * de période sans aucune ligne de bien-être (la mesure 5 en attend zéro) ; une ligne `travelTime` déjà présente sur
     * un plan de période, qui ne recevrait donc pas la sienne. La conversion s'annule : la migration n'est pas
     * enregistrée, la table du réglage par saison est toujours là, aucune ligne de trajet n'a été écrite.
     */
    #[TestWith(['periode-24-vacances-regle-eteinte-cochee', 'aucune ligne de bien-être'])]
    #[TestWith(['periode-24-vacances-regle-eteinte-cochee', 'une ligne de trajet déjà là'])]
    public function testTheTravelConversionIsCancelledOnAPeriodPlanOutsideTheExpected(string $decor, string $fault): void
    {
        $admin = self::ownerConnection(self::caseName());
        [$code, $output] = $this->runMigrationsUpTo(self::INTENSITY_MIGRATION);
        self::assertSame(0, $code, 'la chaîne se joue jusqu\'à la PR 2 : ' . $output);
        $holiday = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = \'HOLIDAY\' ORDER BY id LIMIT 1', [self::DECOR_SEASON]);
        self::assertNotSame('', $holiday, 'témoin : le décor a un plan de vacances');
        if ('aucune ligne de bien-être' === $fault) {
            $admin->executeStatement('DELETE FROM implicit_rule_setting WHERE schedule_plan_id = ?', [$holiday]);
            $planted = 0;
        } else {
            $admin->executeStatement(
                'INSERT INTO implicit_rule_setting (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, rule_key, intensity, params)'
                . ' VALUES (\'7a7e5e70-0000-4000-8000-0000000000f0\', 1, now(), now(), ?, ?, ?, \'travelTime\', \'OFF\', NULL)',
                [self::DECOR_CLUB, self::DECOR_SEASON, $holiday],
            );
            $planted = 1;
        }

        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, \sprintf('la conversion refuse un plan de période hors attendu (%s) : %s', $fault, $output));
        self::assertNotContains(self::TRAVEL_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'la migration n\'est pas enregistrée');
        self::assertNotNull($admin->fetchOne('SELECT to_regclass(\'public.venue_travel_rule_setting\')'), 'la table du réglage par saison est toujours là');
        self::assertSame($planted, (int) $admin->fetchOne('SELECT COUNT(*) FROM implicit_rule_setting WHERE rule_key = \'travelTime\''), 'aucune ligne de trajet n\'a été écrite');
    }

    /**
     * Lot 9, PR 2, décor faussé (ligne 8 du plan) : une passerelle rangée « éteinte » (`OFF`, hors de la liste d'une
     * passerelle) ne se convertit pas en silence. La conversion s'annule : la migration n'est pas enregistrée, la
     * valeur fautive reste visible, rien d'autre n'est renommé (le trajet reste `MANDATORY`).
     */
    #[TestWith(['socle-23-trajet-passerelle-regle-eteinte'])]
    public function testTheIntensityConversionIsCancelledOnAWordOutsideTheList(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $admin->executeStatement('UPDATE team_link SET training_intensity = \'OFF\' WHERE id = ?', [self::ER_LINK_23]);

        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, 'la conversion refuse une intensité hors liste : ' . $output);
        $recorded = array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
        self::assertNotContains(self::INTENSITY_MIGRATION, $recorded, 'la migration n\'est pas enregistrée');
        self::assertSame('OFF', $admin->fetchOne('SELECT training_intensity FROM team_link WHERE id = ?', [self::ER_LINK_23]), 'la valeur fautive reste, visible');
        self::assertSame('MANDATORY', $admin->fetchOne('SELECT intensity FROM venue_travel_rule_setting WHERE season_id = ?', [self::DECOR_SEASON]), 'rien d\'autre n\'est renommé');
    }

    /**
     * Chantier « bulle », PR 3a (lignes 15 et 16 du plan) : chaque règle et chaque passerelle reçoit le planning de saison
     * de sa saison, règle datée comprise ; aucune ne se perd ni n'apparaît ; la colonne devient obligatoire, avec une clé
     * composée (plan, club) en cascade et un index ; l'unicité d'une passerelle gagne le plan. Après la capture de la
     * procédure, la copie du planning de saison porte les mêmes règles qu'avant (les permanentes, jamais les datées) et
     * les mêmes passerelles : aucune modification ne s'annonce. Deux décors : des vacances (règle datée, passerelle) et
     * deux saisons (chacune son planning de saison).
     */
    #[TestWith(['periode-24-vacances-regle-eteinte-cochee'])]
    #[TestWith(['socle-9-trajets-saison-suivante'])]
    public function testTheConversionGivesEveryRuleAndLinkItsSeasonPlan(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        $tables = ['"constraint"' => 'constraint', 'team_link' => 'team_link'];
        $seasonsBefore = [];
        foreach (array_keys($tables) as $table) {
            foreach ($admin->fetchAllAssociative(\sprintf('SELECT id, season_id FROM %s ORDER BY id', $table)) as $row) {
                $seasonsBefore[$table][(string) $row['id']] = (string) $row['season_id'];
            }
            self::assertNotSame([], $seasonsBefore[$table] ?? [], \sprintf('témoin : le décor a des lignes %s', $table));
        }
        $permanent = array_map(strval(...), $admin->fetchFirstColumn('SELECT id FROM "constraint" WHERE season_id = ? AND calendar_entry_id IS NULL ORDER BY id', [self::DECOR_SEASON]));
        $links = array_map(strval(...), $admin->fetchFirstColumn('SELECT id FROM team_link WHERE season_id = ? ORDER BY id', [self::DECOR_SEASON]));
        if ('periode-24-vacances-regle-eteinte-cochee' === $decor) {
            self::assertGreaterThan(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM "constraint" WHERE calendar_entry_id IS NOT NULL'), 'témoin : le décor a une règle datée, rangée elle aussi');
        } else {
            self::assertGreaterThan(1, \count(array_unique($seasonsBefore['"constraint"'])), 'témoin : le décor range des règles dans deux saisons');
        }

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        // Lot 11, PR 1 : la passerelle a quitté son plan (elle vit dans la structure de sa saison) ; la conversion de la
        // PR 3a se vérifie sur les règles, la passerelle par ce qu'elle devient.
        $after = [];
        foreach ($admin->fetchAllAssociative('SELECT id, season_id FROM team_link ORDER BY id') as $row) {
            $after[(string) $row['id']] = (string) $row['season_id'];
        }
        self::assertSame($seasonsBefore['team_link'], $after, 'team_link : aucune passerelle ne se perd, aucune n\'apparaît, chacune garde son identifiant et sa saison');
        self::assertFalse($this->columnExists($admin, 'team_link', 'schedule_plan_id'), 'la passerelle n\'a plus de plan');
        self::assertFalse($this->columnExists($admin, 'team_link', 'copied_from_id'), 'ni d\'origine de copie');
        $plansOfSeason = array_map(strval(...), $admin->fetchFirstColumn('SELECT id FROM schedule_plan WHERE season_id = ? ORDER BY id', [self::DECOR_SEASON]));
        $expectedCases = [];
        foreach ($plansOfSeason as $planId) {
            foreach ($links as $linkId) {
                $expectedCases[] = $planId . '|' . $linkId . '|t';
            }
        }
        sort($expectedCases);
        $cases = array_map(strval(...), $admin->fetchFirstColumn(
            'SELECT c.schedule_plan_id || \'|\' || c.team_link_id || \'|\' || CASE WHEN c.participates THEN \'t\' ELSE \'f\' END FROM plan_team_link c WHERE c.season_id = ? ORDER BY 1',
            [self::DECOR_SEASON],
        ));
        self::assertSame($expectedCases, $cases, 'règle (b) : un décor sans copie de passerelle reçoit, dans chaque planning de la saison, une case cochée par passerelle');
        unset($tables['team_link']);

        foreach ($tables as $table => $name) {
            $after = [];
            foreach ($admin->fetchAllAssociative(\sprintf('SELECT r.id, r.season_id, r.schedule_plan_id, p.id AS season_plan FROM %s r LEFT JOIN schedule_plan p ON p.season_id = r.season_id AND p.type = \'SEASON\' ORDER BY r.id', $table)) as $row) {
                self::assertNotNull($row['season_plan'], \sprintf('%s : la saison de %s a son planning de saison', $name, $row['id']));
                self::assertSame($row['season_plan'], $row['schedule_plan_id'], \sprintf('%s : %s porte le planning de saison de sa saison', $name, $row['id']));
                $after[(string) $row['id']] = (string) $row['season_id'];
            }
            self::assertSame($seasonsBefore[$table], $after, \sprintf('%s : aucune ligne ne se perd, aucune n\'apparaît, chacune garde sa saison', $name));
            self::assertSame('NO', $admin->fetchOne('SELECT is_nullable FROM information_schema.columns WHERE table_schema = \'public\' AND table_name = ? AND column_name = \'schedule_plan_id\'', [$name]), \sprintf('%s.schedule_plan_id est obligatoire', $name));
            self::assertSame(1, (int) $admin->fetchOne(
                'SELECT COUNT(*) FROM pg_constraint c WHERE c.contype = \'f\' AND c.conrelid = (\'public.\' || quote_ident(?))::regclass'
                . ' AND c.confrelid = \'public.schedule_plan\'::regclass AND c.confdeltype = \'c\''
                . ' AND (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a WHERE a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)) = ARRAY[\'club_id\', \'schedule_plan_id\']',
                [$name],
            ), \sprintf('%s : une clé composée (plan, club) vers le plan, en cascade : une ligne ne désigne jamais le plan d\'un autre club', $name));
            self::assertGreaterThan(0, (int) $admin->fetchOne(
                'SELECT COUNT(*) FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0]'
                . ' WHERE i.indrelid = (\'public.\' || quote_ident(?))::regclass AND a.attname = \'schedule_plan_id\'',
                [$name],
            ), \sprintf('%s : un index mené par le plan, que la cascade et les lectures par plan empruntent', $name));
        }
        $uniqueOfLink = array_map(strval(...), $admin->fetchFirstColumn(
            'SELECT (SELECT string_agg(a.attname::text, \',\' ORDER BY k.n) FROM unnest(i.indkey::int2[]) WITH ORDINALITY k(attnum, n) JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum)'
            . ' FROM pg_index i WHERE i.indrelid = \'public.team_link\'::regclass AND i.indisunique AND NOT i.indisprimary AND i.indpred IS NULL',
        ));
        sort($uniqueOfLink);
        // Lot 11, PR 1 : une passerelle par couple et par saison ; les unicités par plan et par origine de copie partent.
        self::assertSame(['club_id,season_id,team_a_id,team_b_id'], $uniqueOfLink, 'une passerelle est unique par (club, saison, couple)');

        // La procédure capture les copies des versions gardées après les migrations : celle du planning de saison porte
        // les règles permanentes et les passerelles d'avant, jamais une règle datée.
        self::assertSame(0, $this->console(['command' => 'app:plans:capture-version-states']), 'la capture réussit');
        $this->scopeGucToClub(self::DECOR_CLUB);
        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = ?', [self::DECOR_SEASON, 'SEASON']);
        $state = self::getContainer()->get(PlanStates::class)->capture($seasonPlan)->toArray();
        self::assertSame($permanent, array_map(strval(...), array_keys($state['Constraint'] ?? [])), 'la copie du planning de saison porte ses règles permanentes, pas une règle datée');
        $caseIds = array_map(static fn (string $linkId): string => PlanTeamLink::lineId($seasonPlan, $linkId), $links);
        sort($caseIds);
        $stateCases = array_map(strval(...), array_keys($state['PlanTeamLink'] ?? []));
        sort($stateCases);
        self::assertSame($caseIds, $stateCases, 'la copie du planning de saison porte la case de chacune de ses passerelles, à l\'identifiant calculé');
        self::assertArrayNotHasKey('TeamLink', $state, 'et plus aucune famille de passerelle');
    }

    /**
     * Chantier « bulle », PR 3a, décor faussé (ligne 16 du plan), joué après la migration de la PR 2 : une saison sans
     * planning de saison (la mesure 1 en attend zéro) porte une règle, ou une passerelle. La conversion s'annule : la
     * migration n'est pas enregistrée, aucune des deux tables ne gagne la colonne de plan.
     */
    #[TestWith(['periode-24-vacances-regle-eteinte-cochee', 'une règle'])]
    #[TestWith(['periode-24-vacances-regle-eteinte-cochee', 'une passerelle'])]
    public function testTheRuleAndLinkConversionIsCancelledOnASeasonWithoutSeasonPlan(string $decor, string $fault): void
    {
        $admin = self::ownerConnection(self::caseName());
        [$code, $output] = $this->runMigrationsUpTo(self::STRUCTURE_MARK_MIGRATION);
        self::assertSame(0, $code, 'la chaîne se joue jusqu\'à la PR 2 du chantier : ' . $output);
        $orphanSeason = 'e1a50000-0000-4000-8000-0000000000b3';
        $admin->executeStatement(
            'INSERT INTO season SELECT * FROM json_populate_record(NULL::season, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'name\', \'2027-2028\', \'start_date\', \'2027-08-01\', \'end_date\', \'2028-07-15\'))::json FROM season s WHERE s.id = ?))',
            [$orphanSeason, self::DECOR_SEASON],
        );
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_plan WHERE season_id = ?', [$orphanSeason]), 'témoin : la saison ajoutée n\'a pas de planning de saison');
        if ('une règle' === $fault) {
            $admin->executeStatement(
                'INSERT INTO "constraint" SELECT * FROM json_populate_record(NULL::"constraint", (SELECT (row_to_json(c)::jsonb || jsonb_build_object(\'id\', ?::text, \'season_id\', ?::text, \'calendar_entry_id\', NULL))::json FROM "constraint" c WHERE c.season_id = ? ORDER BY c.id LIMIT 1))',
                ['c0570000-0000-4000-8000-0000000000b3', $orphanSeason, self::DECOR_SEASON],
            );
        } else {
            $admin->executeStatement(
                'INSERT INTO team_link SELECT * FROM json_populate_record(NULL::team_link, (SELECT (row_to_json(l)::jsonb || jsonb_build_object(\'id\', ?::text, \'season_id\', ?::text))::json FROM team_link l WHERE l.id = ?))',
                ['11c00000-0000-4000-8000-0000000000b3', $orphanSeason, self::ER_LINK_23],
            );
        }
        self::assertSame(1, (int) $admin->fetchOne('SELECT (SELECT COUNT(*) FROM "constraint" WHERE season_id = ?) + (SELECT COUNT(*) FROM team_link WHERE season_id = ?)', [$orphanSeason, $orphanSeason]), \sprintf('témoin : la saison sans planning porte %s', $fault));

        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, \sprintf('la conversion refuse une saison sans planning de saison qui porte %s : %s', $fault, $output));
        self::assertNotContains(self::RULES_IN_THEIR_PLAN_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'la migration n\'est pas enregistrée');
        self::assertFalse($this->columnExists($admin, 'constraint', 'schedule_plan_id'), 'les règles n\'ont pas gagné de colonne de plan');
        self::assertFalse($this->columnExists($admin, 'team_link', 'schedule_plan_id'), 'les passerelles n\'ont pas gagné de colonne de plan');
    }

    /**
     * Lot 9, PR 6 (ligne 41 du plan) : le jour de match ne vit plus que dans l'habitude, le gymnase imposé dans la règle
     * « impose ce gymnase » — les deux colonnes de l'équipe et l'index du gymnase imposé disparaissent, et l'habitude de
     * SM1 reste (la demande 7 garde `matchDay` 6 : testTheMigratedDecorGivesTheReferenceRequest).
     */
    #[TestWith(['socle-7-regles-de-groupe-et-jour-de-match'])]
    public function testTheTeamFieldsConversionDropsBothColumns(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        self::assertSame(6, (int) $admin->fetchOne('SELECT match_day FROM team WHERE id = ?', [self::DECOR_TEAMS['SM1']]), 'témoin : SM1 porte son jour de match en colonne');
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM team_match_habit WHERE team_id = ? AND day_of_week = 6', [self::DECOR_TEAMS['SM1']]), 'témoin : et son habitude du samedi (complements.sql)');

        self::assertSame(self::LOT_MIGRATIONS, $this->migrate(), 'la chaîne joue exactement les migrations du lot');

        self::assertFalse($this->columnExists($admin, 'team', 'match_day'), 'le jour de match quitte l\'équipe');
        self::assertFalse($this->columnExists($admin, 'team', 'forced_venue_id'), 'le gymnase imposé quitte l\'équipe');
        self::assertNull($admin->fetchOne('SELECT to_regclass(\'public.idx_team_forced_venue\')'), 'l\'index du gymnase imposé part avec sa colonne');
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM team_match_habit WHERE team_id = ? AND day_of_week = 6', [self::DECOR_TEAMS['SM1']]), 'l\'habitude, seul porteur du jour de match, reste');
    }

    /**
     * Lot 9, PR 6, décors faussés (ligne 41 du plan) : une équipe porte un jour de match sans habitude de sa saison, ou un
     * gymnase imposé en colonne (les mesures 1 et 2 en attendent zéro). La conversion s'annule : la migration n'est pas
     * enregistrée, les deux colonnes restent, la valeur fautive reste visible.
     */
    #[TestWith(['socle-7-regles-de-groupe-et-jour-de-match', 'un jour de match sans habitude'])]
    #[TestWith(['socle-7-regles-de-groupe-et-jour-de-match', 'un gymnase imposé en colonne'])]
    public function testTheTeamFieldsConversionIsCancelledOnATeamOutsideTheExpected(string $decor, string $fault): void
    {
        $admin = self::ownerConnection(self::caseName());
        if ('un jour de match sans habitude' === $fault) {
            self::assertSame(1, $admin->executeStatement('DELETE FROM team_match_habit WHERE team_id = ?', [self::DECOR_TEAMS['SM1']]), 'témoin : l\'habitude de SM1 retirée, son jour de match reste en colonne');
        } else {
            self::assertSame(1, $admin->executeStatement('UPDATE team SET forced_venue_id = ? WHERE id = ?', [self::DECOR_VENUES['Gymnase Nord'], self::DECOR_TEAMS['SM1']]), 'témoin : SM1 reçoit un gymnase imposé en colonne');
        }

        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, \sprintf('la conversion refuse %s : %s', $fault, $output));
        self::assertNotContains(self::TEAM_FIELDS_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'la migration n\'est pas enregistrée');
        self::assertTrue($this->columnExists($admin, 'team', 'match_day'), 'le jour de match reste en colonne');
        self::assertTrue($this->columnExists($admin, 'team', 'forced_venue_id'), 'le gymnase imposé reste en colonne');
        self::assertSame(6, (int) $admin->fetchOne('SELECT match_day FROM team WHERE id = ?', [self::DECOR_TEAMS['SM1']]), 'la valeur reste, visible');
    }

    /**
     * Lot 6, PR 3 (§6 du plan : réversible) : la migration des clés fait l'aller-retour. Son retour retire les trente clés
     * composées vers équipe, gymnase et coach et les quatre unicités `(id, club_id)`, et rend les deux anciennes clés
     * simples en cascade vers un coach ; l'aller les remet, à l'identique. Après toute la chaîne, la PR 7b en ajoute deux
     * vers `venue` (`venue_travel_time`, une par gymnase du couple) : trente-deux.
     */
    #[TestWith(['socle-11-socle-complet'])]
    public function testTheForeignKeysMigrationGoesDownAndUpAgain(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        self::assertSame(0, $this->runMigrationsUpTo(self::VENUE_PLACE_MIGRATION)[0], 'la chaîne se joue jusqu\'à la migration d\'avant le lot 11, irréversible');
        $up = $this->foreignKeysShape($admin);
        self::assertCount(32, $up['composite'], 'témoin : trente-deux clés composées vers équipe, gymnase et coach après l\'aller, les deux du temps de trajet de saison comprises');
        self::assertSame(['fk_venue_travel_time_venue_a_id_club' => 'a', 'fk_venue_travel_time_venue_b_id_club' => 'a'], array_intersect_key($up['composite'], array_flip(['fk_venue_travel_time_venue_a_id_club', 'fk_venue_travel_time_venue_b_id_club'])), 'les deux clés du temps de trajet de saison vers ses gymnases, NO ACTION (règle de la PR 3)');
        self::assertCount(4, $up['unique'], 'témoin : quatre unicités (id, club_id) après l\'aller');
        self::assertSame([], $up['simple'], 'témoin : plus aucune clé simple vers un coach après l\'aller');

        // Une migration jouée est figée dans son noyau : chaque sens se joue dans un noyau neuf, sur la même base.
        self::ensureKernelShutdown();
        self::bootKernel();
        [$code, $output] = $this->runMigrationsUpTo(self::TEAM_FIELDS_MIGRATION);
        self::assertSame(0, $code, 'le retour se joue : ' . $output);
        self::assertNotContains(self::FOREIGN_KEYS_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'le retour désenregistre la migration');
        $down = $this->foreignKeysShape($admin);
        self::assertSame([], $down['composite'], 'le retour retire les clés composées');
        self::assertSame([], $down['unique'], 'et les quatre unicités');
        self::assertSame(['fk_coach_wish_token_coach' => 'c', 'fk_conflict_mail_receipt_coach' => 'c'], $down['simple'], 'et rend les deux anciennes cascades simples vers un coach');

        self::ensureKernelShutdown();
        self::bootKernel();
        [$code, $output] = $this->runMigrationsUpTo(self::VENUE_PLACE_MIGRATION);
        self::assertSame(0, $code, 'l\'aller se rejoue : ' . $output);
        self::assertSame($up, $this->foreignKeysShape($admin), 'l\'aller remet les clés et les unicités à l\'identique');
    }

    /**
     * Lot 6, PR 3, décors faussés (ligne 12 du plan), joués après la migration du lot 9 PR 6 : un coach d'équipe désigne
     * une équipe qui n'existe pas, ou l'équipe d'un autre club (la mesure 2 du §6 en attend zéro). La migration des clés
     * s'annule : elle n'est pas enregistrée, aucune clé vers une équipe n'est posée, sa sortie nomme la table et la
     * colonne fautives, et la ligne reste, visible.
     */
    #[TestWith(['socle-11-socle-complet', 'une équipe qui n\'existe pas'])]
    #[TestWith(['socle-11-socle-complet', 'l\'équipe d\'un autre club'])]
    public function testTheForeignKeysMigrationIsCancelledOnARowOutsideItsClub(string $decor, string $fault): void
    {
        $admin = self::ownerConnection(self::caseName());
        [$code, $output] = $this->runMigrationsUpTo(self::TEAM_FIELDS_MIGRATION);
        self::assertSame(0, $code, 'les migrations d\'avant la PR 3 se jouent sur le décor : ' . $output);

        $target = 'dead0000-0000-4000-8000-000000000001';
        if ('l\'équipe d\'un autre club' === $fault) {
            $admin->executeStatement(
                'INSERT INTO team SELECT * FROM json_populate_record(NULL::team, (SELECT (row_to_json(t)::jsonb || jsonb_build_object(\'id\', ?::text, \'club_id\', ?::text))::json FROM team t WHERE t.id = ?))',
                [$target, 'c10b0000-0000-4000-8000-0000000000b2', self::DECOR_TEAMS['U13 F']],
            );
            self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM team WHERE id = ? AND club_id <> ?', [$target, self::DECOR_CLUB]), 'témoin : l\'équipe visée existe, dans un autre club');
        }
        self::assertSame(1, $admin->executeStatement('UPDATE team_coach SET team_id = ? WHERE id = ?', [$target, self::DECOR_TEAM_COACH]), \sprintf('témoin : un coach d\'équipe du club du décor désigne %s', $fault));

        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, \sprintf('la migration des clés refuse un coach d\'équipe qui désigne %s : %s', $fault, $output));
        self::assertStringContainsString('team_coach', $output, 'le refus nomme la table');
        self::assertStringContainsString('team_id', $output, 'et la colonne');
        self::assertNotContains(self::FOREIGN_KEYS_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'la migration n\'est pas enregistrée');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM pg_constraint WHERE contype = \'f\' AND confrelid = \'public.team\'::regclass'), 'aucune clé vers une équipe n\'est posée');
        self::assertSame($target, $admin->fetchOne('SELECT team_id FROM team_coach WHERE id = ?', [self::DECOR_TEAM_COACH]), 'la ligne fautive reste, visible');
    }

    /**
     * Lot 6, PR 4 (ligne 14 du plan) : chaque gymnase de la saison reçoit sa ligne au planning de saison, cochée, sans
     * fermeture levée ni masque, à l'identifiant calculé ; les lignes des plans de période ne bougent pas ; une ligne
     * par (plan, gymnase), ni plus ni moins. La demande reste celle de la référence (cas 11 et 12 de
     * testTheMigratedDecorGivesTheReferenceRequest).
     */
    #[TestWith(['socle-11-socle-complet'])]
    #[TestWith(['periode-12-vacances-reglages'])]
    public function testTheSocleVenueConversionGivesEveryVenueItsCheckedLine(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        [$code, $output] = $this->runMigrationsUpTo(self::FOREIGN_KEYS_MIGRATION);
        self::assertSame(0, $code, 'les migrations d\'avant la PR 4 se jouent sur le décor : ' . $output);
        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = ?', [self::DECOR_SEASON, 'SEASON']);
        $periodLinesBefore = $admin->fetchAllAssociative('SELECT id, schedule_plan_id, venue_id, participates, closure_lifted, day_overrides FROM plan_venue WHERE schedule_plan_id <> ? ORDER BY id', [$seasonPlan]);
        self::assertSame([], $this->venueLinesOf($admin, $seasonPlan), 'témoin : avant la PR 4, aucune ligne de gymnase au planning de saison');

        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrations();
        self::assertSame(0, $code, 'la conversion se joue : ' . $output);

        self::assertContains(self::SOCLE_VENUE_LINES_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'la migration est enregistrée');
        $venues = array_map(strval(...), $admin->fetchFirstColumn('SELECT id FROM venue WHERE season_id = ? ORDER BY id', [self::DECOR_SEASON]));
        self::assertSame(array_values(self::DECOR_VENUES), $venues, 'témoin : les deux gymnases du décor');
        self::assertSame(array_fill_keys($venues, [true, false, null]), $this->venueLinesOf($admin, $seasonPlan), 'une ligne cochée par gymnase au planning de saison, au défaut');
        foreach ($venues as $venueId) {
            $hash = md5('plan_venue|' . $seasonPlan . '|' . $venueId);
            $expected = \sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
            self::assertSame($expected, $admin->fetchOne('SELECT id FROM plan_venue WHERE schedule_plan_id = ? AND venue_id = ?', [$seasonPlan, $venueId]), 'l\'identifiant de la ligne est calculé, le même qu\'en PHP');
        }
        self::assertSame($periodLinesBefore, $admin->fetchAllAssociative('SELECT id, schedule_plan_id, venue_id, participates, closure_lifted, day_overrides FROM plan_venue WHERE schedule_plan_id <> ? ORDER BY id', [$seasonPlan]), 'les lignes des plans de période ne bougent pas');
        $plans = (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule_plan WHERE season_id = ?', [self::DECOR_SEASON]);
        self::assertSame(\count($venues) * $plans, (int) $admin->fetchOne('SELECT COUNT(*) FROM plan_venue WHERE season_id = ?', [self::DECOR_SEASON]), 'une ligne par (plan, gymnase), planning de saison compris, ni plus ni moins');
        self::assertSame(0, (int) $admin->fetchOne(
            'SELECT COUNT(*) FROM plan_venue l JOIN schedule_plan p ON p.id = l.schedule_plan_id WHERE l.club_id <> p.club_id OR l.season_id <> p.season_id',
        ), 'chaque ligne porte le club et la saison de son plan');
        self::assertTrue($this->columnExists($admin, 'team', 'is_active'), 'la colonne is_active de l\'équipe reste (sa suppression est la PR 10)');
        self::assertTrue($this->columnExists($admin, 'venue', 'is_active'), 'celle du gymnase aussi');
    }

    /**
     * Lot 6, PR 4, décors faussés (ligne 14 du plan), joués après la PR 3 : une équipe ou un gymnase a `is_active` faux
     * (la mesure 1 du §6 en attend zéro : aucun écran ne le bascule). La conversion s'annule : elle n'est pas
     * enregistrée, aucune ligne de gymnase n'est posée au planning de saison, la valeur fautive reste visible.
     */
    #[TestWith(['socle-11-socle-complet', 'team'])]
    #[TestWith(['socle-11-socle-complet', 'venue'])]
    public function testTheSocleVenueConversionIsCancelledOnAnInactiveTeamOrVenue(string $decor, string $table): void
    {
        $admin = self::ownerConnection(self::caseName());
        [$code, $output] = $this->runMigrationsUpTo(self::FOREIGN_KEYS_MIGRATION);
        self::assertSame(0, $code, 'les migrations d\'avant la PR 4 se jouent sur le décor : ' . $output);
        $target = 'team' === $table ? self::DECOR_TEAMS['SM1'] : self::DECOR_VENUES['Gymnase Sud'];
        self::assertSame(1, $admin->executeStatement(\sprintf('UPDATE %s SET is_active = false WHERE id = ?', $table), [$target]), \sprintf('témoin : un objet de %s désactivé', $table));
        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = ?', [self::DECOR_SEASON, 'SEASON']);

        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, \sprintf('la conversion refuse un objet de %s inactif : %s', $table, $output));
        self::assertNotContains(self::SOCLE_VENUE_LINES_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'la migration n\'est pas enregistrée');
        self::assertSame([], $this->venueLinesOf($admin, $seasonPlan), 'aucune ligne de gymnase n\'est posée au planning de saison');
        self::assertFalse((bool) $admin->fetchOne(\sprintf('SELECT is_active FROM %s WHERE id = ?', $table), [$target]), 'la valeur fautive reste, visible');
    }

    /**
     * Lot 6, PR 4 (annexe de la v4, point 6 : la PR 4 reste réversible) : le retour retire les lignes de gymnase du
     * planning de saison et laisse celles des périodes ; l'aller les remet, à l'identique.
     */
    #[TestWith(['periode-12-vacances-reglages'])]
    public function testTheSocleVenueConversionGoesDownAndUpAgain(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        self::assertSame(0, $this->runMigrationsUpTo(self::VENUE_PLACE_MIGRATION)[0], 'la chaîne se joue jusqu\'à la migration d\'avant le lot 11, irréversible');
        $seasonPlan = (string) $admin->fetchOne('SELECT id FROM schedule_plan WHERE season_id = ? AND type = ?', [self::DECOR_SEASON, 'SEASON']);
        $all = 'SELECT id, schedule_plan_id, venue_id, participates, closure_lifted, day_overrides FROM plan_venue ORDER BY id';
        $up = $admin->fetchAllAssociative($all);
        self::assertNotSame([], $this->venueLinesOf($admin, $seasonPlan), 'témoin : après l\'aller, le planning de saison a ses lignes de gymnase');
        $periodLines = array_values(array_filter($up, static fn (array $row): bool => $row['schedule_plan_id'] !== $seasonPlan));

        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrationsUpTo(self::FOREIGN_KEYS_MIGRATION);
        self::assertSame(0, $code, 'le retour se joue : ' . $output);
        self::assertNotContains(self::SOCLE_VENUE_LINES_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'le retour désenregistre la migration');
        self::assertSame([], $this->venueLinesOf($admin, $seasonPlan), 'le retour retire les lignes de gymnase du planning de saison');
        self::assertSame($periodLines, $admin->fetchAllAssociative($all), 'et laisse celles des périodes');

        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrationsUpTo(self::VENUE_PLACE_MIGRATION);
        self::assertSame(0, $code, 'l\'aller se rejoue : ' . $output);
        self::assertSame($up, $admin->fetchAllAssociative($all), 'l\'aller remet les lignes à l\'identique');
    }

    /**
     * Lot 6, PR 7a (ligne 45 du plan, avenant A6 : réversible) : après les migrations du lot 3 puis celle-ci, chaque coach
     * porte le prénom, le nom, l'e-mail, le téléphone et le genre de sa fiche ; une fiche partagée par deux saisons (le
     * coach repris par « Préparer la saison suivante » du lot 3) donne la même identité à ses deux lignes. La fiche, sa
     * clé et son unicité partent ; les clés de la PR 3 vers `coach` restent. Le retour rend une fiche par coach, sans
     * fusion, à la même identité ; l'aller se rejoue à l'identique.
     */
    #[TestWith(['socle-11-socle-complet'])]
    public function testTheCoachIdentityConversionGoesDownAndUpAgain(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        [$code, $output] = $this->runMigrationsUpTo(self::SOCLE_VENUE_LINES_MIGRATION);
        self::assertSame(0, $code, 'les migrations d\'avant la PR 7a se jouent sur le décor : ' . $output);
        $coaches = array_map(strval(...), $admin->fetchFirstColumn('SELECT id FROM coach WHERE club_id = ? ORDER BY id', [self::DECOR_CLUB]));
        self::assertGreaterThanOrEqual(2, \count($coaches), 'témoin : le décor porte plusieurs coachs');
        // Une identité complète (contacts, genre non par défaut) et une fiche partagée par une seconde ligne, d'une autre saison.
        self::assertSame(1, $admin->executeStatement(
            'UPDATE person SET email = ?, phone = ?, gender = ? WHERE id = (SELECT person_id FROM coach WHERE id = ?)',
            ['alix.entraineur@club.fr', '0601020304', 'FEMALE', $coaches[0]],
        ), 'témoin : la fiche du premier coach reçoit e-mail, téléphone et genre');
        $sharing = 'c0ac0000-0000-4000-8000-0000000000a7';
        $admin->executeStatement(
            'INSERT INTO coach SELECT * FROM json_populate_record(NULL::coach, (SELECT (row_to_json(c)::jsonb || jsonb_build_object(\'id\', ?::text, \'season_id\', ?::text))::json FROM coach c WHERE c.id = ?))',
            [$sharing, '5ea50000-0000-4000-8000-0000000000a7', $coaches[0]],
        );
        $before = $this->identityOfEachCoach($admin, 'person');
        self::assertSame($before[$coaches[0]], $before[$sharing], 'témoin : deux lignes de coach de deux saisons partagent une fiche');
        self::assertSame(['Alix', 'Entraîneur', 'alix.entraineur@club.fr', '0601020304', 'FEMALE'], $before[$coaches[0]], 'témoin : l\'identité complète, lue sur la fiche');
        $keysBefore = $this->foreignKeysShape($admin);

        // L'aller s'arrête à la PR 7a : la PR 7b ajoute ses propres clés vers `venue` (testTheVenuePlaceConversionGoesDownAndUpAgain).
        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrationsUpTo(self::COACH_IDENTITY_MIGRATION);
        self::assertSame(0, $code, 'l\'aller se joue : ' . $output);

        self::assertContains(self::COACH_IDENTITY_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'la migration est enregistrée');
        $up = $this->identityOfEachCoach($admin, 'coach');
        self::assertSame($before, $up, 'chaque coach porte, sur sa ligne, l\'identité qu\'il avait sur sa fiche ; les deux lignes de la fiche partagée aussi');
        self::assertFalse($this->tableExists($admin, 'person'), 'la table des fiches part');
        self::assertFalse($this->columnExists($admin, 'coach', 'person_id'), 'la colonne qui désignait la fiche part');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM pg_constraint WHERE conname IN (\'fk_coach_person_club\', \'uniq_coach_season_person\')'), 'la clé vers la fiche et l\'unicité (saison, fiche) partent');
        self::assertSame($keysBefore, $this->foreignKeysShape($admin), 'les clés composées de la PR 3 vers équipe, gymnase et coach restent, à l\'identique');

        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrationsUpTo(self::SOCLE_VENUE_LINES_MIGRATION);
        self::assertSame(0, $code, 'le retour se joue : ' . $output);
        self::assertNotContains(self::COACH_IDENTITY_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'le retour désenregistre la migration');
        self::assertSame($before, $this->identityOfEachCoach($admin, 'person'), 'le retour rend à chaque coach une fiche à son identité');
        self::assertSame(\count($before), (int) $admin->fetchOne('SELECT COUNT(DISTINCT person_id) FROM coach'), 'une fiche par coach, sans fusion : la fiche partagée devient deux');
        self::assertSame(\count($before), (int) $admin->fetchOne('SELECT COUNT(*) FROM person'), 'et aucune fiche sans coach');
        // Axe *tenant isolation* : la table rendue retrouve la sécurité par club du lot 3 (Version20261122140000).
        self::assertTrue((bool) $admin->fetchOne('SELECT relrowsecurity AND relforcerowsecurity FROM pg_class WHERE oid = \'public.person\'::regclass'), 'le retour remet la RLS forcée sur les fiches');
        self::assertSame(['admin_all', 'readonly_tenant', 'tenant_isolation'], array_map(strval(...), $admin->fetchFirstColumn('SELECT policyname FROM pg_policies WHERE schemaname = \'public\' AND tablename = \'person\' ORDER BY policyname')), 'et ses trois règles d\'accès par club');
        self::assertFalse($this->columnExists($admin, 'coach', 'first_name'), 'l\'identité quitte de nouveau la ligne du coach');
        self::assertSame($keysBefore, $this->foreignKeysShape($admin), 'les clés de la PR 3 restent au retour');

        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrationsUpTo(self::COACH_IDENTITY_MIGRATION);
        self::assertSame(0, $code, 'l\'aller se rejoue : ' . $output);
        self::assertSame($up, $this->identityOfEachCoach($admin, 'coach'), 'l\'aller rejoué redonne la même identité à chaque coach');
    }

    /**
     * Lot 6, PR 7a, décor faussé (ligne 45 du plan) : un coach dont la fiche manque (la clé `fk_coach_person_club` mise
     * de côté le temps du faux). La conversion s'annule : elle n'est pas enregistrée, la table des fiches, la colonne
     * `person_id` et le coach restent ; aucune colonne d'identité n'est posée sur `coach`.
     */
    #[TestWith(['socle-11-socle-complet'])]
    public function testTheCoachIdentityConversionIsCancelledOnACoachWithoutItsRecord(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        [$code, $output] = $this->runMigrationsUpTo(self::SOCLE_VENUE_LINES_MIGRATION);
        self::assertSame(0, $code, 'les migrations d\'avant la PR 7a se jouent sur le décor : ' . $output);
        $coach = (string) $admin->fetchOne('SELECT id FROM coach WHERE club_id = ? ORDER BY id LIMIT 1', [self::DECOR_CLUB]);
        $admin->executeStatement('SET session_replication_role = replica');
        $admin->executeStatement('DELETE FROM person WHERE id = (SELECT person_id FROM coach WHERE id = ?)', [$coach]);
        $admin->executeStatement('SET session_replication_role = DEFAULT');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM coach c JOIN person p ON p.id = c.person_id WHERE c.id = ?', [$coach]), 'témoin : le coach n\'a plus sa fiche');

        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrations();

        self::assertNotSame(0, $code, 'la conversion refuse un coach sans sa fiche : ' . $output);
        // C'est la garde de la migration qui arrête (RAISE EXCEPTION, P0001), avant toute écriture : sans elle, le
        // `SET NOT NULL` du prénom arrêterait aussi (23502), et ce test resterait vert la garde retirée.
        self::assertStringContainsString('SQLSTATE[P0001]', $output, 'la garde de la migration nomme le refus');
        self::assertNotContains(self::COACH_IDENTITY_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'la migration n\'est pas enregistrée');
        self::assertTrue($this->tableExists($admin, 'person'), 'la table des fiches reste');
        self::assertTrue($this->columnExists($admin, 'coach', 'person_id'), 'la colonne qui désigne la fiche reste');
        self::assertFalse($this->columnExists($admin, 'coach', 'first_name'), 'aucune colonne d\'identité n\'est posée sur le coach');
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM coach WHERE id = ?', [$coach]), 'le coach fautif reste, visible');
    }

    /**
     * Lot 6, PR 7b (avenant, A6 : réversible), sur le décor à deux saisons de la référence 9 : Sud et Est y ont, depuis le
     * lot 3, un lieu partagé par leurs deux saisons, Nord un lieu par saison. Après les migrations du lot 3 puis celle-ci,
     * chaque gymnase porte l'adresse et la position de son lieu (celles d'un lieu partagé, sur ses deux lignes) ; chaque
     * temps entre deux lieux devient un temps par saison où les deux lieux ont chacun leur gymnase, entre ces gymnases,
     * minutes et origines recopiées (Sud–Est, partagé, devient deux lignes) ; un lieu sans gymnase et ses temps
     * disparaissent. `venue_travel_time` naît sous RLS forcée, avec ses deux clés composées vers `venue` ; `place`,
     * `place_travel_time`, `venue.place_id`, sa clé et son unicité partent ; les autres clés de la PR 3 restent. Le retour
     * rend un lieu par gymnase et un temps entre lieux par temps de saison, sans fusion, aux mêmes adresses et minutes,
     * RLS comprise ; l'aller se rejoue à l'identique.
     */
    #[TestWith(['socle-9-trajets-saison-suivante'])]
    public function testTheVenuePlaceConversionGoesDownAndUpAgain(string $decor): void
    {
        $admin = self::ownerConnection(self::caseName());
        [$code, $output] = $this->runMigrationsUpTo(self::COACH_IDENTITY_MIGRATION);
        self::assertSame(0, $code, 'les migrations d\'avant la PR 7b se jouent sur le décor : ' . $output);
        // Le lieu partagé de Sud reçoit une adresse et une position ; un lieu sans gymnase, avec un temps vers lui.
        $sudPlace = (string) $admin->fetchOne('SELECT place_id FROM venue WHERE id = ?', [self::DECOR_VENUES['Gymnase Sud']]);
        self::assertSame(1, $admin->executeStatement('UPDATE place SET address = ?, latitude = ?, longitude = ? WHERE id = ?', ['3 rue du Sud', '45.7500000', '4.8500000', $sudPlace]), 'témoin : le lieu de Sud reçoit une adresse');
        $orphan = 'dead0000-0000-4000-8000-0000000000b7';
        $admin->executeStatement('INSERT INTO place (id, version, created_at, updated_at, club_id, address) VALUES (?, 1, now(), now(), ?, ?)', [$orphan, self::DECOR_CLUB, '9 rue de l\'Ancien Gymnase']);
        [$lo, $hi] = strcmp($orphan, $sudPlace) > 0 ? [$sudPlace, $orphan] : [$orphan, $sudPlace];
        $admin->executeStatement('INSERT INTO place_travel_time (id, version, created_at, updated_at, club_id, place_a_id, place_b_id, driving_minutes, driving_source) VALUES (?, 1, now(), now(), ?, ?, ?, 7, \'MANUAL\')', ['7a7e0000-0000-4000-8000-0000000000b7', self::DECOR_CLUB, $lo, $hi]);

        $placesBefore = $this->placeOfEachVenue($admin, 'place');
        self::assertSame(['3 rue du Sud', '45.7500000', '4.8500000'], $placesBefore[self::DECOR_VENUES['Gymnase Sud']], 'témoin : l\'adresse de Sud, lue sur son lieu');
        self::assertCount(2, array_keys($placesBefore, ['3 rue du Sud', '45.7500000', '4.8500000'], true), 'témoin : deux gymnases, de deux saisons, partagent le lieu de Sud');
        $travelsBefore = $this->travelTimesBySeason($admin, 'place');
        self::assertCount(6, $travelsBefore, 'témoin : six temps de saison attendus (Nord–Sud, Nord–Est, Sud–Est dans chaque saison), aucun pour le lieu sans gymnase');
        $keysBefore = $this->foreignKeysShape($admin);

        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrationsUpTo(self::VENUE_PLACE_MIGRATION);
        self::assertSame(0, $code, 'l\'aller se joue : ' . $output);

        self::assertContains(self::VENUE_PLACE_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'la migration est enregistrée');
        $placesUp = $this->placeOfEachVenue($admin, 'venue');
        self::assertSame($placesBefore, $placesUp, 'chaque gymnase porte, sur sa ligne, l\'adresse et la position de son lieu ; les deux gymnases du lieu partagé aussi');
        $travelsUp = $this->travelTimesBySeason($admin, 'venue');
        self::assertSame($travelsBefore, $travelsUp, 'un temps par saison et par couple de gymnases, minutes et origines recopiées ; le lieu sans gymnase et son temps disparaissent');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM venue_travel_time WHERE venue_a_id >= venue_b_id'), 'chaque couple est rangé plus petit identifiant de gymnase d\'abord');
        self::assertFalse($this->tableExists($admin, 'place'), 'la table des lieux part');
        self::assertFalse($this->tableExists($admin, 'place_travel_time'), 'celle des temps entre lieux aussi');
        self::assertFalse($this->columnExists($admin, 'venue', 'place_id'), 'la colonne qui désignait le lieu part');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM pg_constraint WHERE conname IN (\'fk_venue_place_club\', \'uniq_venue_season_place\')'), 'la clé vers le lieu et l\'unicité (saison, lieu) partent');
        $expectedKeys = $keysBefore['composite'] + ['fk_venue_travel_time_venue_a_id_club' => 'a', 'fk_venue_travel_time_venue_b_id_club' => 'a'];
        $keysUp = $this->foreignKeysShape($admin)['composite'];
        ksort($expectedKeys);
        ksort($keysUp);
        self::assertSame($expectedKeys, $keysUp, 'les clés de la PR 3 restent, et le temps de trajet de saison gagne ses deux clés composées vers ses gymnases, NO ACTION');
        // Axe *tenant isolation* : la table neuve est sous la sécurité par club du lot (patron Version20261110120000).
        self::assertTrue((bool) $admin->fetchOne('SELECT relrowsecurity AND relforcerowsecurity FROM pg_class WHERE oid = \'public.venue_travel_time\'::regclass'), 'RLS forcée sur les temps de trajet de saison');
        self::assertSame(['admin_all', 'readonly_tenant', 'tenant_isolation'], array_map(strval(...), $admin->fetchFirstColumn('SELECT policyname FROM pg_policies WHERE schemaname = \'public\' AND tablename = \'venue_travel_time\' ORDER BY policyname')), 'et ses trois règles d\'accès par club');

        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrationsUpTo(self::COACH_IDENTITY_MIGRATION);
        self::assertSame(0, $code, 'le retour se joue : ' . $output);
        self::assertNotContains(self::VENUE_PLACE_MIGRATION, array_map(strval(...), $admin->fetchFirstColumn('SELECT version FROM doctrine_migration_versions')), 'le retour désenregistre la migration');
        self::assertSame($placesBefore, $this->placeOfEachVenue($admin, 'place'), 'le retour rend à chaque gymnase un lieu à son adresse et sa position');
        self::assertSame((int) $admin->fetchOne('SELECT COUNT(*) FROM venue'), (int) $admin->fetchOne('SELECT COUNT(DISTINCT place_id) FROM venue'), 'un lieu par gymnase, sans fusion : le lieu partagé devient deux');
        self::assertSame((int) $admin->fetchOne('SELECT COUNT(*) FROM venue'), (int) $admin->fetchOne('SELECT COUNT(*) FROM place'), 'et aucun lieu sans gymnase');
        self::assertSame($travelsBefore, $this->travelTimesBySeason($admin, 'place'), 'un temps entre lieux par temps de saison, aux mêmes minutes et origines');
        self::assertSame(\count($travelsBefore), (int) $admin->fetchOne('SELECT COUNT(*) FROM place_travel_time'), 'sans fusion : Sud–Est, de deux saisons, reste deux temps');
        foreach (['place', 'place_travel_time'] as $table) {
            self::assertTrue((bool) $admin->fetchOne(\sprintf('SELECT relrowsecurity AND relforcerowsecurity FROM pg_class WHERE oid = \'public.%s\'::regclass', $table)), \sprintf('le retour remet la RLS forcée sur %s', $table));
            self::assertSame(['admin_all', 'readonly_tenant', 'tenant_isolation'], array_map(strval(...), $admin->fetchFirstColumn('SELECT policyname FROM pg_policies WHERE schemaname = \'public\' AND tablename = ? ORDER BY policyname', [$table])), \sprintf('et les trois règles d\'accès par club de %s', $table));
        }
        self::assertFalse($this->tableExists($admin, 'venue_travel_time'), 'la table des temps de saison quitte de nouveau la base');
        self::assertFalse($this->columnExists($admin, 'venue', 'address'), 'l\'adresse quitte de nouveau la ligne du gymnase');
        self::assertSame($keysBefore, $this->foreignKeysShape($admin), 'les clés de la PR 3 restent au retour, et seulement elles');

        $this->ensureKernelShutdownAndBoot();
        [$code, $output] = $this->runMigrationsUpTo(self::VENUE_PLACE_MIGRATION);
        self::assertSame(0, $code, 'l\'aller se rejoue : ' . $output);
        self::assertSame($placesUp, $this->placeOfEachVenue($admin, 'venue'), 'l\'aller rejoué redonne à chaque gymnase son adresse et sa position');
        self::assertSame($travelsUp, $this->travelTimesBySeason($admin, 'venue'), 'et à chaque saison ses temps de trajet');
    }

    /** La base du cas (copie du modèle et décor de sa référence), puis le noyau branché sur elle. */
    protected function setUp(): void
    {
        $reference = $this->providedData()[0] ?? null;
        self::assertIsString($reference);
        $sections = self::readDecorSections();
        $complements = $this->readComplementSections();
        // « @complete » d'abord : une référence dérivée d'une section complétée hérite du complément.
        foreach ($complements as $name => [$base, $complement]) {
            if (null === $base) {
                self::assertArrayHasKey($name, $sections, \sprintf('complements.sql : « @complete %s » complète une section absente de decor-avant.sql', $name));
                $sections[$name] .= "\n" . $complement;
            }
        }
        foreach ($complements as $name => [$base, $complement]) {
            if (null !== $base) {
                self::assertArrayHasKey($base, $sections, \sprintf('complements.sql : la référence %s nomme la section de base %s, absente de decor-avant.sql', $name, $base));
                $sections[$name] = $sections[$base] . "\n" . $complement;
            }
        }
        self::assertArrayHasKey($reference, $sections, \sprintf('decor-avant.sql n\'a pas de section pour la référence %s', $reference));

        $server = self::maintenanceConnection();
        $server->executeStatement(\sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', self::caseName()));
        $server->executeStatement(\sprintf('CREATE DATABASE %s TEMPLATE %s', self::caseName(), self::templateName()));
        $server->close();

        $case = self::ownerConnection(self::caseName());
        $case->executeStatement("SET session_replication_role = replica;\n" . $sections[$reference] . "\nSET session_replication_role = DEFAULT;");
        $case->close();

        self::ensureKernelShutdown();
        foreach (self::DATABASE_VARIABLES as $variable) {
            $this->testUrls[$variable] = self::variable($variable);
            $this->setVariable($variable, self::withDatabase($this->testUrls[$variable], self::caseName()));
        }
        self::bootKernel();
        $this->pinEngineRequestClock();
    }

    protected function tearDown(): void
    {
        if (self::$booted) {
            $this->unpinEngineRequestClock();
        }
        self::ensureKernelShutdown();
        foreach ($this->testUrls as $variable => $url) {
            $this->setVariable($variable, $url);
        }
        $this->testUrls = [];
        $server = self::maintenanceConnection();
        $server->executeStatement(\sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', self::caseName()));
        $server->close();
        parent::tearDown();
    }

    /** Une migration jouée est figée dans son noyau : chaque passe se joue dans un noyau neuf, sur la même base. */
    private function ensureKernelShutdownAndBoot(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
    }

    /**
     * Les clés vers équipe, gymnase et coach, et les unicités `(id, club_id)` des quatre cibles, par nom.
     *
     * @return array{composite: array<string, string>, simple: array<string, string>, unique: list<string>} nom => règle de suppression
     */
    private function foreignKeysShape(Connection $admin): array
    {
        $shape = ['composite' => [], 'simple' => [], 'unique' => []];
        foreach ($admin->fetchAllAssociative(
            'SELECT c.conname, c.confdeltype::text AS on_delete, array_length(c.conkey, 1) AS width FROM pg_constraint c'
            . ' WHERE c.contype = \'f\' AND c.confrelid::regclass::text IN (\'team\', \'venue\', \'coach\', \'"constraint"\') ORDER BY c.conname',
        ) as $row) {
            $shape[2 === (int) $row['width'] ? 'composite' : 'simple'][(string) $row['conname']] = (string) $row['on_delete'];
        }
        $shape['unique'] = array_map(strval(...), $admin->fetchFirstColumn(
            'SELECT c.conname FROM pg_constraint c WHERE c.contype = \'u\' AND c.conrelid::regclass::text IN (\'team\', \'venue\', \'coach\', \'"constraint"\')'
            . ' AND (SELECT array_agg(a.attname::text ORDER BY k.ord) FROM unnest(c.conkey) WITH ORDINALITY k(attnum, ord) JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.attnum) = ARRAY[\'id\', \'club_id\']'
            . ' ORDER BY c.conname',
        ));

        return $shape;
    }

    /**
     * Les compléments du lot 9 : par nom, la section de base d'une référence neuve (« @reference <nom> @base <section> »)
     * ou null pour une section existante complétée sur place (« @complete <section> »), et le SQL ajouté.
     *
     * @return array<string, array{0: ?string, 1: string}>
     */
    private function readComplementSections(): array
    {
        $sections = [];
        $current = null;
        foreach (explode("\n", (string) file_get_contents(self::COMPLEMENTS_FILE)) as $line) {
            if (str_starts_with($line, '-- @complete ')) {
                $current = substr($line, \strlen('-- @complete '));
                self::assertArrayNotHasKey($current, $sections, \sprintf('complements.sql : la section %s est complétée deux fois', $current));
                $sections[$current] = [null, ''];

                continue;
            }
            if (str_starts_with($line, '-- @reference ')) {
                $header = explode(' @base ', substr($line, \strlen('-- @reference ')));
                self::assertCount(2, $header, \sprintf('complements.sql : « %s » ne nomme pas sa section de base (« @base <section> »)', $line));
                $current = $header[0];
                $sections[$current] = [$header[1], ''];

                continue;
            }
            if (null === $current || '' === $line) {
                continue;
            }
            $sections[$current][1] .= ('' === $sections[$current][1] ? '' : "\n") . $line;
        }
        self::assertNotSame([], $sections, 'complements.sql porte au moins une section');

        return $sections;
    }

    /** @param array<string, mixed> $input */
    private function console(array $input): int
    {
        $console = new Application(self::$kernel ?? throw new LogicException('noyau non démarré'));
        $console->setAutoExit(false);

        return $console->run(new ArrayInput([...$input, '--no-interaction' => true]), new BufferedOutput);
    }

    /**
     * Deux plans de vacances jamais ouverts (drapeau à faux), copiés de celui du décor sans son entrée de calendrier :
     * le premier reçoit une version, le second aucune.
     *
     * @return array{0: string, 1: string}
     */
    private function addTwoNeverOpenedHolidayPlans(Connection $admin, string $model): array
    {
        $withVersion = 'e1a50000-0000-4000-8000-0000000000a1';
        $withoutVersion = 'e1a50000-0000-4000-8000-0000000000a2';
        foreach ([$withVersion => 'Vacances jamais ouvertes, avec version', $withoutVersion => 'Vacances jamais ouvertes, sans version'] as $id => $name) {
            $admin->executeStatement(
                'INSERT INTO schedule_plan SELECT * FROM json_populate_record(NULL::schedule_plan, (SELECT (row_to_json(p)::jsonb || jsonb_build_object(\'id\', ?::text, \'name\', ?::text, \'calendar_entry_id\', NULL, \'chosen_schedule_id\', NULL, \'team_selection_initialized\', false, \'last_version_number\', 0))::json FROM schedule_plan p WHERE p.id = ?))',
                [$id, $name, $model],
            );
        }
        $admin->executeStatement(
            'INSERT INTO schedule SELECT * FROM json_populate_record(NULL::schedule, (SELECT (row_to_json(s)::jsonb || jsonb_build_object(\'id\', ?::text, \'schedule_plan_id\', ?::text, \'version_number\', 1))::json FROM schedule s WHERE s.schedule_plan_id = ? LIMIT 1))',
            ['5c4e0000-0000-4000-8000-0000000000a1', $withVersion, $model],
        );
        $admin->executeStatement('UPDATE schedule_plan SET last_version_number = 1 WHERE id = ?', [$withVersion]);
        self::assertSame(1, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule WHERE schedule_plan_id = ?', [$withVersion]), 'témoin : le premier a une version');
        self::assertSame(0, (int) $admin->fetchOne('SELECT COUNT(*) FROM schedule WHERE schedule_plan_id = ?', [$withoutVersion]), 'témoin : le second n\'en a aucune');

        return [$withVersion, $withoutVersion];
    }

    /** @return array<string, array{0: bool, 1: int, 2: int, 3: ?string}> participe, séances, plafond, origine, par équipe */
    private function linesOf(Connection $admin, string $planId): array
    {
        $lines = [];
        foreach ($admin->fetchAllAssociative('SELECT team_id, participates, sessions_per_week, max_sessions_per_day, source FROM plan_team WHERE schedule_plan_id = ? ORDER BY team_id', [$planId]) as $row) {
            $lines[(string) $row['team_id']] = [(bool) $row['participates'], (int) $row['sessions_per_week'], (int) $row['max_sessions_per_day'], null === $row['source'] ? null : (string) $row['source']];
        }

        return $lines;
    }

    /** @return array<string, array{0: bool, 1: bool, 2: array<int, string>|null}> participe, fermeture levée, masque trié, par gymnase */
    private function venueLinesOf(Connection $admin, string $planId): array
    {
        $lines = [];
        foreach ($admin->fetchAllAssociative('SELECT venue_id, participates, closure_lifted, day_overrides FROM plan_venue WHERE schedule_plan_id = ? ORDER BY venue_id', [$planId]) as $row) {
            $mask = null === $row['day_overrides'] ? null : json_decode((string) $row['day_overrides'], true, 512, \JSON_THROW_ON_ERROR);
            if (\is_array($mask)) {
                ksort($mask);
            }
            $lines[(string) $row['venue_id']] = [(bool) $row['participates'], (bool) $row['closure_lifted'], \is_array($mask) && [] !== $mask ? $mask : null];
        }

        return $lines;
    }

    /** @return array<string, bool> « s'applique », par contrainte, trié par identifiant */
    private function ruleLinesOf(Connection $admin, string $planId): array
    {
        $lines = [];
        foreach ($admin->fetchAllAssociative('SELECT constraint_id, applies FROM plan_constraint WHERE schedule_plan_id = ? ORDER BY constraint_id', [$planId]) as $row) {
            $lines[(string) $row['constraint_id']] = (bool) $row['applies'];
        }

        return $lines;
    }

    /** @return array<string, ?string> le plan de chaque ligne, par identifiant */
    private function planOfEachRow(Connection $admin, string $table): array
    {
        $plans = [];
        foreach ($admin->fetchAllAssociative(\sprintf('SELECT id, schedule_plan_id FROM %s ORDER BY id', $table)) as $row) {
            $plans[(string) $row['id']] = null === $row['schedule_plan_id'] ? null : (string) $row['schedule_plan_id'];
        }

        return $plans;
    }

    /**
     * L'identité de chaque coach du décor, lue sur sa fiche (`person`, avant la PR 7a) ou sur sa ligne (`coach`, après).
     *
     * @param 'coach'|'person' $source
     *
     * @return array<string, list<mixed>> identifiant du coach => [prénom, nom, e-mail, téléphone, genre]
     */
    private function identityOfEachCoach(Connection $admin, string $source): array
    {
        $columns = implode(', ', array_map(static fn (string $column): string => ('person' === $source ? 'p.' : 'c.') . $column, self::IDENTITY_COLUMNS));
        $sql = 'person' === $source
            ? \sprintf('SELECT c.id, %s FROM coach c JOIN person p ON p.id = c.person_id AND p.club_id = c.club_id ORDER BY c.id', $columns)
            : \sprintf('SELECT c.id, %s FROM coach c ORDER BY c.id', $columns);
        $identities = [];
        foreach ($admin->fetchAllAssociative($sql) as $row) {
            $identities[(string) $row['id']] = array_values(array_intersect_key($row, array_flip(self::IDENTITY_COLUMNS)));
        }

        return $identities;
    }

    /**
     * L'adresse et la position de chaque gymnase, lues sur son lieu (`place`, avant la PR 7b) ou sur sa ligne (`venue`, après).
     *
     * @param 'place'|'venue' $source
     *
     * @return array<string, list<mixed>> identifiant du gymnase => [adresse, latitude, longitude]
     */
    private function placeOfEachVenue(Connection $admin, string $source): array
    {
        $sql = 'place' === $source
            ? 'SELECT v.id, p.address, p.latitude::text AS latitude, p.longitude::text AS longitude FROM venue v JOIN place p ON p.id = v.place_id AND p.club_id = v.club_id ORDER BY v.id'
            : 'SELECT id, address, latitude::text AS latitude, longitude::text AS longitude FROM venue ORDER BY id';
        $places = [];
        foreach ($admin->fetchAllAssociative($sql) as $row) {
            $places[(string) $row['id']] = [$row['address'], $row['latitude'], $row['longitude']];
        }

        return $places;
    }

    /**
     * Les temps de trajet par saison, entre deux gymnases. Avant la PR 7b (`place`), oracle écrit ici et non dans la
     * migration : chaque temps entre deux lieux vaut, pour chaque saison où ses deux lieux ont chacun leur gymnase, un
     * temps entre ces gymnases (un lieu a au plus un gymnase par saison). Après (`venue`) : `venue_travel_time` lue telle
     * quelle.
     *
     * @param 'place'|'venue' $source
     *
     * @return array<string, list<mixed>> « saison|gymnase A|gymnase B » (A < B) => [voiture, vélo, origine voiture, origine vélo]
     */
    private function travelTimesBySeason(Connection $admin, string $source): array
    {
        $times = [];
        if ('venue' === $source) {
            foreach ($admin->fetchAllAssociative('SELECT season_id, venue_a_id, venue_b_id, driving_minutes, walking_minutes, driving_source, walking_source FROM venue_travel_time') as $row) {
                $times[\sprintf('%s|%s|%s', $row['season_id'], $row['venue_a_id'], $row['venue_b_id'])] = [$row['driving_minutes'], $row['walking_minutes'], $row['driving_source'], $row['walking_source']];
            }
        } else {
            $venueOf = [];
            foreach ($admin->fetchAllAssociative('SELECT id, season_id, place_id FROM venue') as $venue) {
                $venueOf[(string) $venue['place_id']][(string) $venue['season_id']] = (string) $venue['id'];
            }
            foreach ($admin->fetchAllAssociative('SELECT place_a_id, place_b_id, driving_minutes, walking_minutes, driving_source, walking_source FROM place_travel_time') as $row) {
                foreach ($venueOf[(string) $row['place_a_id']] ?? [] as $seasonId => $venueA) {
                    $venueB = $venueOf[(string) $row['place_b_id']][$seasonId] ?? null;
                    if (null === $venueB) {
                        continue;
                    }
                    $couple = strcmp($venueA, $venueB) > 0 ? [$venueB, $venueA] : [$venueA, $venueB];
                    $times[\sprintf('%s|%s|%s', $seasonId, $couple[0], $couple[1])] = [$row['driving_minutes'], $row['walking_minutes'], $row['driving_source'], $row['walking_source']];
                }
            }
        }
        ksort($times);

        return $times;
    }

    private function tableExists(Connection $admin, string $table): bool
    {
        return 1 === (int) $admin->fetchOne('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = \'public\' AND table_name = ?', [$table]);
    }

    private function columnExists(Connection $admin, string $table, string $column): bool
    {
        return 1 === (int) $admin->fetchOne('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = \'public\' AND table_name = ? AND column_name = ?', [$table, $column]);
    }

    private function setVariable(string $name, string $value): void
    {
        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
        putenv($name . '=' . $value);
    }

    /**
     * Joue `doctrine:migrations:migrate` sur la base du cas et rend les versions jouées.
     *
     * @return list<string>
     */
    private function migrate(): array
    {
        $connection = $this->erEm()->getConnection();
        self::assertSame(self::$caseDatabase, $connection->fetchOne('SELECT current_database()'), 'le noyau compose sur la base du cas, jamais sur la base de test');
        $before = $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions');

        [$code, $output] = $this->runMigrations();
        self::assertSame(0, $code, 'les migrations se jouent sur le décor d\'avant le lot : ' . $output);

        $after = $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version');

        return array_values(array_map(strval(...), array_diff($after, $before)));
    }

    /**
     * `doctrine:migrations:migrate` sur la base du cas, sans conclure : rend le code retour et la sortie.
     *
     * @return array{0: int, 1: string}
     */
    private function runMigrations(): array
    {
        return $this->runMigrationsUpTo(null);
    }

    /**
     * `doctrine:migrations:migrate` jusqu'à une version (toutes si null), sans conclure : un décor se fausse entre deux
     * migrations du lot quand une migration antérieure réparerait le faux.
     *
     * @return array{0: int, 1: string}
     */
    private function runMigrationsUpTo(?string $version): array
    {
        $console = new Application(self::$kernel ?? throw new LogicException('noyau non démarré'));
        $console->setAutoExit(false);
        $output = new BufferedOutput;
        $input = ['command' => 'doctrine:migrations:migrate', '--no-interaction' => true, '--allow-no-migration' => true];
        if (null !== $version) {
            $input['version'] = $version;
        }
        $code = $console->run(new ArrayInput($input), $output);

        return [$code, $output->fetch()];
    }
}
