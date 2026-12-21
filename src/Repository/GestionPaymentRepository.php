<?php

namespace App\Repository;

use App\Entity\GestionContact;
use App\Entity\GestionPayment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<GestionPayment> */
class GestionPaymentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GestionPayment::class);
    }

    /**
     * Versements des fiches données (annulés compris), les plus anciens d'abord.
     *
     * @param list<GestionContact> $contacts
     *
     * @return list<GestionPayment>
     */
    public function forContacts(array $contacts): array
    {
        if ($contacts === []) {
            return [];
        }

        return $this->createQueryBuilder('p')
            ->where('p.contact IN (:contacts)')->setParameter('contacts', $contacts)
            ->orderBy('p.paidOn', 'ASC')->addOrderBy('p.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Versements non annulés d'une période de jours [début, fin] (rapports), avec leur fiche.
     *
     * @return list<GestionPayment>
     */
    public function paidBetween(\DateTimeImmutable $fromDay, \DateTimeImmutable $toDay): array
    {
        return $this->createQueryBuilder('p')
            ->addSelect('c')
            ->join('p.contact', 'c')
            ->where('p.paidOn >= :from')->andWhere('p.paidOn <= :to')->andWhere('p.cancelledAt IS NULL')
            ->setParameter('from', $fromDay->format('Y-m-d'))->setParameter('to', $toDay->format('Y-m-d'))
            ->orderBy('p.paidOn', 'DESC')->addOrderBy('p.id', 'DESC')
            ->getQuery()->getResult();
    }
}
