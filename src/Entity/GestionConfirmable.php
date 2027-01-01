<?php

namespace App\Entity;

use App\Gestion\Portal\Confirmation;
use Doctrine\ORM\Mapping as ORM;

/**
 * Confirmation par l'autre partie (espace fournisseurs et partenaires, 01/01/2027) : marchandise et versement.
 * Voir App\Gestion\Portal\Confirmation.
 */
trait GestionConfirmable
{
    #[ORM\Column(type: 'string', length: 12, nullable: true)]
    private ?string $confirmation = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $confirmationRequestedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $confirmationRemindedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $answeredAt = null;

    #[ORM\Column(type: 'string', length: 120, nullable: true)]
    private ?string $answeredByName = null;

    #[ORM\Column(type: 'string', length: 300, nullable: true)]
    private ?string $disputeNote = null;

    public function getConfirmation(): ?string { return $this->confirmation; }
    public function isAwaitingConfirmation(): bool { return $this->confirmation === Confirmation::PENDING; }
    public function isDisputed(): bool { return $this->confirmation === Confirmation::DISPUTED; }
    public function getConfirmationRequestedAt(): ?\DateTimeImmutable { return $this->confirmationRequestedAt; }
    public function getConfirmationRemindedAt(): ?\DateTimeImmutable { return $this->confirmationRemindedAt; }
    public function getAnsweredAt(): ?\DateTimeImmutable { return $this->answeredAt; }
    public function getAnsweredByName(): ?string { return $this->answeredByName; }
    public function getDisputeNote(): ?string { return $this->disputeNote; }

    /** Demande (ou redemande) la réponse de l'autre partie. */
    public function requestConfirmation(\DateTimeImmutable $at): void
    {
        $this->confirmation = Confirmation::PENDING;
        $this->confirmationRequestedAt = $at;
        $this->confirmationRemindedAt = null;
        $this->answeredAt = null;
        $this->answeredByName = null;
    }

    public function confirmBy(string $name, \DateTimeImmutable $at): void
    {
        $this->confirmation = Confirmation::CONFIRMED;
        $this->answeredAt = $at;
        $this->answeredByName = $name;
        $this->disputeNote = null;
    }

    public function disputeBy(string $name, string $note, \DateTimeImmutable $at): void
    {
        $this->confirmation = Confirmation::DISPUTED;
        $this->answeredAt = $at;
        $this->answeredByName = $name;
        $this->disputeNote = $note;
    }

    public function markConfirmationReminded(\DateTimeImmutable $at): void
    {
        $this->confirmationRemindedAt = $at;
    }
}
