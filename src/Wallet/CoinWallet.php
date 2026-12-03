<?php

namespace App\Wallet;

use App\Entity\CoinMovement;
use App\Entity\Reservation;
use App\Entity\User;
use App\Settings\PublicSettingsProvider;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Portefeuille de MALOWS du client (27/11/2026, MALOWS depuis le 29/11/2026 ; règles : App\Wallet\MalowRules) :
 *  - bonus de bienvenue à la création du compte (une seule fois : le compte est créé une seule fois par numéro) ;
 *  - 1 MALOW = 2 FCFA de réduction sur les articles d'une réservation, au choix du client (jamais sur les frais de
 *    livraison) ; autant de MALOWS que le prix des articles le permet ; rendus si la réservation expire ou est annulée ;
 *  - acompte perdu (reste non payé à temps, annulation par le client après l'acompte) : rendu en MALOWS ;
 *  - gains : pourcentage d'un achat retiré ou livré, parrainage (inscription puis premier achat du filleul), partage du
 *    lien au plus une fois tous les 7 jours.
 * Le solde est dans users.coins, chaque mouvement dans coin_movements. Toujours appelé dans la transaction de
 * l'appelant ; la ligne du client crédité ou débité est relue sous verrou (pas de double dépense ni de solde écrasé).
 */
final class CoinWallet
{
    public const COIN_VALUE_FCFA = MalowRules::VALUE_FCFA;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PublicSettingsProvider $settings,
    ) {}

    /**
     * MALOWS utilisables pour des articles de ce montant, et la réduction correspondante.
     *
     * @return array{coins: int, discount: int}
     */
    public static function discountFor(int $articlesAmount, int $balance): array
    {
        $coins = max(0, min($balance, intdiv(max(0, $articlesAmount), self::COIN_VALUE_FCFA)));

        return ['coins' => $coins, 'discount' => $coins * self::COIN_VALUE_FCFA];
    }

    /** Bonus de bienvenue d'un compte qui vient d'être créé (pas encore enregistré). @return int MALOWS offerts */
    public function grantWelcome(User $user, \DateTimeImmutable $now): int
    {
        $bonus = $this->settings->malowRules()->welcomeBonus;
        if ($bonus <= 0) {
            return 0;
        }
        $user->setCoins($user->getCoins() + $bonus);
        $this->em->persist(new CoinMovement($user, $bonus, $user->getCoins(), CoinMovement::REASON_WELCOME, $now));

        return $bonus;
    }

    /**
     * MALOWS retirés pour une réservation. `$lockedBalance` : solde relu sous le verrou de la ligne du client.
     */
    public function spend(User $user, Reservation $reservation, int $lockedBalance, \DateTimeImmutable $now): void
    {
        $coins = $reservation->getCoinsUsed();
        if ($coins <= 0) {
            return;
        }
        $user->setCoins($lockedBalance - $coins);
        $this->em->persist(new CoinMovement($user, -$coins, $user->getCoins(), CoinMovement::REASON_SPENT, $now, $reservation));
    }

    /** MALOWS rendus au client d'une réservation expirée ou annulée (une seule fois). */
    public function refund(Reservation $reservation, \DateTimeImmutable $now): void
    {
        $coins = $reservation->getCoinsUsed();
        if ($coins <= 0 || $reservation->getCoinsRefundedAt() !== null) {
            return;
        }
        $reservation->setCoinsRefundedAt($now);
        $this->credit($reservation->getUser(), $coins, CoinMovement::REASON_REFUND, $now, $reservation);
    }

    /**
     * Acompte perdu (02/12/2026) : reste non payé à temps, ou réservation annulée par le client après l'acompte. Pas de
     * remboursement : l'acompte validé est rendu en MALOWS (1 MALOW = 2 FCFA, même valeur), une seule fois, même à un
     * client bloqué (c'est son argent). Dans la transaction de l'appelant, sous le verrou de la réservation.
     *
     * @return int MALOWS donnés (0 : pas d'acompte à convertir, ou déjà converti)
     */
    public function convertDeposit(Reservation $reservation, \DateTimeImmutable $now): int
    {
        $deposit = $reservation->forfeitableDeposit(); // 0 : pas d'acompte, ou déjà converti
        if ($deposit <= 0) {
            return 0;
        }
        $coins = intdiv($deposit, self::COIN_VALUE_FCFA);
        $reservation->setDepositCredit($coins);
        if ($coins > 0) {
            $this->credit($reservation->getUser(), $coins, CoinMovement::REASON_DEPOSIT, $now, $reservation, rewardKey: 'deposit:' . $reservation->getId());
        }

        return $coins;
    }

    /**
     * Réservation retirée ou livrée (dans la transaction qui change son statut) : pourcentage du prix des articles payé
     * pour le client, et bonus du parrain si c'est le premier achat terminé de son filleul. Chaque gain une seule fois.
     */
    public function rewardCompletedReservation(Reservation $reservation, \DateTimeImmutable $now): void
    {
        $rules = $this->settings->malowRules();
        $client = $reservation->getUser();

        $earned = $rules->purchaseReward($reservation->getSubtotal() - $reservation->getCoinsDiscount());
        if ($earned > 0) {
            $this->credit($client, $earned, CoinMovement::REASON_PURCHASE, $now, $reservation, rewardKey: 'purchase:' . $reservation->getId());
        }

        $referrer = $client->getReferredBy();
        if ($referrer !== null && !$referrer->isBlocked() && $rules->referralPurchaseBonus > 0) {
            $this->credit($referrer, $rules->referralPurchaseBonus, CoinMovement::REASON_REFERRAL_PURCHASE, $now, $reservation, $client, 'referral_buy:' . $client->getId());
        }
    }

    /** Filleul qui vient de créer son compte avec le lien de `$referrer` (compte déjà enregistré). */
    public function rewardReferralSignup(User $referrer, User $referee, \DateTimeImmutable $now): void
    {
        $bonus = $this->settings->malowRules()->referralSignupBonus;
        if ($bonus > 0 && !$referrer->isBlocked()) {
            $this->credit($referrer, $bonus, CoinMovement::REASON_REFERRAL_SIGNUP, $now, null, $referee, 'referral_signup:' . $referee->getId());
        }
    }

    /**
     * Lien partagé : bonus si le dernier date d'au moins 7 jours (dans la transaction de l'appelant).
     *
     * @return array{credited: int, nextShareAt: ?\DateTimeImmutable} nextShareAt : prochain bonus possible (null : pas de bonus de partage)
     */
    public function rewardShare(User $user, \DateTimeImmutable $now): array
    {
        $bonus = $this->settings->malowRules()->shareBonus;
        if ($bonus <= 0) {
            return ['credited' => 0, 'nextShareAt' => null];
        }
        $this->lockedBalance($user); // un seul partage compté à la fois pour ce client
        $next = $this->nextShareAt($user);
        if ($next !== null && $next > $now) {
            return ['credited' => 0, 'nextShareAt' => $next];
        }
        $this->credit($user, $bonus, CoinMovement::REASON_SHARE, $now);

        return ['credited' => $bonus, 'nextShareAt' => $now->modify(sprintf('+%d days', MalowRules::SHARE_EVERY_DAYS))];
    }

    /** Date à partir de laquelle un partage rapporte de nouveau des MALOWS (null : dès maintenant). */
    public function nextShareAt(User $user): ?\DateTimeImmutable
    {
        // Lecture verrouillante : à jour même au milieu d'une transaction déjà commencée
        $last = $this->em->getConnection()->fetchOne(
            'SELECT MAX(created_at) FROM coin_movements WHERE user_id = ? AND reason = ? FOR UPDATE',
            [$user->getId(), CoinMovement::REASON_SHARE],
        );

        return \is_string($last) ? (new \DateTimeImmutable($last))->modify(sprintf('+%d days', MalowRules::SHARE_EVERY_DAYS)) : null;
    }

    /**
     * Ajoute des MALOWS au solde relu sous verrou. Un gain à clé n'est versé qu'une fois : rien si la clé existe déjà.
     * Enregistré aussitôt : un second mouvement dans la même transaction repart du bon solde.
     *
     * @return int MALOWS ajoutés
     */
    private function credit(User $user, int $amount, string $reason, \DateTimeImmutable $now, ?Reservation $reservation = null, ?User $referee = null, ?string $rewardKey = null): int
    {
        $balance = $this->lockedBalance($user);
        if ($rewardKey !== null) {
            $exists = $this->em->getConnection()->fetchOne('SELECT 1 FROM coin_movements WHERE reward_key = ? FOR UPDATE', [$rewardKey]);
            if ($exists !== false) {
                return 0;
            }
        }
        $user->setCoins($balance + $amount);
        $movement = (new CoinMovement($user, $amount, $user->getCoins(), $reason, $now, $reservation))
            ->setReferee($referee)
            ->setRewardKey($rewardKey);
        $this->em->persist($movement);
        $this->em->flush();

        return $amount;
    }

    private function lockedBalance(User $user): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT coins FROM users WHERE id = ? FOR UPDATE', [$user->getId()]);
    }
}
