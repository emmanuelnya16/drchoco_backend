<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Application Gestion, caisse (31/12/2026) : trois colonnes ajoutées aux ventes de la boutique, rien de supprimé.
 *  - `number` : numéro de vente (V-000123) que la caissière peut donner au client et que « Vérifier » retrouve ; les
 *    ventes déjà enregistrées sont numérotées dans l'ordre de leur arrivée ;
 *  - `operator_name` : caissière du jour (la personne qui tient la caisse), vide pour les ventes d'avant ;
 *  - `customer_phone` : téléphone du client, facultatif, pour retrouver ses achats.
 */
final class Version20261231100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Application Gestion : numéro de vente, caissière du jour et téléphone du client (3 colonnes ajoutées)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE gestion_sales ADD number INT DEFAULT NULL, ADD operator_name VARCHAR(60) DEFAULT NULL, ADD customer_phone VARCHAR(20) DEFAULT NULL');
        $this->addSql('SET @gestion_sale_number := 0');
        $this->addSql('UPDATE gestion_sales SET number = (@gestion_sale_number := @gestion_sale_number + 1) ORDER BY received_at ASC, id ASC');
        $this->addSql('CREATE UNIQUE INDEX uniq_gestion_sale_number ON gestion_sales (number)');
        $this->addSql('CREATE INDEX idx_gestion_sale_customer_phone ON gestion_sales (customer_phone)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_gestion_sale_customer_phone ON gestion_sales');
        $this->addSql('DROP INDEX uniq_gestion_sale_number ON gestion_sales');
        $this->addSql('ALTER TABLE gestion_sales DROP number, DROP operator_name, DROP customer_phone');
    }
}
