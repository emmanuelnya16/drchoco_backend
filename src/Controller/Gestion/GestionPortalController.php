<?php

namespace App\Controller\Gestion;

use App\Api\ApiException;
use App\Api\ApiJson;
use App\Api\JsonBody;
use App\Entity\Admin;
use App\Entity\GestionContact;
use App\Entity\GestionDebt;
use App\Entity\GestionPayment;
use App\Gestion\Portal\ContactPortal;
use App\Gestion\Portal\ContactView;
use App\Gestion\Portal\PortalNormalizer;
use App\Gestion\Portal\UploadLimit;
use App\Repository\GestionContactRepository;
use App\Repository\GestionDebtRepository;
use App\Repository\GestionPaymentRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Espace fournisseurs et partenaires, côté caisse (01/01/2027) : donner ou retirer l'accès, joindre la preuve d'un
 * versement, vérifier les versements envoyés par un partenaire, redemander une confirmation. Chaque action renvoie la
 * fiche à jour `{ contact }`. L'administration lit les reçus ; seule la caissière agit.
 */
final class GestionPortalController
{
    public function __construct(
        private readonly ContactPortal $portal,
        private readonly ContactView $view,
        private readonly UploadLimit $uploads,
        private readonly GestionContactRepository $contacts,
        private readonly GestionDebtRepository $debts,
        private readonly GestionPaymentRepository $payments,
    ) {}

    /** POST /api/gestion/contacts/{id}/portal — `{ phone? }` (par défaut, le téléphone de la fiche) */
    #[Route('/gestion/contacts/{id}/portal', name: 'api_gestion_portal_open', methods: ['POST'])]
    public function open(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $contact = $this->contact($id);
        $this->portal->openAccess($admin, $contact, $request->getContent() === '' ? [] : JsonBody::object($request));

        return $this->detail($contact);
    }

    /** DELETE /api/gestion/contacts/{id}/portal */
    #[Route('/gestion/contacts/{id}/portal', name: 'api_gestion_portal_close', methods: ['DELETE'])]
    public function close(string $id, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $contact = $this->contact($id);
        $this->portal->closeAccess($admin, $contact);

        return $this->detail($contact);
    }

    /** POST /api/gestion/payments/{id}/proof — multipart `file` (JPEG, PNG ou WebP, 10 Mo au plus) */
    #[Route('/gestion/payments/{id}/proof', name: 'api_gestion_payment_proof', methods: ['POST'])]
    public function proof(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $payment = $this->payment($id);
        $this->uploads->consume('admin-' . $admin->getId());
        $this->portal->attachProof($admin, $payment, $request);

        return $this->detail($payment->getContact());
    }

    /** POST /api/gestion/payments/{id}/confirm — versement envoyé par un partenaire : « Reçu » (le reçu est créé). */
    #[Route('/gestion/payments/{id}/confirm', name: 'api_gestion_payment_confirm', methods: ['POST'])]
    public function confirm(string $id, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $payment = $this->payment($id);
        $this->portal->review($admin, $payment, true, null);

        return $this->detail($payment->getContact());
    }

    /** POST /api/gestion/payments/{id}/reject — `{ note }` : « Pas reçu », avec l'explication pour le partenaire. */
    #[Route('/gestion/payments/{id}/reject', name: 'api_gestion_payment_reject', methods: ['POST'])]
    public function reject(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $payment = $this->payment($id);
        $this->portal->review($admin, $payment, false, JsonBody::object($request)['note'] ?? null);

        return $this->detail($payment->getContact());
    }

    /** POST /api/gestion/debts/{id}/resend — redemander la confirmation d'une marchandise. */
    #[Route('/gestion/debts/{id}/resend', name: 'api_gestion_debt_resend', methods: ['POST'])]
    public function resendDebt(string $id, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $debt = ctype_digit($id) && \strlen($id) <= 10 ? $this->debts->find((int) $id) : null;
        if (!$debt instanceof GestionDebt) {
            throw ApiException::notFound('DEBT_NOT_FOUND', 'Cette marchandise est introuvable.');
        }
        $this->portal->resend($admin, $debt);

        return $this->detail($debt->getContact());
    }

    /** POST /api/gestion/payments/{id}/resend — redemander au fournisseur s'il a reçu le versement. */
    #[Route('/gestion/payments/{id}/resend', name: 'api_gestion_payment_resend', methods: ['POST'])]
    public function resendPayment(string $id, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $payment = $this->payment($id);
        $this->portal->resend($admin, $payment);

        return $this->detail($payment->getContact());
    }

    /** GET /api/gestion/payments/{id}/receipt → `{ receipt }` (caissière et administration) */
    #[Route('/gestion/payments/{id}/receipt', name: 'api_gestion_payment_receipt', methods: ['GET'])]
    public function receipt(string $id, #[CurrentUser] Admin $admin): JsonResponse
    {
        if (!$admin->isCashier() && !$admin->isSuperAdmin()) {
            throw ApiException::forbidden('Réservé à la caissière et à l’administration.');
        }
        $payment = $this->payment($id);
        if ($payment->getReceiptNumber() === null) {
            throw ApiException::notFound('NO_RECEIPT', 'Ce versement n’a pas encore de reçu : il attend la confirmation.');
        }

        return ApiJson::noStore(['receipt' => PortalNormalizer::receipt($payment, true)]);
    }

    private function detail(GestionContact $contact): JsonResponse
    {
        return ApiJson::noStore(['contact' => $this->view->staff($contact)]);
    }

    private function contact(string $id): GestionContact
    {
        $contact = ctype_digit($id) && \strlen($id) <= 10 ? $this->contacts->find((int) $id) : null;

        return $contact ?? throw ApiException::notFound('CONTACT_NOT_FOUND', 'Cette fiche est introuvable.');
    }

    private function payment(string $id): GestionPayment
    {
        $payment = ctype_digit($id) && \strlen($id) <= 10 ? $this->payments->find((int) $id) : null;

        return $payment ?? throw ApiException::notFound('PAYMENT_NOT_FOUND', 'Ce versement est introuvable.');
    }

    private function assertCashier(Admin $admin): void
    {
        if (!$admin->isCashier()) {
            throw ApiException::forbidden('C’est la caissière qui enregistre : l’administration consulte seulement.');
        }
    }
}
