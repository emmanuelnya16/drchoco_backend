<?php

namespace App\Controller\Gestion;

use App\Api\ApiException;
use App\Entity\GestionPayment;
use App\Media\PrivateMediaStorage;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Photo de la preuve d'un versement (Gestion, 01/01/2027), par lien signé et temporaire (1 h) comme les captures de
 * paiement : GET /api/media/private/gestion-proofs/{id}?expires=…&signature=…
 * Le lien n'est donné qu'à la caissière, à l'administration et au fournisseur ou partenaire de la fiche.
 * Lien faux ou expiré : 403. « /private/ » : le service worker du front ne le met jamais en cache.
 */
final class GestionMediaController
{
    public function __construct(
        private readonly PrivateMediaStorage $storage,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
    ) {}

    #[Route('/media/private/gestion-proofs/{id}', name: 'api_private_gestion_proof', requirements: ['id' => '\d{1,10}'], methods: ['GET'])]
    public function proof(int $id, Request $request): BinaryFileResponse
    {
        $now = new \DateTimeImmutable('@' . $this->clock->now()->getTimestamp());
        $expires = (int) $request->query->get('expires', '0');
        if (!$this->storage->isValid('gestion-proof', $id, $expires, (string) $request->query->get('signature', ''), $now)) {
            throw new ApiException(403, 'LINK_EXPIRED', 'Ce lien a expiré : rechargez la page.');
        }
        $payment = $this->em->find(GestionPayment::class, $id);
        $relative = $payment?->getProofPath();
        $path = $relative !== null ? $this->storage->absolute($relative) : null;
        if ($path === null || $payment?->getProofMime() === null || !is_file($path)) {
            throw ApiException::notFound('NOT_FOUND', 'Image introuvable.');
        }

        $response = new BinaryFileResponse($path, 200, [
            'Content-Type'            => $payment->getProofMime(),
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ], false);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, sprintf('preuve-versement-%d.%s', $id, pathinfo($path, \PATHINFO_EXTENSION)));
        $response->headers->set('Cache-Control', sprintf('private, max-age=%d', max(0, min(3600, $expires - $now->getTimestamp()))));

        return $response;
    }
}
