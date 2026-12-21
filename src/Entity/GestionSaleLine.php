<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Ligne d'une vente de la caisse : article tapé par la caissière (hors catalogue), quantité, prix unitaire.
 * `labelKey` (minuscules, sans accents ni espaces doubles) regroupe « Chemise lin » et « chemise  lin » dans les
 * suggestions et les rapports.
 */
#[ORM\Entity]
#[ORM\Table(name: 'gestion_sale_lines')]
#[ORM\Index(name: 'idx_gestion_line_label', columns: ['label_key'])]
class GestionSaleLine
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: GestionSale::class, inversedBy: 'lines')]
    #[ORM\JoinColumn(name: 'sale_id', nullable: false, onDelete: 'CASCADE')]
    private GestionSale $sale;

    #[ORM\Column(type: 'smallint')]
    private int $position;

    #[ORM\Column(type: 'string', length: 120)]
    private string $label;

    #[ORM\Column(type: 'string', length: 120)]
    private string $labelKey;

    #[ORM\Column(type: 'integer')]
    private int $quantity;

    #[ORM\Column(type: 'integer')]
    private int $unitPrice;

    #[ORM\Column(type: 'integer')]
    private int $lineTotal;

    public function __construct(GestionSale $sale, int $position, string $label, string $labelKey, int $quantity, int $unitPrice)
    {
        $this->sale = $sale;
        $this->position = $position;
        $this->label = $label;
        $this->labelKey = $labelKey;
        $this->quantity = $quantity;
        $this->unitPrice = $unitPrice;
        $this->lineTotal = $quantity * $unitPrice;
    }

    public function getId(): ?int { return $this->id; }
    public function getSale(): GestionSale { return $this->sale; }
    public function getPosition(): int { return $this->position; }
    public function getLabel(): string { return $this->label; }
    public function getLabelKey(): string { return $this->labelKey; }
    public function getQuantity(): int { return $this->quantity; }
    public function getUnitPrice(): int { return $this->unitPrice; }
    public function getLineTotal(): int { return $this->lineTotal; }
}
