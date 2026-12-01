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
use App\Repository\ReservationRepository;
use App\Reservation\ReservationLifecycle;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Comptes livreurs (01/12/2026, écran « Vendeurs & livreurs ») : un ou plusieurs par ville, créés par les super admins.
 * Double contrôle : règle d'accès de config/packages/security.yaml et vérification ici.
 */
final class CourierAccountController
{
    public function __construct(
        private readonly TeamAccountManager $manager,
        private readonly AdminRepository $admins,
        private readonly ReservationRepository $reservations,
        private readonly AdminNormalizer $normalizer,
        private readonly ReservationLifecycle $lifecycle,
    ) {}

    /** GET /api/admin/couriers → `{ couriers: [AdminUser + lastLoginAt, openDeliveries, deliveredLast30Days] }`. */
    #[Route('/admin/couriers', name: 'api_admin_couriers', methods: ['GET'])]
    public function list(#[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertSuperAdmin($admin);
        $couriers = $this->admins->findBy(['role' => Admin::ROLE_COURIER], ['createdAt' => 'ASC', 'id' => 'ASC']);
        $stats = $this->reservations->courierStats($this->lifecycle->now()->modify('-30 days'));

        return ApiJson::noStore([
            'couriers' => array_map(fn (Admin $courier) => $this->item($courier, $stats[(int) $courier->getId()] ?? null), $couriers),
        ]);
    }

    /** POST /api/admin/couriers — `{ name, email, phone?, password, city }` → 201 `{ courier }`. */
    #[Route('/admin/couriers', name: 'api_admin_couriers_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertSuperAdmin($admin);
        $courier = $this->manager->create(JsonBody::object($request), $admin, Admin::ROLE_COURIER);

        return ApiJson::noStore(['courier' => $this->item($courier, null)], 201);
    }

    /** PATCH /api/admin/couriers/{id} — nom, e-mail, téléphone, mot de passe, ville, actif. */
    #[Route('/admin/couriers/{id}', name: 'api_admin_couriers_update', methods: ['PATCH'])]
    public function update(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertSuperAdmin($admin);
        $courier = $this->manager->update($this->find($id), JsonBody::object($request), $admin);

        return ApiJson::noStore(['courier' => $this->item($courier, null)]);
    }

    /** DELETE /api/admin/couriers/{id} — 204 ; ses livraisons pas encore parties redeviennent libres. */
    #[Route('/admin/couriers/{id}', name: 'api_admin_couriers_delete', methods: ['DELETE'])]
    public function delete(string $id, #[CurrentUser] Admin $admin): Response
    {
        $this->assertSuperAdmin($admin);
        $this->manager->delete($this->find($id), $admin);

        $response = new Response(null, Response::HTTP_NO_CONTENT);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * @param array{open: int, delivered: int}|null $stats
     *
     * @return array<string, mixed>
     */
    private function item(Admin $courier, ?array $stats): array
    {
        return $this->normalizer->admin($courier) + [
            'lastLoginAt'         => $courier->getLastLoginAt() !== null ? ApiDate::format($courier->getLastLoginAt()) : null,
            'openDeliveries'      => $stats['open'] ?? 0,
            'deliveredLast30Days' => $stats['delivered'] ?? 0,
        ];
    }

    private function find(string $id): Admin
    {
        $courier = ctype_digit($id) && \strlen($id) <= 10 ? $this->admins->findOneBy(['id' => (int) $id, 'role' => Admin::ROLE_COURIER]) : null;

        return $courier ?? throw ApiException::notFound('COURIER_NOT_FOUND', 'Ce livreur est introuvable.');
    }

    private function assertSuperAdmin(Admin $admin): void
    {
        if (!$admin->isSuperAdmin()) {
            throw ApiException::forbidden('Seul un administrateur peut gérer les comptes livreurs.');
        }
    }
}
