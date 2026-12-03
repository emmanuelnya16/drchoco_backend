<?php

namespace App\Admin\Reservation;

use App\Api\ApiException;
use App\Audit\AuditLog;
use App\Entity\Admin;
use App\Entity\Agency;
use App\Entity\DeliveryCity;
use App\Entity\Reservation;
use App\Entity\ReservationNote;
use App\Entity\ReservationPackagePhoto;
use App\Entity\ReservationProof;
use App\Media\PrivateMediaStorage;
use App\Repository\ReservationRepository;
use App\Reservation\DeliveryOptions;
use App\Reservation\DepositRules;
use App\Reservation\Fcfa;
use App\Reservation\ReservationLifecycle;
use App\Reservation\ReservationNotifier;
use App\Wallet\CoinWallet;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Actions de l'équipe sur une réservation (P6), chacune sur la réservation relue sous verrou
 * (ReservationLifecycle::locked) : deux membres de l'équipe, le client et la tâche planifiée ne peuvent pas
 * agir deux fois sur la même réservation.
 *
 * Validation et rejet du paiement, annulation : super admin seulement (décision du propriétaire). Préparation,
 * photos du colis, remise et notes : tout membre de l'équipe qui voit la réservation (ReservationScope).
 */
final class AdminReservationActions
{
    /** Délai laissé au client pour renvoyer une preuve après un rejet (sans jamais raccourcir l'échéance). */
    public const RESEND_HOURS = 6;

    /** Étapes que POST /status fait avancer : statuts de départ et mode de réception (null : les deux). */
    private const STEPS = [
        Reservation::STATUS_PREPARING  => ['from' => [Reservation::STATUS_CONFIRMED], 'mode' => null],
        Reservation::STATUS_IN_DELIVERY => ['from' => [Reservation::STATUS_HANDED_TO_AGENCY], 'mode' => Reservation::MODE_DELIVERY],
        Reservation::STATUS_DELIVERED  => ['from' => [Reservation::STATUS_HANDED_TO_AGENCY, Reservation::STATUS_IN_DELIVERY], 'mode' => Reservation::MODE_DELIVERY],
        Reservation::STATUS_PICKED_UP  => ['from' => [Reservation::STATUS_READY_FOR_PICKUP], 'mode' => Reservation::MODE_PICKUP],
    ];

    private const DELIVERY_ONLY = [Reservation::STATUS_HANDED_TO_AGENCY, Reservation::STATUS_IN_DELIVERY, Reservation::STATUS_DELIVERED];
    private const PICKUP_ONLY = [Reservation::STATUS_READY_FOR_PICKUP, Reservation::STATUS_PICKED_UP];

    public function __construct(
        private readonly ReservationRepository $reservations,
        private readonly ReservationLifecycle $lifecycle,
        private readonly ReservationNotifier $notifier,
        private readonly PrivateMediaStorage $storage,
        private readonly PackagePhotoInput $photos,
        private readonly DeliveryOptions $delivery,
        private readonly AuditLog $audit,
        private readonly EntityManagerInterface $em,
        private readonly CoinWallet $wallet,
    ) {}

    /** Réservation visible par ce membre de l'équipe ; sinon 404 (jamais 403 : on ne révèle pas qu'elle existe). */
    public function find(Admin $admin, string $ref): Reservation
    {
        $reservation = $this->reservations->findByRef($ref);
        if ($reservation === null || !ReservationScope::canSee($admin, $reservation)) {
            throw ApiException::notFound('RESERVATION_NOT_FOUND', 'Cette réservation est introuvable.');
        }

        return $reservation;
    }

    /** Réservation échue : passée à « expirée » (stock remis) avant d'être montrée à l'équipe. */
    public function expireIfDue(Reservation $reservation): void
    {
        if ($reservation->isOverdue($this->lifecycle->now())) {
            $this->lifecycle->expire($reservation);
        }
    }

    /**
     * Paiement validé : preuve en attente acceptée ; ou validation manuelle (paiement constaté sur le compte
     * marchand sans preuve exploitable) d'une réservation qui attend encore son paiement.
     *
     * Acomptes (02/12/2026), selon la preuve : acompte ⇒ « acompte payé » (le reste reste dû avant `balanceDueAt`, aucune
     * préparation) ; reste ou total ⇒ « confirmée ». Validation manuelle : tout le total ; après l'acompte, seulement si
     * l'admin avait la réservation sous les yeux à ce stade (`expectedStatus` = deposit_paid) : un second clic sur la
     * validation de l'acompte ne valide jamais le reste.
     *
     * @param array{expectedStatus?: string, proofSha256?: ?string} $seen ce que l'admin avait sous les yeux
     */
    public function validatePayment(Admin $admin, Reservation $reservation, ?string $note, array $seen = []): void
    {
        $this->assertSuperAdmin($admin, 'Seul le super admin peut valider un paiement.');

        $manual = false;
        $kind = ReservationProof::KIND_FULL;
        $amount = 0;
        try {
            $changed = $this->lifecycle->locked($reservation, function (Reservation $r, \DateTimeImmutable $now) use ($admin, $note, $seen, &$manual, &$kind, &$amount): bool {
                $this->expireOrFail($r, $now);
                if ($r->getStatus() === Reservation::STATUS_CONFIRMED) {
                    return false; // déjà validé (double clic) : rien à refaire
                }
                $proof = $r->latestProof();
                if ($r->getStatus() === Reservation::STATUS_DEPOSIT_PAID && ($seen['expectedStatus'] ?? null) !== Reservation::STATUS_DEPOSIT_PAID) {
                    // Acompte déjà validé : second clic sur la même preuve, rien à refaire ; sinon l'écran n'est plus à jour
                    if ($proof !== null && $proof->getStatus() === ReservationProof::STATUS_ACCEPTED
                        && (!\array_key_exists('proofSha256', $seen) || $seen['proofSha256'] === $proof->getSha256())) {
                        return false;
                    }
                    $this->assertStillAsSeen($r, ['expectedStatus' => (string) ($seen['expectedStatus'] ?? '')]);
                }
                $this->assertStillAsSeen($r, $seen);
                if (!\in_array($r->getStatus(), [Reservation::STATUS_PENDING_VALIDATION, ...Reservation::PAYMENT_DUE], true)) {
                    throw $this->invalidStatus($r, 'Le paiement de cette réservation n’est plus à valider.');
                }

                $manual = $proof === null || $proof->getStatus() !== ReservationProof::STATUS_PENDING;
                if ($manual) {
                    $kind = $r->hasDeposit() ? ReservationProof::KIND_BALANCE : ReservationProof::KIND_FULL;
                } else {
                    $proof->setStatus(ReservationProof::STATUS_ACCEPTED);
                    $kind = $proof->getKind();
                }
                $r->setRejection(null, null);

                if ($kind === ReservationProof::KIND_DEPOSIT && $proof !== null) {
                    // Acompte : le reste se paie avant la date limite (au moins 24 h si l'acompte est validé tard)
                    $amount = $proof->getAmount();
                    $deadline = max($r->getBalanceDueAt(), $now->modify(sprintf('+%d hours', DepositRules::MIN_BALANCE_HOURS)));
                    $r->setAmountPaid($amount)
                        ->setBalanceDueAt($deadline)
                        ->setExpiresAt($deadline)
                        ->setExpiringNotifiedAt(null)
                        ->setBalanceRemindedAt(null);
                    $r->record(
                        Reservation::STATUS_DEPOSIT_PAID,
                        Reservation::ACTOR_SHOP,
                        $note ?? sprintf('Acompte de %s validé par la boutique. Reste à payer : %s.', Fcfa::format($amount), Fcfa::format($r->balanceDue())),
                        $now,
                        $admin,
                    );

                    return true;
                }

                $amount = $r->balanceDue() > 0 ? $r->balanceDue() : $r->getTotal();
                $r->setAmountPaid($r->getTotal())->setPaidAt($now);
                if ($kind !== ReservationProof::KIND_BALANCE || $r->getDepositPercent() === null) {
                    $r->setDepositPercent(100); // payé en une fois (même après une capture d'acompte refusée)
                }
                $default = $kind === ReservationProof::KIND_BALANCE ? 'Reste du paiement validé par la boutique.' : 'Paiement validé par la boutique.';
                $r->record(Reservation::STATUS_CONFIRMED, Reservation::ACTOR_SHOP, $note ?? $default, $now, $admin);

                return true;
            }, commitOnError: true);
        } finally {
            $this->notifyInlineExpiry($reservation);
        }

        if ($changed) {
            $this->audit->record('payment.validated', $admin, ['ref' => $reservation->getRef(), 'total' => $reservation->getTotal(), 'manual' => $manual, 'kind' => $kind, 'amount' => $amount]);
            $this->notifier->paymentValidated($reservation, $admin);
        }
    }

    /**
     * Preuve rejetée : motif montré au client, qui a de nouveau au moins 6 h pour en envoyer une autre. Preuve du reste :
     * la réservation revient à « acompte payé » (l'acompte reste acquis), même délai.
     *
     * @param array{expectedStatus?: string, proofSha256?: ?string} $seen ce que l'admin avait sous les yeux
     */
    public function rejectPayment(Admin $admin, Reservation $reservation, string $reason, array $seen = []): void
    {
        $this->assertSuperAdmin($admin, 'Seul le super admin peut rejeter un paiement.');

        $changed = $this->lifecycle->locked($reservation, function (Reservation $r, \DateTimeImmutable $now) use ($admin, $reason, $seen): bool {
            $this->assertNotFinal($r);
            if ($r->getStatus() === Reservation::STATUS_PAYMENT_REJECTED) {
                return false; // déjà rejeté (double clic)
            }
            $proof = $r->latestProof();
            if ($r->getStatus() === Reservation::STATUS_DEPOSIT_PAID && $r->getRejectionReason() !== null
                && $proof !== null && $proof->getStatus() === ReservationProof::STATUS_REJECTED
                && ($seen['proofSha256'] ?? $proof->getSha256()) === $proof->getSha256()) {
                return false; // preuve du reste déjà rejetée (double clic)
            }
            $this->assertStillAsSeen($r, $seen);
            if ($r->getStatus() !== Reservation::STATUS_PENDING_VALIDATION) {
                throw $this->invalidStatus($r, 'Seule une preuve en attente de vérification peut être rejetée.');
            }

            if ($proof !== null && $proof->getStatus() === ReservationProof::STATUS_PENDING) {
                $proof->setStatus(ReservationProof::STATUS_REJECTED);
            }
            $deadline = max($r->getExpiresAt(), $now->modify(sprintf('+%d hours', self::RESEND_HOURS)));
            $r->setRejection($reason, $now)
                ->setExpiresAt($deadline)
                ->setExpiringNotifiedAt(null); // nouveau rappel « bientôt expirée » possible
            if ($r->hasDeposit()) {
                $r->setBalanceDueAt($deadline);
                $r->record(Reservation::STATUS_DEPOSIT_PAID, Reservation::ACTOR_SHOP, $reason, $now, $admin);
            } else {
                $r->record(Reservation::STATUS_PAYMENT_REJECTED, Reservation::ACTOR_SHOP, $reason, $now, $admin);
            }

            return true;
        });

        if ($changed) {
            $this->audit->record('payment.rejected', $admin, ['ref' => $reservation->getRef(), 'total' => $reservation->getTotal(), 'reason' => $reason]);
            $this->notifier->paymentRejected($reservation, $admin);
        }
    }

    /** POST /status : préparation, en route, livrée, retirée. */
    public function advance(Admin $admin, Reservation $reservation, string $status, ?string $note): void
    {
        if (\in_array($status, [Reservation::STATUS_READY_FOR_PICKUP, Reservation::STATUS_HANDED_TO_AGENCY], true)) {
            throw new ApiException(422, 'INVALID_STATUS', 'Pour marquer le colis prêt, envoyez d’abord ses photos.', ['status' => $reservation->getStatus()]);
        }
        if (!isset(self::STEPS[$status])) {
            throw new ApiException(422, 'INVALID_STATUS', 'Ce statut ne se change pas ici.', ['status' => $reservation->getStatus()]);
        }
        $this->assertModeAllows($reservation, $status);

        $changed = $this->lifecycle->locked($reservation, function (Reservation $r, \DateTimeImmutable $now) use ($admin, $status, $note): bool {
            if ($r->getStatus() === $status) {
                return false; // déjà fait (double clic)
            }
            $this->assertNotFinal($r);
            if (!\in_array($r->getStatus(), self::STEPS[$status]['from'], true)) {
                throw $this->invalidStatus($r, 'Cette étape n’est pas possible depuis le statut actuel de la réservation.');
            }
            $r->record($status, Reservation::ACTOR_SHOP, $note ?? $this->stepNote($r, $status), $now, $admin);
            if ($r->isFinal()) {
                // Retirée ou livrée : MALOWS de l'achat pour le client, et de son parrain au premier achat
                $this->wallet->rewardCompletedReservation($r, $now);
            }

            return true;
        });

        if ($changed) {
            $this->notifier->statusChanged($reservation, $admin);
        }
    }

    /**
     * Colis prêt : photos enregistrées (elles remplacent les précédentes), puis « prêt en boutique » (retrait) ou
     * « remis à l'agence / au livreur » (livraison). Depuis « confirmée », l'étape « en préparation » est ajoutée.
     */
    public function packageReady(Admin $admin, Reservation $reservation, Request $request, ?string $note, ?string $agencyId): void
    {
        if ($agencyId !== null && $reservation->isPickup()) {
            throw new ApiException(422, 'INVALID_RECEPTION_MODE', 'Retrait en boutique : aucune agence à choisir.');
        }
        $photos = $this->photos->read($request);

        $stored = [];
        $previous = [];
        try {
            $this->lifecycle->locked($reservation, function (Reservation $r, \DateTimeImmutable $now) use ($admin, $photos, $note, $agencyId, &$stored, &$previous): void {
                $this->assertNotFinal($r);
                if (!\in_array($r->getStatus(), [Reservation::STATUS_CONFIRMED, Reservation::STATUS_PREPARING], true)) {
                    throw $this->invalidStatus($r, 'Les photos du colis s’envoient une fois le paiement validé, pendant la préparation.');
                }
                if ($agencyId !== null) {
                    $this->changeAgency($r, $agencyId);
                }

                foreach ($r->getPackagePhotos() as $old) {
                    $previous[] = $old->getStoragePath();
                }
                $entities = [];
                foreach ($photos as $position => $photo) {
                    $path = $this->storage->store('packages/' . $r->getId(), $photo['extension'], $photo['bytes']);
                    $stored[] = $path;
                    $entities[] = new ReservationPackagePhoto($r, $position, $path, $photo['mime'], \strlen($photo['bytes']), $photo['width'], $photo['height'], $admin, $now);
                }
                $r->replacePackagePhotos($entities, $now);

                if ($r->getStatus() === Reservation::STATUS_CONFIRMED) {
                    $r->record(Reservation::STATUS_PREPARING, Reservation::ACTOR_SHOP, $this->stepNote($r, Reservation::STATUS_PREPARING), $now, $admin);
                }
                $target = $r->isPickup() ? Reservation::STATUS_READY_FOR_PICKUP : Reservation::STATUS_HANDED_TO_AGENCY;
                $r->record($target, Reservation::ACTOR_SHOP, $note ?? $this->stepNote($r, $target), $now, $admin);
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                $this->storage->delete($path); // enregistrement annulé : pas de fichier orphelin
            }
            throw $e;
        }

        foreach ($previous as $path) {
            $this->storage->delete($path); // anciennes photos remplacées
        }
        $this->notifier->statusChanged($reservation, $admin);
    }

    /**
     * Annulation par la boutique (super admin) : articles remis en vente, motif affiché au client. Un acompte validé est
     * à rembourser (la boutique annule) ; sauf `$clientRequest` (le client a demandé l'annulation, par téléphone…) :
     * l'acompte est alors rendu en MALOWS, comme si le client avait annulé dans l'application.
     */
    public function cancel(Admin $admin, Reservation $reservation, string $reason, bool $clientRequest = false): void
    {
        $this->assertSuperAdmin($admin, 'Seul le super admin peut annuler une réservation.');

        try {
            $this->lifecycle->locked($reservation, function (Reservation $r, \DateTimeImmutable $now) use ($admin, $reason, $clientRequest): void {
                $this->expireIfOverdue($r, $now);
                $this->assertNotFinal($r);
                $this->lifecycle->releaseStock($r);
                $note = $reason;
                if ($clientRequest) {
                    $deposit = $r->forfeitableDeposit();
                    $credit = $this->wallet->convertDeposit($r, $now);
                    if ($r->getDepositCredit() !== null) {
                        $note = rtrim($reason, '. ') . sprintf('. Annulée à la demande du client : acompte de %s rendu en %s MALOWS.', Fcfa::format($deposit), Fcfa::number($credit));
                    }
                }
                $r->record(Reservation::STATUS_CANCELLED, Reservation::ACTOR_SHOP, $note, $now, $admin);
            }, commitOnError: true);
        } finally {
            $this->notifyInlineExpiry($reservation);
        }

        $this->audit->record('reservation.cancelled', $admin, ['ref' => $reservation->getRef(), 'total' => $reservation->getTotal(), 'reason' => $reason, 'refundDue' => $reservation->isRefundDue(), 'refundAmount' => $reservation->refundAmount(), 'clientRequest' => $clientRequest, 'depositCredit' => $reservation->getDepositCredit()]);
        $this->notifier->cancelledByShop($reservation, $admin);
    }

    /**
     * Remboursement fait par Mobile Money, hors de l'application (ou rien à rembourser : fausse capture) : la marque
     * « remboursement à prévoir » disparaît, l'explication reste dans les notes internes.
     */
    public function settleRefund(Admin $admin, Reservation $reservation, string $note): void
    {
        $this->assertSuperAdmin($admin, 'Seul le super admin peut clore un remboursement.');

        $changed = $this->lifecycle->locked($reservation, function (Reservation $r, \DateTimeImmutable $now) use ($admin, $note): bool {
            if ($r->getRefundSettledAt() !== null) {
                return false; // déjà clos (double clic)
            }
            if (!$r->isRefundDue()) {
                throw $this->invalidStatus($r, 'Aucun remboursement n’est à prévoir pour cette réservation.');
            }
            $r->settleRefund($now);
            $internal = new ReservationNote($r, $admin, 'Remboursement clos : ' . $note, $now);
            $r->addInternalNote($internal);
            $this->em->persist($internal);

            return true;
        });

        if ($changed) {
            $this->audit->record('refund.settled', $admin, ['ref' => $reservation->getRef(), 'total' => $reservation->getTotal(), 'note' => $note]);
            $this->notifier->refundSettled($reservation, $admin);
        }
    }

    /** Note interne de l'équipe (jamais montrée au client). */
    public function addNote(Admin $admin, Reservation $reservation, string $text): ReservationNote
    {
        $note = new ReservationNote($reservation, $admin, $text, $this->lifecycle->now());
        $reservation->addInternalNote($note);
        $this->em->persist($note);
        $this->em->flush();
        $this->notifier->noteAdded($reservation, $admin, $text);

        return $note;
    }

    /**
     * Agences proposées pour remettre le colis : livraison par agence seulement, agences actives de la ville de
     * destination qui desservent la ville de la boutique.
     *
     * @return list<Agency>
     */
    public function availableAgencies(Reservation $reservation): array
    {
        if ($reservation->isPickup() || $reservation->getAgencyId() === null || $reservation->getDeliveryCityId() === null) {
            return [];
        }
        $city = $this->em->find(DeliveryCity::class, $reservation->getDeliveryCityId());
        if ($city === null) {
            return [];
        }

        return $this->delivery->agencies($city, $reservation->getShopCity());
    }

    /** Agence changée au moment de la remise (le prix payé par le client ne change pas). */
    private function changeAgency(Reservation $r, string $agencyId): void
    {
        if ($r->getAgencyId() === null) {
            throw ApiException::validation(['agencyId' => 'Livraison à domicile : aucune agence à choisir.'], 'Livraison à domicile : aucune agence à choisir.');
        }
        if ($agencyId === $r->getAgencyId()) {
            return;
        }
        foreach ($this->availableAgencies($r) as $agency) {
            if ($agency->getId() === $agencyId) {
                $r->setAgency($agency->getId(), [
                    'id'           => $agency->getId(),
                    'name'         => $agency->getName(),
                    'address'      => $agency->getAddress(),
                    'city'         => $agency->getCity()->getName(),
                    'phone'        => $agency->getPhone(),
                    'openingHours' => $agency->getOpeningHours(),
                    'fee'          => $r->getAgency()['fee'] ?? $r->getDeliveryFee(),
                ]);

                return;
            }
        }

        throw ApiException::validation(['agencyId' => 'Agence inconnue, fermée ou qui ne dessert pas cette boutique.'], 'Agence inconnue, fermée ou qui ne dessert pas cette boutique.');
    }

    /** Texte de l'historique par défaut (montré tel quel au client). */
    private function stepNote(Reservation $r, string $status): string
    {
        $agency = $r->getAgency();

        return match ($status) {
            Reservation::STATUS_PREPARING        => 'Préparation du colis en cours.',
            Reservation::STATUS_READY_FOR_PICKUP => sprintf('Colis prêt à la boutique de %s.', $r->getShopCity()),
            Reservation::STATUS_HANDED_TO_AGENCY => $agency !== null ? sprintf('Colis remis à %s.', (string) ($agency['name'] ?? 'l’agence')) : 'Colis prêt, en attente du livreur.',
            Reservation::STATUS_IN_DELIVERY      => $agency !== null ? sprintf('En route vers %s.', (string) $r->getDeliveryCityName()) : 'Le livreur est en route.',
            Reservation::STATUS_DELIVERED        => 'Colis remis au client.',
            Reservation::STATUS_PICKED_UP        => 'Colis retiré à la boutique.',
            default                              => '',
        };
    }

    private function assertSuperAdmin(Admin $admin, string $message): void
    {
        if (!$admin->isSuperAdmin()) {
            throw ApiException::forbidden($message);
        }
    }

    /**
     * L'admin a jugé une preuve précise : si un collègue a déjà répondu, ou si le client a renvoyé une autre capture
     * entre-temps, rien n'est fait et l'écran se recharge.
     *
     * @param array{expectedStatus?: string, proofSha256?: ?string} $seen
     */
    private function assertStillAsSeen(Reservation $r, array $seen): void
    {
        $sameStatus = !\array_key_exists('expectedStatus', $seen) || $seen['expectedStatus'] === $r->getStatus();
        $sameProof = !\array_key_exists('proofSha256', $seen) || $seen['proofSha256'] === $r->latestProof()?->getSha256();
        if (!$sameStatus || !$sameProof) {
            throw new ApiException(409, 'STATE_CHANGED', 'Cette réservation a changé depuis que vous l’avez ouverte (autre preuve ou autre décision). Vérifiez-la à nouveau.', ['status' => $r->getStatus()]);
        }
    }

    private function assertNotFinal(Reservation $r): void
    {
        if ($r->isFinal()) {
            throw new ApiException(409, 'ALREADY_FINAL', 'Cette réservation est déjà terminée.', ['status' => $r->getStatus()]);
        }
    }

    private function assertModeAllows(Reservation $r, string $status): void
    {
        if (($r->isPickup() && \in_array($status, self::DELIVERY_ONLY, true)) || (!$r->isPickup() && \in_array($status, self::PICKUP_ONLY, true))) {
            throw new ApiException(422, 'INVALID_RECEPTION_MODE', $r->isPickup()
                ? 'Cette réservation est un retrait en boutique : pas d’étape de livraison.'
                : 'Cette réservation est une livraison : pas de retrait en boutique.');
        }
    }

    /** Échéance dépassée sans paiement : expirée tout de suite (stock remis, acompte rendu en MALOWS), puis refus. */
    private function expireOrFail(Reservation $r, \DateTimeImmutable $now): void
    {
        if ($this->expireIfOverdue($r, $now)) {
            $message = $r->getDepositCredit() !== null
                ? sprintf('Le reste n’a pas été payé à temps : la réservation a expiré, l’acompte a été rendu au client en %s MALOWS et les articles ont été remis en vente.', Fcfa::number($r->getDepositCredit()))
                : 'Le délai de paiement est dépassé : la réservation a expiré et ses articles ont été remis en vente.';
            throw new ApiException(409, 'RESERVATION_EXPIRED', $message, ['status' => $r->getStatus()]);
        }
        $this->assertNotFinal($r);
    }

    /** @var array<int, true> réservations expirées pendant une action de l'équipe : à notifier une fois enregistrées */
    private array $expiredInline = [];

    /** Échéance dépassée : « expirée » tout de suite (sous le verrou de l'appelant). @return bool expirée maintenant */
    private function expireIfOverdue(Reservation $r, \DateTimeImmutable $now): bool
    {
        if (!$r->isOverdue($now)) {
            return false;
        }
        $this->lifecycle->expireLocked($r, $now);
        $this->em->flush();
        $this->expiredInline[spl_object_id($r)] = true;

        return true;
    }

    /** Une fois la transaction terminée : client et équipe prévenus d'une expiration constatée pendant l'action. */
    private function notifyInlineExpiry(Reservation $r): void
    {
        if (isset($this->expiredInline[spl_object_id($r)])) {
            unset($this->expiredInline[spl_object_id($r)]);
            $this->notifier->expired($r);
        }
    }

    private function invalidStatus(Reservation $r, string $message): ApiException
    {
        return new ApiException(422, 'INVALID_STATUS', $message, ['status' => $r->getStatus()]);
    }
}
