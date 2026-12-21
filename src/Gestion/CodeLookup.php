<?php

namespace App\Gestion;

use App\Account\PhoneNumber;
use App\Api\ApiDate;
use App\Api\ApiException;
use App\Entity\Admin;
use App\Entity\Reservation;
use App\Entity\ReservationProof;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Vérifier un code » (application Gestion, 21/12/2026) : la caissière tape ce que le client lui montre et voit si le
 * système le connaît. Consultation seule : rien n'est validé ni modifié.
 *
 * Codes reconnus :
 *  - référence de réservation : « RES-000124 », « res124 », ou seulement le numéro ;
 *  - numéro de transaction Mobile Money : comparé par ses 6 derniers caractères (seuls gardés depuis le 10/12/2026) ;
 *  - téléphone : celui du payeur (preuve envoyée) ou du client de la réservation.
 *
 * Une caissière ne voit que les réservations de la boutique de sa ville ; un super admin, toutes. 10 résultats au plus,
 * les plus récents d'abord. Ni capture, ni adresse : prénom, initiale du nom, téléphone masqué, montants, états.
 */
final class CodeLookup
{
    private const MAX_RESULTS = 10;
    private const TRANSACTION_CODE_LENGTH = 6;
    private const SEPARATORS = [' ', '.', '-', '_', '/'];

    /** Réservations dont le paiement (ou l'acompte) a été validé par la boutique. */
    private const PAID = [
        Reservation::STATUS_CONFIRMED, Reservation::STATUS_PREPARING, Reservation::STATUS_HANDED_TO_AGENCY,
        Reservation::STATUS_READY_FOR_PICKUP, Reservation::STATUS_IN_DELIVERY, Reservation::STATUS_DELIVERED,
        Reservation::STATUS_PICKED_UP,
    ];

    private const STATUS_LABELS = [
        Reservation::STATUS_RESERVED           => 'Réservée, pas encore payée',
        Reservation::STATUS_PENDING_VALIDATION => 'Preuve reçue, en attente de validation',
        Reservation::STATUS_PAYMENT_REJECTED   => 'Preuve de paiement rejetée',
        Reservation::STATUS_DEPOSIT_PAID       => 'Acompte validé, solde à payer',
        Reservation::STATUS_CONFIRMED          => 'Paiement validé',
        Reservation::STATUS_PREPARING          => 'Paiement validé, en préparation',
        Reservation::STATUS_HANDED_TO_AGENCY   => 'Paiement validé, remise à l’agence',
        Reservation::STATUS_READY_FOR_PICKUP   => 'Paiement validé, prête à retirer',
        Reservation::STATUS_IN_DELIVERY        => 'Paiement validé, en livraison',
        Reservation::STATUS_DELIVERED          => 'Livrée',
        Reservation::STATUS_PICKED_UP          => 'Retirée en boutique',
        Reservation::STATUS_EXPIRED            => 'Expirée',
        Reservation::STATUS_CANCELLED          => 'Annulée',
    ];

    private const PROOF_LABELS = [
        ReservationProof::STATUS_PENDING    => 'En attente de validation',
        ReservationProof::STATUS_ACCEPTED   => 'Validée',
        ReservationProof::STATUS_REJECTED   => 'Rejetée',
        ReservationProof::STATUS_SUPERSEDED => 'Remplacée par une autre preuve',
    ];

    public function __construct(private readonly EntityManagerInterface $em) {}

    /** @return array{code: string, kinds: list<string>, results: list<array<string, mixed>>} */
    public function search(Admin $viewer, mixed $raw): array
    {
        $code = \is_string($raw) ? trim(mb_substr($raw, 0, 60)) : '';
        $compact = strtoupper(str_replace(self::SEPARATORS, '', $code));
        if (\strlen($compact) < 3) {
            throw ApiException::validation(['code' => 'Tapez au moins 3 caractères.'], 'Tapez au moins 3 caractères.');
        }

        $matches = []; // id de réservation → ['reservation' => …, 'by' => [...], 'proofIds' => [...]]
        $kinds = [];

        $ref = self::refOf($compact);
        if ($ref !== null) {
            $kinds[] = 'ref';
            foreach ($this->reservations('r.ref = :ref', ['ref' => $ref], $viewer) as $r) {
                self::add($matches, $r, 'ref');
            }
        }
        $phone = PhoneNumber::normalizeCameroonMobile($code);
        if ($phone !== null) {
            $kinds[] = 'phone';
            foreach ($this->reservations('r.customerPhone = :phone', ['phone' => $phone], $viewer) as $r) {
                self::add($matches, $r, 'phone');
            }
            foreach ($this->proofs('p.payerPhone = :phone', ['phone' => $phone], $viewer) as $proof) {
                self::add($matches, $proof->getReservation(), 'phone', $proof);
            }
        } elseif (preg_match('/^[A-Z0-9]+$/', $compact) === 1 && \strlen($compact) >= self::TRANSACTION_CODE_LENGTH) {
            $kinds[] = 'transaction';
            foreach ($this->proofsByTransactionEnd(substr($compact, -self::TRANSACTION_CODE_LENGTH), $viewer) as $proof) {
                self::add($matches, $proof->getReservation(), 'transaction', $proof);
            }
        }
        if ($kinds === []) {
            throw ApiException::validation(['code' => 'Code non reconnu : référence (RES-…), numéro de transaction ou téléphone.'], 'Code non reconnu : référence (RES-…), numéro de transaction ou téléphone.');
        }

        usort($matches, static fn (array $a, array $b) => $b['reservation']->getCreatedAt() <=> $a['reservation']->getCreatedAt());

        return [
            'code'    => $code,
            'kinds'   => $kinds,
            'results' => array_map(fn (array $m) => $this->result($m['reservation'], $m['by'], $m['proofIds']), \array_slice(array_values($matches), 0, self::MAX_RESULTS)),
        ];
    }

    /** « RES-000124 », « RES124 », « 124 » → « RES-000124 » ; sinon null. */
    private static function refOf(string $compact): ?string
    {
        if (preg_match('/^(?:RES)?0*(\d{1,6})$/', $compact, $m) !== 1) {
            return null;
        }
        // Un numéro seul de 6 chiffres peut aussi être la fin d'un numéro de transaction MTN : les deux sont cherchés
        return sprintf('RES-%06d', (int) $m[1]);
    }

    /**
     * @param array<int, array{reservation: Reservation, by: list<string>, proofIds: list<int>}> $matches
     */
    private static function add(array &$matches, Reservation $r, string $by, ?ReservationProof $proof = null): void
    {
        $id = (int) $r->getId();
        $matches[$id] ??= ['reservation' => $r, 'by' => [], 'proofIds' => []];
        if (!\in_array($by, $matches[$id]['by'], true)) {
            $matches[$id]['by'][] = $by;
        }
        if ($proof !== null && !\in_array((int) $proof->getId(), $matches[$id]['proofIds'], true)) {
            $matches[$id]['proofIds'][] = (int) $proof->getId();
        }
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<Reservation>
     */
    private function reservations(string $condition, array $params, Admin $viewer): array
    {
        $qb = $this->em->createQueryBuilder()->select('r')->from(Reservation::class, 'r')
            ->where($condition)->andWhere('r.ref IS NOT NULL')
            ->orderBy('r.createdAt', 'DESC')->setMaxResults(self::MAX_RESULTS);
        foreach ($params as $key => $value) {
            $qb->setParameter($key, $value);
        }
        if (!$viewer->isSuperAdmin()) {
            $qb->andWhere('r.shopCity = :city')->setParameter('city', (string) $viewer->getCity());
        }

        return array_values($qb->getQuery()->getResult());
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<ReservationProof>
     */
    private function proofs(string $condition, array $params, Admin $viewer): array
    {
        $qb = $this->em->createQueryBuilder()->select('p', 'r')->from(ReservationProof::class, 'p')
            ->innerJoin('p.reservation', 'r')
            ->where($condition)->andWhere('r.ref IS NOT NULL')
            ->orderBy('p.uploadedAt', 'DESC')->setMaxResults(self::MAX_RESULTS * 3);
        foreach ($params as $key => $value) {
            $qb->setParameter($key, $value);
        }
        if (!$viewer->isSuperAdmin()) {
            $qb->andWhere('r.shopCity = :city')->setParameter('city', (string) $viewer->getCity());
        }

        return array_values($qb->getQuery()->getResult());
    }

    /** @return list<ReservationProof> */
    private function proofsByTransactionEnd(string $end, Admin $viewer): array
    {
        $column = 'UPPER(p.transaction_id)';
        foreach (self::SEPARATORS as $separator) {
            $column = sprintf("REPLACE(%s, '%s', '')", $column, $separator);
        }
        $sql = 'SELECT p.id FROM reservation_proofs p INNER JOIN reservations r ON r.id = p.reservation_id
                WHERE p.transaction_id IS NOT NULL AND r.ref IS NOT NULL AND RIGHT(' . $column . ', ?) = ?';
        $params = [self::TRANSACTION_CODE_LENGTH, $end];
        if (!$viewer->isSuperAdmin()) {
            $sql .= ' AND r.shop_city = ?';
            $params[] = (string) $viewer->getCity();
        }
        $ids = $this->em->getConnection()->fetchFirstColumn($sql . ' ORDER BY p.uploaded_at DESC LIMIT ' . (self::MAX_RESULTS * 3), $params);
        if ($ids === []) {
            return [];
        }

        return $this->proofs('p.id IN (:ids)', ['ids' => array_map('intval', $ids)], $viewer);
    }

    /**
     * @param list<string> $by
     * @param list<int>    $proofIds preuves qui correspondent au code tapé
     *
     * @return array<string, mixed>
     */
    private function result(Reservation $r, array $by, array $proofIds): array
    {
        $status = $r->getStatus();
        $payment = match (true) {
            \in_array($status, self::PAID, true)                 => 'validated',
            $status === Reservation::STATUS_DEPOSIT_PAID         => 'deposit_validated',
            $status === Reservation::STATUS_PENDING_VALIDATION   => 'pending',
            $status === Reservation::STATUS_PAYMENT_REJECTED     => 'rejected',
            \in_array($status, [Reservation::STATUS_EXPIRED, Reservation::STATUS_CANCELLED], true) => 'closed',
            default                                              => 'none',
        };
        $lastName = trim($r->getCustomerLastName());
        $proofs = [];
        foreach ($r->getProofs() as $proof) {
            $tx = $proof->getTransactionId();
            $compact = $tx !== null ? strtoupper(str_replace(self::SEPARATORS, '', $tx)) : null;
            $proofs[] = [
                'operator'       => $proof->getOperator(),
                'kind'           => $proof->getKind(),
                'amount'         => $proof->getAmount(),
                'status'         => $proof->getStatus(),
                'statusLabel'    => self::PROOF_LABELS[$proof->getStatus()] ?? $proof->getStatus(),
                'uploadedAt'     => ApiDate::format($proof->getUploadedAt()),
                'transactionEnd' => $compact !== null && $compact !== '' ? substr($compact, -self::TRANSACTION_CODE_LENGTH) : null,
                'matches'        => \in_array((int) $proof->getId(), $proofIds, true),
            ];
        }
        usort($proofs, static fn (array $a, array $b) => strcmp($b['uploadedAt'], $a['uploadedAt']));

        return [
            'ref'           => $r->getRef(),
            'matchedBy'     => $by,
            'status'        => $status,
            'statusLabel'   => self::STATUS_LABELS[$status] ?? $status,
            'payment'       => $payment,
            'shopCity'      => $r->getShopCity(),
            'customer'      => trim($r->getCustomerFirstName() . ($lastName !== '' ? ' ' . mb_strtoupper(mb_substr($lastName, 0, 1)) . '.' : '')),
            'customerPhone' => PhoneNumber::mask($r->getCustomerPhone()),
            'total'         => $r->getTotal(),
            'amountPaid'    => $r->getAmountPaid(),
            'createdAt'     => ApiDate::format($r->getCreatedAt()),
            'proofs'        => $proofs,
        ];
    }
}
