<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261221110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Application Gestion : fournisseurs et boutiques partenaires (fiches, marchandises, échéances, versements) et historique';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE gestion_contacts (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(10) NOT NULL, name VARCHAR(120) NOT NULL, phone VARCHAR(30) DEFAULT NULL, email VARCHAR(180) DEFAULT NULL, note VARCHAR(500) DEFAULT NULL, remind TINYINT NOT NULL, is_active TINYINT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, INDEX idx_gestion_contact_kind (kind, is_active), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE gestion_debts (id INT AUTO_INCREMENT NOT NULL, label VARCHAR(160) NOT NULL, amount INT NOT NULL, taken_on DATE NOT NULL, created_at DATETIME NOT NULL, created_by_name VARCHAR(120) NOT NULL, cancelled_at DATETIME DEFAULT NULL, cancelled_by_name VARCHAR(120) DEFAULT NULL, cancel_reason VARCHAR(200) DEFAULT NULL, contact_id INT NOT NULL, INDEX idx_gestion_debt_contact (contact_id, taken_on), INDEX IDX_227BCD78E7A1254A (contact_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE gestion_events (id INT AUTO_INCREMENT NOT NULL, at DATETIME NOT NULL, actor_name VARCHAR(120) NOT NULL, action VARCHAR(40) NOT NULL, label VARCHAR(255) NOT NULL, contact_id INT DEFAULT NULL, amount INT DEFAULT NULL, actor_id INT DEFAULT NULL, INDEX idx_gestion_event_at (at), INDEX idx_gestion_event_contact (contact_id, at), INDEX IDX_6AC9FBE710DAF24A (actor_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE gestion_installments (id INT AUTO_INCREMENT NOT NULL, due_on DATE NOT NULL, amount INT NOT NULL, position SMALLINT NOT NULL, debt_id INT NOT NULL, INDEX idx_gestion_installment_due (due_on), INDEX IDX_BEB4873A240326A5 (debt_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE gestion_payments (id INT AUTO_INCREMENT NOT NULL, amount INT NOT NULL, paid_on DATE NOT NULL, method VARCHAR(10) NOT NULL, note VARCHAR(200) DEFAULT NULL, created_at DATETIME NOT NULL, created_by_name VARCHAR(120) NOT NULL, cancelled_at DATETIME DEFAULT NULL, cancelled_by_name VARCHAR(120) DEFAULT NULL, cancel_reason VARCHAR(200) DEFAULT NULL, contact_id INT NOT NULL, INDEX idx_gestion_payment_contact (contact_id, paid_on), INDEX idx_gestion_payment_paid (paid_on), INDEX IDX_A11B8F1BE7A1254A (contact_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE gestion_debts ADD CONSTRAINT FK_227BCD78E7A1254A FOREIGN KEY (contact_id) REFERENCES gestion_contacts (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE gestion_events ADD CONSTRAINT FK_6AC9FBE710DAF24A FOREIGN KEY (actor_id) REFERENCES admins (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE gestion_installments ADD CONSTRAINT FK_BEB4873A240326A5 FOREIGN KEY (debt_id) REFERENCES gestion_debts (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE gestion_payments ADD CONSTRAINT FK_A11B8F1BE7A1254A FOREIGN KEY (contact_id) REFERENCES gestion_contacts (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE gestion_debts DROP FOREIGN KEY FK_227BCD78E7A1254A');
        $this->addSql('ALTER TABLE gestion_events DROP FOREIGN KEY FK_6AC9FBE710DAF24A');
        $this->addSql('ALTER TABLE gestion_installments DROP FOREIGN KEY FK_BEB4873A240326A5');
        $this->addSql('ALTER TABLE gestion_payments DROP FOREIGN KEY FK_A11B8F1BE7A1254A');
        $this->addSql('DROP TABLE gestion_contacts');
        $this->addSql('DROP TABLE gestion_debts');
        $this->addSql('DROP TABLE gestion_events');
        $this->addSql('DROP TABLE gestion_installments');
        $this->addSql('DROP TABLE gestion_payments');
    }
}
