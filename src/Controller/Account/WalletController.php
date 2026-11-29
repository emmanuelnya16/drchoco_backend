<?php

namespace App\Controller\Account;

use App\Api\ApiJson;
use App\Entity\User;
use App\Wallet\CoinWallet;
use App\Wallet\WalletView;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Portefeuille de MALOWS du client connecté (29/11/2026) : GET /api/me/wallet, et POST /api/me/wallet/share quand il
 * partage son lien de parrainage (bonus au plus une fois tous les 7 jours ; le partage lui-même n'est pas vérifiable).
 */
final class WalletController
{
    public function __construct(
        private readonly WalletView $view,
        private readonly CoinWallet $wallet,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
    ) {}

    #[Route('/me/wallet', name: 'api_me_wallet', methods: ['GET'])]
    public function show(#[CurrentUser] User $user): JsonResponse
    {
        return ApiJson::privateNoCache($this->view->show($user, $this->now()));
    }

    #[Route('/me/wallet/share', name: 'api_me_wallet_share', methods: ['POST'])]
    public function share(#[CurrentUser] User $user): JsonResponse
    {
        $now = $this->now();
        $result = $this->em->wrapInTransaction(fn (): array => $this->wallet->rewardShare($user, $now));

        return ApiJson::noStore(['credited' => $result['credited'], 'wallet' => $this->view->show($user, $now)]);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $this->clock->now()->getTimestamp());
    }
}
