<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nouveaux horaires de la boutique (02/12/2026) : lundi, mardi, jeudi, vendredi et samedi 7 h – 17 h 30, mercredi
 * 11 h 30 – 17 h 30, dimanche 7 h 30 – 16 h. Seuls les horaires restés ceux de départ (« Lun – Sam · 9 h 30 à
 * 19 h 30 ») sont remplacés, dans les réglages (boutique, point de retrait, boutique de chaque ville) et dans la page
 * d'aide « Livraison et retrait » : des horaires déjà changés dans l'administration ne sont pas touchés.
 */
final class Version20261202100000 extends AbstractMigration
{
    private const NEW_HOURS = 'Lun, mar, jeu, ven, sam : 7 h – 17 h 30 · Mer : 11 h 30 – 17 h 30 · Dim : 7 h 30 – 16 h';
    private const OLD_HOURS = '/^Lun[\s\x{00A0}\x{202F}]*–[\s\x{00A0}\x{202F}]*Sam[\s\x{00A0}\x{202F}]*·[\s\x{00A0}\x{202F}]*9[\s\x{00A0}\x{202F}]*h[\s\x{00A0}\x{202F}]*30[\s\x{00A0}\x{202F}]*(à|–|-)[\s\x{00A0}\x{202F}]*19[\s\x{00A0}\x{202F}]*h[\s\x{00A0}\x{202F}]*30$/u';
    private const NEW_SENTENCE = '- Horaires : lundi, mardi, jeudi, vendredi et samedi de 7 h à 17 h 30 ; mercredi de 11 h 30 à 17 h 30 ; dimanche de 7 h 30 à 16 h.';
    private const OLD_SENTENCE = '/- Horaires[\s\x{00A0}\x{202F}]*:[\s\x{00A0}\x{202F}]*du lundi au samedi,[\s\x{00A0}\x{202F}]*de 9[\s\x{00A0}\x{202F}]*h[\s\x{00A0}\x{202F}]*30 à 19[\s\x{00A0}\x{202F}]*h[\s\x{00A0}\x{202F}]*30\./u';

    public function getDescription(): string
    {
        return 'Horaires de la boutique : 7 h – 17 h 30 (mercredi 11 h 30, dimanche 7 h 30 – 16 h)';
    }

    public function up(Schema $schema): void
    {
        $row = $this->connection->fetchAssociative('SELECT value FROM app_settings WHERE name = ?', ['public']);
        if ($row !== false) {
            $value = json_decode((string) $row['value'], true);
            if (\is_array($value) && $this->replaceHours($value)) {
                $this->addSql('UPDATE app_settings SET value = ?, updated_at = NOW() WHERE name = ?', [json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR), 'public']);
            }
        }

        $page = $this->connection->fetchAssociative('SELECT body FROM content_pages WHERE slug = ?', ['livraison-retrait']);
        if ($page !== false) {
            $body = (string) preg_replace(self::OLD_SENTENCE, self::NEW_SENTENCE, (string) $page['body'], 1, $count);
            if ($count > 0) {
                $this->addSql('UPDATE content_pages SET body = ? WHERE slug = ?', [$body, 'livraison-retrait']);
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Les anciens horaires ne sont pas remis : ils se changent dans l'administration.
    }

    /** @param array<string, mixed> $value */
    private function replaceHours(array &$value): bool
    {
        $changed = false;
        $replace = function (mixed &$hours) use (&$changed): void {
            if (\is_string($hours) && preg_match(self::OLD_HOURS, trim($hours)) === 1) {
                $hours = self::NEW_HOURS;
                $changed = true;
            }
        };
        foreach (['shop', 'pickupAddress'] as $key) {
            if (\is_array($value[$key] ?? null) && \array_key_exists('openingHours', $value[$key])) {
                $replace($value[$key]['openingHours']);
            }
        }
        if (\is_array($value['shops'] ?? null)) {
            foreach ($value['shops'] as $i => $shop) {
                if (\is_array($shop) && \array_key_exists('openingHours', $shop)) {
                    $replace($value['shops'][$i]['openingHours']);
                }
            }
        }

        return $changed;
    }
}
