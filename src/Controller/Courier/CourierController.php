<?php

namespace App\Controller\Courier;

use App\Api\ApiException;
use App\Api\ApiJson;
use App\Courier\CourierDeliveries;
use App\Courier\CourierNormalizer;
use App\Entity\Admin;
use App\Entity\Reservation;
use App\Reservation\ReservationLifecycle;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Espace des livreurs (01/12/2026) : réservé aux comptes « courier » (règle d'accès de config/packages/security.yaml et
 * vérification ici).
 */
final class CourierController
{
    public function __construct(
        private readonly CourierDeliveries $deliveries,
        private readonly CourierNormalizer $normalizer,
        private readonly ReservationLifecycle $lifecycle,
        private readonly EntityManagerInterface $em,
    ) {}

    /** GET /api/courier/deliveries → `{ available, mine, done }` (lignes). */
    #[Route('/courier/deliveries', name: 'api_courier_deliveries', methods: ['GET'])]
    public function board(#[CurrentUser] Admin $courier): JsonResponse
    {
        $this->assertCourier($courier);
        $now = $this->lifecycle->now();
        $board = $this->deliveries->board($courier);
        $rows = fn (array $list): array => array_map(fn (Reservation $r) => $this->normalizer->row($r, $courier, $now), $list);

        return ApiJson::noStore([
            'city'      => $courier->getCity(),
            'available' => $rows($board['available']),
            'mine'      => $rows($board['mine']),
            'done'      => $rows($board['done']),
        ]);
    }

    /** GET /api/courier/deliveries/{ref} → `{ delivery }`. */
    #[Route('/courier/deliveries/{ref}', name: 'api_courier_delivery', methods: ['GET'])]
    public function show(string $ref, #[CurrentUser] Admin $courier): JsonResponse
    {
        $this->assertCourier($courier);

        return $this->delivery($this->deliveries->find($courier, $ref), $courier);
    }

    /** POST /api/courier/deliveries/{ref}/(take|release|start|delivered) → `{ delivery }`. */
    #[Route('/courier/deliveries/{ref}/{action}', name: 'api_courier_delivery_action', requirements: ['action' => 'take|release|start|delivered'], methods: ['POST'])]
    public function act(string $ref, string $action, #[CurrentUser] Admin $courier): JsonResponse
    {
        $this->assertCourier($courier);
        $reservation = $this->deliveries->find($courier, $ref);
        match ($action) {
            'take'      => $this->deliveries->take($courier, $reservation),
            'release'   => $this->deliveries->release($courier, $reservation),
            'start'     => $this->deliveries->start($courier, $reservation),
            'delivered' => $this->deliveries->deliver($courier, $reservation),
        };

        return $this->delivery($reservation, $courier);
    }

    /** `{ delivery }` relue en base ; `null` si elle n'est plus visible (rendue : libre pour tous, donc encore visible). */
    private function delivery(Reservation $reservation, Admin $courier): JsonResponse
    {
        $this->em->refresh($reservation);

        return ApiJson::noStore(['delivery' => $this->normalizer->detail($reservation, $courier, $this->lifecycle->now())]);
    }

    private function assertCourier(Admin $account): void
    {
        if (!$account->isCourier()) {
            throw ApiException::forbidden('Cet espace est réservé aux livreurs.');
        }
    }
}
