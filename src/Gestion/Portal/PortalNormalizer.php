<?php

namespace App\Gestion\Portal;

use App\Entity\GestionContact;
use App\Entity\GestionDebt;
use App\Entity\GestionPayment;
use App\Gestion\ContactBook;
use App\Gestion\ContactNormalizer;
use App\Gestion\Ledger;

/**
 * Espace fournisseurs et partenaires, vu par le fournisseur ou la boutique partenaire (docs/CONTRAT_API_GESTION.md §Espace pro) :
 * son compte avec DR Choco, sans la note interne de la fiche ni le nom des membres de l'équipe ;
 * un élément annulé reste visible, sans son motif. Et le reçu de versement, commun aux deux côtés.
 */
final class PortalNormalizer
{
    /**
     * @param array<string, mixed>  $account Ledger::account()
     * @param list<GestionDebt>     $debts
     * @param list<GestionPayment>  $payments
     *
     * @return array<string, mixed>
     */
    public static function summary(GestionContact $contact, array $account, array $debts, array $payments): array
    {
        $counts = ContactNormalizer::counts($debts, $payments);

        return [
            'id'             => (string) $contact->getId(),
            'kind'           => $contact->getKind(),
            'name'           => $contact->getName(),
            'shop'           => ContactPortal::SHOP_NAME,
            'active'         => $contact->isActive(),
            'totalDue'       => $account['totalDue'],
            'paid'           => $account['paid'],
            'remaining'      => $account['remaining'],
            'advance'        => $account['advance'],
            'overdue'        => $account['overdue'],
            'overdueSince'   => $account['overdueSince'],
            'nextDue'        => $account['nextDue'] !== null ? ['date' => $account['nextDue']['date'], 'amount' => $account['nextDue']['amount']] : null,
            'status'         => $account['status'],
            'toAnswer'       => $counts['awaitingContact'],
            'awaitingAmount' => $counts['awaitingAmount'],
            'sentToCheck'    => $counts['toCheck'],
        ];
    }

    /**
     * @param list<GestionDebt>                       $debts
     * @param list<GestionPayment>                    $payments
     * @param array<string, mixed>                    $account
     * @param (callable(GestionPayment): string)|null $proofUrl
     *
     * @return array<string, mixed>
     */
    public static function detail(GestionContact $contact, array $debts, array $payments, array $account, ?callable $proofUrl = null): array
    {
        $debtRows = [];
        foreach (array_reverse($debts) as $debt) {
            $computed = $account['debts'][(int) $debt->getId()] ?? null;
            $debtRows[] = [
                'id'           => (string) $debt->getId(),
                'label'        => $debt->getLabel(),
                'amount'       => $debt->getAmount(),
                'takenOn'      => ContactBook::dayString($debt->getTakenOn()),
                'cancelled'    => $debt->isCancelled(),
                'paid'         => $computed['paid'] ?? 0,
                'remaining'    => $computed['remaining'] ?? 0,
                'status'       => $debt->isCancelled() ? 'cancelled' : ($computed['status'] ?? Ledger::STATUS_OPEN),
                'installments' => $computed !== null
                    ? array_map(static fn (array $row) => ['dueOn' => $row['dueOn'], 'amount' => $row['amount'], 'paid' => $row['paid'], 'remaining' => $row['remaining'], 'status' => $row['status']], $computed['installments'])
                    : array_map(static fn ($i) => ['dueOn' => ContactBook::dayString($i->getDueOn()), 'amount' => $i->getAmount(), 'paid' => 0, 'remaining' => 0, 'status' => 'cancelled'], $debt->getInstallments()),
                'confirmation' => self::confirmation($debt),
                'canAnswer'    => !$debt->isCancelled() && $debt->isAwaitingConfirmation(),
            ];
        }
        $paymentRows = [];
        foreach (array_reverse($payments) as $payment) {
            $mine = $payment->isDeclaredByContact();
            $paymentRows[] = [
                'id'           => (string) $payment->getId(),
                'amount'       => $payment->getAmount(),
                'paidOn'       => ContactBook::dayString($payment->getPaidOn()),
                'method'       => $payment->getMethod(),
                'methodLabel'  => ContactBook::methodLabel($payment->getMethod()),
                'note'         => $payment->getNote(),
                'cancelled'    => $payment->isCancelled(),
                'origin'       => $payment->getOrigin(),
                'counts'       => $payment->countsInAccount(),
                'confirmation' => self::confirmation($payment),
                'canAnswer'    => !$mine && !$payment->isCancelled() && $payment->isAwaitingConfirmation(),
                'proofUrl'     => $payment->hasProof() && $proofUrl !== null ? $proofUrl($payment) : null,
                'receipt'      => $payment->isCancelled() ? null : ContactNormalizer::receipt($payment),
            ];
        }

        return self::summary($contact, $account, $debts, $payments) + ['debts' => $debtRows, 'payments' => $paymentRows];
    }

    /** @return array{status: string, requestedAt: ?string, answeredAt: ?string, note: ?string}|null */
    private static function confirmation(GestionDebt|GestionPayment $item): ?array
    {
        if ($item->getConfirmation() === null) {
            return null;
        }

        return [
            'status'      => $item->getConfirmation(),
            'requestedAt' => ContactBook::at($item->getConfirmationRequestedAt()),
            'answeredAt'  => ContactBook::at($item->getAnsweredAt()),
            'note'        => $item->getConfirmation() === Confirmation::DISPUTED ? $item->getDisputeNote() : null,
        ];
    }

    /**
     * Reçu de versement (R-000001) : qui a payé qui, combien, quand, par quel moyen, et qui a confirmé la réception.
     * Côté fournisseur ou partenaire, la réception par DR Choco est signée au nom de la boutique.
     *
     * @return array<string, mixed>
     */
    public static function receipt(GestionPayment $payment, bool $forStaff): array
    {
        $contact = $payment->getContact();
        $shopPays = $contact->isSupplier();
        if ($shopPays) {
            $acknowledgedBy = $payment->getAnsweredByName() ?? $contact->getName();
        } else {
            $cashier = $payment->isDeclaredByContact() ? $payment->getAnsweredByName() : $payment->getCreatedByName();
            $acknowledgedBy = $forStaff && $cashier !== null ? sprintf('%s (%s)', $cashier, ContactPortal::SHOP_NAME) : ContactPortal::SHOP_NAME;
        }

        return [
            'id'             => (string) $payment->getId(),
            'number'         => (string) $payment->getReceiptLabel(),
            'issuedAt'       => ContactBook::at($payment->getReceiptIssuedAt()),
            'amount'         => $payment->getAmount(),
            'paidOn'         => ContactBook::dayString($payment->getPaidOn()),
            'method'         => $payment->getMethod(),
            'methodLabel'    => ContactBook::methodLabel($payment->getMethod()),
            'note'           => $payment->getNote(),
            'payer'          => $shopPays ? ContactPortal::SHOP_NAME : $contact->getName(),
            'payee'          => $shopPays ? $contact->getName() : ContactPortal::SHOP_NAME,
            'contact'        => ['id' => (string) $contact->getId(), 'name' => $contact->getName(), 'kind' => $contact->getKind()],
            'acknowledgedBy' => $acknowledgedBy,
            'acknowledgedAt' => ContactBook::at($payment->getAnsweredAt() ?? $payment->getReceiptIssuedAt()),
            'cancelled'      => $payment->isCancelled() ? ['at' => ContactBook::at($payment->getCancelledAt()), 'reason' => $forStaff ? $payment->getCancelReason() : null] : null,
        ];
    }
}
