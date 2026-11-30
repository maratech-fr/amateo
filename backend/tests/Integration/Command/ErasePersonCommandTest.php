<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\Coach;
use App\Entity\Feedback;
use App\Entity\Schedule;
use App\Service\ClubGenerationLock;
use App\Service\MatchPlacementLock;
use App\Service\PdfGenerator;
use App\Structure\PersonEraser;
use App\Tests\Integration\Structure\PersonEraserTest;
use App\Tests\PersonErasureDecorTrait;
use App\Tests\Security\PersonErasureLeavesNoTraceTest;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * La commande de support `app:people:erase --club=<uuid> --coach=<uuid> [--coach=<uuid> …] [--dry-run]` (lot 6, PR 7a,
 * avenant A3 et A10.6) : le support désigne chaque ligne de coach à effacer, une par saison, dans un club donné ; la
 * commande les efface (code 0) ou répond « introuvable » (code 1, rien ne bouge) si l'une n'est pas du club, et ne parle
 * qu'en identifiants et en comptes. Une ligne du même nom qu'il n'a pas désignée n'est jamais effacée (elle peut être
 * celle d'une homonyme) : la commande la nomme par son identifiant. Elle laisse une trace d'audit `PERSON_ERASED` sans
 * nom ni adresse ; l'effacement ne touche ni le signalement ni l'homonyme d'un autre club (abus).
 *
 * Jumeaux cités : {@see PersonEraserTest} (chaque étape de l'effacement, appelé sans la commande),
 * {@see PersonErasureLeavesNoTraceTest} (le balayage de toutes les colonnes) ; ici la porte du support.
 */
#[Group('integration')]
final class ErasePersonCommandTest extends KernelTestCase
{
    use PersonErasureDecorTrait;

    private EntityManagerInterface $em;

    /** Ses deux lignes désignées, saison en cours et saison passée, sont effacées ; l'audit ne porte que des identifiants. */
    public function testTheSupportErasesEveryDesignatedCoachLineAndTracesIdentifiersOnly(): void
    {
        $this->seedErasureDecor();

        $tester = $this->runErase(['--club' => $this->decor['club'], '--coach' => $this->erasedCoachLines()]);

        self::assertSame(0, $tester->getStatusCode(), 'effacée : code 0');
        $this->scopeGucToClub($this->decor['club']);
        self::assertNull($this->em->find(Coach::class, $this->decor['coachPast']), 'sa ligne de la saison passée est effacée');
        self::assertNull($this->em->find(Coach::class, $this->decor['coach']), 'sa ligne de la saison en cours aussi');
        $output = $tester->getDisplay();
        foreach ($this->erasedPersonNeedles() as $needle) {
            self::assertStringNotContainsString($needle, $output, 'la sortie de la commande ne cite rien de la personne');
        }

        $rows = $this->decorConnection()->fetchAllAssociative('SELECT entity_id, details FROM audit_log WHERE club_id = ? AND action = ?', [$this->decor['club'], 'person.erased']);
        self::assertCount(1, $rows, 'une trace d\'audit de l\'effacement');
        $details = json_decode((string) $rows[0]['details'], true, 512, \JSON_THROW_ON_ERROR);
        $removed = $details['removedCoachIds'] ?? [];
        sort($removed);
        $expected = [$this->decor['coach'], $this->decor['coachPast']];
        sort($expected);
        self::assertSame($expected, $removed, 'et les lignes retirées par leurs identifiants');
        foreach ($this->erasedPersonNeedles() as $needle) {
            self::assertStringNotContainsString($needle, json_encode($rows[0], \JSON_UNESCAPED_UNICODE) ?: '', 'la trace d\'audit ne porte ni nom, ni mail, ni téléphone, ni commentaire');
        }
    }

    /**
     * Lot 6, PR 7a (A10.6) : le support ne désigne que sa ligne de la saison en cours. Elle est effacée ; sa ligne de la
     * saison passée, du même nom mais non désignée, reste entière (nom, e-mail, téléphone) et la sortie la nomme par son
     * identifiant, sans jamais citer ni son nom ni ses contacts.
     */
    public function testAnUndesignatedLineOfTheSameNameIsNamedByItsIdentifierAndKept(): void
    {
        $this->seedErasureDecor();

        $tester = $this->runErase(['--club' => $this->decor['club'], '--coach' => [$this->decor['coach']]]);

        self::assertSame(0, $tester->getStatusCode(), 'la ligne désignée est effacée : code 0');
        $output = $tester->getDisplay();
        self::assertStringContainsString($this->decor['coachPast'], $output, 'la sortie nomme la ligne du même nom qu\'elle n\'a pas effacée');
        foreach ($this->erasedPersonNeedles() as $needle) {
            self::assertStringNotContainsString($needle, $output, 'par son identifiant seulement');
        }
        $this->scopeGucToClub($this->decor['club']);
        self::assertNull($this->em->find(Coach::class, $this->decor['coach']), 'la ligne désignée est effacée');
        $kept = $this->em->find(Coach::class, $this->decor['coachPast']);
        self::assertInstanceOf(Coach::class, $kept, 'la ligne non désignée reste');
        self::assertSame([self::ERASED_FIRST_NAME, $this->decor['lastName'], $this->decor['email'], $this->decor['phone']], [$kept->getFirstName(), $kept->getLastName(), $kept->getEmail(), $kept->getPhone()], 'avec son nom, son e-mail et son téléphone');
    }

    /**
     * Une ligne d'un autre club, seule ou désignée avec une ligne du club, est « introuvable » : code 1, rien ne bouge,
     * dans aucun des deux clubs (abus).
     */
    public function testACoachOfAnotherClubIsNotFoundAndNothingMoves(): void
    {
        $this->seedErasureDecor();

        foreach (['seule' => [$this->decor['homonymCoach']], 'avec une ligne du club' => [$this->decor['coach'], $this->decor['homonymCoach']]] as $case => $lines) {
            $tester = $this->runErase(['--club' => $this->decor['club'], '--coach' => $lines]);

            self::assertSame(1, $tester->getStatusCode(), 'une ligne d\'un autre club est introuvable (' . $case . ') : code 1');
            $this->scopeGucToClub($this->decor['clubB']);
            self::assertNotNull($this->em->find(Coach::class, $this->decor['homonymCoach']), 'la ligne de l\'autre club reste (' . $case . ')');
            $this->scopeGucToClub($this->decor['club']);
            self::assertNotNull($this->em->find(Coach::class, $this->decor['coach']), 'la ligne du club désigné n\'est pas effacée (' . $case . ')');
            self::assertSame(0, (int) $this->decorConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ? AND club_id IN (?, ?)', ['person.erased', $this->decor['club'], $this->decor['clubB']]), 'aucune trace d\'effacement (' . $case . ')');
            $this->em->clear();
        }
    }

    public function testAnUnknownCoachIsNotFound(): void
    {
        $this->seedErasureDecor();

        $tester = $this->runErase(['--club' => $this->decor['club'], '--coach' => [$this->decor['coach'], '00000000-0000-4000-8000-000000000000']]);

        self::assertSame(1, $tester->getStatusCode(), 'une ligne inconnue parmi les désignées est introuvable : code 1');
        $this->scopeGucToClub($this->decor['club']);
        self::assertNotNull($this->em->find(Coach::class, $this->decor['coach']), 'rien n\'est effacé');
    }

    /** Effacer la personne d'un club ne touche ni l'homonyme, ni le signalement, ni le PDF d'un autre club (abus). */
    public function testErasingInOneClubLeavesTheHomonymTheFeedbackAndThePdfOfAnotherClubUntouched(): void
    {
        $this->seedErasureDecor();
        $this->scopeGucToClub($this->decor['clubB']);
        $contextBefore = $this->em->find(Feedback::class, $this->decor['feedbackB'])?->getContext();
        $this->em->clear();

        $tester = $this->runErase(['--club' => $this->decor['club'], '--coach' => $this->erasedCoachLines()]);

        self::assertSame(0, $tester->getStatusCode(), 'témoin : la personne du club A est effacée');
        $this->scopeGucToClub($this->decor['clubB']);
        $homonym = $this->em->find(Coach::class, $this->decor['homonymCoach']);
        self::assertInstanceOf(Coach::class, $homonym, 'la ligne de l\'homonyme de l\'autre club reste');
        self::assertSame([self::ERASED_FIRST_NAME, $this->decor['lastName']], [$homonym->getFirstName(), $homonym->getLastName()], 'avec son nom');
        self::assertSame($contextBefore, $this->em->find(Feedback::class, $this->decor['feedbackB'])?->getContext(), 'le signalement de l\'autre club qui la cite n\'est pas réécrit');
        self::assertFileExists($this->decor['pdfB'], 'le PDF de l\'autre club reste sur le disque');
        self::assertNotNull($this->em->find(Schedule::class, $this->decor['scheduleB'])?->getPdfExportUrl(), 'et son adresse');
    }

    /** `--dry-run` compte sans rien effacer ni tracer. */
    public function testADryRunErasesNothing(): void
    {
        $this->seedErasureDecor();

        $tester = $this->runErase(['--club' => $this->decor['club'], '--coach' => $this->erasedCoachLines(), '--dry-run' => true]);

        self::assertSame(0, $tester->getStatusCode(), 'ses lignes sont trouvées : code 0');
        $this->scopeGucToClub($this->decor['club']);
        self::assertNotNull($this->em->find(Coach::class, $this->decor['coach']), 'rien n\'est effacé à blanc');
        self::assertNotNull($this->em->find(Coach::class, $this->decor['coachPast']), 'ses deux lignes restent');
        self::assertFileExists($this->decor['pdfV1'], 'les PDF restent');
        self::assertSame(0, (int) $this->decorConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ? AND club_id = ?', ['person.erased', $this->decor['club']]), 'aucune trace d\'effacement');
    }

    /**
     * Lot 6, PR 7a (décision de l'orchestrateur) : l'essai à blanc nomme, par identifiant seulement, la ligne du même nom
     * que le support n'a pas désignée — il voit l'homonyme AVANT d'effacer, comme l'effacement réel la nomme après.
     */
    public function testADryRunNamesTheUndesignatedLineOfTheSameNameByItsIdentifier(): void
    {
        $this->seedErasureDecor();

        $tester = $this->runErase(['--club' => $this->decor['club'], '--coach' => [$this->decor['coach']], '--dry-run' => true]);

        self::assertSame(0, $tester->getStatusCode(), 'la ligne désignée est trouvée : code 0');
        $output = $tester->getDisplay();
        self::assertStringContainsString($this->decor['coachPast'], $output, 'l\'essai à blanc nomme la ligne du même nom non désignée');
        foreach ($this->erasedPersonNeedles() as $needle) {
            self::assertStringNotContainsString($needle, $output, 'par son identifiant seulement');
        }
        $this->scopeGucToClub($this->decor['club']);
        self::assertNotNull($this->em->find(Coach::class, $this->decor['coach']), 'rien n\'est effacé à blanc');
        self::assertNotNull($this->em->find(Coach::class, $this->decor['coachPast']), 'ni la ligne nommée');
    }

    /**
     * Une génération ou un placement de matchs en cours dans le club (son verrou tenu) refuse
     * l'effacement : code 1, rien ne bouge, sinon le run en cours réécrirait son nom après la
     * validation. Jumeau, les verrous tenus pendant l'écriture et rendus :
     * {@see PersonEraserTest::testTheErasureHoldsTheClubLocksWhileWritingAndGivesThemBackAfterSuccessAndFailure}.
     */
    public function testAGenerationOrPlacementInProgressRefusesTheErasureAndNothingMoves(): void
    {
        $this->seedErasureDecor();
        $locks = [
            'génération' => self::getContainer()->get(ClubGenerationLock::class),
            'placement de matchs' => self::getContainer()->get(MatchPlacementLock::class),
        ];

        foreach ($locks as $run => $lock) {
            $token = $lock->acquire($this->decor['club'], 60);
            self::assertNotNull($token, 'témoin : le verrou de ' . $run . ' est pris');

            try {
                $tester = $this->runErase(['--club' => $this->decor['club'], '--coach' => $this->erasedCoachLines()]);
            } finally {
                $lock->release($this->decor['club'], $token);
            }

            self::assertSame(1, $tester->getStatusCode(), 'un(e) ' . $run . ' en cours refuse l\'effacement : code 1');
            $this->scopeGucToClub($this->decor['club']);
            self::assertNotNull($this->em->find(Coach::class, $this->decor['coachPast']), 'sa ligne de la saison passée reste (' . $run . ')');
            self::assertNotNull($this->em->find(Coach::class, $this->decor['coach']), 'sa ligne de la saison en cours reste (' . $run . ')');
            self::assertFileExists($this->decor['pdfV1'], 'les PDF restent (' . $run . ')');
            self::assertSame(0, (int) $this->decorConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ? AND club_id = ?', ['person.erased', $this->decor['club']]), 'aucune trace d\'effacement (' . $run . ')');
            $this->em->clear();
        }
    }

    /**
     * Reprise après un arrêt entre la validation et la suppression des fichiers : la personne est déjà
     * effacée (« introuvable » par son rôle), ses PDF sont restés sur le disque. `--sweep-files` balaie
     * les rendus de chaque planning du club, vue club et vues par gymnase, et ne touche à aucun fichier
     * d'un autre club.
     */
    public function testTheFileSweepResumesAfterAStopBetweenCommitAndFileDeletionAndTouchesOnlyTheClub(): void
    {
        $this->seedErasureDecor();
        $this->scopeGucToClub($this->decor['club']);
        self::getContainer()->get(PersonEraser::class)->erase($this->decor['club'], $this->erasedCoachLines());
        $this->em->clear();
        $left = [];
        foreach ([$this->decor['v1'] => ['all', 'venue-nord'], $this->decor['v0'] => ['all']] as $scheduleId => $views) {
            foreach ($views as $view) {
                $left[] = $this->leftBehindRender((string) $scheduleId, $view);
            }
        }
        self::assertSame(1, $this->runErase(['--club' => $this->decor['club'], '--coach' => [$this->decor['coach']]])->getStatusCode(), 'témoin : rejouée par sa ligne, la commande ne la trouve plus');
        foreach ($left as $path) {
            self::assertFileExists($path, 'témoin : le rendu est resté sur le disque');
        }

        $tester = $this->runErase(['--club' => $this->decor['club'], '--sweep-files' => true]);

        self::assertSame(0, $tester->getStatusCode(), 'la reprise du balayage réussit : code 0');
        foreach ($left as $path) {
            self::assertFileDoesNotExist($path, 'le rendu resté sur le disque est supprimé');
        }
        self::assertFileExists($this->decor['pdfB'], 'le PDF d\'un autre club reste sur le disque');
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

    /** @param array<string, mixed> $input */
    private function runErase(array $input): CommandTester
    {
        $this->clearGuc();
        $tester = new CommandTester(new Application(self::$kernel)->find('app:people:erase'));
        $tester->execute($input);
        $this->em->clear();

        return $tester;
    }

    /** Un rendu laissé sur le disque (`schedule-<id>-<vue>.pdf`), retiré en fin de test s'il reste. */
    private function leftBehindRender(string $scheduleId, string $view): string
    {
        $path = PdfGenerator::outputDir() . '/schedule-' . $scheduleId . '-' . $view . '.pdf';
        file_put_contents($path, "%PDF-1.4\n%%EOF\n");
        $this->decorFiles[] = $path;

        return $path;
    }
}
