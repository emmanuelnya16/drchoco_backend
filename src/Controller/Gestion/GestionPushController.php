<?php

namespace App\Controller\Gestion;

use App\Api\ApiException;
use App\Api\ApiJson;
use App\Api\JsonBody;
use App\Entity\Admin;
use App\Entity\PushSubscription;
use App\Push\PushSubscriptions;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Notifications de l'application Gestion (21/12/2026) : abonnement de l'appareil (même format que
 * /api/admin/push/subscribe), réservé aux caissières. Ces appareils reçoivent le rappel des échéances, jamais les
 * notifications de l'administration (et inversement) ; le gérant et le propriétaire le reçoivent dans l'administration.
 */
final class GestionPushController
{
    public function __construct(private readonly PushSubscriptions $subscriptions) {}

    /** POST /api/gestion/push/subscribe — `{ subscription: { endpoint, keys }, platform?, userAgent?, oldEndpoint? }` → 201 `{ ok, devices }` */
    #[Route('/gestion/push/subscribe', name: 'api_gestion_push_subscribe', methods: ['POST'])]
    public function subscribe(Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);

        return ApiJson::noStore(['ok' => true, 'devices' => $this->subscriptions->subscribe($admin, JsonBody::object($request), PushSubscription::APP_GESTION)], 201);
    }

    /** POST /api/gestion/push/unsubscribe — `{ endpoint }` → 204 */
    #[Route('/gestion/push/unsubscribe', name: 'api_gestion_push_unsubscribe', methods: ['POST'])]
    public function unsubscribe(Request $request, #[CurrentUser] Admin $admin): Response
    {
        $this->assertCashier($admin);
        $this->subscriptions->unsubscribe($admin, JsonBody::object($request, allowEmpty: true)['endpoint'] ?? null);

        return new Response(null, 204, ['Cache-Control' => 'no-store, private']);
    }

    private function assertCashier(Admin $admin): void
    {
        if (!$admin->isCashier()) {
            throw ApiException::forbidden('Réservé aux caissières : l’administration a ses propres notifications.');
        }
    }
}
