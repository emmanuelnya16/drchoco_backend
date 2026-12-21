<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Application Gestion, notifications (21/12/2026) : chaque abonnement push note son application. Vide pour la boutique
 * et l'administration (rien ne change pour eux), « gestion » pour l'application Gestion. Une seule colonne ajoutée.
 */
final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Application Gestion : application de chaque abonnement push (colonne app, vide pour l’existant)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE push_subscriptions ADD app VARCHAR(10) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE push_subscriptions DROP app');
    }
}
