<?php

namespace App\Entity;

use App\Repository\CoinMovementRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Mouvement du portefeuille de MALOWS d'un client (App\Wallet\CoinWallet) : bonus de bienvenue, MALOWS utilisés pour
 * une réservation ou rendus (réservation expirée ou annulée), gains (achat terminé, parrainage, partage du lien).
 * Jamais modifié ni supprimé. `rewardKey` (unique) empêche de verser deux fois le même gain.
 */
#[ORM\Entity(repositoryClass: CoinMovementRepository::class)]
#[ORM\Table(name: 'coin_movements')]
#[ORM\Index(name: 'idx_coin_movements_user', columns: ['user_id', 'created_at'])]
#[ORM\Index(name: 'idx_coin_movements_reservation', columns: ['reservation_id'])]
#[ORM\Index(name: 'idx_coin_movements_referee', columns: ['referee_id'])]
#[ORM\UniqueConstraint(name: 'uniq_coin_movements_reward', columns: ['reward_key'])]
class CoinMovement
{
    public const REASON_WELCOME = 'welcome';
    public const REASON_SPENT = 'spent';
    public const REASON_REFUND = 'refund';
    /** Pourcentage d'un achat retiré ou livré. */
    public const REASON_PURCHASE = 'purchase';
    /** Filleul inscrit avec le lien du client. */
    public const REASON_REFERRAL_SIGNUP = 'referral_signup';
    /** Premier achat du filleul retiré ou livré. */
    public const REASON_REFERRAL_PURCHASE = 'referral_buy';
    /** Lien partagé (au plus une fois tous les 7 jours). */
    public const REASON_SHARE = 'share';
    /**
     * Acompte perdu (reste non payé à temps, ou réservation annulée par le client après l'acompte) : rendu en MALOWS,
     * jamais remboursé (02/12/2026). Pas un gain : c'est l'argent du client.
     */
    public const REASON_DEPOSIT = 'deposit';

    /** Raisons qui sont des gains (les MALOWS rendus ne sont pas un gain : ils annulent une dépense). */
    public const EARNINGS = [self::REASON_WELCOME, self::REASON_PURCHASE, self::REASON_REFERRAL_SIGNUP, self::REASON_REFERRAL_PURCHASE, self::REASON_SHARE];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: Reservation::class)]
    #[ORM\JoinColumn(name: 'reservation_id', nullable: true, onDelete: 'SET NULL')]
    private ?Reservation $reservation;

    /** Filleul à l'origine d'un gain de parrainage. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'referee_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $referee = null;

    /** MALOWS ajoutés (positif) ou retirés (négatif). */
    #[ORM\Column(type: 'integer')]
    private int $amount;

    #[ORM\Column(type: 'integer')]
    private int $balanceAfter;

    #[ORM\Column(type: 'string', length: 16)]
    private string $reason;

    /** Gain versé une seule fois (ex. « purchase:12 », « referral_buy:7 ») ; null pour les autres mouvements. */
    #[ORM\Column(name: 'reward_key', type: 'string', length: 40, nullable: true)]
    private ?string $rewardKey = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $user, int $amount, int $balanceAfter, string $reason, \DateTimeImmutable $createdAt, ?Reservation $reservation = null)
    {
        $this->user = $user;
        $this->amount = $amount;
        $this->balanceAfter = $balanceAfter;
        $this->reason = $reason;
        $this->createdAt = $createdAt;
        $this->reservation = $reservation;
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getReservation(): ?Reservation { return $this->reservation; }
    public function getReferee(): ?User { return $this->referee; }
    public function setReferee(?User $v): static { $this->referee = $v; return $this; }
    public function getAmount(): int { return $this->amount; }
    public function getBalanceAfter(): int { return $this->balanceAfter; }
    public function getReason(): string { return $this->reason; }
    public function getRewardKey(): ?string { return $this->rewardKey; }
    public function setRewardKey(?string $v): static { $this->rewardKey = $v; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
