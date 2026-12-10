<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * 1 MALOW = 1 FCFA au lieu de 2 FCFA (10/12/2026, décision du propriétaire). Textes seulement : dans les pages publiées,
 * « 1 MALOW = 2 FCFA » devient « 1 MALOW = 1 FCFA », le reste du texte n'est pas touché.
 *
 * Les soldes ne changent pas : la base ne contenait que des comptes d'essai à cette date (décision du propriétaire).
 */
final class Version20261210180000 extends AbstractMigration
{
    private const OLD_VALUE = '/(1[ \x{00A0}\x{202F}]MALOW[ \x{00A0}\x{202F}]=[ \x{00A0}\x{202F}])2([ \x{00A0}\x{202F}]FCFA)/u';

    public function getDescription(): string
    {
        return 'Pages publiées : 1 MALOW = 1 FCFA (textes)';
    }

    public function up(Schema $schema): void
    {
        $changed = 0;
        foreach ($this->connection->fetchAllAssociative('SELECT slug, body FROM content_pages') as $page) {
            $updated = preg_replace(self::OLD_VALUE, '${1}1${2}', (string) $page['body'], -1, $count);
            if ($updated !== null && $count > 0) {
                $this->addSql('UPDATE content_pages SET body = ?, updated_at = NOW() WHERE slug = ?', [$updated, $page['slug']]);
                ++$changed;
            }
        }
        if ($changed === 0) {
            $this->write('Aucune page ne cite l’ancienne valeur d’un MALOW.');
        }
    }

    public function down(Schema $schema): void
    {
        // Les anciens textes ne sont pas remis : ils se modifient dans l'administration.
    }
}
