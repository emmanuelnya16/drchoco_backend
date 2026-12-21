<?php

namespace App\Repository;

use App\Entity\GestionEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<GestionEvent> */
class GestionEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GestionEvent::class);
    }

    /**
     * Historique, le plus récent d'abord, par pages (`before` : identifiant du dernier élément de la page précédente).
     *
     * @return list<GestionEvent>
     */
    public function latest(int $limit, ?int $before = null, ?int $contactId = null): array
    {
        $qb = $this->createQueryBuilder('e')->orderBy('e.id', 'DESC')->setMaxResults($limit);
        if ($before !== null) {
            $qb->andWhere('e.id < :before')->setParameter('before', $before);
        }
        if ($contactId !== null) {
            $qb->andWhere('e.contactId = :contact')->setParameter('contact', $contactId);
        }

        return $qb->getQuery()->getResult();
    }
}
