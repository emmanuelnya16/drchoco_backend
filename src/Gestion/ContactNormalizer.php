<?php

namespace App\Gestion;

use App\Entity\GestionContact;
use App\Entity\GestionDebt;
use App\Entity\GestionPayment;
use App\Gestion\Portal\Confirmation;

/** Fiches fournisseur / partenaire telles que l'application Gestion les lit (docs/CONTRAT_API_GESTION.md). */
final class ContactNormalizer
{
    /**
     * @param array<string, mixed>      $account  Ledger::account()
     * @param list<GestionDebt>|null    $debts    pour compter les confirmations (liste et fiche)
     * @param list<GestionPayment>|null $payments
     *
     * @return array<string, mixed>
     */
    public static function summary(GestionContact $contact, array $account, ?array $debts = null, ?array $payments = null): array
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
            'portal'       => $contact->hasPortal() ? [
                'phone'     => $contact->getPortalPhone(),
                'grantedAt' => ContactBook::at($contact->getPortalGrantedAt()),
                'grantedBy' => $contact->getPortalGrantedByName(),
            ] : null,
            'confirmations' => $debts !== null && $payments !== null ? self::counts($debts, $payments) : null,
        ];
    }

    /**
     * Ce qui attend une réponse : du fournisseur ou partenaire (awaitingContact, avec le montant des versements
     * de DR Choco « à confirmer »), de la caisse (toCheck : versements envoyés par un partenaire), et ce qui est
     * contesté par le fournisseur ou partenaire (disputed).
     *
     * @param list<GestionDebt>    $debts
     * @param list<GestionPayment> $payments
     *
     * @return array{awaitingContact: int, awaitingAmount: int, toCheck: int, disputed: int}
     */
    public static function counts(array $debts, array $payments): array
    {
        $counts = ['awaitingContact' => 0, 'awaitingAmount' => 0, 'toCheck' => 0, 'disputed' => 0];
        foreach ($debts as $debt) {
            if ($debt->isCancelled()) {
                continue;
            }
            if ($debt->isAwaitingConfirmation()) {
                ++$counts['awaitingContact'];
            } elseif ($debt->isDisputed()) {
                ++$counts['disputed'];
            }
        }
        foreach ($payments as $payment) {
            if ($payment->isCancelled()) {
                continue;
            }
            if ($payment->isDeclaredByContact()) {
                if ($payment->isAwaitingConfirmation()) {
                    ++$counts['toCheck'];
                }
            } elseif ($payment->isAwaitingConfirmation()) {
                ++$counts['awaitingContact'];
                $counts['awaitingAmount'] += $payment->getAmount();
            } elseif ($payment->isDisputed()) {
                ++$counts['disputed'];
            }
        }

        return $counts;
    }

    /**
     * @param list<GestionDebt>                  $debts
     * @param list<GestionPayment>               $payments
     * @param array<string, mixed>               $account
     * @param (callable(GestionPayment): string)|null $proofUrl lien signé de la photo de la preuve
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
                'createdAt'    => ContactBook::at($debt->getCreatedAt()),
                'createdBy'    => $debt->getCreatedByName(),
                'cancelled'    => $debt->isCancelled() ? ['at' => ContactBook::at($debt->getCancelledAt()), 'by' => $debt->getCancelledByName(), 'reason' => $debt->getCancelReason()] : null,
                'paid'         => $computed['paid'] ?? 0,
                'remaining'    => $computed['remaining'] ?? 0,
                'status'       => $debt->isCancelled() ? 'cancelled' : ($computed['status'] ?? Ledger::STATUS_OPEN),
                'installments' => $computed !== null
                    ? array_map(static fn (array $row) => ['id' => $row['id'] !== null ? (string) $row['id'] : null] + $row, $computed['installments'])
                    : array_map(static fn ($i) => ['id' => (string) $i->getId(), 'dueOn' => ContactBook::dayString($i->getDueOn()), 'amount' => $i->getAmount(), 'paid' => 0, 'remaining' => 0, 'status' => 'cancelled'], $debt->getInstallments()),
                'confirmation' => self::confirmation($debt),
            ];
        }
        $paymentRows = [];
        foreach (array_reverse($payments) as $payment) {
            $paymentRows[] = [
                'id'           => (string) $payment->getId(),
                'amount'       => $payment->getAmount(),
                'paidOn'       => ContactBook::dayString($payment->getPaidOn()),
                'method'       => $payment->getMethod(),
                'methodLabel'  => ContactBook::methodLabel($payment->getMethod()),
                'note'         => $payment->getNote(),
                'createdAt'    => ContactBook::at($payment->getCreatedAt()),
                'createdBy'    => $payment->getCreatedByName(),
                'cancelled'    => $payment->isCancelled() ? ['at' => ContactBook::at($payment->getCancelledAt()), 'by' => $payment->getCancelledByName(), 'reason' => $payment->getCancelReason()] : null,
                'origin'       => $payment->getOrigin(),
                'counts'       => $payment->countsInAccount(),
                'confirmation' => self::confirmation($payment),
                'proofUrl'     => $payment->hasProof() && $proofUrl !== null ? $proofUrl($payment) : null,
                'receipt'      => self::receipt($payment),
            ];
        }

        return self::summary($contact, $account, $debts, $payments) + ['debts' => $debtRows, 'payments' => $paymentRows];
    }

    /** @return array{status: string, requestedAt: ?string, answeredAt: ?string, answeredBy: ?string, note: ?string, remindedAt: ?string}|null */
    public static function confirmation(GestionDebt|GestionPayment $item): ?array
    {
        if ($item->getConfirmation() === null) {
            return null;
        }

        return [
            'status'      => $item->getConfirmation(),
            'requestedAt' => ContactBook::at($item->getConfirmationRequestedAt()),
            'answeredAt'  => ContactBook::at($item->getAnsweredAt()),
            'answeredBy'  => $item->getAnsweredByName(),
            'note'        => $item->getConfirmation() === Confirmation::DISPUTED ? $item->getDisputeNote() : null,
            'remindedAt'  => ContactBook::at($item->getConfirmationRemindedAt()),
        ];
    }

    /** @return array{number: string, issuedAt: ?string}|null */
    public static function receipt(GestionPayment $payment): ?array
    {
        $label = $payment->getReceiptLabel();

        return $label === null ? null : ['number' => $label, 'issuedAt' => ContactBook::at($payment->getReceiptIssuedAt())];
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
