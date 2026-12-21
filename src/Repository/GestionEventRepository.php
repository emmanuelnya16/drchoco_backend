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
     * `$prefixes` : familles d'actions gardées (« sale. », « cashier. »…), toutes si vide.
     *
     * @param list<string> $prefixes
     *
     * @return list<GestionEvent>
     */
    public function latest(int $limit, ?int $before = null, ?int $contactId = null, array $prefixes = []): array
    {
        $qb = $this->createQueryBuilder('e')->orderBy('e.id', 'DESC')->setMaxResults($limit);
        if ($prefixes !== []) {
            $or = $qb->expr()->orX();
            foreach (array_values($prefixes) as $i => $prefix) {
                $or->add("e.action LIKE :prefix$i");
                $qb->setParameter("prefix$i", addcslashes($prefix, '%_\\\\') . '%');
            }
            $qb->andWhere($or);
        }
        if ($before !== null) {
            $qb->andWhere('e.id < :before')->setParameter('before', $before);
        }
        if ($contactId !== null) {
            $qb->andWhere('e.contactId = :contact')->setParameter('contact', $contactId);
        }

        return $qb->getQuery()->getResult();
    }

    /** Nombre d'actions de ce type depuis cet instant (ex. rappel des échéances déjà envoyé aujourd'hui). */
    public function countSince(string $action, \DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('e')->select('COUNT(e.id)')
            ->where('e.action = :action')->andWhere('e.at >= :since')
            ->setParameter('action', $action)->setParameter('since', $since)
            ->getQuery()->getSingleScalarResult();
    }
}
