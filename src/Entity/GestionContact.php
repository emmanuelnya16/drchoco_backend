<?php

namespace App\Entity;

use App\Repository\GestionContactRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Fournisseur de DR Choco, ou boutique partenaire à qui DR Choco fournit de la marchandise (application Gestion,
 * 21/12/2026).
 *
 * Même fiche dans les deux sens :
 *  - fournisseur (`supplier`) : DR Choco lui doit de l'argent, les versements sont faits par DR Choco ;
 *  - partenaire (`partner`) : la boutique doit de l'argent à DR Choco, les versements sont reçus.
 * Jamais supprimée (ses marchandises et versements gardent leur fiche) : une fiche qui ne sert plus est archivée.
 * `remind` : le fournisseur ou le partenaire voudra un rappel avant ses échéances (e-mail, SMS ou WhatsApp, branché
 * plus tard) ; le gérant et le propriétaire sont prévenus dans l'application dans tous les cas.
 *
 * Espace en ligne (01/01/2027) : `portalPhone` est le numéro (mobile du Cameroun) avec lequel le fournisseur ou le
 * partenaire se connecte sur drchoco.com/espace-pro (code WhatsApp, comme les clients). null : pas d'accès.
 */
#[ORM\Entity(repositoryClass: GestionContactRepository::class)]
#[ORM\Table(name: 'gestion_contacts')]
#[ORM\Index(name: 'idx_gestion_contact_kind', columns: ['kind', 'is_active'])]
#[ORM\Index(name: 'idx_gestion_contact_portal', columns: ['portal_phone'])]
class GestionContact
{
    public const KIND_SUPPLIER = 'supplier';
    public const KIND_PARTNER = 'partner';
    public const KINDS = [self::KIND_SUPPLIER, self::KIND_PARTNER];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 10)]
    private string $kind;

    #[ORM\Column(type: 'string', length: 120)]
    private string $name;

    #[ORM\Column(type: 'string', length: 30, nullable: true)]
    private ?string $phone = null;

    #[ORM\Column(type: 'string', length: 180, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(type: 'string', length: 500, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(type: 'boolean')]
    private bool $remind = false;

    #[ORM\Column(type: 'boolean')]
    private bool $isActive = true;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    private ?string $portalPhone = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $portalGrantedAt = null;

    #[ORM\Column(type: 'string', length: 120, nullable: true)]
    private ?string $portalGrantedByName = null;

    public function __construct(string $kind, string $name, \DateTimeImmutable $createdAt)
    {
        $this->kind = $kind;
        $this->name = $name;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getKind(): string { return $this->kind; }
    public function isSupplier(): bool { return $this->kind === self::KIND_SUPPLIER; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): void { $this->name = $name; }
    public function getPhone(): ?string { return $this->phone; }
    public function setPhone(?string $phone): void { $this->phone = $phone; }
    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $email): void { $this->email = $email; }
    public function getNote(): ?string { return $this->note; }
    public function setNote(?string $note): void { $this->note = $note; }
    public function wantsReminders(): bool { return $this->remind; }
    public function setRemind(bool $remind): void { $this->remind = $remind; }
    public function isActive(): bool { return $this->isActive; }
    public function setActive(bool $active): void { $this->isActive = $active; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): ?\DateTimeImmutable { return $this->updatedAt; }
    public function touch(\DateTimeImmutable $at): void { $this->updatedAt = $at; }

    public function getPortalPhone(): ?string { return $this->portalPhone; }
    public function hasPortal(): bool { return $this->portalPhone !== null; }
    public function getPortalGrantedAt(): ?\DateTimeImmutable { return $this->portalGrantedAt; }
    public function getPortalGrantedByName(): ?string { return $this->portalGrantedByName; }

    public function openPortal(string $phone, string $byName, \DateTimeImmutable $at): void
    {
        $this->portalPhone = $phone;
        $this->portalGrantedAt = $at;
        $this->portalGrantedByName = $byName;
    }

    public function closePortal(): void
    {
        $this->portalPhone = null;
        $this->portalGrantedAt = null;
        $this->portalGrantedByName = null;
    }
}
