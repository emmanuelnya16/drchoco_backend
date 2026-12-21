<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Échéance d'une marchandise (application Gestion, 21/12/2026) : un montant à payer (fournisseur) ou à recevoir
 * (partenaire) au plus tard tel jour. Les versements couvrent les échéances dans l'ordre des dates.
 */
#[ORM\Entity]
#[ORM\Table(name: 'gestion_installments')]
#[ORM\Index(name: 'idx_gestion_installment_due', columns: ['due_on'])]
class GestionInstallment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: GestionDebt::class, inversedBy: 'installments')]
    #[ORM\JoinColumn(name: 'debt_id', nullable: false, onDelete: 'CASCADE')]
    private GestionDebt $debt;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $dueOn;

    #[ORM\Column(type: 'integer')]
    private int $amount;

    #[ORM\Column(type: 'smallint')]
    private int $position;

    public function __construct(GestionDebt $debt, \DateTimeImmutable $dueOn, int $amount, int $position)
    {
        $this->debt = $debt;
        $this->dueOn = $dueOn;
        $this->amount = $amount;
        $this->position = $position;
    }

    public function getId(): ?int { return $this->id; }
    public function getDebt(): GestionDebt { return $this->debt; }
    public function getDueOn(): \DateTimeImmutable { return $this->dueOn; }
    public function getAmount(): int { return $this->amount; }
    public function getPosition(): int { return $this->position; }
}
