<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Livreurs (01/12/2026) : livreur qui a pris une livraison à domicile (compte supprimé : la livraison redevient libre)
 * et position partagée par le client à la commande.
 */
final class Version20261201100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Livreurs : reservations.courier_id, courier_taken_at, delivery_latitude, delivery_longitude, delivery_location_accuracy';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reservations ADD courier_id INT DEFAULT NULL, ADD courier_taken_at DATETIME DEFAULT NULL, ADD delivery_latitude NUMERIC(9, 6) DEFAULT NULL, ADD delivery_longitude NUMERIC(9, 6) DEFAULT NULL, ADD delivery_location_accuracy INT DEFAULT NULL');
        $this->addSql('ALTER TABLE reservations ADD CONSTRAINT FK_RESERVATIONS_COURIER FOREIGN KEY (courier_id) REFERENCES admins (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_reservation_courier ON reservations (courier_id, status)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reservations DROP FOREIGN KEY FK_RESERVATIONS_COURIER');
        $this->addSql('DROP INDEX idx_reservation_courier ON reservations');
        $this->addSql('ALTER TABLE reservations DROP courier_id, DROP courier_taken_at, DROP delivery_latitude, DROP delivery_longitude, DROP delivery_location_accuracy');
    }
}
