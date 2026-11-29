<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Chantier « Les plannings dans leur bulle », PR 3b : chaque plan de période porte sa copie des règles permanentes
 * (`constraint`) et des passerelles (`team_link`). `copied_from_id` nomme la règle ou la passerelle d'origine (celle du
 * planning de saison, ou la règle propre à une période recopiée dans un plan sœur) : c'est l'identifiant que la demande
 * au moteur émet. Sans clé étrangère : une copie survit à la suppression de son origine dans le planning de saison.
 * Une seule copie d'une même origine par plan.
 *
 * Elle ne copie rien elle-même : la copie dans les plans de période nés avant elle est la commande
 * `app:plans:convert-period-rules`, jouée par la procédure après `app:plans:capture-version-states`.
 *
 * Réversible : `down()` retire la colonne et son index.
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les copies de période : constraint.copied_from_id et team_link.copied_from_id (origine de la copie), uniques par plan.';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        foreach (['"constraint"' => 'constraint', 'team_link' => 'team_link'] as $table => $name) {
            $this->addSql(\sprintf('ALTER TABLE %s ADD copied_from_id UUID DEFAULT NULL', $table));
            $this->addSql(\sprintf('CREATE UNIQUE INDEX uniq_%s_plan_copied_from ON %s (schedule_plan_id, copied_from_id)', $name, $table));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['"constraint"' => 'constraint', 'team_link' => 'team_link'] as $table => $name) {
            $this->addSql(\sprintf('DROP INDEX uniq_%s_plan_copied_from', $name));
            $this->addSql(\sprintf('ALTER TABLE %s DROP COLUMN copied_from_id', $table));
        }
    }
}
