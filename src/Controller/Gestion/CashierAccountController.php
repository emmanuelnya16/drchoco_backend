<?php

namespace App\Controller\Gestion;

use App\Admin\AdminNormalizer;
use App\Admin\TeamAccountManager;
use App\Api\ApiDate;
use App\Api\ApiException;
use App\Api\ApiJson;
use App\Api\JsonBody;
use App\Catalog\ShopCity;
use App\Entity\Admin;
use App\Repository\AdminRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Comptes des caissières (application Gestion → Équipe, 21/12/2026), gérés par les super admins. Pas de suppression :
 * leurs ventes gardent leur nom ; un compte qui ne sert plus est désactivé (ses sessions sont coupées aussitôt).
 */
final class CashierAccountController
{
    public function __construct(
        private readonly TeamAccountManager $manager,
        private readonly AdminRepository $admins,
        private readonly AdminNormalizer $normalizer,
    ) {}

    /** GET /api/gestion/cashiers → `{ cashiers: [AdminUser + lastLoginAt] }`. */
    #[Route('/gestion/cashiers', name: 'api_gestion_cashiers', methods: ['GET'])]
    public function list(#[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertSuperAdmin($admin);
        $cashiers = $this->admins->findBy(['role' => Admin::ROLE_CASHIER], ['isActive' => 'DESC', 'createdAt' => 'ASC', 'id' => 'ASC']);

        return ApiJson::noStore(['cashiers' => array_map(fn (Admin $cashier) => $this->item($cashier), $cashiers)]);
    }

    /** POST /api/gestion/cashiers — `{ name, email, phone?, password, city? }` (Yaoundé par défaut) → 201 `{ cashier }`. */
    #[Route('/gestion/cashiers', name: 'api_gestion_cashiers_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertSuperAdmin($admin);
        $body = JsonBody::object($request);
        $body['city'] ??= ShopCity::YAOUNDE;
        $cashier = $this->manager->create($body, $admin, Admin::ROLE_CASHIER);

        return ApiJson::noStore(['cashier' => $this->item($cashier)], 201);
    }

    /** PATCH /api/gestion/cashiers/{id} — nom, e-mail, téléphone, mot de passe, ville, actif. */
    #[Route('/gestion/cashiers/{id}', name: 'api_gestion_cashiers_update', methods: ['PATCH'])]
    public function update(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertSuperAdmin($admin);
        $cashier = $this->manager->update($this->find($id), JsonBody::object($request), $admin);

        return ApiJson::noStore(['cashier' => $this->item($cashier)]);
    }

    /** @return array<string, mixed> */
    private function item(Admin $cashier): array
    {
        return $this->normalizer->admin($cashier) + [
            'lastLoginAt' => $cashier->getLastLoginAt() !== null ? ApiDate::format($cashier->getLastLoginAt()) : null,
        ];
    }

    private function find(string $id): Admin
    {
        $cashier = ctype_digit($id) && \strlen($id) <= 10 ? $this->admins->findOneBy(['id' => (int) $id, 'role' => Admin::ROLE_CASHIER]) : null;

        return $cashier ?? throw ApiException::notFound('CASHIER_NOT_FOUND', 'Cette caissière est introuvable.');
    }

    private function assertSuperAdmin(Admin $admin): void
    {
        if (!$admin->isSuperAdmin()) {
            throw ApiException::forbidden('Seul un administrateur peut gérer les comptes des caissières.');
        }
    }
}
