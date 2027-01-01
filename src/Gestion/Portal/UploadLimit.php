<?php

namespace App\Gestion\Portal;

use App\Api\ApiException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/** Photos des preuves de versement : 20 par heure et par compte (même réglage que les captures de paiement, compteur à part). */
final class UploadLimit
{
    public function __construct(
        #[Autowire(service: 'limiter.proof_upload')]
        private readonly RateLimiterFactory $limiter,
    ) {}

    public function consume(string $key): void
    {
        $limit = $this->limiter->create('gestion-proof-' . $key)->consume();
        if (!$limit->isAccepted()) {
            throw ApiException::tooManyRequests('TOO_MANY_REQUESTS', 'Trop de photos envoyées. Réessayez dans quelques minutes.', max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
    }
}
