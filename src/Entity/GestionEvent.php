<?php

namespace App\Entity;

use App\Repository\GestionEventRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Historique de l'application Gestion (21/12/2026) : qui a fait quoi, et quand (vente annulée, fournisseur ajouté,
 * versement enregistré ou annulé, compte de caissière modifié…). Affiché au gérant et au propriétaire ; jamais modifié.
 */
#[ORM\Entity(repositoryClass: GestionEventRepository::class)]
#[ORM\Table(name: 'gestion_events')]
#[ORM\Index(name: 'idx_gestion_event_at', columns: ['at'])]
#[ORM\Index(name: 'idx_gestion_event_contact', columns: ['contact_id', 'at'])]
class GestionEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $at;

    #[ORM\ManyToOne(targetEntity: Admin::class)]
    #[ORM\JoinColumn(name: 'actor_id', nullable: true, onDelete: 'SET NULL')]
    private ?Admin $actor;

    #[ORM\Column(type: 'string', length: 120)]
    private string $actorName;

    /** Ex. « sale.cancelled », « payment.created », « contact.updated ». */
    #[ORM\Column(type: 'string', length: 40)]
    private string $action;

    /** Phrase affichée telle quelle : « Versement de 200 000 FCFA à Ets Kamga ». */
    #[ORM\Column(type: 'string', length: 255)]
    private string $label;

    #[ORM\Column(name: 'contact_id', type: 'integer', nullable: true)]
    private ?int $contactId;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $amount;

    public function __construct(\DateTimeImmutable $at, ?Admin $actor, string $actorName, string $action, string $label, ?int $contactId = null, ?int $amount = null)
    {
        $this->at = $at;
        $this->actor = $actor;
        $this->actorName = $actorName;
        $this->action = $action;
        $this->label = mb_substr($label, 0, 255);
        $this->contactId = $contactId;
        $this->amount = $amount;
    }

    public function getId(): ?int { return $this->id; }
    public function getAt(): \DateTimeImmutable { return $this->at; }
    public function getActor(): ?Admin { return $this->actor; }
    public function getActorName(): string { return $this->actorName; }
    public function getAction(): string { return $this->action; }
    public function getLabel(): string { return $this->label; }
    public function getContactId(): ?int { return $this->contactId; }
    public function getAmount(): ?int { return $this->amount; }
}
