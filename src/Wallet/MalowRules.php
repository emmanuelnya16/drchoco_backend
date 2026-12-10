<?php

namespace App\Wallet;

/**
 * Règles des MALOWS, la monnaie du portefeuille client (29/11/2026, décision du propriétaire) :
 *  - 1 MALOW = 1 FCFA de réduction sur les articles depuis le 10/12/2026 (2 FCFA avant). Valeur fixe : la changer
 *    demande une migration des soldes (Version20261210180000), sinon les clients gagnent ou perdent de l'argent ;
 *  - bonus de bienvenue à la création du compte ;
 *  - pourcentage du prix des articles payé, rendu en MALOWS quand la réservation est retirée ou livrée ;
 *  - parrainage : bonus au parrain quand son filleul s'inscrit avec son lien, puis quand le premier achat du filleul
 *    est retiré ou livré ;
 *  - partage du lien : bonus au plus une fois tous les 7 jours.
 * Les montants sont réglables par le super admin (réglages publics, clé `coins` : nom technique conservé pour l'API).
 */
final class MalowRules
{
    public const VALUE_FCFA = 1;
    public const SHARE_EVERY_DAYS = 7;

    /** Valeurs de départ, et bornes acceptées dans l'administration. */
    public const DEFAULTS = [
        'welcomeBonus'          => 1000,
        'purchasePercent'       => 2,
        'referralSignupBonus'   => 50,
        'referralPurchaseBonus' => 250,
        'shareBonus'            => 50,
    ];

    public const LIMITS = [
        'welcomeBonus'          => [0, 100000],
        'purchasePercent'       => [0, 50],
        'referralSignupBonus'   => [0, 100000],
        'referralPurchaseBonus' => [0, 100000],
        'shareBonus'            => [0, 100000],
    ];

    private function __construct(
        public readonly int $welcomeBonus,
        public readonly int $purchasePercent,
        public readonly int $referralSignupBonus,
        public readonly int $referralPurchaseBonus,
        public readonly int $shareBonus,
    ) {}

    /** Règles enregistrées (réglages publics, clé `coins`) ; valeur absente ou invalide : valeur de départ. */
    public static function fromSettings(mixed $stored): self
    {
        $stored = \is_array($stored) ? $stored : [];
        $value = static function (string $key) use ($stored): int {
            [$min, $max] = self::LIMITS[$key];
            $v = $stored[$key] ?? null;

            return \is_int($v) && $v >= $min && $v <= $max ? $v : self::DEFAULTS[$key];
        };

        return new self(
            $value('welcomeBonus'),
            $value('purchasePercent'),
            $value('referralSignupBonus'),
            $value('referralPurchaseBonus'),
            $value('shareBonus'),
        );
    }

    /** MALOWS gagnés pour des articles payés de ce montant (FCFA), arrondi à l'inférieur. */
    public function purchaseReward(int $articlesPaidFcfa): int
    {
        return intdiv(max(0, $articlesPaidFcfa) * $this->purchasePercent, 100 * self::VALUE_FCFA);
    }

    /** @return array<string, int> forme publique (GET /settings/public, clé `coins`) */
    public function toArray(): array
    {
        return [
            'valueFcfa'             => self::VALUE_FCFA,
            'welcomeBonus'          => $this->welcomeBonus,
            'purchasePercent'       => $this->purchasePercent,
            'referralSignupBonus'   => $this->referralSignupBonus,
            'referralPurchaseBonus' => $this->referralPurchaseBonus,
            'shareBonus'            => $this->shareBonus,
            'shareEveryDays'        => self::SHARE_EVERY_DAYS,
        ];
    }
}
