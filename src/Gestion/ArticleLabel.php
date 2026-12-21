<?php

namespace App\Gestion;

/**
 * Clé d'un nom d'article tapé à la caisse : minuscules, sans accents, espaces simples. « Chemise Lin  Blanche » et
 * « chemise lin blanche » sont le même article dans les suggestions et les rapports.
 */
final class ArticleLabel
{
    private const ACCENTS = [
        'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a',
        'ç' => 'c',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ì' => 'i',
        'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ò' => 'o', 'õ' => 'o',
        'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
        'ÿ' => 'y', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae',
        '’' => "'", '‘' => "'", 'ɛ' => 'e', 'ɔ' => 'o', 'ŋ' => 'n',
    ];

    public static function key(string $label): string
    {
        $key = strtr(mb_strtolower($label), self::ACCENTS);
        $key = (string) preg_replace('/\s+/u', ' ', $key);

        return mb_substr(trim($key), 0, 120);
    }
}
