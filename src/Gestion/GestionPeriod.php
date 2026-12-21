<?php

namespace App\Gestion;

use App\Api\ApiException;

/**
 * Périodes civiles de l'application Gestion, à l'heure du Cameroun : jour, semaine (lundi → dimanche), mois, trimestre
 * (janvier-mars, avril-juin…), année. Chaque période est [début, fin[ en UTC.
 */
final class GestionPeriod
{
    public const TIMEZONE = 'Africa/Douala';
    public const KINDS = ['day', 'week', 'month', 'quarter', 'year'];

    private function __construct(
        public readonly string $kind,
        public readonly \DateTimeImmutable $from,
        public readonly \DateTimeImmutable $to,
        /** Premier jour de la période, AAAA-MM-JJ (heure du Cameroun). */
        public readonly string $startDate,
    ) {}

    /** Date AAAA-MM-JJ à l'heure du Cameroun ; vide : aujourd'hui. Date invalide : 422. */
    public static function localDate(?string $raw, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $zone = new \DateTimeZone(self::TIMEZONE);
        if ($raw === null || $raw === '') {
            return $now->setTimezone($zone)->setTime(0, 0);
        }
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $raw) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $zone) : false;
        if ($date === false || $date->format('Y-m-d') !== $raw) {
            throw ApiException::validation(['date' => 'Date invalide (AAAA-MM-JJ).'], 'Date invalide (AAAA-MM-JJ).');
        }

        return $date;
    }

    public static function of(string $kind, \DateTimeImmutable $localDate): self
    {
        $day = $localDate->setTimezone(new \DateTimeZone(self::TIMEZONE))->setTime(0, 0);
        [$start, $end] = match ($kind) {
            'day'     => [$day, $day->modify('+1 day')],
            'week'    => [$w = $day->modify('-' . ((int) $day->format('N') - 1) . ' days'), $w->modify('+7 days')],
            'month'   => [$m = $day->modify('first day of this month'), $m->modify('+1 month')],
            'quarter' => [$q = $day->setDate((int) $day->format('Y'), intdiv((int) $day->format('n') - 1, 3) * 3 + 1, 1), $q->modify('+3 months')],
            'year'    => [$y = $day->setDate((int) $day->format('Y'), 1, 1), $y->modify('+1 year')],
            default   => throw ApiException::validation(['period' => 'Période invalide : jour, semaine, mois, trimestre ou année.'], 'Période invalide.'),
        };
        $utc = new \DateTimeZone('UTC');

        return new self($kind, $start->setTimezone($utc), $end->setTimezone($utc), $start->format('Y-m-d'));
    }

    /** Période précédente de même type (comparaison dans les rapports). */
    public function previous(): self
    {
        $start = $this->from->setTimezone(new \DateTimeZone(self::TIMEZONE));

        return self::of($this->kind, $start->modify('-1 day'));
    }

    /** Dernier jour de la période, AAAA-MM-JJ. */
    public function endDate(): string
    {
        return $this->to->setTimezone(new \DateTimeZone(self::TIMEZONE))->modify('-1 day')->format('Y-m-d');
    }
}
