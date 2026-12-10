<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Paiement (10/12/2026) : le QR code est dessiné par l'application et contient le montant, et le client ne donne que les
 * 6 derniers chiffres du numéro de transaction. Textes mis à jour : l'étape « Depuis un autre téléphone » de chaque
 * opérateur (réglages) et la page d'aide « Payer par Mobile Money ».
 *
 * Seules les phrases restées celles de départ sont remplacées (espaces ordinaires ou insécables indifférents) : une
 * phrase déjà modifiée dans l'administration n'est pas touchée.
 */
final class Version20261210100000 extends AbstractMigration
{
    private const OLD_STEP = 'Depuis un autre téléphone : scannez le QR code, le clavier s’ouvre avec le code marchand ; ajoutez le montant exact (sans espace) puis « # » et lancez l’appel.';
    private const NEW_STEP = "Depuis un autre téléphone\u{00A0}: scannez le QR code, le code de paiement s’affiche avec le montant\u{00A0}; il reste à lancer l’appel.";
    private const PAGE = 'paiement-mobile-money';
    private const OLD_SENTENCE = 'Vous pouvez aussi indiquer le numéro qui a payé et l’identifiant de la transaction.';
    private const NEW_SENTENCE = "Ajoutez si possible les 6 derniers chiffres du numéro de transaction, inscrit dans le SMS de confirmation\u{00A0}: la boutique retrouve votre paiement plus vite.";

    public function getDescription(): string
    {
        return 'Paiement : QR code avec le montant, 6 derniers chiffres du numéro de transaction (textes)';
    }

    public function up(Schema $schema): void
    {
        $json = $this->connection->fetchOne('SELECT value FROM app_settings WHERE name = ?', ['public']);
        $value = \is_string($json) ? json_decode($json, true) : null;
        if (\is_array($value) && \is_array($value['payment']['operators'] ?? null)) {
            $changed = 0;
            foreach ($value['payment']['operators'] as $i => $operator) {
                foreach (\is_array($operator['steps'] ?? null) ? $operator['steps'] : [] as $j => $step) {
                    if (\is_string($step) && preg_match(self::pattern(self::OLD_STEP, true), $step) === 1) {
                        $value['payment']['operators'][$i]['steps'][$j] = self::NEW_STEP;
                        ++$changed;
                    }
                }
            }
            if ($changed > 0) {
                $this->addSql('UPDATE app_settings SET value = ?, updated_at = NOW() WHERE name = ?', [json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR), 'public']);
            } else {
                $this->write('Réglages : étape « Depuis un autre téléphone » déjà modifiée, laissée telle quelle.');
            }
        }

        $body = $this->connection->fetchOne('SELECT body FROM content_pages WHERE slug = ?', [self::PAGE]);
        if (\is_string($body)) {
            $updated = preg_replace_callback(self::pattern(self::OLD_SENTENCE), fn () => self::NEW_SENTENCE, $body, 1, $count);
            if ($count === 1) {
                $this->addSql('UPDATE content_pages SET body = ?, updated_at = NOW() WHERE slug = ?', [$updated, self::PAGE]);
            } else {
                $this->write(sprintf('Page « %s » : phrase déjà modifiée, laissée telle quelle.', self::PAGE));
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Les anciens textes ne sont pas remis : ils se modifient dans l'administration.
    }

    private static function pattern(string $text, bool $whole = false): string
    {
        $words = array_map(fn (string $word) => preg_quote($word, '/'), explode(' ', $text));
        $inner = implode('[ \x{00A0}\x{202F}]+', $words);

        return $whole ? '/^\s*' . $inner . '\s*$/u' : '/' . $inner . '/u';
    }
}
