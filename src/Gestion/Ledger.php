<?php

namespace App\Gestion;

use App\Entity\GestionContact;
use App\Entity\GestionDebt;
use App\Entity\GestionPayment;

/**
 * Compte d'une fiche (fournisseur ou boutique partenaire, application Gestion, 21/12/2026) : ce qui est dû, ce qui est
 * versé, le reste, les échéances en retard et la prochaine échéance.
 *
 * Règles :
 *  - les marchandises et versements annulés ne comptent pas, ni un versement envoyé par un partenaire tant que la
 *    caissière ne l'a pas confirmé (GestionPayment::countsInAccount, 01/01/2027) ;
 *  - les versements couvrent les marchandises de la plus ancienne à la plus récente, puis, dans une marchandise, ses
 *    échéances dans l'ordre des dates ;
 *  - une échéance non couverte est « en retard » le lendemain de sa date (« aujourd'hui » le jour même) ;
 *  - versé au-delà de tout ce qui est dû : une avance, qui couvrira la prochaine marchandise.
 * Calcul pur, sans base de données : « aujourd'hui » est le jour du Cameroun, donné par l'appelant.
 */
final class Ledger
{
    public const STATUS_NONE = 'none';
    public const STATUS_OPEN = 'open';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_OVERDUE = 'overdue';
    public const STATUS_PAID = 'paid';

    /**
     * @param list<GestionDebt>    $debts    marchandises de la fiche (annulées comprises)
     * @param list<GestionPayment> $payments versements de la fiche (annulés compris)
     *
     * @return array{
     *   totalDue: int, paid: int, remaining: int, advance: int, overdue: int, overdueSince: ?string,
     *   nextDue: ?array{date: string, amount: int, debtId: ?int},
     *   status: string,
     *   debts: array<int, array{paid: int, remaining: int, status: string, installments: list<array{id: ?int, dueOn: string, amount: int, paid: int, remaining: int, status: string}>}>,
     *   dues: list<array{debtId: ?int, debtLabel: string, installmentId: ?int, dueOn: string, remaining: int, status: string}>
     * }
     */
    public static function account(array $debts, array $payments, string $today): array
    {
        $active = array_values(array_filter($debts, static fn (GestionDebt $d) => !$d->isCancelled()));
        usort($active, static fn (GestionDebt $a, GestionDebt $b) => [$a->getTakenOn()->format('Y-m-d'), $a->getId() ?? PHP_INT_MAX] <=> [$b->getTakenOn()->format('Y-m-d'), $b->getId() ?? PHP_INT_MAX]);
        $paid = array_sum(array_map(static fn (GestionPayment $p) => $p->countsInAccount() ? $p->getAmount() : 0, $payments));
        $totalDue = array_sum(array_map(static fn (GestionDebt $d) => $d->getAmount(), $active));

        $left = $paid;
        $overdue = 0;
        $overdueSince = null;
        $nextDue = null;
        $byDebt = [];
        $dues = [];
        foreach ($active as $debt) {
            $debtPaid = min($left, $debt->getAmount());
            $left -= $debtPaid;
            $toSpread = $debtPaid;
            $rows = [];
            $hasOverdue = false;
            foreach (self::schedule($debt) as $installment) {
                $covered = min($toSpread, $installment['amount']);
                $toSpread -= $covered;
                $remaining = $installment['amount'] - $covered;
                $status = self::installmentStatus($installment['dueOn'], $remaining, $covered, $today);
                if ($remaining > 0) {
                    if ($status === 'overdue') {
                        $overdue += $remaining;
                        $hasOverdue = true;
                        $overdueSince = $overdueSince === null ? $installment['dueOn'] : min($overdueSince, $installment['dueOn']);
                    } elseif ($nextDue === null || $installment['dueOn'] < $nextDue['date']) {
                        $nextDue = ['date' => $installment['dueOn'], 'amount' => $remaining, 'debtId' => $debt->getId()];
                    }
                    $dues[] = ['debtId' => $debt->getId(), 'debtLabel' => $debt->getLabel(), 'installmentId' => $installment['id'], 'dueOn' => $installment['dueOn'], 'remaining' => $remaining, 'status' => $status];
                }
                $rows[] = ['id' => $installment['id'], 'dueOn' => $installment['dueOn'], 'amount' => $installment['amount'], 'paid' => $covered, 'remaining' => $remaining, 'status' => $status];
            }
            $debtRemaining = $debt->getAmount() - $debtPaid;
            $byDebt[(int) $debt->getId()] = [
                'paid'         => $debtPaid,
                'remaining'    => $debtRemaining,
                'status'       => $debtRemaining === 0 ? self::STATUS_PAID : ($hasOverdue ? self::STATUS_OVERDUE : ($debtPaid > 0 ? self::STATUS_PARTIAL : self::STATUS_OPEN)),
                'installments' => $rows,
            ];
        }
        usort($dues, static fn (array $a, array $b) => [$a['dueOn'], $a['debtId'] ?? 0] <=> [$b['dueOn'], $b['debtId'] ?? 0]);

        $remaining = max(0, $totalDue - $paid);

        return [
            'totalDue'     => $totalDue,
            'paid'         => $paid,
            'remaining'    => $remaining,
            'advance'      => max(0, $paid - $totalDue),
            'overdue'      => $overdue,
            'overdueSince' => $overdueSince,
            'nextDue'      => $nextDue,
            'status'       => match (true) {
                $totalDue === 0 && $paid === 0 => self::STATUS_NONE,
                $remaining === 0               => self::STATUS_PAID,
                $overdue > 0                   => self::STATUS_OVERDUE,
                $paid > 0                      => self::STATUS_PARTIAL,
                default                        => self::STATUS_OPEN,
            },
            'debts' => $byDebt,
            'dues'  => $dues,
        ];
    }

    /**
     * Échéances d'une marchandise, par date ; sans échéance enregistrée (ne devrait pas arriver) : tout le jour même.
     *
     * @return list<array{id: ?int, dueOn: string, amount: int}>
     */
    private static function schedule(GestionDebt $debt): array
    {
        $rows = array_map(static fn ($i) => ['id' => $i->getId(), 'dueOn' => $i->getDueOn()->format('Y-m-d'), 'amount' => $i->getAmount()], $debt->getInstallments());

        return $rows !== [] ? $rows : [['id' => null, 'dueOn' => $debt->getTakenOn()->format('Y-m-d'), 'amount' => $debt->getAmount()]];
    }

    private static function installmentStatus(string $dueOn, int $remaining, int $covered, string $today): string
    {
        return match (true) {
            $remaining === 0 => 'paid',
            $dueOn < $today  => 'overdue',
            $dueOn === $today => 'due_today',
            $covered > 0     => 'partial',
            default          => 'upcoming',
        };
    }

    /** Libellé d'un sens : « fournisseur », « boutique partenaire ». */
    public static function kindLabel(string $kind): string
    {
        return $kind === GestionContact::KIND_SUPPLIER ? 'fournisseur' : 'boutique partenaire';
    }
}
