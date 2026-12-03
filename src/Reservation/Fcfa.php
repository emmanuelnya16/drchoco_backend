<?php

namespace App\Reservation;

/** Montant lisible : « 44 500 FCFA » (espaces fines insécables, comme les notifications). */
final class Fcfa
{
    private const NNBSP = "\u{202F}";

    public static function format(int $amount): string
    {
        return number_format($amount, 0, ',', self::NNBSP) . self::NNBSP . 'FCFA';
    }

    /** « 4 450 » : nombre seul (MALOWS). */
    public static function number(int $value): string
    {
        return number_format($value, 0, ',', self::NNBSP);
    }
}
