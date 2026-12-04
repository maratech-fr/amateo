<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Coach;
use App\Entity\Constraint;
use App\Entity\Feedback;
use App\Entity\Schedule;
use App\Entity\ScheduleDiagnostic;
use App\Entity\SchedulePlan;
use App\Entity\TeamCoach;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleDiagnosticSeverity;
use App\Enum\SchedulePlanType;
use App\Enum\ScheduleStatus;
use App\Plans\PlanBirth;
use App\Plans\PlanComposition;
use App\Plans\PlanStates;
use App\Service\SchedulePlanProvisioner;
use App\Structure\PersonEraser;
use App\Tests\Integration\Structure\PersonEraserTest;
use App\Tests\PersonErasureDecorTrait;
use App\Tests\PersonTraceSweep;
use App\Tests\SeasonPlanOf;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Après l'effacement d'une personne (RGPD art. 17, lot conception 3, PR 3), toutes ses lignes de coach désignées
 * (une par saison ; lot 6 PR 7a : chacune porte son nom, son e-mail et son téléphone), aucune colonne de la base
 * vue par son club ne contient plus son nom, son mail, son téléphone ni le commentaire de sa doléance,
 * et « Charger » une version d'avant l'effacement ne la ramène pas (abus) ; l'homonyme d'un autre club
 * n'est pas touchée.
 *
 * Le balayage ({@see PersonTraceSweep}) lit toutes les colonnes texte, JSON et tableau du
 * schéma sous le GUC du club ; il est d'abord prouvé sur le décor AVANT l'effacement (il y trouve
 * chaque endroit du relevé), sans quoi un zéro ne prouverait rien. Le décor reprend le relevé du §2 du
 * plan, deux cas compris qu'aucun geste ne joue vite : le signalement né d'une génération en échec
 * (composé par le vrai `FeedbackContextEnricher`) et le récapitulatif de fin de collecte rangé dans la
 * boîte d'un club de démonstration. Il ne prouve que ce relevé : la même promesse par les vrais gestes
 * est `features/effacer-une-personne-efface-tout.feature` (jumelle, citée) ; le détail de chaque étape,
 * {@see PersonEraserTest}.
 */
#[Group('phase1')]
#[Group('integration')]
final class PersonErasureLeavesNoTraceTest extends KernelTestCase
{
    use PersonErasureDecorTrait;

    private EntityManagerInterface $em;

    public function testNoColumnSeenByTheClubStillCarriesHerNameMailPhoneOrCommentAndTheOtherClubKeepsItsHomonym(): void
    {
        $this->seedErasureDecor(demo: true);
        $before = explode(', ', $this->tracesSeenByClub($this->decor['club'], $this->erasedPersonNeedles()));
        foreach (['coach.last_name', 'coach.email', 'coach.phone', 'coach_wish.comment', 'constraint.name', 'schedule.snapshot_data',
            'schedule_diagnostic.message', 'feedback.context', 'club_mailbox_message.body_text',
            'club_mailbox_message.subject', 'club_mailbox_message.to_address'] as $column) {
            self::assertContains($column, $before, 'témoin : le balayage trouve sa trace dans ' . $column . ' avant l\'effacement');
        }
        $failure = $this->em->find(Feedback::class, $this->decor['feedbackFailure'])?->getContext() ?? [];
        self::assertStringContainsString($this->decor['fullName'], (string) json_encode($failure['auto']['generationFailure'] ?? null, \JSON_UNESCAPED_UNICODE), 'témoin : le signalement né de l\'échec embarque son nom');
        $this->em->clear();

        $this->scopeGucToClub($this->decor['club']);
        self::getContainer()->get(PersonEraser::class)->erase($this->decor['club'], $this->erasedCoachLines());
        $this->em->clear();

        self::assertSame('', $this->tracesSeenByClub($this->decor['club'], $this->erasedPersonNeedles()), 'aucune colonne du club ne garde son nom, son mail, son téléphone ni son commentaire');
        $other = explode(', ', $this->tracesSeenByClub($this->decor['clubB'], [$this->decor['fullName'], $this->decor['lastName']]));
        self::assertContains('coach.last_name', $other, 'la ligne de coach de l\'homonyme d\'un autre club reste, avec son nom');
        self::assertContains('feedback.context', $other, 'le signalement d\'un autre club qui la cite reste tel quel');
    }

    /**
     * Lot conception 5, PR 3 (ligne 20 du plan) : l'effacement retire ses identifiants de rôle de la copie de chaque
     * version du club, toutes saisons, et laisse ceux des autres coachs. Lot 12 : la copie ne porte plus la structure
     * (liens de coach), seulement le planning et ses règles — chaque rôle reçoit donc une règle à sa portée, et la
     * copie de chaque version terminée est reprise. Avant l'effacement, les copies les portent (témoin : sans lui, un
     * zéro ne prouverait rien).
     */
    public function testTheErasureRemovesHerIdentifiersFromEveryVersionCopy(): void
    {
        $this->seedErasureDecor();
        $this->scopeGucToClub($this->decor['club']);
        $this->coachRule($this->decor['club'], $this->decor['previous'], $this->decor['coachPast'], 'Indispo saison passée');
        $this->coachRule($this->decor['club'], $this->decor['current'], $this->decor['dominique'], 'Dominique · indispo mardi');
        $states = self::getContainer()->get(PlanStates::class);
        foreach ($this->em->getRepository(Schedule::class)->findBy(['clubId' => $this->decor['club'], 'status' => ScheduleStatus::COMPLETED]) as $version) {
            $states->store($version, $states->capture((string) $version->getSchedulePlanId()));
        }
        $this->em->flush();
        $this->em->clear();
        $herRoles = [$this->decor['coach'], $this->decor['coachPast']];
        self::assertSame(2, $this->copiesCiting($herRoles), 'témoin : les copies des versions de la saison en cours et de la saison passée citent ses rôles');
        self::assertSame(1, $this->copiesCiting([$this->decor['dominique']]), 'témoin : la copie de la saison en cours cite Dominique');

        $this->scopeGucToClub($this->decor['club']);
        self::getContainer()->get(PersonEraser::class)->erase($this->decor['club'], $this->erasedCoachLines());
        $this->em->clear();

        self::assertSame(0, $this->copiesCiting($herRoles), 'aucune copie ne garde l\'identifiant de l\'un de ses rôles');
        self::assertSame(1, $this->copiesCiting([$this->decor['dominique']]), 'la copie garde le coach qui reste');
    }

    /**
     * Bulle, PR 3b (ligne 26) : effacer une personne retire la copie de son indisponibilité de chaque plan de période, et
     * de la copie des versions de ce plan ; la règle d'un autre coach et ses copies restent.
     */
    public function testTheErasureRemovesHerRulesFromThePeriodsAndFromTheirVersionCopies(): void
    {
        $this->seedErasureDecor();
        $this->scopeGucToClub($this->decor['club']);
        $seasonPlan = SeasonPlanOf::id(self::getContainer(), $this->decor['current']);
        $kept = $this->coachRule($this->decor['club'], $this->decor['current'], $this->decor['dominique'], 'Dominique · indispo jeudi');
        $plan = (new SchedulePlan)->setClubId($this->decor['club'])->setSeasonId($this->decor['current'])->setType(SchedulePlanType::CLOSURE)->setName('Fermeture de février')
            ->setStartDate(new DateTimeImmutable('2026-02-09'))->setEndDate(new DateTimeImmutable('2026-02-15'));
        $this->em->persist($plan);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($this->decor['current']);
        self::getContainer()->get(PlanBirth::class)->copy($seasonPlan, $plan->getId());
        $this->em->flush();
        $version = (new Schedule)->setClubId($this->decor['club'])->setSeasonId($this->decor['current'])->setName('Février')->setStatus(ScheduleStatus::COMPLETED)->setSchedulePlanId($plan->getId());
        $this->em->persist($version);
        self::getContainer()->get(SchedulePlanProvisioner::class)->linkSchedule($version);
        $this->em->flush();
        $states = self::getContainer()->get(PlanStates::class);
        $states->store($version, $states->capture($plan->getId()));
        $connection = $this->em->getConnection();
        $copies = 'SELECT COUNT(*) FROM "constraint" WHERE schedule_plan_id = ? AND copied_from_id = ?';
        self::assertSame(1, (int) $connection->fetchOne($copies, [$plan->getId(), $this->decor['rule']]), 'témoin : la fermeture porte la copie de son indisponibilité');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM schedule_state WHERE schedule_id = ? AND data::text LIKE ?', [$version->getId(), '%' . $this->decor['coach'] . '%']), 'témoin : la copie de la version de février la cite');

        self::getContainer()->get(PersonEraser::class)->erase($this->decor['club'], $this->erasedCoachLines());
        $this->em->clear();

        $this->scopeGucToClub($this->decor['club']);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM "constraint" WHERE scope_target_id = ?', [$this->decor['coach']]), 'son indisponibilité part du planning de saison et de la fermeture');
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM schedule_state WHERE schedule_id = ? AND data::text LIKE ?', [$version->getId(), '%' . $this->decor['coach'] . '%']), 'la copie de la version de février ne la cite plus');
        self::assertSame(1, (int) $connection->fetchOne($copies, [$plan->getId(), $kept]), 'la copie de l\'indisponibilité d\'un autre coach reste');
    }

    /** « Charger » une version générée avant l'effacement ne ramène ni sa ligne de coach, ni ses liens, ni ses règles, ni son nom (abus). */
    public function testLoadingAVersionFromBeforeTheErasureBringsBackNeitherHerRoleNorHerName(): void
    {
        $this->seedErasureDecor();
        $this->scopeGucToClub($this->decor['club']);
        self::getContainer()->get(PersonEraser::class)->erase($this->decor['club'], $this->erasedCoachLines());
        $this->em->clear();

        $this->scopeGucToClub($this->decor['club']);
        $v1 = $this->em->find(Schedule::class, $this->decor['v1']);
        self::assertNotNull($v1);
        $states = self::getContainer()->get(PlanStates::class);
        $states->restore($v1->getSchedulePlanId(), $states->of($v1->getId()));
        $this->em->clear();

        $this->scopeGucToClub($this->decor['club']);
        self::assertNull($this->em->find(Coach::class, $this->decor['coach']), 'son rôle ne revient pas');
        self::assertSame([], $this->em->getRepository(TeamCoach::class)->findBy(['coachId' => $this->decor['coach']]), 'ni ses liens d\'équipe');
        self::assertSame([], $this->em->getRepository(Constraint::class)->findBy(['scopeTargetId' => $this->decor['coach']]), 'ni ses règles');
        self::assertNotNull($this->em->find(Coach::class, $this->decor['dominique']), 'témoin : le reste de la version revient');
        self::assertSame('', $this->tracesSeenByClub($this->decor['club'], $this->erasedPersonNeedles()), 'et son nom ne revient nulle part');
    }

    /**
     * Ses règles sont relevées par IDENTIFIANT (portée coach, l'un de ses rôles, toutes saisons) avant
     * que la cascade ne les supprime : un diagnostic d'une autre équipe qui en cite une dont le nom ne
     * porte pas son nom composé (« Indispo Camille … », prénom seul ; « Indispo C. Durand-… », initiale)
     * n'en garde le nom ni dans ses causes, ni dans son message, ni dans ses suggestions, ni dans le
     * signalement qui l'embarque. Jamais par motif de prénom : la règle d'ÉQUIPE nommée avec son prénom
     * reste (limite 4 du plan), la règle d'une homonyme du même club aussi, et l'autre club n'est pas lu.
     */
    public function testANeighbourDiagnosticNoLongerNamesHerRulesNamedWithoutHerFullName(): void
    {
        $this->seedErasureDecor();
        $this->scopeGucToClub($this->decor['club']);
        $uid = $this->decor['uid'];
        $firstNameOnly = 'Indispo ' . self::ERASED_FIRST_NAME . ' mardi ' . $uid;
        $initial = 'Indispo C. ' . $this->decor['lastName'];
        $teamRuleName = 'Creneau de ' . self::ERASED_FIRST_NAME . ' pour U13 ' . $uid;
        $twinRuleName = 'Indispo ' . self::ERASED_FIRST_NAME . ' jeudi ' . $uid;
        $twin = $this->newCoach($this->decor['club'], $this->decor['current'], self::ERASED_FIRST_NAME, 'Autre' . ucfirst($uid));
        $this->em->flush();
        $herRule = $this->coachRule($this->decor['club'], $this->decor['current'], $this->decor['coach'], $firstNameOnly);
        $herPastRule = $this->coachRule($this->decor['club'], $this->decor['previous'], $this->decor['coachPast'], $initial);
        $twinRule = $this->coachRule($this->decor['club'], $this->decor['current'], $twin->getId(), $twinRuleName);
        $teamRule = (new Constraint)->setClubId($this->decor['club'])->setSeasonId($this->decor['current'])->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->decor['current']))
            ->setName($teamRuleName)->setScope(ConstraintScope::TEAM)->setScopeTargetId($this->decor['u13'])
            ->setFamily(ConstraintFamily::COACH_AVAILABILITY)->setRuleType(RuleIntensity::PREFERRED)->setConfig(['unavailableDays' => [3]]);
        $this->em->persist($teamRule);
        $this->em->flush();

        $message = 'SM1 : bloquée par ' . $firstNameOnly . ', ' . $initial . ', ' . $teamRuleName . ' et ' . $twinRuleName;
        $suggestions = ['Assouplir « ' . $firstNameOnly . ' »', 'Assouplir « ' . $initial . ' »', 'Assouplir « ' . $teamRuleName . ' »'];
        $causes = [
            ['kind' => 'rule', 'constraintId' => $herRule, 'label' => $firstNameOnly, 'count' => 2],
            ['kind' => 'rule', 'constraintId' => $herPastRule, 'label' => $initial, 'count' => 1],
            ['kind' => 'rule', 'constraintId' => $teamRule->getId(), 'label' => $teamRuleName, 'count' => 1],
            ['kind' => 'rule', 'constraintId' => $twinRule, 'label' => $twinRuleName, 'count' => 1],
        ];
        $neighbour = $this->em->find(ScheduleDiagnostic::class, $this->decor['citedDiagnostic']);
        self::assertInstanceOf(ScheduleDiagnostic::class, $neighbour);
        $neighbour->setMessage($message)->setSuggestions($suggestions)->setCauses($causes);
        $feedback = $this->em->find(Feedback::class, $this->decor['feedbackNamed']);
        self::assertInstanceOf(Feedback::class, $feedback);
        $context = $feedback->getContext() ?? [];
        $context['diagnostics'][] = ['type' => 'rule_conflict', 'teamId' => $this->decor['sm1'], 'message' => $message, 'suggestions' => $suggestions, 'causes' => $causes];
        $feedback->setContext($context);
        $this->em->flush();

        // L'autre club : une règle de son homonyme au même nom, citée par un diagnostic.
        $this->scopeGucToClub($this->decor['clubB']);
        $otherRule = $this->coachRule($this->decor['clubB'], $this->decor['seasonB'], $this->decor['homonymCoach'], $firstNameOnly);
        $other = (new ScheduleDiagnostic)->setClubId($this->decor['clubB'])->setSeasonId($this->decor['seasonB'])->setScheduleId($this->decor['scheduleB'])
            ->setType('rule_conflict')->setSeverity(ScheduleDiagnosticSeverity::ERROR)->setMessage('Bloquée par ' . $firstNameOnly)
            ->setCauses([['kind' => 'rule', 'constraintId' => $otherRule, 'label' => $firstNameOnly, 'count' => 1]]);
        $this->em->persist($other);
        $this->em->flush();
        $otherId = $other->getId();
        $this->em->clear();

        $herNames = [$firstNameOnly, $initial];
        $before = explode(', ', $this->tracesSeenByClub($this->decor['club'], $herNames));
        foreach (['schedule_diagnostic.causes', 'schedule_diagnostic.message', 'schedule_diagnostic.suggestions', 'feedback.context'] as $column) {
            self::assertContains($column, $before, 'témoin : le balayage trouve le nom de ses règles dans ' . $column . ' avant l\'effacement');
        }
        $teamBefore = explode(', ', $this->tracesSeenByClub($this->decor['club'], [$teamRuleName]));
        foreach (['constraint.name', 'schedule_diagnostic.causes', 'schedule_diagnostic.message', 'schedule_diagnostic.suggestions', 'feedback.context'] as $column) {
            self::assertContains($column, $teamBefore, 'témoin : le balayage trouve la règle d\'équipe dans ' . $column . ' avant l\'effacement');
        }
        $this->em->clear();

        $this->scopeGucToClub($this->decor['club']);
        self::getContainer()->get(PersonEraser::class)->erase($this->decor['club'], $this->erasedCoachLines());
        $this->em->clear();

        self::assertSame('', $this->tracesSeenByClub($this->decor['club'], $herNames), 'aucune colonne du club ne garde le nom de ses règles, même sans son nom composé');
        $kept = explode(', ', $this->tracesSeenByClub($this->decor['club'], [$teamRuleName]));
        foreach (['constraint.name', 'schedule_diagnostic.causes', 'schedule_diagnostic.message', 'schedule_diagnostic.suggestions', 'feedback.context'] as $column) {
            self::assertContains($column, $kept, 'la règle d\'équipe nommée avec son prénom reste, dans ' . $column);
        }
        $twinKept = explode(', ', $this->tracesSeenByClub($this->decor['club'], [$twinRuleName]));
        foreach (['constraint.name', 'schedule_diagnostic.causes', 'schedule_diagnostic.message', 'feedback.context'] as $column) {
            self::assertContains($column, $twinKept, 'la règle de l\'homonyme du même club, au même prénom, reste dans ' . $column);
        }
        $this->scopeGucToClub($this->decor['clubB']);
        $other = $this->em->find(ScheduleDiagnostic::class, $otherId);
        self::assertInstanceOf(ScheduleDiagnostic::class, $other);
        self::assertSame('Bloquée par ' . $firstNameOnly, $other->getMessage(), 'le diagnostic de l\'autre club n\'est pas réécrit');
        self::assertSame($firstNameOnly, $other->getCauses()[0]['label'] ?? null, 'ni sa cause');
    }

    /**
     * Un nom accentué (« Hélène Bérard-… ») ne survit à l'effacement dans aucune colonne `json`, et le
     * balayage l'y voit d'abord : Doctrine l'y écrit en « Hélène », un balayage du texte brut
     * rendrait un zéro aveugle ({@see PersonTraceSweep}).
     */
    public function testAnAccentedNameLeavesNoTraceInJsonColumnsEither(): void
    {
        $this->seedErasureDecor();
        $this->scopeGucToClub($this->decor['club']);
        $lastName = 'Bérard-' . ucfirst(strtr($this->decor['uid'], '0123456789', 'ghijklmnop'));
        $fullName = 'Hélène ' . $lastName;
        $helene = $this->newCoach($this->decor['club'], $this->decor['current'], 'Hélène', $lastName);
        $this->em->flush();
        $heleneId = $helene->getId();

        $diagnostic = $this->em->find(ScheduleDiagnostic::class, $this->decor['citedDiagnostic']);
        self::assertInstanceOf(ScheduleDiagnostic::class, $diagnostic);
        $diagnostic->setMessage('SM1 : créneau partagé avec ' . $fullName)->setSuggestions(['Prévenir ' . $fullName])
            ->setCauses([['kind' => 'team', 'label' => $fullName . ' indisponible', 'count' => 1]]);
        $feedback = $this->em->find(Feedback::class, $this->decor['feedbackNamed']);
        self::assertInstanceOf(Feedback::class, $feedback);
        $feedback->setContext(($feedback->getContext() ?? []) + ['note' => 'cite ' . $fullName]);
        $this->em->flush();
        $this->em->clear();

        $before = explode(', ', $this->tracesSeenByClub($this->decor['club'], [$fullName, $lastName]));
        foreach (['coach.last_name', 'schedule_diagnostic.message', 'schedule_diagnostic.causes', 'schedule_diagnostic.suggestions', 'feedback.context'] as $column) {
            self::assertContains($column, $before, 'témoin : le balayage trouve le nom accentué dans ' . $column . ' avant l\'effacement');
        }
        $this->em->clear();

        $this->scopeGucToClub($this->decor['club']);
        self::getContainer()->get(PersonEraser::class)->erase($this->decor['club'], [$heleneId]);
        $this->em->clear();

        self::assertSame('', $this->tracesSeenByClub($this->decor['club'], [$fullName, $lastName]), 'aucune colonne du club, json comprise, ne garde le nom accentué');
    }

    /**
     * Lot 6, PR 7a (RGPD) : ses deux lignes portent deux graphies de son nom (le prénom corrigé dans une seule saison,
     * « Camile » puis « Camille »). Désignées toutes deux, aucune graphie ne survit dans un texte libre du club : le nom
     * de chaque ligne désignée est remplacé, pas seulement celui de la première.
     */
    public function testEveryNameSpellingOfTheDesignatedLinesLeavesNoTrace(): void
    {
        $this->seedErasureDecor();
        $this->scopeGucToClub($this->decor['club']);
        $pastSpelling = 'Camile ' . $this->decor['lastName'];
        $past = $this->em->find(Coach::class, $this->decor['coachPast']);
        self::assertInstanceOf(Coach::class, $past);
        $past->setFirstName('Camile');
        $diagnostic = $this->em->find(ScheduleDiagnostic::class, $this->decor['citedDiagnostic']);
        self::assertInstanceOf(ScheduleDiagnostic::class, $diagnostic);
        $diagnostic->setMessage('SM1 : créneau partagé avec ' . $pastSpelling . ' puis avec ' . $this->decor['fullName']);
        $this->em->flush();
        $this->em->clear();
        $before = explode(', ', $this->tracesSeenByClub($this->decor['club'], [$pastSpelling, $this->decor['fullName']]));
        self::assertContains('schedule_diagnostic.message', $before, 'témoin : le balayage trouve les deux graphies avant l\'effacement');

        $this->scopeGucToClub($this->decor['club']);
        self::getContainer()->get(PersonEraser::class)->erase($this->decor['club'], $this->erasedCoachLines());
        $this->em->clear();

        self::assertSame('', $this->tracesSeenByClub($this->decor['club'], [$pastSpelling]), 'la graphie de sa ligne de la saison passée ne survit nulle part');
        self::assertSame('', $this->tracesSeenByClub($this->decor['club'], [$this->decor['fullName']]), 'celle de sa ligne de la saison en cours non plus');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->removeErasureDecorFiles();
        parent::tearDown();
    }

    /**
     * Le nombre de copies d'état des versions du club qui citent l'un de ces identifiants, lu sous son contexte.
     *
     * @param list<string> $ids
     */
    private function copiesCiting(array $ids): int
    {
        $this->scopeGucToClub($this->decor['club']);

        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM schedule_state WHERE club_id = ? AND (' . implode(' OR ', array_fill(0, \count($ids), 'data::text LIKE ?')) . ')',
            [$this->decor['club'], ...array_map(static fn (string $id): string => '%' . $id . '%', $ids)],
        );
    }

    /** Une indisponibilité de portée coach, visant ce rôle ; rend son identifiant. */
    private function coachRule(string $clubId, string $seasonId, string $coachId, string $name): string
    {
        $rule = (new Constraint)->setClubId($clubId)->setSeasonId($seasonId)->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $seasonId))
            ->setName($name)->setScope(ConstraintScope::COACH)->setScopeTargetId($coachId)
            ->setFamily(ConstraintFamily::COACH_AVAILABILITY)->setRuleType(RuleIntensity::HARD)->setConfig(['unavailableDays' => [2]]);
        $this->em->persist($rule);
        $this->em->flush();

        return $rule->getId();
    }
}
