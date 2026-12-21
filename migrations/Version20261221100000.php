<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Application Gestion (21/12/2026) : ventes enregistrées à la caisse de la boutique, sans lien avec le catalogue en ligne.
 * Ajout de tables seulement : rien d'existant ne change.
 */
final class Version20261221100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Application Gestion : ventes de la caisse (gestion_sales, gestion_sale_lines)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE gestion_sale_lines (id INT AUTO_INCREMENT NOT NULL, position SMALLINT NOT NULL, label VARCHAR(120) NOT NULL, label_key VARCHAR(120) NOT NULL, quantity INT NOT NULL, unit_price INT NOT NULL, line_total INT NOT NULL, sale_id VARCHAR(36) NOT NULL, INDEX idx_gestion_line_label (label_key), INDEX IDX_C1415B4A4A7E4868 (sale_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE gestion_sales (id VARCHAR(36) NOT NULL, cashier_name VARCHAR(120) NOT NULL, shop_city VARCHAR(60) NOT NULL, sold_at DATETIME NOT NULL, device_sold_at DATETIME NOT NULL, received_at DATETIME NOT NULL, clock_skew_seconds INT NOT NULL, payment_method VARCHAR(10) NOT NULL, total INT NOT NULL, items_count INT NOT NULL, cancelled_at DATETIME DEFAULT NULL, cancelled_by_name VARCHAR(120) DEFAULT NULL, cancel_reason VARCHAR(200) DEFAULT NULL, cashier_id INT DEFAULT NULL, cancelled_by_id INT DEFAULT NULL, INDEX idx_gestion_sale_city_sold (shop_city, sold_at), INDEX idx_gestion_sale_cashier_sold (cashier_id, sold_at), INDEX IDX_269E1FA72EDB0489 (cashier_id), INDEX IDX_269E1FA7187B2D12 (cancelled_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE gestion_sale_lines ADD CONSTRAINT FK_C1415B4A4A7E4868 FOREIGN KEY (sale_id) REFERENCES gestion_sales (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE gestion_sales ADD CONSTRAINT FK_269E1FA72EDB0489 FOREIGN KEY (cashier_id) REFERENCES admins (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE gestion_sales ADD CONSTRAINT FK_269E1FA7187B2D12 FOREIGN KEY (cancelled_by_id) REFERENCES admins (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE gestion_sale_lines DROP FOREIGN KEY FK_C1415B4A4A7E4868');
        $this->addSql('ALTER TABLE gestion_sales DROP FOREIGN KEY FK_269E1FA72EDB0489');
        $this->addSql('ALTER TABLE gestion_sales DROP FOREIGN KEY FK_269E1FA7187B2D12');
        $this->addSql('DROP TABLE gestion_sale_lines');
        $this->addSql('DROP TABLE gestion_sales');
    }
}
