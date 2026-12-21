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

/** « Vérifier un code » de l'application Gestion (21/12/2026) : consultation seule, 30 recherches par minute et par compte. */
final class GestionCodeController
{
    public function __construct(
        private readonly CodeLookup $lookup,
        #[Autowire(service: 'limiter.gestion_verify')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {}

    /** GET /api/gestion/verify?code= → `{ code, kinds, results }`. */
    #[Route('/gestion/verify', name: 'api_gestion_verify', methods: ['GET'])]
    public function verify(Request $request, #[CurrentUser] Admin $account): JsonResponse
    {
        if (!$account->isCashier() && !$account->isSuperAdmin()) {
            throw ApiException::forbidden('Réservé à la caisse et aux administrateurs.');
        }
        $limit = $this->limiter->create('gestion-verify-' . $account->getId())->consume();
        if (!$limit->isAccepted()) {
            throw ApiException::tooManyRequests('RATE_LIMITED', 'Trop de recherches en peu de temps. Réessayez dans une minute.', max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }

        return ApiJson::noStore($this->lookup->search($account, $request->query->all()['code'] ?? null));
    }
}
