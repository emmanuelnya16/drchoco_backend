<?php

namespace App\Controller\Gestion;

use App\Api\ApiException;
use App\Api\ApiJson;
use App\Entity\Admin;
use App\Gestion\CodeLookup;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * « Vérifier » de l'application Gestion (21/12/2026, toute la plateforme depuis le 31/12/2026) et recherche du compte
 * d'un client à la caisse. Consultation seule : 30 recherches par minute et par compte, pour chacune des deux.
 */
final class GestionCodeController
{
    public function __construct(
        private readonly CodeLookup $lookup,
        #[Autowire(service: 'limiter.gestion_verify')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {}

    /** GET /api/gestion/verify?code= → `{ code, kinds, account, results, sales }`. */
    #[Route('/gestion/verify', name: 'api_gestion_verify', methods: ['GET'])]
    public function verify(Request $request, #[CurrentUser] Admin $account): JsonResponse
    {
        $this->guard($account, 'gestion-verify-');

        return ApiJson::noStore($this->lookup->search($request->query->all()['code'] ?? null));
    }

    /** GET /api/gestion/customers?phone= → `{ phone, account }` : le téléphone a-t-il un compte DR Choco ? */
    #[Route('/gestion/customers', name: 'api_gestion_customer', methods: ['GET'])]
    public function customer(Request $request, #[CurrentUser] Admin $account): JsonResponse
    {
        $this->guard($account, 'gestion-customer-');

        return ApiJson::noStore($this->lookup->customer($request->query->all()['phone'] ?? null));
    }

    private function guard(Admin $account, string $limiterPrefix): void
    {
        if (!$account->isCashier() && !$account->isSuperAdmin()) {
            throw ApiException::forbidden('Réservé à la caisse et aux administrateurs.');
        }
        $limit = $this->limiter->create($limiterPrefix . $account->getId())->consume();
        if (!$limit->isAccepted()) {
            throw ApiException::tooManyRequests('RATE_LIMITED', 'Trop de recherches en peu de temps. Réessayez dans une minute.', max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
    }
}
