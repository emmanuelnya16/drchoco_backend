<?php

namespace App\Gestion;

use App\Entity\GestionContact;
use App\Entity\GestionDebt;
use App\Entity\GestionPayment;

/** Fiches fournisseur / partenaire telles que l'application Gestion les lit (docs/CONTRAT_API_GESTION.md). */
final class ContactNormalizer
{
    /**
     * @param array<string, mixed> $account Ledger::account()
     *
     * @return array<string, mixed>
     */
    public static function summary(GestionContact $contact, array $account): array
    {
        return [
            'id'           => (string) $contact->getId(),
            'kind'         => $contact->getKind(),
            'name'         => $contact->getName(),
            'phone'        => $contact->getPhone(),
            'email'        => $contact->getEmail(),
            'note'         => $contact->getNote(),
            'remind'       => $contact->wantsReminders(),
            'active'       => $contact->isActive(),
            'createdAt'    => ContactBook::at($contact->getCreatedAt()),
            'totalDue'     => $account['totalDue'],
            'paid'         => $account['paid'],
            'remaining'    => $account['remaining'],
            'advance'      => $account['advance'],
            'overdue'      => $account['overdue'],
            'overdueSince' => $account['overdueSince'],
            'nextDue'      => $account['nextDue'] !== null ? ['date' => $account['nextDue']['date'], 'amount' => $account['nextDue']['amount']] : null,
            'status'       => $account['status'],
        ];
    }

    /**
     * @param list<GestionDebt>    $debts
     * @param list<GestionPayment> $payments
     * @param array<string, mixed> $account
     *
     * @return array<string, mixed>
     */
    public static function detail(GestionContact $contact, array $debts, array $payments, array $account): array
    {
        $debtRows = [];
        foreach (array_reverse($debts) as $debt) {
            $computed = $account['debts'][(int) $debt->getId()] ?? null;
            $debtRows[] = [
                'id'           => (string) $debt->getId(),
                'label'        => $debt->getLabel(),
                'amount'       => $debt->getAmount(),
                'takenOn'      => ContactBook::dayString($debt->getTakenOn()),
                'createdAt'    => ContactBook::at($debt->getCreatedAt()),
                'createdBy'    => $debt->getCreatedByName(),
                'cancelled'    => $debt->isCancelled() ? ['at' => ContactBook::at($debt->getCancelledAt()), 'by' => $debt->getCancelledByName(), 'reason' => $debt->getCancelReason()] : null,
                'paid'         => $computed['paid'] ?? 0,
                'remaining'    => $computed['remaining'] ?? 0,
                'status'       => $debt->isCancelled() ? 'cancelled' : ($computed['status'] ?? Ledger::STATUS_OPEN),
                'installments' => $computed !== null
                    ? array_map(static fn (array $row) => ['id' => $row['id'] !== null ? (string) $row['id'] : null] + $row, $computed['installments'])
                    : array_map(static fn ($i) => ['id' => (string) $i->getId(), 'dueOn' => ContactBook::dayString($i->getDueOn()), 'amount' => $i->getAmount(), 'paid' => 0, 'remaining' => 0, 'status' => 'cancelled'], $debt->getInstallments()),
            ];
        }
        $paymentRows = [];
        foreach (array_reverse($payments) as $payment) {
            $paymentRows[] = [
                'id'          => (string) $payment->getId(),
                'amount'      => $payment->getAmount(),
                'paidOn'      => ContactBook::dayString($payment->getPaidOn()),
                'method'      => $payment->getMethod(),
                'methodLabel' => ContactBook::methodLabel($payment->getMethod()),
                'note'        => $payment->getNote(),
                'createdAt'   => ContactBook::at($payment->getCreatedAt()),
                'createdBy'   => $payment->getCreatedByName(),
                'cancelled'   => $payment->isCancelled() ? ['at' => ContactBook::at($payment->getCancelledAt()), 'by' => $payment->getCancelledByName(), 'reason' => $payment->getCancelReason()] : null,
            ];
        }

        return self::summary($contact, $account) + ['debts' => $debtRows, 'payments' => $paymentRows];
    }

    /**
     * Échéance non couverte, avec sa fiche (tableau de bord, notifications).
     *
     * @param array<string, mixed> $due Ledger::account()['dues'][n]
     *
     * @return array<string, mixed>
     */
    public static function due(GestionContact $contact, array $due): array
    {
        return [
            'contact'   => ['id' => (string) $contact->getId(), 'name' => $contact->getName(), 'kind' => $contact->getKind()],
            'debtId'    => $due['debtId'] !== null ? (string) $due['debtId'] : null,
            'debtLabel' => $due['debtLabel'],
            'dueOn'     => $due['dueOn'],
            'remaining' => $due['remaining'],
            'status'    => $due['status'],
        ];
    }
}
