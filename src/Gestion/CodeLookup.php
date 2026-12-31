<?php

namespace App\Gestion;

use App\Account\PhoneNumber;
use App\Api\ApiDate;
use App\Api\ApiException;
use App\Entity\GestionSale;
use App\Entity\Reservation;
use App\Entity\ReservationProof;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Vérifier » (application Gestion, 21/12/2026, élargi le 31/12/2026) : la caissière tape ce que le client lui montre
 * et voit si le système le connaît. Consultation seule : rien n'est validé ni modifié.
 *
 * Codes reconnus, sur toute la plateforme (Yaoundé et Douala) :
 *  - numéro de commande, c'est-à-dire de réservation : « RES-000124 », « res124 », ou seulement le numéro ;
 *  - numéro de vente en boutique : « V-000123 », « v123 », ou seulement le numéro (cherché avec les réservations) ;
 *  - numéro de transaction Mobile Money : comparé par ses 6 derniers caractères (seuls gardés depuis le 10/12/2026) ;
 *  - téléphone : le compte DR Choco de la personne s'il existe, ses commandes en ligne (téléphone de la commande ou
 *    compte), les preuves qu'elle a payées et ses achats en boutique (téléphone noté sur la vente).
 *
 * 10 résultats au plus par liste, les plus récents d'abord. Ni capture, ni adresse : prénom, initiale du nom,
 * téléphone masqué, montants, états.
 */
final class CodeLookup
{
    private const MAX_RESULTS = 10;
    private const TRANSACTION_CODE_LENGTH = 6;
    private const SEPARATORS = [' ', '.', '-', '_', '/'];
    private const UNRECOGNIZED = 'Code non reconnu : numéro de commande (RES-…), de vente (V-…), de transaction, ou téléphone.';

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

    /**
     * @return array{code: string, kinds: list<string>, account: array<string, mixed>|null, results: list<array<string, mixed>>, sales: list<array<string, mixed>>}
     */
    public function search(mixed $raw): array
    {
        $code = \is_string($raw) ? trim(mb_substr($raw, 0, 60)) : '';
        $compact = strtoupper(str_replace(self::SEPARATORS, '', $code));
        // Un numéro (« V2 », « 12 ») est cherché tel quel, même court ; le reste demande 3 caractères au moins
        if (\strlen($compact) < 3 && preg_match('/^(?:RES|V)?\d+$/', $compact) !== 1) {
            throw ApiException::validation(['code' => 'Tapez au moins 3 caractères.'], 'Tapez au moins 3 caractères.');
        }

        $matches = []; // id de réservation → ['reservation' => …, 'by' => [...], 'proofIds' => [...]]
        $sales = [];   // id de vente → ['sale' => …, 'by' => [...]]
        $kinds = [];
        $account = null;

        $ref = self::refOf($compact);
        if ($ref !== null) {
            $kinds[] = 'ref';
            foreach ($this->reservations('r.ref = :ref', ['ref' => $ref]) as $r) {
                self::add($matches, $r, 'ref');
            }
        }
        $saleNumber = self::saleNumberOf($compact);
        if ($saleNumber !== null) {
            $kinds[] = 'sale';
            foreach ($this->sales('s.number = :number', ['number' => $saleNumber]) as $sale) {
                self::addSale($sales, $sale, 'sale');
            }
        }
        $phone = PhoneNumber::normalizeCameroonMobile($code);
        if ($phone !== null) {
            $kinds[] = 'phone';
            $user = $this->userByPhone($phone);
            $account = $user !== null ? $this->account($user) : null;
            $condition = $user !== null ? '(r.customerPhone = :phone OR r.user = :user)' : 'r.customerPhone = :phone';
            foreach ($this->reservations($condition, $user !== null ? ['phone' => $phone, 'user' => $user] : ['phone' => $phone]) as $r) {
                self::add($matches, $r, 'phone');
            }
            foreach ($this->proofs('p.payerPhone = :phone', ['phone' => $phone]) as $proof) {
                self::add($matches, $proof->getReservation(), 'phone', $proof);
            }
            foreach ($this->sales('s.customerPhone = :phone', ['phone' => $phone]) as $sale) {
                self::addSale($sales, $sale, 'phone');
            }
        } elseif (preg_match('/^(?:RES|V)\d+$/', $compact) !== 1 // « RES-… » ou « V-… » : un numéro de commande ou de vente
            && preg_match('/^[A-Z0-9]+$/', $compact) === 1 && \strlen($compact) >= self::TRANSACTION_CODE_LENGTH) {
            $kinds[] = 'transaction';
            foreach ($this->proofsByTransactionEnd(substr($compact, -self::TRANSACTION_CODE_LENGTH)) as $proof) {
                self::add($matches, $proof->getReservation(), 'transaction', $proof);
            }
        }
        if ($kinds === []) {
            throw ApiException::validation(['code' => self::UNRECOGNIZED], self::UNRECOGNIZED);
        }

        usort($matches, static fn (array $a, array $b) => $b['reservation']->getCreatedAt() <=> $a['reservation']->getCreatedAt());
        usort($sales, static fn (array $a, array $b) => [$b['sale']->getSoldAt(), $b['sale']->getId()] <=> [$a['sale']->getSoldAt(), $a['sale']->getId()]);

        return [
            'code'    => $code,
            'kinds'   => $kinds,
            'account' => $account,
            'results' => array_map(fn (array $m) => $this->result($m['reservation'], $m['by'], $m['proofIds']), \array_slice(array_values($matches), 0, self::MAX_RESULTS)),
            'sales'   => array_map(fn (array $m) => $this->saleResult($m['sale'], $m['by']), \array_slice(array_values($sales), 0, self::MAX_RESULTS)),
        ];
    }

    /**
     * Compte DR Choco d'un téléphone (caisse : « Client inscrit : Junior M. »).
     *
     * @return array{phone: string, account: array<string, mixed>|null}
     */
    public function customer(mixed $raw): array
    {
        $phone = PhoneNumber::normalizeCameroonMobile($raw);
        if ($phone === null) {
            $message = 'Téléphone invalide : un numéro mobile du Cameroun (9 chiffres, ex. 6 90 00 00 00).';

            throw ApiException::validation(['phone' => $message], $message);
        }
        $user = $this->userByPhone($phone);

        return ['phone' => $phone, 'account' => $user !== null ? $this->account($user) : null];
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

    /** « V-000123 », « V123 », « 123 » → 123 ; sinon null. */
    private static function saleNumberOf(string $compact): ?int
    {
        if (preg_match('/^V?0*(\d{1,6})$/', $compact, $m) !== 1 || (int) $m[1] === 0) {
            return null;
        }

        return (int) $m[1];
    }

    private function userByPhone(string $phone): ?User
    {
        return $this->em->getRepository(User::class)->findOneBy(['phone' => $phone]);
    }

    /** @return array<string, mixed> */
    private function account(User $user): array
    {
        $orders = (int) $this->em->createQueryBuilder()->select('COUNT(r.id)')->from(Reservation::class, 'r')
            ->where('r.user = :user')->andWhere('r.ref IS NOT NULL')->setParameter('user', $user)
            ->getQuery()->getSingleScalarResult();
        $name = self::shortName((string) $user->getFirstName(), (string) $user->getLastName());

        return [
            'name'        => $name !== '' ? $name : 'Client sans nom',
            'phone'       => PhoneNumber::mask($user->getPhone()),
            'city'        => $user->getCity(),
            'since'       => ApiDate::format($user->getCreatedAt()),
            'active'      => $user->isActive(),
            'ordersCount' => $orders,
        ];
    }

    /** « Junior Mbarga » → « Junior M. » */
    private static function shortName(string $firstName, string $lastName): string
    {
        $lastName = trim($lastName);

        return trim(trim($firstName) . ($lastName !== '' ? ' ' . mb_strtoupper(mb_substr($lastName, 0, 1)) . '.' : ''));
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
     * @param array<string, array{sale: GestionSale, by: list<string>}> $sales
     */
    private static function addSale(array &$sales, GestionSale $sale, string $by): void
    {
        $id = (string) $sale->getId();
        $sales[$id] ??= ['sale' => $sale, 'by' => []];
        if (!\in_array($by, $sales[$id]['by'], true)) {
            $sales[$id]['by'][] = $by;
        }
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<Reservation>
     */
    private function reservations(string $condition, array $params): array
    {
        $qb = $this->em->createQueryBuilder()->select('r')->from(Reservation::class, 'r')
            ->where($condition)->andWhere('r.ref IS NOT NULL')
            ->orderBy('r.createdAt', 'DESC')->setMaxResults(self::MAX_RESULTS);
        foreach ($params as $key => $value) {
            $qb->setParameter($key, $value);
        }

        return array_values($qb->getQuery()->getResult());
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<ReservationProof>
     */
    private function proofs(string $condition, array $params): array
    {
        $qb = $this->em->createQueryBuilder()->select('p', 'r')->from(ReservationProof::class, 'p')
            ->innerJoin('p.reservation', 'r')
            ->where($condition)->andWhere('r.ref IS NOT NULL')
            ->orderBy('p.uploadedAt', 'DESC')->setMaxResults(self::MAX_RESULTS * 3);
        foreach ($params as $key => $value) {
            $qb->setParameter($key, $value);
        }

        return array_values($qb->getQuery()->getResult());
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<GestionSale>
     */
    private function sales(string $condition, array $params): array
    {
        $qb = $this->em->createQueryBuilder()->select('s')->from(GestionSale::class, 's')
            ->where($condition)->orderBy('s.soldAt', 'DESC')->addOrderBy('s.id', 'DESC')->setMaxResults(self::MAX_RESULTS);
        foreach ($params as $key => $value) {
            $qb->setParameter($key, $value);
        }

        return array_values($qb->getQuery()->getResult());
    }

    /** @return list<ReservationProof> */
    private function proofsByTransactionEnd(string $end): array
    {
        $column = 'UPPER(p.transaction_id)';
        foreach (self::SEPARATORS as $separator) {
            $column = sprintf("REPLACE(%s, '%s', '')", $column, $separator);
        }
        $sql = 'SELECT p.id FROM reservation_proofs p INNER JOIN reservations r ON r.id = p.reservation_id
                WHERE p.transaction_id IS NOT NULL AND r.ref IS NOT NULL AND RIGHT(' . $column . ', ?) = ?
                ORDER BY p.uploaded_at DESC LIMIT ' . (self::MAX_RESULTS * 3);
        $ids = $this->em->getConnection()->fetchFirstColumn($sql, [self::TRANSACTION_CODE_LENGTH, $end]);
        if ($ids === []) {
            return [];
        }

        return $this->proofs('p.id IN (:ids)', ['ids' => array_map('intval', $ids)]);
    }

    /**
     * @param list<string> $by
     *
     * @return array<string, mixed>
     */
    private function saleResult(GestionSale $sale, array $by): array
    {
        $phone = $sale->getCustomerPhone();

        return [
            'number'        => $sale->getNumberLabel(),
            'matchedBy'     => $by,
            'soldAt'        => ApiDate::format($sale->getSoldAt()),
            'shopCity'      => $sale->getShopCity(),
            'seller'        => $sale->getSellerName(),
            'paymentMethod' => $sale->getPaymentMethod(),
            'total'         => $sale->getTotal(),
            'itemsCount'    => $sale->getItemsCount(),
            'lines'         => array_map(static fn ($line) => [
                'label'    => $line->getLabel(),
                'quantity' => $line->getQuantity(),
            ], $sale->getLines()),
            'customerPhone' => $phone !== null ? PhoneNumber::mask($phone) : null,
            'cancelled'     => $sale->isCancelled(),
        ];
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
            'customer'      => self::shortName($r->getCustomerFirstName(), $r->getCustomerLastName()),
            'customerPhone' => PhoneNumber::mask($r->getCustomerPhone()),
            'total'         => $r->getTotal(),
            'amountPaid'    => $r->getAmountPaid(),
            'createdAt'     => ApiDate::format($r->getCreatedAt()),
            'proofs'        => $proofs,
        ];
    }
}
