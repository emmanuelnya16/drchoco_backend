<?php

namespace App\Reservation;

use App\Api\ApiException;
use App\Entity\Reservation;
use App\Entity\User;
use App\Repository\ReservationRepository;
use App\Wallet\CoinWallet;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Changements de statut côté client et automatiques : expiration (échéance sans paiement) et annulation.
 *
 * Chaque changement se fait sous verrou de la ligne, relue en base : la tâche planifiée, le client et la
 * boutique ne peuvent pas agir deux fois sur la même réservation. Le stock est remis en vente au passage
 * à « expirée » ou « annulée », donc une seule fois ; les pièces du portefeuille utilisées sont rendues au même moment.
 * Acompte validé puis reste non payé à temps, ou annulation par le client : l'acompte est rendu en MALOWS (02/12/2026).
 */
final class ReservationLifecycle
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReservationRepository $reservations,
        private readonly ReservationNotifier $notifier,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly CoinWallet $wallet,
    ) {}

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $this->clock->now()->getTimestamp());
    }

    /**
     * Expire les réservations échues (toutes, ou celles d'un client avant de lui répondre).
     *
     * @return int nombre de réservations expirées
     */
    public function expireDue(?User $user = null, int $limit = 500): int
    {
        $count = 0;
        foreach ($this->reservations->dueIds($this->now(), $user, $limit) as $id) {
            $reservation = $this->em->find(Reservation::class, $id);
            try {
                if ($reservation !== null && $this->expire($reservation)) {
                    ++$count;
                }
            } catch (\Doctrine\DBAL\Exception\RetryableException $e) {
                // Interblocage ou attente de verrou trop longue : réessayée au prochain passage (ou à la prochaine
                // lecture du client), sans bloquer les autres.
                $this->logger->warning('Expiration d’une réservation reportée (base occupée).', ['id' => $id, 'exception' => $e]);
            }
        }

        return $count;
    }

    /** Passe à « expirée » si l'échéance est passée (relu sous verrou). @return bool expirée maintenant */
    public function expire(Reservation $reservation): bool
    {
        $expired = $this->locked($reservation, function (Reservation $r, \DateTimeImmutable $now): bool {
            if (!$r->isOverdue($now)) {
                return false;
            }
            $this->expireLocked($r, $now);

            return true;
        });
        if ($expired) {
            $this->notifier->expired($reservation);
        }

        return $expired;
    }

    /**
     * Échéance dépassée (réservation déjà relue sous verrou par l'appelant) : articles remis en vente, MALOWS utilisés
     * rendus et, après un acompte validé, acompte rendu en MALOWS (jamais remboursé). Le SEUL chemin vers « expirée » :
     * tâche planifiée, lecture du client ou de l'équipe, envoi d'une preuve, annulation.
     */
    public function expireLocked(Reservation $r, \DateTimeImmutable $now): void
    {
        $this->releaseStock($r);
        $deposit = $r->forfeitableDeposit();
        $credit = $this->wallet->convertDeposit($r, $now);
        $note = $r->getDepositCredit() !== null
            ? sprintf('Reste non payé à temps : acompte de %s rendu en %s MALOWS, articles remis en vente.', Fcfa::format($deposit), Fcfa::number($credit))
            : 'Délai de paiement dépassé : articles remis en vente.';
        $r->record(Reservation::STATUS_EXPIRED, Reservation::ACTOR_SYSTEM, $note, $now);
    }

    /** Message d'une réservation expirée (refus d'une action) : acompte rendu en MALOWS ou délai dépassé. */
    public static function expiredMessage(Reservation $r): string
    {
        return $r->getDepositCredit() !== null
            ? sprintf('Le reste n’a pas été payé à temps : votre acompte a été rendu en %s MALOWS et les articles ont été remis en vente.', Fcfa::number($r->getDepositCredit()))
            : 'Le délai de paiement de cette réservation est dépassé : les articles ont été remis en vente.';
    }

    /**
     * POST /reservations/{ref}/cancel (client). Après l'acompte (même une fois le reste payé) : acompte rendu en MALOWS,
     * jamais remboursé (seul le reste payé l'est), et seulement si le client l'a accepté (`$acceptDepositLoss`) ; sinon
     * 409 DEPOSIT_WOULD_BE_LOST.
     */
    public function cancelByClient(Reservation $reservation, ?string $reason, bool $acceptDepositLoss = false): void
    {
        $expiredNow = false;
        try {
            $this->locked($reservation, function (Reservation $r, \DateTimeImmutable $now) use ($reason, $acceptDepositLoss, &$expiredNow): void {
                if ($r->isOverdue($now)) {
                    $this->expireLocked($r, $now);
                    $this->em->flush();
                    $expiredNow = true;
                }
                if (!$r->isCancellableByClient()) {
                    $message = match ($r->getStatus()) {
                        Reservation::STATUS_PENDING_VALIDATION => 'Le paiement du reste est en cours de vérification : attendez la réponse de la boutique avant d’annuler.',
                        Reservation::STATUS_EXPIRED            => self::expiredMessage($r),
                        Reservation::STATUS_CANCELLED          => 'Cette réservation est déjà annulée.',
                        default                                => 'Votre réservation est déjà en préparation et ne peut plus être annulée ici.',
                    };
                    throw new ApiException(422, 'CANCEL_NOT_ALLOWED', $message, ['status' => $r->getStatus()]);
                }
                $deposit = $r->forfeitableDeposit();
                if ($deposit > 0 && !$acceptDepositLoss) {
                    $coins = intdiv($deposit, CoinWallet::COIN_VALUE_FCFA);
                    $refund = max(0, $r->paidSoFar() - $deposit);
                    $message = sprintf('Votre acompte de %s ne sera pas remboursé : il sera rendu en %s MALOWS.', Fcfa::format($deposit), Fcfa::number($coins))
                        . ($refund > 0 ? sprintf(' Le reste payé (%s) vous sera remboursé.', Fcfa::format($refund)) : '')
                        . ' Confirmez l’annulation pour continuer.';
                    throw new ApiException(409, 'DEPOSIT_WOULD_BE_LOST', $message, ['amountPaid' => $deposit, 'coins' => $coins, 'refund' => $refund]);
                }
                $this->releaseStock($r);
                $credit = $this->wallet->convertDeposit($r, $now);
                $note = $reason ?? 'Annulée par le client.';
                if ($r->getDepositCredit() !== null) {
                    $note .= sprintf(' Acompte de %s rendu en %s MALOWS.', Fcfa::format($deposit), Fcfa::number($credit));
                }
                $r->record(Reservation::STATUS_CANCELLED, Reservation::ACTOR_CLIENT, $note, $now);
            }, commitOnError: true);
        } catch (ApiException $e) {
            if ($expiredNow) {
                $this->notifier->expired($reservation); // échéance passée juste avant : acompte rendu en MALOWS
            }
            throw $e;
        }

        $this->notifier->cancelledByClient($reservation);
    }

    /**
     * POST /reservations/{ref}/received (client) : « J'ai bien reçu mon colis ». Seule la date est notée, le statut ne
     * change pas : la boutique confirme elle-même le retrait ou la livraison. Sans effet la seconde fois.
     */
    public function confirmReceiptByClient(Reservation $reservation): void
    {
        $first = $this->locked($reservation, function (Reservation $r, \DateTimeImmutable $now): bool {
            if ($r->getCustomerReceivedAt() !== null) {
                return false;
            }
            if (!$r->canClientConfirmReceipt()) {
                throw new ApiException(422, 'RECEIPT_NOT_ALLOWED', 'Votre colis n’est pas encore prêt : vous pourrez confirmer sa réception quand la boutique l’aura remis.', ['status' => $r->getStatus()]);
            }
            $r->confirmReceiptByClient($now);

            return true;
        });

        if ($first) {
            $this->notifier->receivedByClient($reservation);
        }
    }

    /**
     * Exécute `$change` sur la réservation relue sous verrou, dans une transaction, puis enregistre.
     * `commitOnError` : une expiration constatée en chemin est gardée même si l'action est refusée ensuite.
     *
     * @template T
     *
     * @param callable(Reservation, \DateTimeImmutable): T $change
     *
     * @return T
     */
    public function locked(Reservation $reservation, callable $change, bool $commitOnError = false): mixed
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $this->em->refresh($reservation, LockMode::PESSIMISTIC_WRITE);
            $result = $change($reservation, $this->now());
            $this->em->flush();
        } catch (ApiException $e) {
            if ($commitOnError) {
                $this->em->flush();
                $connection->commit();
            } else {
                $connection->rollBack();
            }
            throw $e;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        $connection->commit();

        return $result;
    }

    /**
     * Remet les pièces réservées en stock (variante supprimée entre-temps : rien à remettre), dans l'ordre des
     * identifiants, comme la création d'une réservation : pas d'interblocage entre les deux.
     */
    public function releaseStock(Reservation $reservation): void
    {
        $quantities = [];
        $products = [];
        foreach ($reservation->getItems() as $item) {
            $quantities[$item->getVariantId()] = ($quantities[$item->getVariantId()] ?? 0) + $item->getQuantity();
            $products[$item->getProductId()] = $item->getProductId();
        }
        ksort($quantities, \SORT_STRING);
        sort($products, \SORT_STRING);

        // « Les plus réservés » : une réservation expirée ou annulée ne compte plus (sinon il suffirait de réserver puis
        // d'annuler en boucle pour faire monter un article). Articles d'abord, comme à la création.
        $connection = $this->em->getConnection();
        $connection->executeStatement(
            'UPDATE products SET reservations_count = reservations_count - 1 WHERE reservations_count > 0 AND id IN (?)',
            [$products],
            [ArrayParameterType::STRING],
        );
        foreach ($quantities as $variantId => $quantity) {
            $connection->executeStatement('UPDATE product_variants SET stock = stock + ? WHERE id = ?', [$quantity, $variantId]);
        }

        // Pièces du portefeuille utilisées pour cette réservation : rendues au client (une seule fois)
        $this->wallet->refund($reservation, $this->now());
    }
}
