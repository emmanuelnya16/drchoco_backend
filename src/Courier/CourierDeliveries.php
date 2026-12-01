<?php

namespace App\Courier;

use App\Admin\Reservation\AdminReservationActions;
use App\Api\ApiException;
use App\Audit\AuditLog;
use App\Entity\Admin;
use App\Entity\Reservation;
use App\Repository\ReservationRepository;
use App\Reservation\ReservationLifecycle;
use App\Reservation\ReservationNotifier;

/**
 * Espace des livreurs (01/12/2026). Un livreur voit les livraisons à domicile de sa ville dont le colis est prêt
 * (paiement validé, photos du colis envoyées) ; plusieurs livreurs par ville : le premier qui touche « Je la prends »
 * l'a, elle disparaît chez les autres. Il marque ensuite « En route » puis « Livré » : le client et l'équipe sont
 * prévenus à chaque fois (mêmes étapes que l'administration, App\Admin\Reservation\AdminReservationActions::advance).
 * Avant de partir, il peut la rendre : elle redevient libre et les autres livreurs sont prévenus.
 */
final class CourierDeliveries
{
    /** Livraisons remises montrées dans « Livrées ». */
    private const DONE_DAYS = 7;

    public function __construct(
        private readonly ReservationRepository $reservations,
        private readonly ReservationLifecycle $lifecycle,
        private readonly AdminReservationActions $actions,
        private readonly ReservationNotifier $notifier,
        private readonly AuditLog $audit,
    ) {}

    /** @return array{available: list<Reservation>, mine: list<Reservation>, done: list<Reservation>} */
    public function board(Admin $courier): array
    {
        $city = (string) $courier->getCity();
        $since = $this->lifecycle->now()->modify(sprintf('-%d days', self::DONE_DAYS));

        return [
            'available' => $city !== '' ? $this->reservations->availableHomeDeliveries($city) : [],
            'mine'      => $this->reservations->courierOpenDeliveries($courier),
            'done'      => $this->reservations->courierDoneDeliveries($courier, $since),
        ];
    }

    /** Livraison visible par ce livreur : libre dans sa ville, ou prise par lui. Sinon 404 (jamais celles des autres). */
    public function find(Admin $courier, string $ref): Reservation
    {
        $reservation = $this->reservations->findByRef($ref);
        if ($reservation === null || !$this->canSee($courier, $reservation)) {
            throw ApiException::notFound('DELIVERY_NOT_FOUND', 'Cette livraison est introuvable ou a été prise par un autre livreur.');
        }

        return $reservation;
    }

    public function canSee(Admin $courier, Reservation $r): bool
    {
        if ($r->getCourier() !== null) {
            return $r->getCourier()->getId() === $courier->getId();
        }

        return $r->isHomeDelivery() && $r->getShopCity() === $courier->getCity() && $r->getStatus() === Reservation::STATUS_HANDED_TO_AGENCY;
    }

    /** « Je la prends » : à lui seul, si personne ne l'a prise entre-temps (409 sinon). */
    public function take(Admin $courier, Reservation $reservation): void
    {
        $taken = $this->lifecycle->locked($reservation, function (Reservation $r, \DateTimeImmutable $now) use ($courier): bool {
            if ($r->getCourier() !== null) {
                if ($r->getCourier()->getId() === $courier->getId()) {
                    return false; // déjà à lui (double appui)
                }
                throw new ApiException(409, 'DELIVERY_TAKEN', 'Un autre livreur a déjà pris cette livraison.');
            }
            if (!$r->isHomeDelivery() || $r->getShopCity() !== $courier->getCity() || $r->getStatus() !== Reservation::STATUS_HANDED_TO_AGENCY) {
                throw new ApiException(409, 'DELIVERY_NOT_AVAILABLE', 'Cette livraison n’est plus à prendre.', ['status' => $r->getStatus()]);
            }
            $r->setCourier($courier, $now);

            return true;
        });
        if ($taken) {
            $this->audit->record('delivery.taken', $courier, ['ref' => $reservation->getRef()]);
            $this->notifier->deliveryTaken($reservation, $courier);
        }
    }

    /** « Rendre la livraison » : seulement avant d'être parti ; elle redevient libre pour les autres livreurs. */
    public function release(Admin $courier, Reservation $reservation): void
    {
        $released = $this->lifecycle->locked($reservation, function (Reservation $r) use ($courier): bool {
            $this->assertMine($courier, $r);
            if ($r->getStatus() !== Reservation::STATUS_HANDED_TO_AGENCY) {
                throw new ApiException(409, 'DELIVERY_ALREADY_STARTED', 'Vous êtes déjà en route : terminez la livraison, ou appelez la boutique.', ['status' => $r->getStatus()]);
            }
            $r->setCourier(null, null);

            return true;
        });
        if ($released) {
            $this->audit->record('delivery.released', $courier, ['ref' => $reservation->getRef()]);
            $this->notifier->deliveryReleased($reservation, $courier);
        }
    }

    /** « Je pars livrer » : le colis est en route (client et équipe prévenus). */
    public function start(Admin $courier, Reservation $reservation): void
    {
        $this->assertMine($courier, $reservation);
        $this->actions->advance($courier, $reservation, Reservation::STATUS_IN_DELIVERY, null);
    }

    /** « Livré » : remis au client (client et équipe prévenus, MALOWS de l'achat versés). */
    public function deliver(Admin $courier, Reservation $reservation): void
    {
        $this->assertMine($courier, $reservation);
        $this->actions->advance($courier, $reservation, Reservation::STATUS_DELIVERED, null);
    }

    private function assertMine(Admin $courier, Reservation $r): void
    {
        if ($r->getCourier()?->getId() !== $courier->getId()) {
            throw new ApiException(409, 'DELIVERY_NOT_YOURS', 'Prenez d’abord cette livraison (« Je la prends »).');
        }
    }
}
