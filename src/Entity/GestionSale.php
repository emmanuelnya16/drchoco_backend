<?php

namespace App\Entity;

use App\Repository\GestionSaleRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Vente enregistrée à la caisse de la boutique (application Gestion, 21/12/2026).
 *
 * - Sans lien avec le catalogue en ligne ni son stock (décision du propriétaire) : chaque ligne porte le nom tapé par la
 *   caissière, la quantité et le prix.
 * - Identifiant choisi par l'appareil (UUID) : une vente enregistrée hors connexion puis renvoyée après une coupure
 *   n'est jamais comptée deux fois.
 * - `soldAt` : heure de la vente, corrigée de l'écart entre l'horloge de l'appareil et celle du serveur ; l'heure lue
 *   sur l'appareil reste dans `deviceSoldAt`.
 * - Jamais effacée : une erreur s'annule, avec son motif et son auteur.
 * - Numéro de vente (31/12/2026) : « V-000123 », donné par le serveur à l'arrivée (une vente faite hors connexion le
 *   reçoit à son envoi) ; caissière du jour (la personne qui tient la caisse sur le compte) ; téléphone du client,
 *   facultatif.
 */
#[ORM\Entity(repositoryClass: GestionSaleRepository::class)]
#[ORM\Table(name: 'gestion_sales')]
#[ORM\Index(name: 'idx_gestion_sale_city_sold', columns: ['shop_city', 'sold_at'])]
#[ORM\Index(name: 'idx_gestion_sale_cashier_sold', columns: ['cashier_id', 'sold_at'])]
#[ORM\Index(name: 'idx_gestion_sale_customer_phone', columns: ['customer_phone'])]
#[ORM\UniqueConstraint(name: 'uniq_gestion_sale_number', columns: ['number'])]
class GestionSale
{
    public const PAYMENT_CASH = 'cash';
    public const PAYMENT_ORANGE = 'orange';
    public const PAYMENT_MTN = 'mtn';
    public const PAYMENTS = [self::PAYMENT_CASH, self::PAYMENT_ORANGE, self::PAYMENT_MTN];
    public const OPERATOR_MAX_LENGTH = 60;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: Admin::class)]
    #[ORM\JoinColumn(name: 'cashier_id', nullable: true, onDelete: 'SET NULL')]
    private ?Admin $cashier = null;

    /** Nom de la caissière au moment de la vente (gardé si le compte change de nom). */
    #[ORM\Column(type: 'string', length: 120)]
    private string $cashierName;

    #[ORM\Column(type: 'string', length: 60)]
    private string $shopCity;

    /** Numéro de vente, donné à l'arrivée sur le serveur (« V-000123 »). */
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $number = null;

    /** Caissière du jour : la personne qui tient la caisse sur ce compte (vide pour les ventes d'avant le 31/12/2026). */
    #[ORM\Column(type: 'string', length: 60, nullable: true)]
    private ?string $operatorName = null;

    /** Téléphone du client (+237…), facultatif. */
    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    private ?string $customerPhone = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $soldAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $deviceSoldAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $receivedAt;

    /** Avance (+) ou retard (−) de l'horloge de l'appareil sur celle du serveur, en secondes, à l'envoi. */
    #[ORM\Column(type: 'integer')]
    private int $clockSkewSeconds = 0;

    #[ORM\Column(type: 'string', length: 10)]
    private string $paymentMethod;

    #[ORM\Column(type: 'integer')]
    private int $total = 0;

    #[ORM\Column(type: 'integer')]
    private int $itemsCount = 0;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\ManyToOne(targetEntity: Admin::class)]
    #[ORM\JoinColumn(name: 'cancelled_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?Admin $cancelledBy = null;

    #[ORM\Column(type: 'string', length: 120, nullable: true)]
    private ?string $cancelledByName = null;

    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    private ?string $cancelReason = null;

    /** @var Collection<int, GestionSaleLine> */
    #[ORM\OneToMany(targetEntity: GestionSaleLine::class, mappedBy: 'sale', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $lines;

    public function __construct(string $id, Admin $cashier, string $shopCity, \DateTimeImmutable $receivedAt)
    {
        $this->id = $id;
        $this->cashier = $cashier;
        $this->cashierName = $cashier->getName();
        $this->shopCity = $shopCity;
        $this->receivedAt = $receivedAt;
        $this->soldAt = $receivedAt;
        $this->deviceSoldAt = $receivedAt;
        $this->lines = new ArrayCollection();
    }

    public function getId(): string { return $this->id; }
    public function getCashier(): ?Admin { return $this->cashier; }
    public function getCashierName(): string { return $this->cashierName; }
    public function getShopCity(): string { return $this->shopCity; }

    public function getNumber(): ?int { return $this->number; }
    public function setNumber(int $v): static { $this->number = $v; return $this; }
    /** « V-000123 », ou null tant que le serveur n'a pas donné de numéro. */
    public function getNumberLabel(): ?string { return $this->number !== null ? self::numberLabel($this->number) : null; }
    public static function numberLabel(int $number): string { return sprintf('V-%06d', $number); }

    public function getOperatorName(): ?string { return $this->operatorName; }
    public function setOperatorName(?string $v): static { $this->operatorName = $v; return $this; }
    /** Qui a encaissé : la caissière du jour, sinon le nom du compte. */
    public function getSellerName(): string { return $this->operatorName ?? $this->cashierName; }

    public function getCustomerPhone(): ?string { return $this->customerPhone; }
    public function setCustomerPhone(?string $v): static { $this->customerPhone = $v; return $this; }

    public function getSoldAt(): \DateTimeImmutable { return $this->soldAt; }
    public function getDeviceSoldAt(): \DateTimeImmutable { return $this->deviceSoldAt; }
    public function getReceivedAt(): \DateTimeImmutable { return $this->receivedAt; }
    public function getClockSkewSeconds(): int { return $this->clockSkewSeconds; }

    public function setTiming(\DateTimeImmutable $soldAt, \DateTimeImmutable $deviceSoldAt, int $clockSkewSeconds): static
    {
        $this->soldAt = $soldAt;
        $this->deviceSoldAt = $deviceSoldAt;
        $this->clockSkewSeconds = $clockSkewSeconds;

        return $this;
    }

    public function getPaymentMethod(): string { return $this->paymentMethod; }
    public function setPaymentMethod(string $v): static { $this->paymentMethod = $v; return $this; }

    public function getTotal(): int { return $this->total; }
    public function getItemsCount(): int { return $this->itemsCount; }

    /** @return list<GestionSaleLine> */
    public function getLines(): array { return array_values($this->lines->toArray()); }

    public function addLine(GestionSaleLine $line): static
    {
        $this->lines->add($line);
        $this->total += $line->getLineTotal();
        $this->itemsCount += $line->getQuantity();

        return $this;
    }

    public function isCancelled(): bool { return $this->cancelledAt !== null; }
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    public function getCancelledByName(): ?string { return $this->cancelledByName; }
    public function getCancelledBy(): ?Admin { return $this->cancelledBy; }
    public function getCancelReason(): ?string { return $this->cancelReason; }

    public function cancel(Admin $by, ?string $reason, \DateTimeImmutable $at): static
    {
        $this->cancelledAt = $at;
        $this->cancelledBy = $by;
        $this->cancelledByName = $by->getName();
        $this->cancelReason = $reason;

        return $this;
    }
}
