<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * 1 MALOW = 1 FCFA au lieu de 2 FCFA (10/12/2026, décision du propriétaire). Les soldes, les mouvements, les MALOWS
 * utilisés par les réservations et ceux donnés pour un acompte perdu sont multipliés par 2 : chaque client garde
 * exactement la même valeur en FCFA (les MALOWS d'un acompte sont son argent). La réduction en FCFA des réservations ne
 * change pas. Les bonus réglés par le super admin gardent leur nombre de MALOWS : 1 000 à l'inscription = 1 000 FCFA.
 *
 * Pages publiées : « 1 MALOW = 2 FCFA » devient « 1 MALOW = 1 FCFA », le reste du texte n'est pas touché.
 */
final class Version20261210180000 extends AbstractMigration
{
    private const OLD_VALUE = '/(1[ \x{00A0}\x{202F}]MALOW[ \x{00A0}\x{202F}]=[ \x{00A0}\x{202F}])2([ \x{00A0}\x{202F}]FCFA)/u';

    public function getDescription(): string
    {
        return 'MALOWS : 1 MALOW = 1 FCFA, soldes × 2 (même valeur en FCFA)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE users SET coins = coins * 2');
        $this->addSql('UPDATE reservations SET coins_used = coins_used * 2, deposit_credit = deposit_credit * 2');
        $this->addSql('UPDATE coin_movements SET amount = amount * 2, balance_after = balance_after * 2');

        foreach ($this->connection->fetchAllAssociative('SELECT slug, body FROM content_pages') as $page) {
            $updated = preg_replace(self::OLD_VALUE, '${1}1${2}', (string) $page['body'], -1, $count);
            if ($updated !== null && $count > 0) {
                $this->addSql('UPDATE content_pages SET body = ?, updated_at = NOW() WHERE slug = ?', [$updated, $page['slug']]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Arrondi à l'inférieur : un nombre impair de MALOWS à 1 FCFA ne se convertit pas exactement à 2 FCFA.
        // Les textes des pages ne sont pas remis : ils se modifient dans l'administration.
        $this->addSql('UPDATE coin_movements SET amount = amount DIV 2, balance_after = balance_after DIV 2');
        $this->addSql('UPDATE reservations SET coins_used = coins_used DIV 2, deposit_credit = deposit_credit DIV 2');
        $this->addSql('UPDATE users SET coins = coins DIV 2');
    }
}
