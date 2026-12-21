<?php

namespace App\Repository;

use App\Entity\GestionContact;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<GestionContact> */
class GestionContactRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GestionContact::class);
    }

    /**
     * Fiches d'un sens (fournisseurs ou partenaires), actives d'abord, par nom.
     *
     * @return list<GestionContact>
     */
    public function ofKind(?string $kind, bool $withArchived = true): array
    {
        $qb = $this->createQueryBuilder('c')->orderBy('c.isActive', 'DESC')->addOrderBy('c.name', 'ASC')->addOrderBy('c.id', 'ASC');
        if ($kind !== null) {
            $qb->andWhere('c.kind = :kind')->setParameter('kind', $kind);
        }
        if (!$withArchived) {
            $qb->andWhere('c.isActive = true');
        }

        return $qb->getQuery()->getResult();
    }
}
