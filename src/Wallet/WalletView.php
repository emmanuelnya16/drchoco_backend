<?php

namespace App\Wallet;

use App\Api\ApiDate;
use App\Entity\CoinMovement;
use App\Entity\User;
use App\Repository\CoinMovementRepository;
use App\Settings\PublicSettingsProvider;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Portefeuille de MALOWS du client (GET /api/me/wallet) : solde et sa valeur, totaux gagnés et dépensés, code de
 * parrainage, filleuls, prochain bonus de partage, règles et derniers mouvements.
 */
final class WalletView
{
    public const MOVEMENTS_LIMIT = 50;

    public function __construct(
        private readonly CoinMovementRepository $movements,
        private readonly ReferralCodes $referralCodes,
        private readonly CoinWallet $wallet,
        private readonly PublicSettingsProvider $settings,
        private readonly EntityManagerInterface $em,
    ) {}

    /** @return array<string, mixed> */
    public function show(User $user, \DateTimeImmutable $now): array
    {
        $code = $this->referralCodes->ensure($user);
        $rules = $this->settings->malowRules();
        $connection = $this->em->getConnection();

        $totals = $connection->fetchAssociative(
            'SELECT
                COALESCE(SUM(CASE WHEN reason IN (?) THEN amount ELSE 0 END), 0) AS earned,
                COALESCE(SUM(CASE WHEN reason IN (?, ?) THEN amount ELSE 0 END), 0) AS net_spent
             FROM coin_movements WHERE user_id = ?',
            [CoinMovement::EARNINGS, CoinMovement::REASON_SPENT, CoinMovement::REASON_REFUND, $user->getId()],
            [\Doctrine\DBAL\ArrayParameterType::STRING],
        ) ?: ['earned' => 0, 'net_spent' => 0];
        $signedUp = (int) $connection->fetchOne('SELECT COUNT(*) FROM users WHERE referred_by_id = ?', [$user->getId()]);
        $purchased = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM coin_movements WHERE user_id = ? AND reason = ?',
            [$user->getId(), CoinMovement::REASON_REFERRAL_PURCHASE],
        );
        $nextShareAt = $rules->shareBonus > 0 ? $this->wallet->nextShareAt($user) : null;

        return [
            'balance'      => $user->getCoins(),
            'valueFcfa'    => $user->getCoins() * MalowRules::VALUE_FCFA,
            'earned'       => (int) $totals['earned'],
            'spent'        => max(0, -(int) $totals['net_spent']),
            'referralCode' => $code,
            'referrals'    => ['signedUp' => $signedUp, 'purchased' => $purchased],
            'share'        => [
                'bonus'       => $rules->shareBonus,
                'everyDays'   => MalowRules::SHARE_EVERY_DAYS,
                // null : un partage rapporte des MALOWS dès maintenant (ou pas de bonus de partage si bonus = 0)
                'availableAt' => $nextShareAt !== null && $nextShareAt > $now ? ApiDate::format($nextShareAt) : null,
            ],
            'rules'        => $rules->toArray(),
            'movements'    => array_map($this->movement(...), $this->movements->latestFor($user, self::MOVEMENTS_LIMIT)),
        ];
    }

    /** @return array<string, mixed> champs inconnus omis */
    private function movement(CoinMovement $m): array
    {
        $data = [
            'id'           => $m->getId(),
            'reason'       => $m->getReason(),
            'amount'       => $m->getAmount(),
            'balanceAfter' => $m->getBalanceAfter(),
            'createdAt'    => ApiDate::format($m->getCreatedAt()),
        ];
        if ($m->getReservation() !== null) {
            $data['reservationRef'] = $m->getReservation()->getRef();
        }
        $refereeName = $m->getReferee()?->getFirstName();
        if ($refereeName !== null && $refereeName !== '') {
            // Prénom seulement : le parrain sait qui il a invité, sans voir son numéro
            $data['refereeName'] = $refereeName;
        }

        return $data;
    }
}
