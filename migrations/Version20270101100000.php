<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Espace fournisseurs et partenaires (01/01/2027) : colonnes ajoutées, rien de supprimé ni de modifié dans les données.
 *  - fiches (`gestion_contacts`) : numéro qui ouvre l'espace en ligne, date et auteur de l'accès ;
 *  - marchandises et versements : réponse de l'autre partie (en attente, confirmé, contesté, avec sa note), date de la
 *    demande et du rappel ;
 *  - versements : origine (caisse, ou envoyé par le partenaire), photo de la preuve (dossier privé), numéro du reçu.
 * Les marchandises et versements déjà enregistrés restent sans confirmation (rien à confirmer) et comptent comme avant.
 */
final class Version20270101100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Espace fournisseurs et partenaires : accès, confirmations, preuves et reçus (colonnes ajoutées)';
    }

    public function up(Schema $schema): void
    {
        $confirmation = 'ADD confirmation VARCHAR(12) DEFAULT NULL, ADD confirmation_requested_at DATETIME DEFAULT NULL, ADD confirmation_reminded_at DATETIME DEFAULT NULL, ADD answered_at DATETIME DEFAULT NULL, ADD answered_by_name VARCHAR(120) DEFAULT NULL, ADD dispute_note VARCHAR(300) DEFAULT NULL';
        $this->addSql('ALTER TABLE gestion_contacts ADD portal_phone VARCHAR(20) DEFAULT NULL, ADD portal_granted_at DATETIME DEFAULT NULL, ADD portal_granted_by_name VARCHAR(120) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_gestion_contact_portal ON gestion_contacts (portal_phone)');
        $this->addSql('ALTER TABLE gestion_debts ' . $confirmation);
        $this->addSql('ALTER TABLE gestion_payments ' . $confirmation . ', ADD origin VARCHAR(10) DEFAULT \'shop\' NOT NULL, ADD proof_path VARCHAR(255) DEFAULT NULL, ADD proof_mime VARCHAR(40) DEFAULT NULL, ADD receipt_number INT DEFAULT NULL, ADD receipt_issued_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_gestion_payment_receipt ON gestion_payments (receipt_number)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_gestion_payment_receipt ON gestion_payments');
        $this->addSql('ALTER TABLE gestion_payments DROP confirmation, DROP confirmation_requested_at, DROP confirmation_reminded_at, DROP answered_at, DROP answered_by_name, DROP dispute_note, DROP origin, DROP proof_path, DROP proof_mime, DROP receipt_number, DROP receipt_issued_at');
        $this->addSql('ALTER TABLE gestion_debts DROP confirmation, DROP confirmation_requested_at, DROP confirmation_reminded_at, DROP answered_at, DROP answered_by_name, DROP dispute_note');
        $this->addSql('DROP INDEX idx_gestion_contact_portal ON gestion_contacts');
        $this->addSql('ALTER TABLE gestion_contacts DROP portal_phone, DROP portal_granted_at, DROP portal_granted_by_name');
    }
}
