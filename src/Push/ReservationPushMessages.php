<?php

namespace App\Push;

use App\Entity\Admin;
use App\Entity\Reservation;
use App\Entity\ReservationPackagePhoto;
use App\Media\PrivateMediaStorage;

/**
 * Textes des notifications des réservations (contrat §2.11, P7), en français, heures du Cameroun (Africa/Douala).
 * Le client ne reçoit que la référence (jamais son téléphone) ; l'équipe reçoit aussi le nom et le montant.
 */
final class ReservationPushMessages
{
    private const TIMEZONE = 'Africa/Douala';
    private const NNBSP = "\u{202F}";
    /** Caractères d'une note interne montrés dans la notification. */
    private const NOTE_PREVIEW = 120;

    public function __construct(private readonly PrivateMediaStorage $media) {}

    // --- Équipe ---

    public function newReservation(Reservation $r): PushMessage
    {
        $where = $r->isPickup() ? 'Retrait à ' . $r->getShopCity() : 'Livraison à ' . $r->getDeliveryCityName();

        return $this->team($r, 'new_reservation', 'Nouvelle réservation', sprintf('%s · %s · %s · %s', $r->getRef(), $this->customer($r), self::fcfa($r->getTotal()), $where));
    }

    public function proofReceived(Reservation $r): PushMessage
    {
        $operator = match ($r->getPaymentOperator()) {
            'orange' => 'Orange Money',
            'mtn'    => 'MTN MoMo',
            default  => 'Mobile Money',
        };

        return $this->team($r, 'proof_received', 'Preuve de paiement à vérifier', sprintf('%s · %s · %s', $r->getRef(), $operator, self::fcfa($r->getTotal())), PushMessage::URGENCY_HIGH);
    }

    public function cancelledByClientAfterPayment(Reservation $r): PushMessage
    {
        return $this->team($r, 'reservation_cancelled', 'Réservation annulée par le client', sprintf('%s · paiement déjà validé (%s) : remboursement à prévoir.', $r->getRef(), self::fcfa($r->getTotal())), PushMessage::URGENCY_HIGH);
    }

    public function cancelledByClientWithProof(Reservation $r): PushMessage
    {
        return $this->team($r, 'reservation_cancelled', 'Réservation annulée par le client', sprintf('%s · preuve de paiement envoyée (%s) : à vérifier puis rembourser.', $r->getRef(), self::fcfa($r->getTotal())), PushMessage::URGENCY_HIGH);
    }

    public function receivedByClient(Reservation $r): PushMessage
    {
        $action = $r->isPickup() ? 'confirmez le retrait' : 'confirmez la livraison';

        return $this->team($r, 'package_received', 'Colis reçu par le client', sprintf('%s · %s confirme avoir reçu son colis : %s.', $r->getRef(), $this->customer($r), $action));
    }

    // --- Équipe : suivi de chaque événement (30/11/2026), le gérant et le vendeur concerné ---

    /** Preuve reçue, version du vendeur : seul le super admin la vérifie. */
    public function proofReceivedForSeller(Reservation $r): PushMessage
    {
        return $this->team($r, 'reservation_update', 'Preuve de paiement reçue', sprintf('%s · %s · %s · vérification par le gérant.', $r->getRef(), $this->customer($r), self::fcfa($r->getTotal())));
    }

    /** Annulée par le client sans paiement à vérifier : articles remis en vente. */
    public function cancelledByClientUnpaid(Reservation $r): PushMessage
    {
        return $this->team($r, 'reservation_cancelled', 'Réservation annulée par le client', sprintf('%s · %s · rien à rembourser : articles remis en vente.', $r->getRef(), $this->customer($r)));
    }

    /** Rappel envoyé au client : l'équipe peut le relancer. */
    public function teamExpiringSoon(Reservation $r, \DateTimeImmutable $now): PushMessage
    {
        $title = $r->getStatus() === Reservation::STATUS_PAYMENT_REJECTED ? 'Nouvelle preuve toujours attendue' : 'Paiement toujours attendu';

        return $this->team($r, 'reservation_update', $title, sprintf('%s · %s · %s · expire %s. Relancez le client si besoin.', $r->getRef(), $this->customer($r), self::fcfa($r->getTotal()), $this->dayAndTime($r->getExpiresAt(), $now, 'à ')));
    }

    public function teamExpired(Reservation $r): PushMessage
    {
        return $this->team($r, 'reservation_update', 'Réservation expirée', sprintf('%s · %s · délai de paiement dépassé : articles remis en vente.', $r->getRef(), $this->customer($r)));
    }

    public function teamPaymentValidated(Reservation $r, ?Admin $by): PushMessage
    {
        return $this->team($r, 'reservation_update', 'Paiement validé ✓', sprintf('%s · %s · %s · colis à préparer%s.', $r->getRef(), $this->customer($r), self::fcfa($r->getTotal()), self::by($by)));
    }

    public function teamPaymentRejected(Reservation $r, ?Admin $by): PushMessage
    {
        $reason = self::withoutFinalDots((string) $r->getRejectionReason());

        return $this->team($r, 'reservation_update', 'Paiement rejeté', sprintf('%s · %s · %s%s. Le client peut renvoyer sa preuve.', $r->getRef(), $this->customer($r), $reason !== '' ? $reason : 'preuve refusée', self::by($by)));
    }

    /** Étape du colis faite par un membre de l'équipe ; null pour un statut qui n'en est pas une. */
    public function teamStatusChanged(Reservation $r, ?Admin $by): ?PushMessage
    {
        $agency = $r->getAgency();
        [$title, $what] = match ($r->getStatus()) {
            Reservation::STATUS_PREPARING        => ['Colis en préparation', 'en préparation'],
            Reservation::STATUS_READY_FOR_PICKUP => ['Colis prêt en boutique 📦', 'prêt au retrait à ' . $r->getShopCity()],
            Reservation::STATUS_HANDED_TO_AGENCY => $agency !== null
                ? ['Colis remis à l’agence 📦', 'remis à ' . (string) ($agency['name'] ?? 'l’agence')]
                : ['Colis remis au livreur 📦', 'remis au livreur'],
            Reservation::STATUS_IN_DELIVERY      => ['Colis en route', $agency !== null ? 'en route vers ' . (string) $r->getDeliveryCityName() : 'le livreur est en route'],
            Reservation::STATUS_DELIVERED        => ['Colis livré ✓', 'livré au client'],
            Reservation::STATUS_PICKED_UP        => ['Colis retiré ✓', 'retiré à la boutique'],
            default                              => [null, null],
        };
        if ($title === null) {
            return null;
        }

        return $this->team($r, 'reservation_update', $title, sprintf('%s · %s · %s%s.', $r->getRef(), $this->customer($r), $what, self::by($by)));
    }

    public function teamCancelledByShop(Reservation $r, ?string $reason, ?Admin $by): PushMessage
    {
        $reason = self::withoutFinalDots((string) $reason);
        $body = sprintf('%s · %s · %s%s.', $r->getRef(), $this->customer($r), $reason !== '' ? $reason : 'articles remis en vente', self::by($by));
        if ($r->isRefundDue()) {
            $body .= ' Remboursement à prévoir.';
        }

        return $this->team($r, 'reservation_cancelled', 'Réservation annulée par la boutique', $body, $r->isRefundDue() ? PushMessage::URGENCY_HIGH : PushMessage::URGENCY_NORMAL);
    }

    public function refundSettled(Reservation $r, ?Admin $by): PushMessage
    {
        return $this->team($r, 'reservation_update', 'Remboursement effectué', sprintf('%s · %s · %s · remboursement clos%s.', $r->getRef(), $this->customer($r), self::fcfa($r->getTotal()), self::by($by)));
    }

    // --- Livreurs (01/12/2026) ---

    /** Livreurs de la ville : colis prêt pour une livraison à domicile, à prendre dans leur espace. */
    public function deliveryAvailable(Reservation $r): PushMessage
    {
        $district = trim((string) $r->getDistrict());

        return new PushMessage(
            'delivery_available',
            'Nouvelle livraison 🛵',
            sprintf('%s · %s · %s · colis prêt à la boutique.', $r->getRef(), $district !== '' ? $district : $r->getShopCity(), $this->customer($r)),
            '/admin/livraisons/' . $r->getRef(),
            $r->getRef(),
            null,
            'courier-' . $r->getRef(),
            PushMessage::DEFAULT_TTL,
            PushMessage::URGENCY_HIGH,
            $r->getRef(),
        );
    }

    public function teamDeliveryTaken(Reservation $r, Admin $courier): PushMessage
    {
        return $this->team($r, 'reservation_update', 'Livraison prise en charge', sprintf('%s · %s · prise par %s (livreur).', $r->getRef(), $this->customer($r), $courier->getName()));
    }

    public function teamDeliveryReleased(Reservation $r, Admin $courier): PushMessage
    {
        return $this->team($r, 'reservation_update', 'Livraison de nouveau libre', sprintf('%s · %s · rendue par %s : un autre livreur peut la prendre.', $r->getRef(), $this->customer($r), $courier->getName()));
    }

    /** Note interne d'un membre de l'équipe (texte raccourci : la notification reste petite). */
    public function internalNote(Reservation $r, Admin $by, string $text): PushMessage
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) > self::NOTE_PREVIEW) {
            $text = rtrim(mb_substr($text, 0, self::NOTE_PREVIEW - 1)) . '…';
        }

        return $this->team($r, 'reservation_update', 'Note interne · ' . $r->getRef(), sprintf('%s : %s', $by->getName(), $text));
    }

    // --- Client ---

    public function paymentValidated(Reservation $r): PushMessage
    {
        return $this->client($r, 'payment_validated', 'Paiement validé ✓', sprintf('%s est confirmée. Nous préparons votre colis.', $r->getRef()));
    }

    public function paymentRejected(Reservation $r, \DateTimeImmutable $now): PushMessage
    {
        $reason = self::withoutFinalDots((string) $r->getRejectionReason());

        return $this->client(
            $r,
            'payment_rejected',
            'Paiement non validé',
            sprintf('%s : %s. Renvoyez votre preuve avant %s.', $r->getRef(), $reason, $this->dayAndTime($r->getExpiresAt(), $now)),
            PushMessage::URGENCY_HIGH,
            $this->untilDeadline($r, $now),
        );
    }

    /** Colis prêt (photos envoyées) : photo du colis dans la notification. */
    public function packageReady(Reservation $r, \DateTimeImmutable $now): PushMessage
    {
        $agency = $r->getAgency();
        $body = match (true) {
            $r->isPickup()    => sprintf('%s vous attend à la boutique de %s. Voyez la photo de votre colis.', $r->getRef(), $r->getShopCity()),
            $agency !== null  => sprintf('%s a été remis à %s. Voyez la photo de votre colis.', $r->getRef(), (string) ($agency['name'] ?? 'l’agence')),
            default           => sprintf('%s est emballé, le livreur part bientôt. Voyez la photo de votre colis.', $r->getRef()),
        };
        $photo = $r->getPackagePhotos()->first();
        $image = $photo instanceof ReservationPackagePhoto && $photo->getId() !== null ? $this->media->packagePhotoPushUrl((int) $photo->getId(), $now) : null;

        return new PushMessage('package_ready', 'Votre colis est prêt 📦', $body, '/reservations/' . $r->getRef() . '#colis', $r->getRef(), $image, $r->getRef(), topic: $r->getRef());
    }

    public function inDelivery(Reservation $r): PushMessage
    {
        $body = $r->getAgency() !== null
            ? sprintf('%s part vers %s.', $r->getRef(), (string) $r->getDeliveryCityName())
            : sprintf('%s : le livreur est en route.', $r->getRef());

        return $this->client($r, 'in_delivery', 'Votre colis est en route', $body);
    }

    public function delivered(Reservation $r): PushMessage
    {
        return $r->getStatus() === Reservation::STATUS_PICKED_UP
            ? $this->client($r, 'delivered', 'Colis retiré ✓', sprintf('%s a été retiré à la boutique. Merci pour votre confiance !', $r->getRef()))
            : $this->client($r, 'delivered', 'Colis livré ✓', sprintf('%s a été livré. Merci pour votre confiance !', $r->getRef()));
    }

    public function expiringSoon(Reservation $r, \DateTimeImmutable $now): PushMessage
    {
        $when = $this->dayAndTime($r->getExpiresAt(), $now, 'à ');
        $body = $r->getStatus() === Reservation::STATUS_PAYMENT_REJECTED
            ? sprintf('%s expire %s. Renvoyez votre preuve de paiement.', $r->getRef(), $when)
            : sprintf('%s expire %s. Payez pour garder vos articles.', $r->getRef(), $when);

        return $this->client($r, 'expiring_soon', 'Votre réservation expire bientôt', $body, PushMessage::URGENCY_HIGH, $this->untilDeadline($r, $now));
    }

    public function cancelledByShop(Reservation $r, ?string $reason): PushMessage
    {
        $reason = self::withoutFinalDots((string) $reason);
        $body = $reason !== ''
            ? sprintf('%s a été annulée par la boutique : %s.', $r->getRef(), $reason)
            : sprintf('%s a été annulée par la boutique.', $r->getRef());
        if ($r->isRefundDue()) {
            $body .= $r->getPaidAt() !== null
                ? ' La boutique vous contacte pour le remboursement.'
                : ' Si vous avez payé, la boutique vous contacte pour le remboursement.';
        }

        return $this->client($r, 'reservation_cancelled', 'Réservation annulée', $body, PushMessage::URGENCY_HIGH);
    }

    private function client(Reservation $r, string $type, string $title, string $body, string $urgency = PushMessage::URGENCY_NORMAL, int $ttl = PushMessage::DEFAULT_TTL): PushMessage
    {
        return new PushMessage($type, $title, $body, '/reservations/' . $r->getRef(), $r->getRef(), null, $r->getRef(), $ttl, $urgency, $r->getRef());
    }

    private function team(Reservation $r, string $type, string $title, string $body, string $urgency = PushMessage::URGENCY_NORMAL): PushMessage
    {
        return new PushMessage($type, $title, $body, '/admin/reservations/' . $r->getRef(), $r->getRef(), null, 'admin-' . $r->getRef(), PushMessage::DEFAULT_TTL, $urgency, $r->getRef());
    }

    private function customer(Reservation $r): string
    {
        return trim($r->getCustomerFirstName() . ' ' . $r->getCustomerLastName());
    }

    /** « (par Junior Mbarga) » : qui a fait l'action, pour le reste de l'équipe. */
    private static function by(?Admin $admin): string
    {
        $name = $admin !== null ? trim($admin->getName()) : '';

        return $name !== '' ? ' (par ' . $name . ')' : '';
    }

    /** Jusqu'à l'échéance (une minute au moins) : un rappel arrivé trop tard ne sert à rien. */
    private function untilDeadline(Reservation $r, \DateTimeImmutable $now): int
    {
        return max(60, min(PushMessage::DEFAULT_TTL, $r->getExpiresAt()->getTimestamp() - $now->getTimestamp()));
    }

    /** « 18 h 30 », « demain 9 h 05 », « le 19/11 à 9 h 05 » (heure du Cameroun). `$at` : « à » devant l'heure seule. */
    private function dayAndTime(\DateTimeImmutable $date, \DateTimeImmutable $now, string $at = ''): string
    {
        $tz = new \DateTimeZone(self::TIMEZONE);
        $local = $date->setTimezone($tz);
        $today = $now->setTimezone($tz)->setTime(0, 0);
        $days = (int) $today->diff($local->setTime(0, 0))->format('%r%a');
        $time = $local->format('G') . self::NNBSP . 'h' . self::NNBSP . $local->format('i');

        return match ($days) {
            0       => $at . $time,
            1       => 'demain ' . $at . $time,
            default => 'le ' . $local->format('d/m') . ' à ' . $time,
        };
    }

    /** Motif sans espaces ni points finaux (Unicode : « déjà. » garde son « à »). */
    private static function withoutFinalDots(string $text): string
    {
        return preg_replace('/[\s.\x{00A0}\x{202F}]+$/u', '', $text) ?? $text;
    }

    private static function fcfa(int $amount): string
    {
        return number_format($amount, 0, ',', self::NNBSP) . self::NNBSP . 'FCFA';
    }
}
