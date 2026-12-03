<?php

namespace App\Reservation;

use App\Api\ApiDate;
use App\Entity\Reservation;
use App\Entity\ReservationEvent;
use App\Entity\ReservationItem;
use App\Media\PrivateMediaStorage;
use App\Settings\PublicSettingsProvider;

/**
 * Réservation telle que le front l'attend (src/lib/api/schemas/reservation.ts, contrat §10.4), avec les
 * ajouts de la P5 : `shopCity`, `pickupShop`, `deliveryFeePayment`, prix de l'agence ; et de la P6 : photos du
 * colis (`packagePhotos`, `packageReadyAt`, `packagePhotoThumb`) ; des acomptes (02/12/2026) : bloc `payment`.
 */
final class ReservationNormalizer
{
    public function __construct(
        private readonly PrivateMediaStorage $media,
        private readonly PublicSettingsProvider $settings,
    ) {}

    /** @return array<string, mixed> fiche complète */
    public function detail(Reservation $r, \DateTimeImmutable $now): array
    {
        $data = [
            'ref'                => $r->getRef(),
            'status'             => $r->getStatus(),
            'receptionMode'      => $r->getReceptionMode(),
            'city'               => $this->city($r),
            'shopCity'           => $r->getShopCity(),
            'items'              => array_map($this->item(...), $r->getItems()->toArray()),
            'subtotal'           => $r->getSubtotal(),
            'deliveryFee'        => $r->getDeliveryFee(),
            'total'              => $r->getTotal(),
            'amount'             => ['subtotal' => $r->getSubtotal(), 'deliveryFee' => $r->getDeliveryFee(), 'total' => $r->getTotal()],
            'deliveryFeePayment' => $r->getDeliveryFeePayment(),
            'createdAt'          => ApiDate::format($r->getCreatedAt()),
            'updatedAt'          => ApiDate::format($r->getUpdatedAt()),
            'expiresAt'          => ApiDate::format($r->getExpiresAt()),
            'serverTime'         => ApiDate::format($now),
            'cancellable'        => $r->isCancellableByClient(),
            'cancelDeadline'     => null,
            'timeline'           => array_map($this->event(...), $r->getEvents()->toArray()),
            'payment'            => $this->payment($r),
            'packagePhotos'      => $this->packagePhotos($r, $now),
            'packageReadyAt'     => $r->getPackageReadyAt() !== null ? ApiDate::format($r->getPackageReadyAt()) : null,
            'customer'           => [
                'firstName' => $r->getCustomerFirstName(),
                'lastName'  => $r->getCustomerLastName(),
                'phone'     => $r->getCustomerPhone(),
            ],
        ];
        // « J'ai bien reçu mon colis » : bouton proposé au client, puis date de sa confirmation (champs absents sinon)
        if ($r->canClientConfirmReceipt()) {
            $data['canConfirmReceipt'] = true;
        }
        if ($r->getCustomerReceivedAt() !== null) {
            $data['customerReceivedAt'] = ApiDate::format($r->getCustomerReceivedAt());
        }
        // Pièces du portefeuille utilisées : réduction déjà retirée de `total` (champs absents sans pièces)
        if ($r->getCoinsUsed() > 0) {
            $data['coinsUsed'] = $r->getCoinsUsed();
            $data['coinsDiscount'] = $r->getCoinsDiscount();
            $data['amount']['coinsDiscount'] = $r->getCoinsDiscount();
        }

        if ($r->isPickup()) {
            $data['pickupShop'] = $r->getPickupShop();
        } else {
            $agency = $r->getAgency();
            if ($agency !== null) {
                $data['agency'] = $agency;
            } else {
                $data['address'] = ['district' => (string) $r->getDistrict(), 'landmark' => (string) $r->getLandmark()];
            }
            $data['deliveryAddress'] = array_filter([
                'city'           => (string) $r->getDeliveryCityName(),
                'quarter'        => $agency !== null ? (string) ($agency['name'] ?? '') : (string) $r->getDistrict(),
                'district'       => $r->getDistrict(),
                'landmark'       => $r->getLandmark(),
                'agencyId'       => $r->getAgencyId(),
                'agencyName'     => $agency['name'] ?? null,
                'recipientName'  => $r->getRecipientName(),
                'recipientPhone' => (string) $r->getRecipientPhone(),
            ], fn ($v) => $v !== null);
        }

        if ($r->getNotes() !== null) {
            $data['notes'] = $r->getNotes();
        }

        $proof = $r->latestProof();
        if ($proof !== null) {
            $data['proof'] = array_filter([
                'thumbnailUrl'  => $this->media->proofUrl((int) $proof->getId(), $now),
                'uploadedAt'    => ApiDate::format($proof->getUploadedAt()),
                'sha256'        => $proof->getSha256(),
                'operator'      => $proof->getOperator(),
                'payerPhone'    => $proof->getPayerPhone(),
                'transactionId' => $proof->getTransactionId(),
                // Paiement prouvé : tout le total, l'acompte ou le reste, et le montant attendu (02/12/2026)
                'kind'          => $proof->getKind(),
                'amount'        => $proof->getAmount(),
            ], fn ($v) => $v !== null);
        }

        // Preuve refusée : premier paiement (payment_rejected), ou reste après l'acompte (retour à deposit_paid)
        if (\in_array($r->getStatus(), [Reservation::STATUS_PAYMENT_REJECTED, Reservation::STATUS_DEPOSIT_PAID], true) && $r->getRejectionReason() !== null) {
            $data['rejection'] = [
                'reason'     => $r->getRejectionReason(),
                'rejectedAt' => ApiDate::format($r->getRejectedAt() ?? $r->getUpdatedAt()),
            ];
            $data['rejectionReason'] = $r->getRejectionReason();
        }

        return $data;
    }

    /** @return array<string, mixed> ligne de l'historique (GET /reservations?scope=) */
    public function listItem(Reservation $r, \DateTimeImmutable $now): array
    {
        $data = [
            'ref'           => $r->getRef(),
            'status'        => $r->getStatus(),
            'createdAt'     => ApiDate::format($r->getCreatedAt()),
            'updatedAt'     => ApiDate::format($r->getUpdatedAt()),
            'serverTime'    => ApiDate::format($now),
            'amount'        => ['total' => $r->getTotal()],
            'itemsCount'    => $r->itemsCount(),
            'itemsPreview'  => array_map(
                fn (ReservationItem $i) => ['image' => $i->getImage(), 'name' => $i->getProductName()],
                \array_slice($r->getItems()->toArray(), 0, 3),
            ),
            'packagePhotoThumb' => $this->packagePhotos($r, $now)[0]['thumbnailUrl'] ?? null,
            'receptionMode'     => $r->getReceptionMode(),
            'city'              => $this->city($r),
            'shopCity'          => $r->getShopCity(),
        ];
        if ($r->isPaymentDue()) {
            $data['expiresAt'] = ApiDate::format($r->getExpiresAt());
        }
        // Acompte validé, reste à payer : montants de la carte (« Reste 35 600 FCFA avant le … »)
        if ($r->hasDeposit() && !$r->isFinal()) {
            $data['amountPaid'] = $r->getAmountPaid();
            $data['balanceDue'] = $r->balanceDue();
            // Preuve du reste refusée : la carte propose « Renvoyer ma preuve »
            if ($r->getStatus() === Reservation::STATUS_DEPOSIT_PAID && $r->getRejectionReason() !== null) {
                $data['balanceRejected'] = true;
            }
        }
        if (\in_array($r->getStatus(), [Reservation::STATUS_EXPIRED, Reservation::STATUS_CANCELLED], true)) {
            $reached = $this->reachedStatus($r);
            if ($reached !== null) {
                $data['reachedStatus'] = $reached;
            }
            // Acompte perdu (reste non payé à temps, annulation par le client) : MALOWS donnés à la place
            if ($r->getDepositCredit() !== null) {
                $data['depositCredit'] = $r->getDepositCredit();
            }
        }

        return $data;
    }

    /** Articles de la réservation (même forme que la fiche du client), pour l'espace des livreurs. @return list<array<string, mixed>> */
    public function items(Reservation $r): array
    {
        return array_map($this->item(...), $r->getItems()->toArray());
    }

    /**
     * Photos du colis prêt, par liens signés (contrat §2.9 : URL complètes, valables 1 h).
     *
     * @return list<array{id: string, url: string, thumbnailUrl: string, width: int, height: int, takenAt: string}>
     */
    public function packagePhotos(Reservation $r, \DateTimeImmutable $now): array
    {
        $photos = [];
        foreach ($r->getPackagePhotos() as $photo) {
            // Pas de miniature générée (pas d'extension GD) : la photo elle-même, déjà réduite par le front.
            $url = $this->media->packagePhotoUrl((int) $photo->getId(), $now);
            $photos[] = [
                'id'           => (string) $photo->getId(),
                'url'          => $url,
                'thumbnailUrl' => $url,
                'width'        => $photo->getWidth(),
                'height'       => $photo->getHeight(),
                'takenAt'      => ApiDate::format($photo->getTakenAt()),
            ];
        }

        return $photos;
    }

    /**
     * Paiement de la réservation (acomptes, 02/12/2026) :
     *  - `stage` : `first` (premier paiement attendu), `balance` (acompte validé, reste attendu), `paid` (tout payé) ;
     *  - `percent` : part choisie au premier paiement (null : pas encore choisie) ;
     *  - `amountPaid`, `balanceDue` : déjà validé, reste à payer ; `balanceDueAt` : date limite du reste ;
     *  - `depositCredit` : MALOWS donnés à la place de l'acompte perdu (null sinon) ; `depositAmount` : acompte validé
     *    (même une fois le reste payé ; null sans acompte) ;
     *  - `choices` : au premier paiement seulement, parts proposées et montant exact de chacune (arrondi du serveur).
     *
     * @return array<string, mixed>
     */
    private function payment(Reservation $r): array
    {
        $payment = [
            'stage'         => $r->paymentStage(),
            'percent'       => $r->getDepositPercent(),
            'amountPaid'    => $r->paidSoFar(),
            'balanceDue'    => $r->balanceDue(),
            'balanceDueAt'  => ApiDate::format($r->getBalanceDueAt()),
            'depositCredit' => $r->getDepositCredit(),
            'depositAmount' => $r->validatedDeposit() > 0 ? $r->validatedDeposit() : null,
        ];
        if ($payment['stage'] === 'first' && !$r->isFinal()) {
            $choices = [];
            foreach ($this->settings->depositRules()->choices as $percent) {
                $amount = DepositRules::amountFor($r->getTotal(), $percent);
                if ($percent < 100 && $amount >= $r->getTotal()) {
                    continue; // petit total : la part revient au total, seul « 100 % » est proposé
                }
                $choices[] = ['percent' => $percent, 'amount' => $amount];
            }
            $payment['choices'] = $choices;
        }

        return $payment;
    }

    /**
     * Réservation expirée ou annulée : dernière étape du parcours atteinte avant l'arrêt (barre de progression du
     * front). Un rejet du paiement compte comme « paiement envoyé » (même règle que reachedStatusFromTimeline) ; un
     * acompte validé (puis reste rejeté) comme « acompte payé ».
     */
    private function reachedStatus(Reservation $r): ?string
    {
        $path = $r->isPickup()
            ? [Reservation::STATUS_RESERVED, Reservation::STATUS_PENDING_VALIDATION, Reservation::STATUS_DEPOSIT_PAID, Reservation::STATUS_CONFIRMED, Reservation::STATUS_PREPARING, Reservation::STATUS_READY_FOR_PICKUP, Reservation::STATUS_PICKED_UP]
            : [Reservation::STATUS_RESERVED, Reservation::STATUS_PENDING_VALIDATION, Reservation::STATUS_DEPOSIT_PAID, Reservation::STATUS_CONFIRMED, Reservation::STATUS_PREPARING, Reservation::STATUS_HANDED_TO_AGENCY, Reservation::STATUS_IN_DELIVERY, Reservation::STATUS_DELIVERED];
        $events = $r->getEvents()->toArray();
        for ($i = \count($events) - 1; $i >= 0; --$i) {
            $event = $events[$i];
            if (!$event instanceof ReservationEvent) {
                continue;
            }
            $status = $event->getStatus() === Reservation::STATUS_PAYMENT_REJECTED ? Reservation::STATUS_PENDING_VALIDATION : $event->getStatus();
            if (\in_array($status, $path, true)) {
                return $status;
            }
        }

        return null;
    }

    /** Ville affichée : destination pour une livraison, boutique pour un retrait. */
    private function city(Reservation $r): string
    {
        return $r->isPickup() ? $r->getShopCity() : (string) $r->getDeliveryCityName();
    }

    /** @return array<string, mixed> */
    private function item(ReservationItem $i): array
    {
        return [
            'id'        => (string) $i->getId(),
            'productId' => $i->getProductId(),
            'slug'      => $i->getProductSlug(),
            'name'      => $i->getProductName(),
            'image'     => $i->getImage(),
            'variantId' => $i->getVariantId(),
            'size'      => $i->getSize(),
            'colorName' => $i->getColorName(),
            'colorCode' => $i->getColorCode(),
            'colorHex'  => $i->getColorHex(),
            'unitPrice' => $i->getUnitPrice(),
            'quantity'  => $i->getQuantity(),
            'city'      => $i->getCity(),
        ];
    }

    /** @return array<string, mixed> */
    private function event(ReservationEvent $e): array
    {
        return array_filter([
            'status' => $e->getStatus(),
            'at'     => ApiDate::format($e->getAt()),
            'note'   => $e->getNote(),
            'actor'  => $e->getActor(),
        ], fn ($v) => $v !== null);
    }
}
