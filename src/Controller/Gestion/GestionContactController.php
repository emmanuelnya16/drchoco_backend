<?php

namespace App\Controller\Gestion;

use App\Api\ApiException;
use App\Api\ApiJson;
use App\Api\JsonBody;
use App\Entity\Admin;
use App\Entity\GestionContact;
use App\Entity\GestionDebt;
use App\Entity\GestionPayment;
use App\Gestion\ContactBook;
use App\Gestion\ContactNormalizer;
use App\Repository\GestionContactRepository;
use App\Repository\GestionDebtRepository;
use App\Repository\GestionPaymentRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Fournisseurs et boutiques partenaires (application Gestion, 21/12/2026) : la caissière crée les fiches et enregistre
 * marchandises et versements ; l'administration (gérant, propriétaire) consulte seulement. Chaque action renvoie la
 * fiche à jour (compte, échéances, versements).
 */
final class GestionContactController
{
    public function __construct(
        private readonly ContactBook $book,
        private readonly GestionContactRepository $contacts,
        private readonly GestionDebtRepository $debts,
        private readonly GestionPaymentRepository $payments,
    ) {}

    /** GET /api/gestion/contacts?kind=supplier|partner → `{ contacts, totals }` */
    #[Route('/gestion/contacts', name: 'api_gestion_contacts', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertReader($admin);
        $kind = $request->query->get('kind');
        if ($kind !== null && !\in_array($kind, GestionContact::KINDS, true)) {
            throw ApiException::validation(['kind' => 'Sens inconnu.'], 'Sens inconnu.');
        }
        $accounts = $this->book->accounts($this->contacts->ofKind($kind));
        $today = $this->book->today();
        $in7 = (new \DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d');
        $totals = ['count' => 0, 'remaining' => 0, 'overdue' => 0, 'dueToday' => 0, 'next7Days' => 0, 'advance' => 0];
        $rows = [];
        foreach ($accounts as ['contact' => $contact, 'account' => $account]) {
            $rows[] = ContactNormalizer::summary($contact, $account);
            if (!$contact->isActive() && $account['remaining'] === 0) {
                continue;
            }
            $totals['count']++;
            $totals['remaining'] += $account['remaining'];
            $totals['overdue'] += $account['overdue'];
            $totals['advance'] += $account['advance'];
            foreach ($account['dues'] as $due) {
                if ($due['dueOn'] === $today) {
                    $totals['dueToday'] += $due['remaining'];
                } elseif ($due['dueOn'] > $today && $due['dueOn'] <= $in7) {
                    $totals['next7Days'] += $due['remaining'];
                }
            }
        }

        return ApiJson::noStore(['contacts' => $rows, 'totals' => $totals]);
    }

    /** POST /api/gestion/contacts — `{ kind, name, phone?, email?, note?, remind? }` → 201 `{ contact }` */
    #[Route('/gestion/contacts', name: 'api_gestion_contacts_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $contact = $this->book->create($admin, JsonBody::object($request));

        return $this->detail($contact, 201);
    }

    /** GET /api/gestion/contacts/{id} → `{ contact }` (compte, marchandises et échéances, versements) */
    #[Route('/gestion/contacts/{id}', name: 'api_gestion_contacts_show', methods: ['GET'])]
    public function show(string $id, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertReader($admin);

        return $this->detail($this->findContact($id));
    }

    /** PATCH /api/gestion/contacts/{id} — nom, téléphone, e-mail, note, rappel, actif. */
    #[Route('/gestion/contacts/{id}', name: 'api_gestion_contacts_update', methods: ['PATCH'])]
    public function update(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);

        return $this->detail($this->book->update($admin, $this->findContact($id), JsonBody::object($request)));
    }

    /** POST /api/gestion/contacts/{id}/debts — `{ label, amount, takenOn, installments: [{ dueOn, amount }] }` */
    #[Route('/gestion/contacts/{id}/debts', name: 'api_gestion_contacts_debt', methods: ['POST'])]
    public function addDebt(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $contact = $this->findContact($id);
        $this->book->addDebt($admin, $contact, JsonBody::object($request));

        return $this->detail($contact, 201);
    }

    /** POST /api/gestion/contacts/{id}/payments — `{ amount, paidOn, method, note?, allowAdvance? }` */
    #[Route('/gestion/contacts/{id}/payments', name: 'api_gestion_contacts_payment', methods: ['POST'])]
    public function addPayment(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $contact = $this->findContact($id);
        $this->book->addPayment($admin, $contact, JsonBody::object($request));

        return $this->detail($contact, 201);
    }

    /** POST /api/gestion/debts/{id}/cancel — `{ reason }` */
    #[Route('/gestion/debts/{id}/cancel', name: 'api_gestion_debts_cancel', methods: ['POST'])]
    public function cancelDebt(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $debt = ctype_digit($id) && \strlen($id) <= 10 ? $this->debts->find((int) $id) : null;
        if (!$debt instanceof GestionDebt) {
            throw ApiException::notFound('DEBT_NOT_FOUND', 'Cette marchandise est introuvable.');
        }
        $this->book->cancelDebt($admin, $debt, JsonBody::object($request)['reason'] ?? null);

        return $this->detail($debt->getContact());
    }

    /** POST /api/gestion/payments/{id}/cancel — `{ reason }` */
    #[Route('/gestion/payments/{id}/cancel', name: 'api_gestion_payments_cancel', methods: ['POST'])]
    public function cancelPayment(string $id, Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertCashier($admin);
        $payment = ctype_digit($id) && \strlen($id) <= 10 ? $this->payments->find((int) $id) : null;
        if (!$payment instanceof GestionPayment) {
            throw ApiException::notFound('PAYMENT_NOT_FOUND', 'Ce versement est introuvable.');
        }
        $this->book->cancelPayment($admin, $payment, JsonBody::object($request)['reason'] ?? null);

        return $this->detail($payment->getContact());
    }

    /**
     * GET /api/gestion/dues?days=7 → échéances non couvertes des fiches actives : `{ today, overdue, dueToday, upcoming }`
     * (à venir : dans les `days` prochains jours, 1 à 60).
     */
    #[Route('/gestion/dues', name: 'api_gestion_dues', methods: ['GET'])]
    public function dues(Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertReader($admin);
        $days = max(1, min(60, (int) $request->query->get('days', '7')));
        $today = $this->book->today();
        $limit = (new \DateTimeImmutable($today))->modify("+$days days")->format('Y-m-d');
        $result = ['today' => $today, 'overdue' => [], 'dueToday' => [], 'upcoming' => []];
        foreach ($this->book->accounts($this->contacts->ofKind(null, withArchived: false)) as ['contact' => $contact, 'account' => $account]) {
            foreach ($account['dues'] as $due) {
                $row = ContactNormalizer::due($contact, $due);
                if ($due['dueOn'] < $today) {
                    $result['overdue'][] = $row;
                } elseif ($due['dueOn'] === $today) {
                    $result['dueToday'][] = $row;
                } elseif ($due['dueOn'] <= $limit) {
                    $result['upcoming'][] = $row;
                }
            }
        }
        foreach (['overdue', 'dueToday', 'upcoming'] as $key) {
            usort($result[$key], static fn (array $a, array $b) => [$a['dueOn'], $a['contact']['name']] <=> [$b['dueOn'], $b['contact']['name']]);
        }

        return ApiJson::noStore($result);
    }

    private function detail(GestionContact $contact, int $status = 200): JsonResponse
    {
        ['debts' => $debts, 'payments' => $payments, 'account' => $account] = $this->book->accounts([$contact])[(int) $contact->getId()];

        return ApiJson::noStore(['contact' => ContactNormalizer::detail($contact, $debts, $payments, $account)], $status);
    }

    private function findContact(string $id): GestionContact
    {
        $contact = ctype_digit($id) && \strlen($id) <= 10 ? $this->contacts->find((int) $id) : null;

        return $contact ?? throw ApiException::notFound('CONTACT_NOT_FOUND', 'Cette fiche est introuvable.');
    }

    /** Lecture : la caissière et l'administration. */
    private function assertReader(Admin $admin): void
    {
        if (!$admin->isCashier() && !$admin->isSuperAdmin()) {
            throw ApiException::forbidden('Réservé à la caissière et à l’administration.');
        }
    }

    /** Écriture : la caissière seulement (l'administration consulte). */
    private function assertCashier(Admin $admin): void
    {
        if (!$admin->isCashier()) {
            throw ApiException::forbidden('C’est la caissière qui enregistre : l’administration consulte seulement.');
        }
    }
}
