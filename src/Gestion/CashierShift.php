<?php

namespace App\Gestion;

/**
 * Journée d'une caissière (application Gestion, 21/12/2026).
 *
 * Demande du propriétaire : elle ne doit pas se reconnecter « pour rien », une connexion par jour au plus, quand elle
 * arrive le matin. Une durée fixe de 24 h la couperait en pleine journée dès qu'elle arrive plus tôt que la veille
 * (connectée à 8 h 10 lundi, arrivée à 7 h 50 mardi : coupée à 8 h 10). Sa session finit donc à 4 h du matin (heure du
 * Cameroun) : elle se connecte une fois en arrivant et n'est jamais coupée pendant la journée. Une connexion faite
 * moins de 2 h avant 4 h (en pleine nuit) dure jusqu'au 4 h du lendemain.
 */
final class CashierShift
{
    public const TIMEZONE = 'Africa/Douala';
    public const ENDS_AT_HOUR = 4;
    private const MIN_HOURS = 2;

    public static function sessionEnd(\DateTimeImmutable $now): \DateTimeImmutable
    {
        $local = $now->setTimezone(new \DateTimeZone(self::TIMEZONE));
        $end = $local->setTime(self::ENDS_AT_HOUR, 0);
        while ($end <= $local->modify(sprintf('+%d hours', self::MIN_HOURS))) {
            $end = $end->modify('+1 day');
        }

        return $end->setTimezone(new \DateTimeZone('UTC'));
    }
}
