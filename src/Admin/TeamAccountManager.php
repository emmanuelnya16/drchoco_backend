<?php

namespace App\Admin;

use App\Account\PhoneNumber;
use App\Account\TextInput;
use App\Api\ApiException;
use App\Audit\AuditLog;
use App\Catalog\ShopCity;
use App\Entity\Admin;
use App\Entity\RefreshToken;
use App\Push\PushSubscriptions;
use App\Repository\AdminRepository;
use App\Repository\ProductRepository;
use App\Repository\ReservationRepository;
use App\Service\Auth\RefreshTokenService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Comptes de l'équipe, gérés par les super admins (propriétaire, gérants) :
 *  - vendeurs (écran « Vendeurs (Villes) ») : rattachés à Yaoundé ou à Douala ; s'ils changent de ville, leurs articles
 *    les suivent. Suppression d'un vendeur qui a encore des articles : refusée (409) sauf si ses articles sont confiés à
 *    un autre vendeur actif de sa ville, ou à la boutique (sans vendeur) ;
 *  - livreurs (01/12/2026) : rattachés à une ville, ils ne voient que les livraisons à domicile de leur ville ; s'ils
 *    changent de ville, sont désactivés ou supprimés, les livraisons qu'ils avaient prises sans être partis redeviennent
 *    libres pour les autres livreurs ;
 *  - caissières (application Gestion, 21/12/2026) : rattachées à une ville, elles n'ont accès qu'à la caisse de
 *    l'application Gestion. Jamais supprimées (leurs ventes gardent leur nom), seulement désactivées ;
 *  - administrateurs (Paramètres → Administrateurs, 01/12/2026) : propriétaires et gérants, sans ville. Tout super admin
 *    les gère, sauf son propre compte (« Mon compte ») ; il reste toujours au moins un propriétaire actif.
 * Désactivation, changement de mot de passe ou de rôle, suppression : toutes les sessions du compte sont coupées
 * aussitôt (en plus du contrôle à chaque requête, App\Security\AccountStatusChecker) et ses appareils ne reçoivent plus
 * les notifications. Mot de passe : règle de App\Admin\AdminPassword ; haché (bcrypt), jamais renvoyé.
 * Chaque action est écrite dans le journal d'audit, avec son auteur.
 */
final class TeamAccountManager
{
    public const PASSWORD_MIN_LENGTH = AdminPassword::MIN_LENGTH;

    /** Rôles rattachés à une ville. */
    public const CITY_ROLES = [Admin::ROLE_SELLER, Admin::ROLE_COURIER, Admin::ROLE_CASHIER];
    /** Rôles d'administration de la plateforme. */
    public const ADMIN_ROLES = [Admin::ROLE_OWNER, Admin::ROLE_MANAGER];

    /** Articles d'un vendeur supprimé confiés à la boutique (aucun vendeur). */
    public const TRANSFER_TO_SHOP = 'shop';

    public function __construct(
        private readonly AdminRepository $admins,
        private readonly ProductRepository $products,
        private readonly ReservationRepository $reservations,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly RefreshTokenService $refreshTokens,
        private readonly PushSubscriptions $pushDevices,
        private readonly AuditLog $audit,
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Nouveau compte. `$role` : vendeur (ville obligatoire) ou administrateur (`role` du corps : manager par défaut,
     * owner possible).
     *
     * @param array<string, mixed> $body
     */
    public function create(array $body, ?Admin $actor = null, string $role = Admin::ROLE_SELLER): Admin
    {
        $errors = [];
        if (\in_array($role, self::ADMIN_ROLES, true)) {
            $role = $this->adminRole($body['role'] ?? Admin::ROLE_MANAGER, $errors);
        }
        $name = $this->name($body['name'] ?? null, $role, $errors);
        $email = $this->email($body['email'] ?? null, $errors);
        $phone = $this->phone($body['phone'] ?? null, $errors);
        $password = $this->password($body['password'] ?? null, $errors, required: true, personal: [$email, $phone]);
        $city = \in_array($role, self::CITY_ROLES, true) ? $this->city($body['city'] ?? null, $errors) : null;
        $this->throwIfInvalid($errors);
        $this->assertNotTaken($email, $phone, null, $role);

        $account = (new Admin())
            ->setName($name)
            ->setEmail($email)
            ->setPhone($phone)
            ->setRole($role)
            ->setCity($city)
            ->setIsActive(true);
        $account->setPassword($this->hasher->hashPassword($account, $password));

        $this->em->persist($account);
        $this->em->flush();
        $this->audit->record(self::event($role, 'created'), $actor, ['account' => $account->getId(), 'email' => $account->getEmail(), 'role' => $role, 'city' => $city]);

        return $account;
    }

    /**
     * Seuls les champs présents sont modifiés : nom, e-mail, téléphone, mot de passe, ville (vendeur), rôle
     * (administrateur), actif.
     *
     * @param array<string, mixed> $body
     */
    public function update(Admin $account, array $body, ?Admin $actor = null): Admin
    {
        $isAdminAccount = \in_array($account->getRole(), self::ADMIN_ROLES, true);
        $errors = [];
        $changes = [];
        if (\array_key_exists('name', $body)) {
            $changes['name'] = $this->name($body['name'], $account->getRole(), $errors);
        }
        if (\array_key_exists('email', $body)) {
            $changes['email'] = $this->email($body['email'], $errors);
        }
        if (\array_key_exists('phone', $body)) {
            $changes['phone'] = $this->phone($body['phone'], $errors);
        }
        if (\array_key_exists('password', $body) && $body['password'] !== null && $body['password'] !== '') {
            $changes['password'] = $this->password($body['password'], $errors, required: true, personal: [$changes['email'] ?? $account->getEmail(), $changes['phone'] ?? $account->getPhone()]);
        }
        if (\array_key_exists('city', $body) && \in_array($account->getRole(), self::CITY_ROLES, true)) {
            $changes['city'] = $this->city($body['city'], $errors);
        }
        if (\array_key_exists('role', $body) && $isAdminAccount) {
            $changes['role'] = $this->adminRole($body['role'], $errors);
        }
        if (\array_key_exists('active', $body)) {
            if (!\is_bool($body['active'])) {
                $errors['active'] = 'Statut invalide.';
            } else {
                $changes['active'] = $body['active'];
            }
        }
        $this->throwIfInvalid($errors);
        $this->assertNotTaken($changes['email'] ?? null, $changes['phone'] ?? null, $account, $account->getRole());

        $demoted = isset($changes['role']) && $changes['role'] !== $account->getRole();
        $deactivated = isset($changes['active']) && $account->isActive() && $changes['active'] === false;
        if ($actor !== null && $actor->getId() === $account->getId() && ($demoted || $deactivated)) {
            throw ApiException::validation(['account' => 'own'], 'Vous ne pouvez pas désactiver votre propre compte ni changer votre rôle.');
        }
        if ($account->getRole() === Admin::ROLE_OWNER && $account->isActive() && ($demoted || $deactivated)) {
            $this->assertAnotherActiveOwner($account);
        }

        $cutSessions = false;
        $movedCity = null;
        if (isset($changes['name'])) {
            $account->setName($changes['name']);
        }
        if (isset($changes['email'])) {
            $account->setEmail($changes['email']);
        }
        if (\array_key_exists('phone', $changes)) {
            $account->setPhone($changes['phone']);
        }
        if (isset($changes['password'])) {
            $account->setPassword($this->hasher->hashPassword($account, $changes['password']));
            $cutSessions = true;
        }
        if (isset($changes['city']) && $changes['city'] !== $account->getCity()) {
            $account->setCity($changes['city']);
            $movedCity = $changes['city'];
        }
        if ($demoted) {
            $account->setRole($changes['role']);
            $cutSessions = true;
        }
        if (isset($changes['active'])) {
            $cutSessions = $cutSessions || $deactivated;
            $account->setIsActive($changes['active']);
        }

        // Sessions et appareils coupés dans la même transaction que le nouveau mot de passe : une connexion en cours avec
        // l'ancien attend la ligne verrouillée, puis la relit changée (App\Admin\AdminLogin).
        $this->em->wrapInTransaction(function () use ($account, $movedCity, $cutSessions, $deactivated): void {
            $this->em->flush();
            if ($movedCity !== null && $account->getRole() === Admin::ROLE_SELLER) {
                $this->products->moveSellerProductsToCity($account, $movedCity);
            }
            if ($account->getRole() === Admin::ROLE_COURIER && ($movedCity !== null || $deactivated)) {
                $this->reservations->releaseCourierDeliveries($account);
            }
            if ($cutSessions) {
                $this->refreshTokens->revokeAll((int) $account->getId(), RefreshToken::TYPE_ADMIN);
                $this->pushDevices->forgetAdmin((int) $account->getId());
            }
        });
        $this->audit->record(self::event($account->getRole(), 'updated'), $actor, ['account' => $account->getId(), 'changes' => array_diff_key($changes, ['password' => true]) + (isset($changes['password']) ? ['password' => 'changé'] : [])]);

        return $account;
    }

    /**
     * Suppression définitive. L'historique des réservations garde le nom de l'auteur de chaque étape.
     * Vendeur avec des articles : `$transferTo` = identifiant d'un autre vendeur actif de sa ville, ou « shop »
     * (articles gérés par la boutique) ; sinon 409 SELLER_HAS_PRODUCTS.
     */
    public function delete(Admin $account, ?Admin $actor = null, ?string $transferTo = null): void
    {
        if ($actor !== null && $actor->getId() === $account->getId()) {
            throw ApiException::validation(['account' => 'own'], 'Vous ne pouvez pas supprimer votre propre compte.');
        }
        if ($account->getRole() === Admin::ROLE_OWNER && $account->isActive()) {
            $this->assertAnotherActiveOwner($account);
        }

        $heir = false;
        if ($account->getRole() === Admin::ROLE_SELLER) {
            $count = $this->products->countOwnedBy($account);
            if ($transferTo === null && $count > 0) {
                throw new ApiException(
                    409,
                    'SELLER_HAS_PRODUCTS',
                    sprintf('Ce vendeur a encore %d article%s : confiez-les à un autre vendeur ou à la boutique, ou désactivez plutôt son compte.', $count, $count > 1 ? 's' : ''),
                    ['productsCount' => $count],
                );
            }
            $heir = $transferTo !== null ? $this->heir($account, $transferTo) : false;
        }

        $id = (int) $account->getId();
        $email = $account->getEmail();
        $role = $account->getRole();
        $moved = 0;
        $this->em->wrapInTransaction(function () use ($account, $heir, &$moved): void {
            if ($heir !== false) {
                $moved = $this->products->transferSellerProducts($account, $heir);
            }
            if ($account->getRole() === Admin::ROLE_COURIER) {
                $this->reservations->releaseCourierDeliveries($account);
            }
            $this->em->remove($account);
            $this->em->flush();
        });
        $this->refreshTokens->revokeAll($id, RefreshToken::TYPE_ADMIN);
        $this->audit->record(self::event($role, 'deleted'), $actor, ['account' => $id, 'email' => $email, 'role' => $role] + ($heir !== false ? ['productsTo' => $heir?->getId() ?? self::TRANSFER_TO_SHOP, 'productsMoved' => $moved] : []));
    }

    /**
     * Le compte qui reçoit les articles d'un vendeur supprimé : autre vendeur actif de la même ville, ou null (boutique).
     *
     * @return Admin|null|false
     */
    private function heir(Admin $seller, string $transferTo): Admin|null|false
    {
        if ($transferTo === self::TRANSFER_TO_SHOP) {
            return null;
        }
        $heir = $this->admins->findSeller($transferTo);
        if ($heir === null || $heir->getId() === $seller->getId() || !$heir->isActive() || $heir->getCity() !== $seller->getCity()) {
            throw ApiException::validation(['transferTo' => 'invalid'], 'Choisissez un autre vendeur actif de la même ville, ou la boutique.');
        }

        return $heir;
    }

    private function assertAnotherActiveOwner(Admin $owner): void
    {
        if ($this->admins->countActiveOwners($owner) === 0) {
            throw new ApiException(409, 'LAST_OWNER', 'Il doit rester au moins un propriétaire actif : nommez-en un autre d’abord.');
        }
    }

    private static function event(string $role, string $action): string
    {
        return match ($role) {
            Admin::ROLE_SELLER  => 'seller.' . $action,
            Admin::ROLE_COURIER => 'courier.' . $action,
            Admin::ROLE_CASHIER => 'cashier.' . $action,
            default             => 'admin.' . $action,
        };
    }

    // ── Contrôles ─────────────────────────────────────────────────────────

    /** @param array<string, string> $errors */
    private function adminRole(mixed $raw, array &$errors): string
    {
        if (!\in_array($raw, self::ADMIN_ROLES, true)) {
            $errors['role'] = 'Choisissez le rôle : propriétaire ou gérant.';

            return Admin::ROLE_MANAGER;
        }

        return $raw;
    }

    /** @param array<string, string> $errors */
    private function name(mixed $raw, string $role, array &$errors): string
    {
        $name = TextInput::clean($raw) ?? '';
        if (TextInput::length($name) < 2) {
            $errors['name'] = match ($role) {
                Admin::ROLE_SELLER  => 'Indiquez le nom complet du vendeur.',
                Admin::ROLE_COURIER => 'Indiquez le nom complet du livreur.',
                Admin::ROLE_CASHIER => 'Indiquez le nom complet de la caissière.',
                default             => 'Indiquez le nom complet.',
            };
        } elseif (TextInput::length($name) > 120) {
            $errors['name'] = 'Le nom ne doit pas dépasser 120 caractères.';
        }

        return $name;
    }

    /** @param array<string, string> $errors */
    private function email(mixed $raw, array &$errors): string
    {
        $email = mb_strtolower(trim(\is_string($raw) ? $raw : ''));
        if ($email === '' || \strlen($email) > 180 || filter_var($email, \FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Indiquez une adresse e-mail valide.';
        }

        return $email;
    }

    /**
     * Téléphone facultatif (aussi utilisable pour se connecter). Le préfixe laissé seul dans le formulaire
     * (« +237 6 ») vaut « pas de téléphone ».
     *
     * @param array<string, string> $errors
     */
    private function phone(mixed $raw, array &$errors): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (!\is_string($raw)) {
            $errors['phone'] = 'Numéro de téléphone invalide.';

            return null;
        }
        $digits = (string) preg_replace('/\D/', '', $raw);
        if ($digits === '' || \in_array($digits, ['237', '2376', '6'], true)) {
            return null;
        }
        $phone = PhoneNumber::normalizeCameroonMobile($raw);
        if ($phone === null) {
            $errors['phone'] = 'Entrez un numéro mobile camerounais valide (9 chiffres commençant par 6).';
        }

        return $phone;
    }

    /**
     * Mot de passe gardé tel quel (pas de rognage : la connexion compare exactement ce qui est saisi).
     *
     * @param array<string, string> $errors
     * @param list<?string>         $personal e-mail, téléphone… : le mot de passe ne doit pas les reprendre
     */
    private function password(mixed $raw, array &$errors, bool $required, array $personal = []): string
    {
        $password = \is_string($raw) ? $raw : '';
        if ($password === '' && !$required) {
            return '';
        }
        $error = self::passwordProblem($password, $personal);
        if ($error !== null) {
            $errors['password'] = $error;
        }

        return $password;
    }

    /**
     * Règle commune à tous les comptes de l'équipe : voir App\Admin\AdminPassword.
     *
     * @param list<?string> $personal
     */
    public static function passwordProblem(string $password, array $personal = []): ?string
    {
        return AdminPassword::problem($password, $personal);
    }

    /** @param array<string, string> $errors */
    private function city(mixed $raw, array &$errors): string
    {
        $city = ShopCity::normalize(\is_string($raw) ? $raw : null);
        if ($city === null) {
            $errors['city'] = 'Choisissez Yaoundé ou Douala.';
        }

        return (string) $city;
    }

    /** @param array<string, string> $errors */
    private function throwIfInvalid(array $errors): void
    {
        if ($errors !== []) {
            // Le front affiche le message tel quel : le premier problème, en clair.
            throw ApiException::validation($errors, reset($errors));
        }
    }

    private function assertNotTaken(?string $email, ?string $phone, ?Admin $except, string $role): void
    {
        if ($this->admins->isTaken($email, $phone, $except)) {
            throw new ApiException(409, $role === Admin::ROLE_SELLER ? 'DUPLICATE_SELLER' : 'DUPLICATE_ACCOUNT', 'Un compte utilise déjà cet e-mail ou ce numéro de téléphone.');
        }
    }
}
