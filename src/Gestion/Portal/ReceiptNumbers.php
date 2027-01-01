<?php

namespace App\Gestion\Portal;

use App\Entity\GestionPayment;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reçu de versement (espace fournisseurs et partenaires, 01/01/2027) : numéro suivant (R-000001, R-000002…), donné une
 * seule fois, quand l'argent est reconnu reçu :
 *  - versement de DR Choco à un fournisseur : quand le fournisseur confirme « J'ai reçu » ;
 *  - versement d'une boutique partenaire : dès que la caissière l'enregistre, ou quand elle confirme celui que le
 *    partenaire a envoyé depuis son espace.
 */
final class ReceiptNumbers
{
    private const ATTEMPTS = 5;

    public function __construct(private readonly EntityManagerInterface $em) {}

    /** Le versement doit déjà être enregistré (flush fait). Sans effet s'il a déjà son reçu. */
    public function issue(GestionPayment $payment, \DateTimeImmutable $at): void
    {
        if ($payment->getReceiptNumber() !== null || $payment->getId() === null) {
            return;
        }
        $db = $this->em->getConnection();
        for ($attempt = 1; ; ++$attempt) {
            try {
                $db->executeStatement(
                    'UPDATE gestion_payments SET receipt_issued_at = ?, receipt_number = (SELECT next_number FROM (SELECT COALESCE(MAX(receipt_number), 0) + 1 AS next_number FROM gestion_payments) AS t) WHERE id = ? AND receipt_number IS NULL',
                    [$at->format('Y-m-d H:i:s'), $payment->getId()],
                );
                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
            }
        }
        $this->em->refresh($payment);
    }
}
