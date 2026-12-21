<?php

namespace App\Entity;

use App\Catalog\ShopCity;
use App\Repository\AdminRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Compte de l'équipe DR Choco : super admin (owner, manager) ou vendeur (seller).
 *
 * Repris du backend de référence (e-mail + mot de passe bcrypt, actif/inactif, dernière connexion),
 * adapté au front DR Choco (AdminUser : name, phone, role owner|manager|seller, city).
 * Le parcours d'activation par jeton du backend de référence n'existe pas chez DR Choco : retiré.
 */
#[ORM\Entity(repositoryClass: AdminRepository::class)]
#[ORM\Table(name: 'admins')]
#[ORM\HasLifecycleCallbacks]
class Admin implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const ROLE_OWNER   = 'owner';
    public const ROLE_MANAGER = 'manager';
    public const ROLE_SELLER  = 'seller';
    /** Livreur (01/12/2026) : livraisons à domicile de sa ville, dans son propre espace ; aucun accès à l'administration. */
    public const ROLE_COURIER = 'courier';
    /** Caissière (21/12/2026) : ventes de la boutique de sa ville, dans l'application DR Choco Gestion ; aucun accès à l'administration. */
    public const ROLE_CASHIER = 'cashier';

    public const ROLES = [self::ROLE_OWNER, self::ROLE_MANAGER, self::ROLE_SELLER, self::ROLE_COURIER, self::ROLE_CASHIER];

    // Villes possibles pour un vendeur.
    public const CITIES = ShopCity::ALL;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name;

    #[ORM\Column(type: 'string', length: 180, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    private string $email;

    // Téléphone E.164 (+2376XXXXXXXX), utilisable aussi comme identifiant de connexion.
    #[ORM\Column(type: 'string', length: 20, unique: true, nullable: true)]
    #[Assert\Regex(pattern: '/^\+2376\d{8}$/', message: 'Numéro camerounais invalide.')]
    private ?string $phone = null;

    // Mot de passe haché (bcrypt) : en écriture seule, JAMAIS renvoyé dans une réponse de l'API.
    #[ORM\Column(type: 'string')]
    #[Ignore]
    private string $password;

    #[ORM\Column(type: 'string', length: 20)]
    #[Assert\Choice(choices: self::ROLES)]
    private string $role = self::ROLE_SELLER;

    // Obligatoire pour un vendeur, vide pour un super admin (qui voit toutes les villes).
    #[ORM\Column(type: 'string', length: 60, nullable: true)]
    private ?string $city = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    // ── Sécurité ──────────────────────────────────────────────────────────

    public function getUserIdentifier(): string { return $this->email; }

    public function getRoles(): array
    {
        // Un livreur ou une caissière n'a pas ROLE_ADMIN : les routes /api/admin lui restent fermées (sauf celles de son compte)
        return match ($this->role) {
            self::ROLE_COURIER => ['ROLE_COURIER'],
            self::ROLE_CASHIER => ['ROLE_CASHIER'],
            default            => ['ROLE_' . strtoupper($this->role), 'ROLE_ADMIN'],
        };
    }

    public function eraseCredentials(): void {}

    // ── Helpers métier ────────────────────────────────────────────────────

    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_OWNER || $this->role === self::ROLE_MANAGER;
    }

    public function isCourier(): bool
    {
        return $this->role === self::ROLE_COURIER;
    }

    public function isCashier(): bool
    {
        return $this->role === self::ROLE_CASHIER;
    }

    public function isSeller(): bool
    {
        return $this->role === self::ROLE_SELLER;
    }

    // ── Getters / Setters ─────────────────────────────────────────────────

    public function getId(): ?int { return $this->id; }

    public function getName(): string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }

    public function getEmail(): string { return $this->email; }
    public function setEmail(string $v): static { $this->email = mb_strtolower(trim($v)); return $this; }

    public function getPhone(): ?string { return $this->phone; }
    public function setPhone(?string $v): static { $this->phone = $v; return $this; }

    /**
     * Exigé par Symfony pour vérifier le mot de passe à la connexion.
     * Exclu de toute sérialisation (#[Ignore]) : même un `$this->json($admin)` ne l'exposerait pas.
     */
    #[Ignore]
    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $v): static
    {
        $this->password = $v;

        return $this;
    }

    public function getRole(): string { return $this->role; }
    public function setRole(string $v): static { $this->role = $v; return $this; }

    public function getCity(): ?string { return $this->city; }
    public function setCity(?string $v): static { $this->city = $v; return $this; }

    public function isActive(): bool { return $this->isActive; }
    public function setIsActive(bool $v): static { $this->isActive = $v; return $this; }

    public function getLastLoginAt(): ?\DateTimeImmutable { return $this->lastLoginAt; }
    public function setLastLoginAt(?\DateTimeImmutable $v): static { $this->lastLoginAt = $v; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): ?\DateTimeImmutable { return $this->updatedAt; }
}
