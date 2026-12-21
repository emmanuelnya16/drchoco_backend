<?php

namespace App\Repository;

use App\Entity\GestionContact;
use App\Entity\GestionDebt;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<GestionDebt> */
class GestionDebtRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GestionDebt::class);
    }

    /**
     * Marchandises des fiches données (annulées comprises), échéances chargées avec, de la plus ancienne à la plus
     * récente : l'ordre dans lequel les versements les couvrent.
     *
     * @param list<GestionContact> $contacts
     *
     * @return list<GestionDebt>
     */
    public function forContacts(array $contacts): array
    {
        if ($contacts === []) {
            return [];
        }

        return $this->createQueryBuilder('d')
            ->addSelect('i')
            ->leftJoin('d.installments', 'i')
            ->where('d.contact IN (:contacts)')->setParameter('contacts', $contacts)
            ->orderBy('d.takenOn', 'ASC')->addOrderBy('d.id', 'ASC')
            ->getQuery()->getResult();
    }
}
