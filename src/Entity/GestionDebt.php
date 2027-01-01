<?php

namespace App\Entity;

use App\Repository\GestionDebtRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Marchandise prise chez un fournisseur, ou donnée à une boutique partenaire (application Gestion, 21/12/2026) : un
 * montant dû, payable en une ou plusieurs échéances. Jamais effacée : une erreur s'annule, avec son motif.
 * Espace en ligne (01/01/2027) : le fournisseur ou le partenaire confirme le montant et les échéances (GestionConfirmable).
 */
#[ORM\Entity(repositoryClass: GestionDebtRepository::class)]
#[ORM\Table(name: 'gestion_debts')]
#[ORM\Index(name: 'idx_gestion_debt_contact', columns: ['contact_id', 'taken_on'])]
class GestionDebt
{
    use GestionConfirmable;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: GestionContact::class)]
    #[ORM\JoinColumn(name: 'contact_id', nullable: false, onDelete: 'CASCADE')]
    private GestionContact $contact;

    #[ORM\Column(type: 'string', length: 160)]
    private string $label;

    #[ORM\Column(type: 'integer')]
    private int $amount;

    /** Jour où la marchandise a été prise ou donnée. */
    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $takenOn;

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

    /** @var Collection<int, GestionInstallment> */
    #[ORM\OneToMany(mappedBy: 'debt', targetEntity: GestionInstallment::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['dueOn' => 'ASC', 'position' => 'ASC'])]
    private Collection $installments;

    public function __construct(GestionContact $contact, string $label, int $amount, \DateTimeImmutable $takenOn, \DateTimeImmutable $createdAt, string $createdByName)
    {
        $this->contact = $contact;
        $this->label = $label;
        $this->amount = $amount;
        $this->takenOn = $takenOn;
        $this->createdAt = $createdAt;
        $this->createdByName = $createdByName;
        $this->installments = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getContact(): GestionContact { return $this->contact; }
    public function getLabel(): string { return $this->label; }
    public function getAmount(): int { return $this->amount; }
    public function getTakenOn(): \DateTimeImmutable { return $this->takenOn; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getCreatedByName(): string { return $this->createdByName; }

    /** @return list<GestionInstallment> */
    public function getInstallments(): array
    {
        $list = $this->installments->toArray();
        usort($list, static fn (GestionInstallment $a, GestionInstallment $b) => [$a->getDueOn(), $a->getPosition()] <=> [$b->getDueOn(), $b->getPosition()]);

        return $list;
    }

    public function addInstallment(GestionInstallment $installment): void { $this->installments->add($installment); }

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
