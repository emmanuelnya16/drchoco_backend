<?php

namespace App\Controller\Admin;

use App\Admin\AdminNormalizer;
use App\Admin\TeamAccountManager;
use App\Api\ApiDate;
use App\Api\ApiException;
use App\Api\ApiJson;
use App\Api\JsonBody;
use App\Entity\Admin;
use App\Repository\AdminRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Administrateurs de la plateforme (Paramètres → Administrateurs, 01/12/2026) : propriétaires et gérants, gérés par
 * tout super admin, sauf son propre compte (« Mon compte ») ; il reste toujours au moins un propriétaire actif.
 * Double contrôle : règle d'accès de config/packages/security.yaml et vérification ici.
 * « Mon compte » (PATCH /admin/me) : chaque membre de l'équipe modifie son nom, son e-mail et son téléphone.
 */
final class AdminAccountController
{
    public function __construct(
        private readonly TeamAccountManager $manager,
        private readonly AdminRepository $admins,
        private readonly AdminNormalizer $normalizer,
    ) {}

    /** GET /api/admin/admins → `{ admins: [AdminUser + lastLoginAt] }`. */
    #[Route('/admin/admins', name: 'api_admin_admins', methods: ['GET'])]
    public function list(#[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertSuperAdmin($admin);

        return ApiJson::noStore([
            'admins' => array_map(fn (Admin $account) => $this->item($account), $this->admins->findAdminAccounts()),
        ]);
    }

    /** POST /api/admin/admins — `{ name, email, phone?, password, role: manager|owner }` → 201 `{ admin }`. */
    #[Route('/admin/admins', name: 'api_admin_admins_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertSuperAdmin($admin);
        $account = $this->manager->create(JsonBody::object($request), $admin, Admin::ROLE_MANAGER);

        return ApiJson::noStore(['admin' => $this->item($account)], 201);
    }

    /** PATCH /api/admin/admins/{id} — nom, e-mail, téléphone, mot de passe, rôle, actif (pas son propre compte). */
    #[Route('/admin/admins/{id}', name: 'api_admin_admins_update', methods: ['PATCH'])]
    public function update(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertSuperAdmin($admin);
        $account = $this->find($id);
        $this->assertNotSelf($admin, $account);

        return ApiJson::noStore(['admin' => $this->item($this->manager->update($account, JsonBody::object($request), $admin))]);
    }

    /** DELETE /api/admin/admins/{id} — 204 ; jamais son propre compte ni le dernier propriétaire actif (409 LAST_OWNER). */
    #[Route('/admin/admins/{id}', name: 'api_admin_admins_delete', methods: ['DELETE'])]
    public function delete(string $id, #[CurrentUser] Admin $admin): Response
    {
        $this->assertSuperAdmin($admin);
        $account = $this->find($id);
        $this->assertNotSelf($admin, $account);
        $this->manager->delete($account, $admin);

        $response = new Response(null, Response::HTTP_NO_CONTENT);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** PATCH /api/admin/me — `{ name?, email?, phone? }` → `{ admin }` (mot de passe : POST /admin/auth/password). */
    #[Route('/admin/me', name: 'api_admin_me_update', methods: ['PATCH'])]
    public function updateMe(Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $body = array_intersect_key(JsonBody::object($request), array_flip(['name', 'email', 'phone']));

        return ApiJson::noStore(['admin' => $this->normalizer->admin($this->manager->update($admin, $body, $admin))]);
    }

    /** @return array<string, mixed> */
    private function item(Admin $account): array
    {
        return $this->normalizer->admin($account) + ['lastLoginAt' => $account->getLastLoginAt() !== null ? ApiDate::format($account->getLastLoginAt()) : null];
    }

    private function find(string $id): Admin
    {
        return $this->admins->findAdminAccount($id)
            ?? throw ApiException::notFound('ADMIN_NOT_FOUND', 'Cet administrateur est introuvable.');
    }

    private function assertSuperAdmin(Admin $admin): void
    {
        if (!$admin->isSuperAdmin()) {
            throw ApiException::forbidden('Seul un administrateur peut gérer les comptes administrateurs.');
        }
    }

    private function assertNotSelf(Admin $admin, Admin $account): void
    {
        if ($admin->getId() === $account->getId()) {
            throw ApiException::validation(['account' => 'own'], 'Votre propre compte se modifie dans « Mon compte ».');
        }
    }
}
