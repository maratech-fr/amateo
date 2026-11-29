<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Chantier « Les plannings dans leur bulle », PR 2 : `schedule_plan.structure_changed_at`, l'instant où la structure du
 * club (équipe, gymnase, coach) a changé pour ce planning. Le planning affiche alors « La structure du club a changé :
 * ce planning est à revoir. », jusqu'à « J'ai vu » ou une version réussie née après. Nulle à la naissance : aucun
 * changement passé n'est daté.
 *
 * Part dans la mise en production unique du lot conception, site fermé.
 */
final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'schedule_plan.structure_changed_at : la structure du club a changé pour ce planning.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE schedule_plan ADD structure_changed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE schedule_plan DROP COLUMN structure_changed_at');
    }
}
