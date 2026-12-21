<?php

namespace App\Gestion;

use App\Api\ApiDate;
use App\Entity\Admin;
use App\Entity\GestionSale;

/** Ventes de la caisse telles que l'application Gestion les lit (contrat : docs/CONTRAT_API_GESTION.md). */
final class SaleNormalizer
{
    /** Au-delà, l'heure de l'appareil était fausse : l'écran le signale. */
    private const SKEW_WARNING_SECONDS = 300;

    public function __construct(private readonly SaleRecorder $recorder) {}

    /** @return array<string, mixed> */
    public function sale(GestionSale $sale, Admin $viewer, \DateTimeImmutable $now): array
    {
        return [
            'id'            => $sale->getId(),
            'soldAt'        => ApiDate::format($sale->getSoldAt()),
            'receivedAt'    => ApiDate::format($sale->getReceivedAt()),
            'shopCity'      => $sale->getShopCity(),
            'cashier'       => ['id' => $sale->getCashier() !== null ? (string) $sale->getCashier()->getId() : null, 'name' => $sale->getCashierName()],
            'paymentMethod' => $sale->getPaymentMethod(),
            'total'         => $sale->getTotal(),
            'itemsCount'    => $sale->getItemsCount(),
            'lines'         => array_map(static fn ($line) => [
                'label'     => $line->getLabel(),
                'quantity'  => $line->getQuantity(),
                'unitPrice' => $line->getUnitPrice(),
                'lineTotal' => $line->getLineTotal(),
            ], $sale->getLines()),
            'clockWasWrong' => abs($sale->getClockSkewSeconds()) > self::SKEW_WARNING_SECONDS,
            'cancelled'     => $sale->isCancelled() ? [
                'at'     => ApiDate::format($sale->getCancelledAt()),
                'by'     => $sale->getCancelledByName(),
                'reason' => $sale->getCancelReason(),
            ] : null,
            'canCancel'     => $this->recorder->canCancel($viewer, $sale, $now),
            // Caissière : heure à partir de laquelle un motif est obligatoire pour annuler
            'reasonRequiredFrom' => $viewer->isCashier() && !$sale->isCancelled()
                ? ApiDate::format(SaleRecorder::reasonRequiredFrom($sale))
                : null,
        ];
    }

    /**
     * Totaux d'une liste de ventes : ventes annulées comptées à part, jamais dans les montants.
     *
     * @param list<GestionSale> $sales
     *
     * @return array<string, mixed>
     */
    public static function summary(array $sales): array
    {
        $byPayment = array_fill_keys(GestionSale::PAYMENTS, 0);
        $byCashier = [];
        $count = $cancelled = $total = $items = 0;
        foreach ($sales as $sale) {
            if ($sale->isCancelled()) {
                ++$cancelled;
                continue;
            }
            ++$count;
            $total += $sale->getTotal();
            $items += $sale->getItemsCount();
            $byPayment[$sale->getPaymentMethod()] += $sale->getTotal();
            $key = $sale->getCashier() !== null ? (string) $sale->getCashier()->getId() : 'x-' . $sale->getCashierName();
            $byCashier[$key] ??= ['id' => $sale->getCashier() !== null ? (string) $sale->getCashier()->getId() : null, 'name' => $sale->getCashierName(), 'count' => 0, 'total' => 0];
            ++$byCashier[$key]['count'];
            $byCashier[$key]['total'] += $sale->getTotal();
        }
        usort($byCashier, static fn (array $a, array $b) => $b['total'] <=> $a['total']);

        return [
            'count'          => $count,
            'cancelledCount' => $cancelled,
            'total'          => $total,
            'itemsCount'     => $items,
            'byPayment'      => $byPayment,
            'byCashier'      => array_values($byCashier),
        ];
    }
}
