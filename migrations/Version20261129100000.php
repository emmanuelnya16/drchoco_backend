<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les pièces deviennent des MALOWS (29/11/2026) : 1 MALOW = 2 FCFA au lieu de 1 pièce = 20 FCFA. Les soldes, les
 * mouvements et les pièces utilisées par les réservations sont multipliés par 10 : chaque client garde exactement la
 * même valeur en FCFA (100 pièces = 1 000 MALOWS = 2 000 FCFA ; la réduction en FCFA des réservations ne change pas).
 * Ajoute le parrainage (code du client, parrain) et, sur les mouvements, le filleul et la clé qui empêche de verser
 * deux fois le même gain.
 */
final class Version20261129100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MALOWS : soldes × 10 (1 MALOW = 2 FCFA), parrainage, gains versés une seule fois';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE users SET coins = coins * 10');
        $this->addSql('UPDATE reservations SET coins_used = coins_used * 10');
        $this->addSql('UPDATE coin_movements SET amount = amount * 10, balance_after = balance_after * 10');

        $this->addSql('ALTER TABLE users ADD referral_code VARCHAR(12) DEFAULT NULL, ADD referred_by_id INT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_users_referral_code ON users (referral_code)');
        $this->addSql('CREATE INDEX idx_users_referred_by ON users (referred_by_id)');
        $this->addSql('ALTER TABLE users ADD CONSTRAINT FK_USERS_REFERRED_BY FOREIGN KEY (referred_by_id) REFERENCES users (id) ON DELETE SET NULL');

        $this->addSql('ALTER TABLE coin_movements ADD referee_id INT DEFAULT NULL, ADD reward_key VARCHAR(40) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_coin_movements_reward ON coin_movements (reward_key)');
        $this->addSql('CREATE INDEX idx_coin_movements_referee ON coin_movements (referee_id)');
        $this->addSql('ALTER TABLE coin_movements ADD CONSTRAINT FK_COIN_MOVEMENTS_REFEREE FOREIGN KEY (referee_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE coin_movements DROP FOREIGN KEY FK_COIN_MOVEMENTS_REFEREE');
        $this->addSql('DROP INDEX idx_coin_movements_referee ON coin_movements');
        $this->addSql('DROP INDEX uniq_coin_movements_reward ON coin_movements');
        $this->addSql('ALTER TABLE coin_movements DROP referee_id, DROP reward_key');

        $this->addSql('ALTER TABLE users DROP FOREIGN KEY FK_USERS_REFERRED_BY');
        $this->addSql('DROP INDEX idx_users_referred_by ON users');
        $this->addSql('DROP INDEX uniq_users_referral_code ON users');
        $this->addSql('ALTER TABLE users DROP referral_code, DROP referred_by_id');

        // Arrondi à l'inférieur : un gain de MALOWS non multiple de 10 ne se convertit pas exactement en pièces
        $this->addSql('UPDATE coin_movements SET amount = amount DIV 10, balance_after = balance_after DIV 10');
        $this->addSql('UPDATE reservations SET coins_used = coins_used DIV 10');
        $this->addSql('UPDATE users SET coins = coins DIV 10');
    }
}
