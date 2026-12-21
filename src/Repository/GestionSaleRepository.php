<?php

namespace App\Repository;

use App\Entity\Admin;
use App\Entity\GestionSale;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<GestionSale> */
class GestionSaleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GestionSale::class);
    }

    /**
     * Ventes d'une période [début, fin[ (annulées comprises), les plus récentes d'abord, lignes chargées avec.
     *
     * @return list<GestionSale>
     */
    public function between(\DateTimeImmutable $from, \DateTimeImmutable $to, ?Admin $cashier = null, ?string $city = null): array
    {
        $qb = $this->createQueryBuilder('s')
            ->addSelect('l')
            ->leftJoin('s.lines', 'l')
            ->where('s.soldAt >= :from')->andWhere('s.soldAt < :to')
            ->setParameter('from', $from)->setParameter('to', $to)
            ->orderBy('s.soldAt', 'DESC')->addOrderBy('s.id', 'ASC')->addOrderBy('l.position', 'ASC');
        if ($cashier !== null) {
            $qb->andWhere('s.cashier = :cashier')->setParameter('cashier', $cashier);
        }
        if ($city !== null) {
            $qb->andWhere('s.shopCity = :city')->setParameter('city', $city);
        }

        return array_values($qb->getQuery()->getResult());
    }

    /**
     * Articles déjà vendus (ventes non annulées), les plus vendus d'abord : nom tel qu'écrit la dernière fois, nombre
     * vendu, dernier prix. `$keyFilter` : clé (App\Gestion\ArticleLabel) contenue dans celle de l'article.
     *
     * @return list<array{label: string, sold: int, lastPrice: int}>
     */
    public function articles(?string $city, string $keyFilter, int $limit): array
    {
        $where = ['s.cancelled_at IS NULL'];
        $params = [];
        if ($city !== null) {
            $where[] = 's.shop_city = ?';
            $params[] = $city;
        }
        if ($keyFilter !== '') {
            $where[] = 'l.label_key LIKE ?';
            $params[] = '%' . addcslashes($keyFilter, '%_\\') . '%';
        }
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT SUBSTRING_INDEX(GROUP_CONCAT(l.label ORDER BY s.sold_at DESC, l.id DESC SEPARATOR '\n'), '\n', 1) AS label,
                    SUM(l.quantity) AS sold,
                    SUBSTRING_INDEX(GROUP_CONCAT(l.unit_price ORDER BY s.sold_at DESC, l.id DESC), ',', 1) AS last_price,
                    MAX(s.sold_at) AS last_at
             FROM gestion_sale_lines l INNER JOIN gestion_sales s ON s.id = l.sale_id
             WHERE " . implode(' AND ', $where) . '
             GROUP BY l.label_key
             ORDER BY sold DESC, last_at DESC
             LIMIT ' . max(1, min(500, $limit)),
            $params,
        );

        return array_map(static fn (array $row): array => [
            'label'     => (string) $row['label'],
            'sold'      => (int) $row['sold'],
            'lastPrice' => (int) $row['last_price'],
        ], $rows);
    }
}
