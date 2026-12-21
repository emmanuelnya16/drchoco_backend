<?php

namespace App\Controller\Gestion;

use App\Api\ApiException;
use App\Api\ApiJson;
use App\Api\JsonBody;
use App\Catalog\ShopCity;
use App\Entity\Admin;
use App\Entity\GestionSale;
use App\Gestion\ArticleLabel;
use App\Gestion\GestionPeriod;
use App\Gestion\SaleNormalizer;
use App\Gestion\SaleRecorder;
use App\Repository\AdminRepository;
use App\Repository\GestionSaleRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Caisse de l'application Gestion (21/12/2026) : ventes de la boutique. Caissières (leurs ventes du jour) et super
 * admins (toutes les ventes) ; règle d'accès de config/packages/security.yaml, contrôle fin ici.
 */
final class GestionSaleController
{
    public function __construct(
        private readonly SaleRecorder $recorder,
        private readonly SaleNormalizer $normalizer,
        private readonly GestionSaleRepository $sales,
        private readonly AdminRepository $admins,
    ) {}

    /**
     * POST /api/gestion/sales — `{ id, soldAt, sentAt, paymentMethod, lines: [{ label, quantity, unitPrice }], cancelled? }`
     * → 201 `{ sale }` (nouvelle) ou 200 `{ sale }` (déjà reçue : même identifiant).
     */
    #[Route('/gestion/sales', name: 'api_gestion_sales_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] Admin $account): JsonResponse
    {
        ['sale' => $sale, 'created' => $created] = $this->recorder->record($account, JsonBody::object($request));

        return ApiJson::noStore(['sale' => $this->normalizer->sale($sale, $account, $this->recorder->now())], $created ? 201 : 200);
    }

    /**
     * GET /api/gestion/sales?date=AAAA-MM-JJ&cashierId=&city= → `{ date, sales, summary }`.
     * Caissière : ses propres ventes d'aujourd'hui seulement (date et filtres ignorés).
     */
    #[Route('/gestion/sales', name: 'api_gestion_sales', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] Admin $account): JsonResponse
    {
        $now = $this->recorder->now();
        $cashier = null;
        $city = null;
        if ($account->isCashier()) {
            $day = GestionPeriod::of('day', GestionPeriod::localDate(null, $now));
            $cashier = $account;
        } else {
            $this->assertSuperAdmin($account);
            $day = GestionPeriod::of('day', GestionPeriod::localDate(self::query($request, 'date'), $now));
            $cashierId = self::query($request, 'cashierId');
            if ($cashierId !== null && $cashierId !== '') {
                $cashier = ctype_digit($cashierId) && \strlen($cashierId) <= 10 ? $this->admins->findOneBy(['id' => (int) $cashierId, 'role' => Admin::ROLE_CASHIER]) : null;
                if ($cashier === null) {
                    throw ApiException::notFound('CASHIER_NOT_FOUND', 'Cette caissière est introuvable.');
                }
            }
            $rawCity = self::query($request, 'city');
            if ($rawCity !== null && $rawCity !== '') {
                $city = ShopCity::normalize($rawCity) ?? throw ApiException::validation(['city' => 'Choisissez Yaoundé ou Douala.'], 'Choisissez Yaoundé ou Douala.');
            }
        }
        $list = $this->sales->between($day->from, $day->to, $cashier, $city);

        return ApiJson::noStore([
            'date'    => $day->startDate,
            'sales'   => array_map(fn (GestionSale $sale) => $this->normalizer->sale($sale, $account, $now), $list),
            'summary' => SaleNormalizer::summary($list),
        ]);
    }

    /** POST /api/gestion/sales/{id}/cancel — `{ reason }` → `{ sale }`. */
    #[Route('/gestion/sales/{id}/cancel', name: 'api_gestion_sales_cancel', methods: ['POST'])]
    public function cancel(string $id, Request $request, #[CurrentUser] Admin $account): JsonResponse
    {
        $sale = preg_match('/^[0-9a-fA-F-]{36}$/D', $id) === 1 ? $this->sales->find(strtolower($id)) : null;
        // Une caissière ne voit pas les ventes des autres : introuvable plutôt qu'interdit
        if ($sale === null || ($account->isCashier() && $sale->getCashier()?->getId() !== $account->getId()) || (!$account->isCashier() && !$account->isSuperAdmin())) {
            throw ApiException::notFound('SALE_NOT_FOUND', 'Cette vente est introuvable.');
        }
        $body = JsonBody::object($request);
        $this->recorder->cancel($account, $sale, $body['reason'] ?? null);

        return ApiJson::noStore(['sale' => $this->normalizer->sale($sale, $account, $this->recorder->now())]);
    }

    /**
     * GET /api/gestion/articles?q= → `{ articles: [{ label, sold, lastPrice }] }` : noms déjà tapés à la caisse, les
     * plus vendus d'abord (8 avec un texte, 300 sans : liste gardée sur l'appareil pour les suggestions hors connexion).
     */
    #[Route('/gestion/articles', name: 'api_gestion_articles', methods: ['GET'])]
    public function articles(Request $request, #[CurrentUser] Admin $account): JsonResponse
    {
        if (!$account->isCashier()) {
            $this->assertSuperAdmin($account);
        }
        $filter = ArticleLabel::key(mb_substr(self::query($request, 'q') ?? '', 0, 60));
        $city = $account->isCashier() ? $account->getCity() : null;

        return ApiJson::noStore(['articles' => $this->sales->articles($city, $filter, $filter === '' ? 300 : 8)]);
    }

    private static function query(Request $request, string $name): ?string
    {
        $value = $request->query->all()[$name] ?? null;

        return \is_string($value) ? trim($value) : null;
    }

    private function assertSuperAdmin(Admin $account): void
    {
        if (!$account->isSuperAdmin()) {
            throw ApiException::forbidden('Réservé à la caisse et aux administrateurs.');
        }
    }
}
