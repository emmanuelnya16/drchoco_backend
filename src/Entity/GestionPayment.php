<?php

namespace App\Entity;

use App\Repository\GestionPaymentRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Versement fait à un fournisseur, ou reçu d'une boutique partenaire (application Gestion, 21/12/2026). Il couvre les
 * marchandises de la fiche de la plus ancienne à la plus récente. Jamais effacé : une erreur s'annule, avec son motif.
 */
#[ORM\Entity(repositoryClass: GestionPaymentRepository::class)]
#[ORM\Table(name: 'gestion_payments')]
#[ORM\Index(name: 'idx_gestion_payment_contact', columns: ['contact_id', 'paid_on'])]
#[ORM\Index(name: 'idx_gestion_payment_paid', columns: ['paid_on'])]
class GestionPayment
{
    public const METHOD_CASH = 'cash';
    public const METHOD_ORANGE = 'orange';
    public const METHOD_MTN = 'mtn';
    public const METHOD_BANK = 'bank';
    public const METHOD_OTHER = 'other';
    public const METHODS = [self::METHOD_CASH, self::METHOD_ORANGE, self::METHOD_MTN, self::METHOD_BANK, self::METHOD_OTHER];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: GestionContact::class)]
    #[ORM\JoinColumn(name: 'contact_id', nullable: false, onDelete: 'CASCADE')]
    private GestionContact $contact;

    #[ORM\Column(type: 'integer')]
    private int $amount;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $paidOn;

    #[ORM\Column(type: 'string', length: 10)]
    private string $method;

    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'string', length: 120)]
    private string $createdByName;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(type: 'string', length: 120, nullable: true)]
    private ?string $cancelledByName = null;

    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    private ?string $cancelReason = null;

    public function __construct(GestionContact $contact, int $amount, \DateTimeImmutable $paidOn, string $method, ?string $note, \DateTimeImmutable $createdAt, string $createdByName)
    {
        $this->contact = $contact;
        $this->amount = $amount;
        $this->paidOn = $paidOn;
        $this->method = $method;
        $this->note = $note;
        $this->createdAt = $createdAt;
        $this->createdByName = $createdByName;
    }

    public function getId(): ?int { return $this->id; }
    public function getContact(): GestionContact { return $this->contact; }
    public function getAmount(): int { return $this->amount; }
    public function getPaidOn(): \DateTimeImmutable { return $this->paidOn; }
    public function getMethod(): string { return $this->method; }
    public function getNote(): ?string { return $this->note; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getCreatedByName(): string { return $this->createdByName; }
    public function isCancelled(): bool { return $this->cancelledAt !== null; }
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    public function getCancelledByName(): ?string { return $this->cancelledByName; }
    public function getCancelReason(): ?string { return $this->cancelReason; }

    public function cancel(string $byName, string $reason, \DateTimeImmutable $at): void
    {
        $this->cancelledAt = $at;
        $this->cancelledByName = $byName;
        $this->cancelReason = $reason;
    }
}
