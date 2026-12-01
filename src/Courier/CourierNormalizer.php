<?php

namespace App\Courier;

use App\Api\ApiDate;
use App\Entity\Admin;
use App\Entity\Reservation;
use App\Reservation\ReservationNormalizer;

/**
 * Livraison vue par un livreur (01/12/2026) : de quoi la récupérer et la remettre, rien de plus (pas de paiement, pas
 * de preuve, pas de notes internes).
 */
final class CourierNormalizer
{
    public function __construct(private readonly ReservationNormalizer $reservations) {}

    /**
     * Ligne de la liste.
     *
     * @return array<string, mixed>
     */
    public function row(Reservation $r, Admin $courier, \DateTimeImmutable $now): array
    {
        $photo = $this->reservations->packagePhotos($r, $now)[0]['thumbnailUrl'] ?? null;
        $items = 0;
        foreach ($r->getItems() as $item) {
            $items += $item->getQuantity();
        }

        return [
            'ref'             => (string) $r->getRef(),
            'status'          => $r->getStatus(),
            'mine'            => $r->getCourier()?->getId() === $courier->getId(),
            'city'            => $r->getShopCity(),
            'district'        => (string) $r->getDistrict(),
            'landmark'        => (string) $r->getLandmark(),
            'customerName'    => $this->customerName($r),
            'itemsCount'      => $items,
            'amountToCollect' => $this->amountToCollect($r),
            'hasLocation'     => $r->getDeliveryLocation() !== null,
            'packagePhoto'    => $photo,
            'readyAt'         => $r->getPackageReadyAt() !== null ? ApiDate::format($r->getPackageReadyAt()) : null,
            'takenAt'         => $r->getCourierTakenAt() !== null ? ApiDate::format($r->getCourierTakenAt()) : null,
            'updatedAt'       => ApiDate::format($r->getUpdatedAt()),
        ];
    }

    /**
     * Fiche complète : client, adresse, position, articles, photos du colis, montant à encaisser.
     *
     * @return array<string, mixed>
     */
    public function detail(Reservation $r, Admin $courier, \DateTimeImmutable $now): array
    {
        $location = $r->getDeliveryLocation();
        $recipientPhone = $r->getRecipientPhone();

        return $this->row($r, $courier, $now) + [
            'customerPhone'      => $r->getCustomerPhone(),
            'recipientName'      => $r->getRecipientName(),
            'recipientPhone'     => $recipientPhone !== null && $recipientPhone !== $r->getCustomerPhone() ? $recipientPhone : null,
            'notes'              => $r->getNotes(),
            'location'           => $location !== null ? $location + [
                'mapsUrl'       => sprintf('https://www.google.com/maps/search/?api=1&query=%s,%s', $location['lat'], $location['lng']),
                'directionsUrl' => sprintf('https://www.google.com/maps/dir/?api=1&destination=%s,%s', $location['lat'], $location['lng']),
            ] : null,
            'items'              => $this->reservations->items($r),
            'packagePhotos'      => $this->reservations->packagePhotos($r, $now),
            'deliveryFee'        => $r->getDeliveryFee(),
            'deliveryFeePayment' => $r->getDeliveryFeePayment(),
        ];
    }

    private function customerName(Reservation $r): string
    {
        return trim($r->getCustomerFirstName() . ' ' . $r->getCustomerLastName());
    }

    /** Frais de livraison payés à la remise (réglage de la boutique) : à encaisser par le livreur. */
    private function amountToCollect(Reservation $r): int
    {
        return $r->getDeliveryFeePayment() === 'on_delivery' ? $r->getDeliveryFee() : 0;
    }
}
