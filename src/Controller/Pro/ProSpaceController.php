<?php

namespace App\Controller\Pro;

use App\Api\ApiException;
use App\Api\ApiJson;
use App\Api\JsonBody;
use App\Entity\GestionDebt;
use App\Entity\GestionPayment;
use App\Entity\User;
use App\Gestion\Portal\ContactPortal;
use App\Gestion\Portal\ContactView;
use App\Gestion\Portal\PortalNormalizer;
use App\Gestion\Portal\UploadLimit;
use App\Repository\GestionDebtRepository;
use App\Repository\GestionPaymentRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Espace fournisseurs et partenaires (drchoco.com/espace-pro, 01/01/2027) : le fournisseur ou la boutique partenaire se
 * connecte comme un client (téléphone + code WhatsApp) ; il voit les fiches ouvertes à son numéro par la caissière.
 * Un élément qui n'est pas à lui : 404.
 */
final class ProSpaceController
{
    public function __construct(
        private readonly ContactPortal $portal,
        private readonly ContactView $view,
        private readonly UploadLimit $uploads,
        private readonly GestionDebtRepository $debts,
        private readonly GestionPaymentRepository $payments,
    ) {}

    /** GET /api/pro → `{ shop, contacts }` (vide : ce numéro n'a pas d'espace) */
    #[Route('/pro', name: 'api_pro_home', methods: ['GET'])]
    public function home(#[CurrentUser] User $user): JsonResponse
    {
        return ApiJson::noStore(['shop' => ContactPortal::SHOP_NAME, 'contacts' => $this->view->proList($this->portal->contactsOf($user))]);
    }

    /** GET /api/pro/contacts/{id} → `{ contact }` */
    #[Route('/pro/contacts/{id}', name: 'api_pro_contact', methods: ['GET'])]
    public function contact(string $id, #[CurrentUser] User $user): JsonResponse
    {
        return ApiJson::noStore(['contact' => $this->view->pro($this->portal->contactOf($user, $id))]);
    }

    /** POST /api/pro/debts/{id}/confirm — « C'est exact » (montant et échéances). */
    #[Route('/pro/debts/{id}/confirm', name: 'api_pro_debt_confirm', methods: ['POST'])]
    public function confirmDebt(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $debt = $this->debt($user, $id);
        $this->portal->answerDebt($user, $debt, true, null);

        return ApiJson::noStore(['contact' => $this->view->pro($debt->getContact())]);
    }

    /** POST /api/pro/debts/{id}/dispute — `{ note }` : « Ce n'est pas exact ». */
    #[Route('/pro/debts/{id}/dispute', name: 'api_pro_debt_dispute', methods: ['POST'])]
    public function disputeDebt(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $debt = $this->debt($user, $id);
        $this->portal->answerDebt($user, $debt, false, JsonBody::object($request)['note'] ?? null);

        return ApiJson::noStore(['contact' => $this->view->pro($debt->getContact())]);
    }

    /** POST /api/pro/payments/{id}/confirm — « J'ai reçu » : le reçu de versement est créé. */
    #[Route('/pro/payments/{id}/confirm', name: 'api_pro_payment_confirm', methods: ['POST'])]
    public function confirmPayment(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $payment = $this->payment($user, $id);
        $this->portal->answerPayment($user, $payment, true, null);

        return ApiJson::noStore(['contact' => $this->view->pro($payment->getContact()), 'receipt' => PortalNormalizer::receipt($payment, false)]);
    }

    /** POST /api/pro/payments/{id}/dispute — `{ note }` : « Je n'ai pas reçu ». */
    #[Route('/pro/payments/{id}/dispute', name: 'api_pro_payment_dispute', methods: ['POST'])]
    public function disputePayment(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $payment = $this->payment($user, $id);
        $this->portal->answerPayment($user, $payment, false, JsonBody::object($request)['note'] ?? null);

        return ApiJson::noStore(['contact' => $this->view->pro($payment->getContact())]);
    }

    /**
     * POST /api/pro/contacts/{id}/payments — boutique partenaire : multipart `amount`, `paidOn` (AAAA-MM-JJ), `method`,
     * `note?`, `file` (photo de la preuve, obligatoire) → 201 `{ contact, createdId }`. Compte une fois confirmé par la caisse.
     */
    #[Route('/pro/contacts/{id}/payments', name: 'api_pro_payment_declare', methods: ['POST'])]
    public function declare(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $contact = $this->portal->contactOf($user, $id);
        $this->uploads->consume('user-' . $user->getId());
        $payment = $this->portal->declarePayment($user, $contact, $request);

        return ApiJson::noStore(['contact' => $this->view->pro($contact), 'createdId' => (string) $payment->getId()], 201);
    }

    /** GET /api/pro/payments/{id}/receipt → `{ receipt }` */
    #[Route('/pro/payments/{id}/receipt', name: 'api_pro_payment_receipt', methods: ['GET'])]
    public function receipt(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $payment = $this->payment($user, $id);
        if ($payment->getReceiptNumber() === null || $payment->isCancelled()) {
            throw ApiException::notFound('NO_RECEIPT', 'Ce versement n’a pas de reçu.');
        }

        return ApiJson::noStore(['receipt' => PortalNormalizer::receipt($payment, false)]);
    }

    private function debt(User $user, string $id): GestionDebt
    {
        $debt = ctype_digit($id) && \strlen($id) <= 10 ? $this->debts->find((int) $id) : null;
        if (!$debt instanceof GestionDebt || !$this->portal->owns($user, $debt->getContact())) {
            throw ApiException::notFound('NOT_FOUND', 'Élément introuvable.');
        }

        return $debt;
    }

    private function payment(User $user, string $id): GestionPayment
    {
        $payment = ctype_digit($id) && \strlen($id) <= 10 ? $this->payments->find((int) $id) : null;
        if (!$payment instanceof GestionPayment || !$this->portal->owns($user, $payment->getContact())) {
            throw ApiException::notFound('NOT_FOUND', 'Élément introuvable.');
        }

        return $payment;
    }
}
