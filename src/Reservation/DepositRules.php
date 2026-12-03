<?php

namespace App\Reservation;

/**
 * Acomptes (02/12/2026, décision de la boutique). Au moment de payer, le client choisit la part payée tout de suite
 * parmi des pourcentages fixes du total à payer (20, 50, 75 ou 100 % par défaut ; jamais de montant libre). Le premier
 * versement se paie dans le délai habituel (réglage `reservationHoldHours`, 24 h) ; une fois l'acompte validé, le reste
 * se paie en une seule fois, au plus tard `balanceDays` jours après la réservation. Reste non payé à temps, ou
 * annulation par le client après l'acompte : pas de remboursement, l'acompte est rendu en MALOWS.
 * Réglable par le super admin (réglages publics, clé `deposit`).
 */
final class DepositRules
{
    public const DEFAULT_CHOICES = [20, 50, 75, 100];
    public const DEFAULT_BALANCE_DAYS = 7;
    /** Montant d'un acompte arrondi à la centaine de FCFA supérieure. */
    public const ROUNDING = 100;
    /** Bornes acceptées dans l'administration : jamais moins de 20 % d'acompte (décision de la boutique). */
    public const MIN_PERCENT = 20;
    public const MAX_CHOICES = 6;
    public const BALANCE_DAYS_LIMITS = [1, 30];
    /** Acompte validé tard (preuve examinée près de la date limite) : au moins ce délai pour payer le reste. */
    public const MIN_BALANCE_HOURS = 24;

    /** @param non-empty-list<int> $choices pourcentages croissants, le dernier vaut 100 */
    private function __construct(
        public readonly array $choices,
        public readonly int $balanceDays,
    ) {}

    /** Règles enregistrées (réglages publics, clé `deposit`) ; valeur absente ou invalide : valeur de départ. */
    public static function fromSettings(mixed $stored): self
    {
        $stored = \is_array($stored) ? $stored : [];
        $choices = self::validChoices($stored['choices'] ?? null) ?? self::DEFAULT_CHOICES;
        $days = $stored['balanceDays'] ?? null;
        [$min, $max] = self::BALANCE_DAYS_LIMITS;

        return new self($choices, \is_int($days) && $days >= $min && $days <= $max ? $days : self::DEFAULT_BALANCE_DAYS);
    }

    /**
     * Pourcentages proposés, s'ils sont valables : entiers de MIN_PERCENT à 100, sans doublon, 100 compris (payer tout
     * reste toujours possible), MAX_CHOICES au plus. Rangés dans l'ordre croissant.
     *
     * @return non-empty-list<int>|null
     */
    public static function validChoices(mixed $raw): ?array
    {
        if (!\is_array($raw) || !array_is_list($raw) || $raw === [] || \count($raw) > self::MAX_CHOICES) {
            return null;
        }
        foreach ($raw as $percent) {
            if (!\is_int($percent) || $percent < self::MIN_PERCENT || $percent > 100) {
                return null;
            }
        }
        $choices = array_values(array_unique($raw));
        if (\count($choices) !== \count($raw) || !\in_array(100, $choices, true)) {
            return null;
        }
        sort($choices);

        return $choices;
    }

    /** Pourcentage minimum (le premier choix). */
    public function minPercent(): int
    {
        return $this->choices[0];
    }

    public function allows(int $percent): bool
    {
        return \in_array($percent, $this->choices, true);
    }

    /** Montant d'un versement de `$percent` % du total : arrondi à la centaine supérieure, jamais plus que le total. */
    public static function amountFor(int $total, int $percent): int
    {
        if ($percent >= 100 || $total <= 0) {
            return max(0, $total);
        }
        $raw = intdiv($total * $percent + 99, 100);
        $rounded = intdiv($raw + self::ROUNDING - 1, self::ROUNDING) * self::ROUNDING;

        return min($total, $rounded);
    }

    /** @return array{minPercent: int, choices: list<int>, balanceDays: int} forme publique (GET /settings/public) */
    public function toArray(): array
    {
        return ['minPercent' => $this->minPercent(), 'choices' => $this->choices, 'balanceDays' => $this->balanceDays];
    }
}
