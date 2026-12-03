<?php

namespace App\Reservation;

use App\Account\PhoneNumber;
use App\Admin\Reservation\ReservationScope;
use App\Entity\Admin;
use App\Entity\Reservation;
use App\Entity\ReservationEvent;
use App\Push\PushMessage;
use App\Push\PushQueue;
use App\Push\ReservationPushMessages;
use App\Repository\AdminRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Événements des réservations : écrits dans le journal de l'application et, depuis la P7, notifications push
 * mises en file (ReservationPushMessages pour les textes, PushQueue pour la file).
 *  - équipe (30/11/2026) : CHAQUE événement d'une réservation, pour les super admins (propriétaire, gérants) et
 *    les vendeurs concernés (ceux qui voient la réservation, règle P6), jamais pour l'auteur de l'action :
 *    nouvelle réservation, preuve reçue, rappel et expiration, annulation (client ou boutique), paiement validé
 *    ou rejeté, étapes du colis, colis reçu selon le client, remboursement clos, note interne ;
 *  - livreurs (01/12/2026) : colis prêt pour une livraison à domicile de leur ville (« Nouvelle livraison »), et de
 *    nouveau quand un livreur rend une livraison ; l'équipe sait quand un livreur prend ou rend une livraison ;
 *  - client : paiement validé ou rejeté, colis prêt (avec sa photo), en route, livré ou retiré, bientôt expirée,
 *    annulée par la boutique ; acomptes (02/12/2026) : acompte validé, rappel du reste, acompte rendu en MALOWS.
 * Appelé après l'enregistrement : une panne ici n'annule jamais l'action.
 */
class ReservationNotifier
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly PushQueue $push,
        private readonly ReservationPushMessages $messages,
        private readonly AdminRepository $admins,
        private readonly ClockInterface $clock,
    ) {}

    public function created(Reservation $r): void
    {
        $this->log('Nouvelle réservation', $r, ['total' => $r->getTotal(), 'shopCity' => $r->getShopCity()]);
        $this->toTeam($r, fn () => $this->messages->newReservation($r));
    }

    /** Preuve reçue : « à vérifier » pour les super admins, pour information aux vendeurs concernés. */
    public function proofReceived(Reservation $r): void
    {
        $this->log('Preuve de paiement reçue', $r, ['operator' => $r->getPaymentOperator()]);
        $this->toTeam($r, fn () => $this->messages->proofReceived($r), forSellers: fn () => $this->messages->proofReceivedForSeller($r));
    }

    public function expiringSoon(Reservation $r): void
    {
        $this->log('Réservation bientôt expirée (rappel au client)', $r, ['expiresAt' => $r->getExpiresAt()->format(\DATE_ATOM)]);
        $this->toClient($r, fn () => $this->messages->expiringSoon($r, $this->now()));
        $this->toTeam($r, fn () => $this->messages->teamExpiringSoon($r, $this->now()));
    }

    public function expired(Reservation $r): void
    {
        $this->log('Réservation expirée, articles remis en vente', $r, ['depositCredit' => $r->getDepositCredit()]);
        if ($r->getDepositCredit() !== null) {
            $this->toClient($r, fn () => $this->messages->depositKept($r));
        }
        $this->toTeam($r, fn () => $this->messages->teamExpired($r));
    }

    /** Rappel du reste à payer, 2 jours avant la date limite (client seulement). */
    public function balanceDueSoon(Reservation $r): void
    {
        $this->log('Reste à payer bientôt (rappel au client)', $r, ['expiresAt' => $r->getExpiresAt()->format(\DATE_ATOM), 'balance' => $r->balanceDue()]);
        $this->toClient($r, fn () => $this->messages->balanceDueSoon($r, $this->now()));
    }

    public function cancelledByClient(Reservation $r): void
    {
        $this->log('Réservation annulée par le client', $r);
        // Rien à rembourser : articles remis en vente. Sinon (paiement validé, ou preuve envoyée et jamais examinée) :
        // la boutique doit vérifier et rembourser.
        $this->toTeam($r, fn () => match (true) {
            $r->getDepositCredit() !== null => $this->messages->cancelledByClientDepositKept($r),
            !$r->isRefundDue()       => $this->messages->cancelledByClientUnpaid($r),
            $r->getPaidAt() !== null => $this->messages->cancelledByClientAfterPayment($r),
            default                  => $this->messages->cancelledByClientWithProof($r),
        });
    }

    /** « J'ai bien reçu mon colis » : l'équipe (et le vendeur concerné) confirme à son tour, si ce n'est pas déjà fait. */
    public function receivedByClient(Reservation $r): void
    {
        $this->log('Réception du colis confirmée par le client', $r);
        if (!$r->isFinal()) {
            $this->toTeam($r, fn () => $this->messages->receivedByClient($r));
        }
    }

    /** `$by` : membre de l'équipe qui a validé (il n'est pas notifié de sa propre action). */
    public function paymentValidated(Reservation $r, ?Admin $by = null): void
    {
        if ($r->getStatus() === Reservation::STATUS_DEPOSIT_PAID) {
            $this->log('Acompte validé par la boutique', $r, ['amountPaid' => $r->getAmountPaid(), 'total' => $r->getTotal()]);
            $this->toClient($r, fn () => $this->messages->depositValidated($r, $this->now()));
            $this->toTeam($r, fn () => $this->messages->teamDepositValidated($r, $by, $this->now()), $by);

            return;
        }
        $this->log('Paiement validé par la boutique', $r, ['total' => $r->getTotal()]);
        $this->toClient($r, fn () => $this->messages->paymentValidated($r));
        $this->toTeam($r, fn () => $this->messages->teamPaymentValidated($r, $by), $by);
    }

    public function paymentRejected(Reservation $r, ?Admin $by = null): void
    {
        $this->log('Paiement rejeté par la boutique', $r, ['expiresAt' => $r->getExpiresAt()->format(\DATE_ATOM)]);
        $this->toClient($r, fn () => $this->messages->paymentRejected($r, $this->now()));
        $this->toTeam($r, fn () => $this->messages->teamPaymentRejected($r, $by), $by);
    }

    /**
     * Étape de la boutique. Client : colis prêt (avec photos), en route, livré ou retiré (rien pour la préparation).
     * Équipe : toutes les étapes, préparation comprise.
     */
    public function statusChanged(Reservation $r, ?Admin $by = null): void
    {
        $this->log('Réservation mise à jour par la boutique', $r);
        $message = match ($r->getStatus()) {
            Reservation::STATUS_READY_FOR_PICKUP, Reservation::STATUS_HANDED_TO_AGENCY => fn () => $this->messages->packageReady($r, $this->now()),
            Reservation::STATUS_IN_DELIVERY                                            => fn () => $this->messages->inDelivery($r),
            Reservation::STATUS_DELIVERED, Reservation::STATUS_PICKED_UP               => fn () => $this->messages->delivered($r),
            default                                                                    => null,
        };
        if ($message !== null) {
            $this->toClient($r, $message);
        }
        $this->toTeam($r, fn () => $this->messages->teamStatusChanged($r, $by), $by);
        // Colis prêt pour une livraison à domicile : les livreurs de la ville peuvent la prendre
        if ($r->getStatus() === Reservation::STATUS_HANDED_TO_AGENCY && $r->isHomeDelivery() && $r->getCourier() === null) {
            $this->toCouriers($r);
        }
    }

    /** Un livreur prend la livraison (01/12/2026) : l'équipe le sait. */
    public function deliveryTaken(Reservation $r, Admin $courier): void
    {
        $this->log('Livraison prise par un livreur', $r, ['courier' => $courier->getId()]);
        $this->toTeam($r, fn () => $this->messages->teamDeliveryTaken($r, $courier));
    }

    /** Un livreur rend la livraison avant de partir : l'équipe et les autres livreurs de la ville le savent. */
    public function deliveryReleased(Reservation $r, Admin $courier): void
    {
        $this->log('Livraison rendue par un livreur', $r, ['courier' => $courier->getId()]);
        $this->toTeam($r, fn () => $this->messages->teamDeliveryReleased($r, $courier));
        $this->toCouriers($r, $courier);
    }

    public function cancelledByShop(Reservation $r, ?Admin $by = null): void
    {
        $this->log('Réservation annulée par la boutique, articles remis en vente', $r);
        $last = $r->getEvents()->last();
        $reason = $last instanceof ReservationEvent ? $last->getNote() : null;
        $this->toClient($r, fn () => $this->messages->cancelledByShop($r, $reason));
        $this->toTeam($r, fn () => $this->messages->teamCancelledByShop($r, $reason, $by), $by);
    }

    public function refundSettled(Reservation $r, ?Admin $by = null): void
    {
        $this->log('Remboursement clos par la boutique', $r);
        $this->toTeam($r, fn () => $this->messages->refundSettled($r, $by), $by);
    }

    /** Note interne : pour le reste de l'équipe concernée, jamais pour le client. */
    public function noteAdded(Reservation $r, Admin $by, string $text): void
    {
        $this->toTeam($r, fn () => $this->messages->internalNote($r, $by, $text), $by);
    }

    /** @param callable(): PushMessage $message */
    private function toClient(Reservation $r, callable $message): void
    {
        try {
            $this->push->toUser($r->getUser(), $message(), $r->getId());
        } catch (\Throwable $e) {
            $this->logger->error('Notification push au client non préparée.', ['ref' => $r->getRef(), 'exception' => $e]);
        }
    }

    /**
     * Équipe concernée : super admins actifs et vendeurs actifs qui voient la réservation (règle P6), sauf `$by`,
     * l'auteur de l'action. `$forSellers` : texte propre aux vendeurs (par défaut le même).
     *
     * @param callable(): ?PushMessage      $message
     * @param (callable(): PushMessage)|null $forSellers
     */
    private function toTeam(Reservation $r, callable $message, ?Admin $by = null, ?callable $forSellers = null): void
    {
        try {
            $managers = [];
            $sellers = [];
            foreach ($this->admins->findBy(['isActive' => true]) as $admin) {
                if ($by !== null && $admin->getId() === $by->getId()) {
                    continue;
                }
                if ($admin->isSuperAdmin()) {
                    $managers[] = (int) $admin->getId();
                } elseif ($admin->isSeller() && ReservationScope::canSee($admin, $r)) {
                    $sellers[] = (int) $admin->getId();
                }
            }
            if ($forSellers === null) {
                $ids = [...$managers, ...$sellers];
                $built = $ids !== [] ? $message() : null;
                if ($built !== null) {
                    $this->push->toAdmins($ids, $built, $r->getId());
                }

                return;
            }
            $built = $managers !== [] ? $message() : null;
            if ($built !== null) {
                $this->push->toAdmins($managers, $built, $r->getId());
            }
            if ($sellers !== []) {
                $this->push->toAdmins($sellers, $forSellers(), $r->getId());
            }
        } catch (\Throwable $e) {
            $this->logger->error('Notification push à l’équipe non préparée.', ['ref' => $r->getRef(), 'exception' => $e]);
        }
    }

    /** Livreurs actifs de la ville de la boutique, sauf `$except`. */
    private function toCouriers(Reservation $r, ?Admin $except = null): void
    {
        try {
            $ids = [];
            foreach ($this->admins->findBy(['isActive' => true, 'role' => Admin::ROLE_COURIER, 'city' => $r->getShopCity()]) as $courier) {
                if ($except === null || $courier->getId() !== $except->getId()) {
                    $ids[] = (int) $courier->getId();
                }
            }
            if ($ids !== []) {
                $this->push->toAdmins($ids, $this->messages->deliveryAvailable($r), $r->getId());
            }
        } catch (\Throwable $e) {
            $this->logger->error('Notification push aux livreurs non préparée.', ['ref' => $r->getRef(), 'exception' => $e]);
        }
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $this->clock->now()->getTimestamp());
    }

    /** @param array<string, mixed> $context */
    private function log(string $message, Reservation $r, array $context = []): void
    {
        try {
            $this->logger->info($message, $context + [
                'ref'      => $r->getRef(),
                'status'   => $r->getStatus(),
                'customer' => PhoneNumber::mask($r->getCustomerPhone()),
            ]);
        } catch (\Throwable) {
            // jamais bloquant
        }
    }
}
