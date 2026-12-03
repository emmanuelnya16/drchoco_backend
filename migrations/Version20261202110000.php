<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Acomptes (02/12/2026) : part choisie au premier paiement, montant déjà payé (validé), date limite du reste, rappel du
 * reste, MALOWS rendus quand l'acompte est perdu ; montant et nature attendus de chaque capture. Les réservations
 * existantes gardent leur fonctionnement : montant payé = total si le paiement a été validé.
 */
final class Version20261202110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Acomptes : reservations.deposit_percent, amount_paid, balance_due_at, balance_reminded_at, deposit_credit ; reservation_proofs.amount, kind';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reservations ADD deposit_percent SMALLINT DEFAULT NULL, ADD amount_paid INT DEFAULT 0 NOT NULL, ADD balance_due_at DATETIME DEFAULT NULL, ADD balance_reminded_at DATETIME DEFAULT NULL, ADD deposit_credit INT DEFAULT NULL');
        $this->addSql('ALTER TABLE reservation_proofs ADD amount INT DEFAULT NULL, ADD kind VARCHAR(10) DEFAULT NULL');
        // Réservations déjà payées : tout est payé. Date limite du reste : 7 jours après la réservation (jamais avant
        // l'échéance actuelle), comme pour une nouvelle réservation : un acompte validé après le déploiement n'expire pas aussitôt.
        $this->addSql('UPDATE reservations SET amount_paid = total, deposit_percent = 100 WHERE paid_at IS NOT NULL');
        $this->addSql('UPDATE reservations SET balance_due_at = GREATEST(expires_at, DATE_ADD(created_at, INTERVAL 7 DAY))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reservation_proofs DROP amount, DROP kind');
        $this->addSql('ALTER TABLE reservations DROP deposit_percent, DROP amount_paid, DROP balance_due_at, DROP balance_reminded_at, DROP deposit_credit');
    }
}
