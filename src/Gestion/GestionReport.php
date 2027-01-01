<?php

namespace App\Gestion;

use App\Entity\GestionContact;
use App\Entity\GestionSale;
use App\Entity\Reservation;
use App\Repository\GestionContactRepository;
use Doctrine\DBAL\Connection;

/**
 * Rapports de l'application Gestion (21/12/2026) : ventes de la caisse, ventes du site (pour lire boutique, site et
 * total côte à côte) et mouvements des fournisseurs et des boutiques partenaires sur une période civile (jour, semaine
 * lundi → dimanche, mois, trimestre, année), à l'heure du Cameroun.
 *
 * Ventes du site : même règle que le tableau de bord de l'administration (App\Admin\SalesFigures) : réservation au
 * paiement validé (`paid_at` dans la période) et toujours dans un statut payé ; montant = Σ prix × quantité des articles,
 * frais de livraison exclus ; ville = boutique de la réservation.
 *
 * Les totaux sont calculés par la base (une année de ventes ne se charge pas en mémoire). Le Cameroun n'a pas d'heure
 * d'été : l'heure locale est l'heure UTC décalée du même nombre de minutes toute l'année.
 */
final class GestionReport
{
    public const TOP_ARTICLES = 10;
    public const MOVEMENTS = 50;

    public function __construct(
        private readonly Connection $db,
        private readonly ContactBook $book,
        private readonly GestionContactRepository $contacts,
    ) {}

    /** @return array<string, mixed> */
    public function build(GestionPeriod $period, ?string $city): array
    {
        $today = $this->book->today();
        $previous = $period->previous();
        $next = GestionPeriod::of($period->kind, $period->to->setTimezone(new \DateTimeZone(GestionPeriod::TIMEZONE)));

        return [
            'period'         => self::describe($period) + ['current' => $period->startDate <= $today && $today <= $period->endDate()],
            'previous'       => self::describe($previous),
            'next'           => $next->startDate <= $today ? self::describe($next) : null,
            'today'          => $today,
            'city'           => $city,
            'sales'          => $this->sales($period, $city),
            'previousSales'  => $this->salesTotals($previous, $city),
            'online'         => $this->online($period, $city, true),
            'previousOnline' => $this->online($previous, $city, false),
            'contacts'       => $this->contactsReport($period),
        ];
    }

    /** @return array{kind: string, from: string, to: string} */
    private static function describe(GestionPeriod $period): array
    {
        return ['kind' => $period->kind, 'from' => $period->startDate, 'to' => $period->endDate()];
    }

    // ── Ventes de la caisse ─────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function sales(GestionPeriod $period, ?string $city): array
    {
        [$where, $params] = self::salesWhere($period, $city, 's');
        $byPayment = array_fill_keys(GestionSale::PAYMENTS, 0);
        $count = $total = $items = 0;
        foreach ($this->db->fetchAllAssociative("SELECT s.payment_method, COUNT(*) AS n, SUM(s.total) AS t, SUM(s.items_count) AS i FROM gestion_sales s WHERE $where AND s.cancelled_at IS NULL GROUP BY s.payment_method", $params) as $row) {
            $count += (int) $row['n'];
            $total += (int) $row['t'];
            $items += (int) $row['i'];
            if (\array_key_exists($row['payment_method'], $byPayment)) {
                $byPayment[$row['payment_method']] += (int) $row['t'];
            }
        }
        $cancelled = $this->db->fetchAssociative("SELECT COUNT(*) AS n, COALESCE(SUM(s.total), 0) AS t FROM gestion_sales s WHERE $where AND s.cancelled_at IS NOT NULL", $params);

        // Par caissière du jour (la personne qui tenait la caisse), sinon par compte ; `account` : le compte utilisé
        $byCashier = array_map(static fn (array $row): array => [
            'id'      => $row['cashier_id'] !== null ? (string) $row['cashier_id'] : null,
            'name'    => (string) $row['name'],
            'account' => (string) $row['account'],
            'city'    => (string) $row['city'],
            'count' => (int) $row['n'],
            'total' => (int) $row['t'],
        ], $this->db->fetchAllAssociative(
            "SELECT s.cashier_id, MAX(COALESCE(s.operator_name, s.cashier_name)) AS name, MAX(s.cashier_name) AS account, MAX(s.shop_city) AS city, COUNT(*) AS n, SUM(s.total) AS t
             FROM gestion_sales s WHERE $where AND s.cancelled_at IS NULL
             GROUP BY s.cashier_id, CASE WHEN s.cashier_id IS NULL THEN s.cashier_name ELSE '' END, LOWER(COALESCE(s.operator_name, s.cashier_name))
             ORDER BY t DESC, n DESC",
            $params,
        ));

        $byCity = array_map(static fn (array $row): array => [
            'city'  => (string) $row['shop_city'],
            'count' => (int) $row['n'],
            'total' => (int) $row['t'],
        ], $this->db->fetchAllAssociative("SELECT s.shop_city, COUNT(*) AS n, SUM(s.total) AS t FROM gestion_sales s WHERE $where AND s.cancelled_at IS NULL GROUP BY s.shop_city ORDER BY t DESC", $params));

        $topArticles = array_map(static fn (array $row): array => [
            'label'    => (string) $row['label'],
            'quantity' => (int) $row['q'],
            'total'    => (int) $row['t'],
        ], $this->db->fetchAllAssociative(
            "SELECT SUBSTRING_INDEX(GROUP_CONCAT(l.label ORDER BY s.sold_at DESC, l.id DESC SEPARATOR '\n'), '\n', 1) AS label,
                    SUM(l.quantity) AS q, SUM(l.line_total) AS t
             FROM gestion_sale_lines l INNER JOIN gestion_sales s ON s.id = l.sale_id
             WHERE $where AND s.cancelled_at IS NULL
             GROUP BY l.label_key
             ORDER BY t DESC, q DESC
             LIMIT " . self::TOP_ARTICLES,
            $params,
        ));

        return [
            'count'          => $count,
            'total'          => $total,
            'itemsCount'     => $items,
            'average'        => $count > 0 ? intdiv($total + intdiv($count, 2), $count) : 0,
            'cancelledCount' => (int) $cancelled['n'],
            'cancelledTotal' => (int) $cancelled['t'],
            'byPayment'      => $byPayment,
            'byCashier'      => $byCashier,
            'byCity'         => $byCity,
            'topArticles'    => $topArticles,
            'series'         => $this->series($period, $where, $params),
        ];
    }

    /** @return array{count: int, total: int} */
    private function salesTotals(GestionPeriod $period, ?string $city): array
    {
        [$where, $params] = self::salesWhere($period, $city, 's');
        $row = $this->db->fetchAssociative("SELECT COUNT(*) AS n, COALESCE(SUM(s.total), 0) AS t FROM gestion_sales s WHERE $where AND s.cancelled_at IS NULL", $params);

        return ['count' => (int) $row['n'], 'total' => (int) $row['t']];
    }

    /**
     * Ventes par tranche, toutes les tranches présentes (même vides) : heures pour un jour, jours pour une semaine ou un
     * mois, semaines (du lundi) pour un trimestre, mois pour une année.
     *
     * @param list<string> $params
     *
     * @return list<array{key: string, count: int, total: int}>
     */
    private function series(GestionPeriod $period, string $where, array $params): array
    {
        $bucket = self::bucket($period, 's.sold_at');

        return self::fill($period, $this->db->fetchAllAssociative("SELECT $bucket AS k, COUNT(*) AS n, SUM(s.total) AS t FROM gestion_sales s WHERE $where AND s.cancelled_at IS NULL GROUP BY k", $params));
    }

    /** Tranche (SQL) d'une date UTC : heure, jour, semaine du lundi ou mois, à l'heure du Cameroun. */
    private static function bucket(GestionPeriod $period, string $column): string
    {
        $local = sprintf('DATE_ADD(%s, INTERVAL %d MINUTE)', $column, self::offsetMinutes($period->from));

        return match ($period->kind) {
            'day'           => "LPAD(HOUR($local), 2, '0')",
            'week', 'month' => "DATE_FORMAT($local, '%Y-%m-%d')",
            'quarter'       => "DATE_FORMAT(DATE_SUB(DATE($local), INTERVAL WEEKDAY($local) DAY), '%Y-%m-%d')",
            default         => "DATE_FORMAT($local, '%Y-%m')",
        };
    }

    /**
     * Toutes les tranches de la période, les vides à zéro.
     *
     * @param list<array<string, mixed>> $rows lignes { k, n, t }
     *
     * @return list<array{key: string, count: int, total: int}>
     */
    private static function fill(GestionPeriod $period, array $rows): array
    {
        [$step, $format] = match ($period->kind) {
            'day'           => ['+1 hour', 'H'],
            'week', 'month' => ['+1 day', 'Y-m-d'],
            'quarter'       => ['+7 days', 'Y-m-d'],
            default         => ['+1 month', 'Y-m'],
        };
        $found = [];
        foreach ($rows as $row) {
            $found[(string) $row['k']] = ['count' => (int) $row['n'], 'total' => (int) $row['t']];
        }

        $zone = new \DateTimeZone(GestionPeriod::TIMEZONE);
        $cursor = $period->from->setTimezone($zone);
        if ($period->kind === 'quarter') {
            // Semaine du lundi qui contient le 1er jour du trimestre
            $cursor = $cursor->modify('-' . ((int) $cursor->format('N') - 1) . ' days');
        }
        $end = $period->to->setTimezone($zone);
        $series = [];
        while ($cursor < $end) {
            $key = $cursor->format($format);
            $series[] = ['key' => $key] + ($found[$key] ?? ['count' => 0, 'total' => 0]);
            $cursor = $cursor->modify($step);
        }

        return $series;
    }

    // ── Ventes du site ───────────────────────────────────────────────────────

    /**
     * @return array{count: int, total: int, itemsCount?: int, byCity?: list<array{city: string, count: int, total: int}>, series?: list<array{key: string, count: int, total: int}>}
     */
    private function online(GestionPeriod $period, ?string $city, bool $detail): array
    {
        $paid = implode(', ', array_map(fn (string $status) => $this->db->quote($status), Reservation::PAID_STATUSES));
        $where = "r.paid_at >= ? AND r.paid_at < ? AND r.status IN ($paid)";
        $params = [$period->from->format('Y-m-d H:i:s'), $period->to->format('Y-m-d H:i:s')];
        if ($city !== null) {
            $where .= ' AND r.shop_city = ?';
            $params[] = $city;
        }
        $from = 'FROM reservations r INNER JOIN reservation_items i ON i.reservation_id = r.id';
        $row = $this->db->fetchAssociative("SELECT COUNT(DISTINCT r.id) AS n, COALESCE(SUM(i.unit_price * i.quantity), 0) AS t, COALESCE(SUM(i.quantity), 0) AS q $from WHERE $where", $params) ?: [];
        $result = ['count' => (int) ($row['n'] ?? 0), 'total' => (int) ($row['t'] ?? 0)];
        if (!$detail) {
            return $result;
        }
        $bucket = self::bucket($period, 'r.paid_at');

        return $result + [
            'itemsCount' => (int) ($row['q'] ?? 0),
            'byCity'     => array_map(static fn (array $r): array => ['city' => (string) $r['shop_city'], 'count' => (int) $r['n'], 'total' => (int) $r['t']], $this->db->fetchAllAssociative(
                "SELECT r.shop_city, COUNT(DISTINCT r.id) AS n, SUM(i.unit_price * i.quantity) AS t $from WHERE $where GROUP BY r.shop_city ORDER BY t DESC",
                $params,
            )),
            'series' => self::fill($period, $this->db->fetchAllAssociative("SELECT $bucket AS k, COUNT(DISTINCT r.id) AS n, SUM(i.unit_price * i.quantity) AS t $from WHERE $where GROUP BY k", $params)),
        ];
    }

    /** @return array{0: string, 1: list<string>} */
    private static function salesWhere(GestionPeriod $period, ?string $city, string $alias): array
    {
        $where = "$alias.sold_at >= ? AND $alias.sold_at < ?";
        $params = [$period->from->format('Y-m-d H:i:s'), $period->to->format('Y-m-d H:i:s')];
        if ($city !== null) {
            $where .= " AND $alias.shop_city = ?";
            $params[] = $city;
        }

        return [$where, $params];
    }

    private static function offsetMinutes(\DateTimeImmutable $at): int
    {
        return intdiv((new \DateTimeZone(GestionPeriod::TIMEZONE))->getOffset($at), 60);
    }

    // ── Fournisseurs et boutiques partenaires ───────────────────────────────

    /** @return array<string, mixed> */
    private function contactsReport(GestionPeriod $period): array
    {
        $from = $period->startDate;
        $to = $period->endDate();
        $report = [];
        foreach (GestionContact::KINDS as $kind) {
            $report[$kind] = ['payments' => 0, 'paymentsCount' => 0, 'debts' => 0, 'debtsCount' => 0, 'remaining' => 0, 'overdue' => 0, 'advance' => 0];
        }
        foreach ($this->db->fetchAllAssociative(
            'SELECT c.kind, COUNT(*) AS n, SUM(p.amount) AS t FROM gestion_payments p INNER JOIN gestion_contacts c ON c.id = p.contact_id
             WHERE p.paid_on BETWEEN ? AND ? AND p.cancelled_at IS NULL AND (p.origin = \'shop\' OR p.confirmation = \'confirmed\') GROUP BY c.kind',
            [$from, $to],
        ) as $row) {
            if (isset($report[$row['kind']])) {
                $report[$row['kind']]['payments'] = (int) $row['t'];
                $report[$row['kind']]['paymentsCount'] = (int) $row['n'];
            }
        }
        foreach ($this->db->fetchAllAssociative(
            'SELECT c.kind, COUNT(*) AS n, SUM(d.amount) AS t FROM gestion_debts d INNER JOIN gestion_contacts c ON c.id = d.contact_id
             WHERE d.taken_on BETWEEN ? AND ? AND d.cancelled_at IS NULL GROUP BY c.kind',
            [$from, $to],
        ) as $row) {
            if (isset($report[$row['kind']])) {
                $report[$row['kind']]['debts'] = (int) $row['t'];
                $report[$row['kind']]['debtsCount'] = (int) $row['n'];
            }
        }
        // Ce qui reste dû aujourd'hui (pas à la fin de la période : les comptes ne se recalculent pas dans le passé)
        foreach ($this->book->accounts($this->contacts->ofKind(null)) as ['contact' => $contact, 'account' => $account]) {
            $report[$contact->getKind()]['remaining'] += $account['remaining'];
            $report[$contact->getKind()]['overdue'] += $account['overdue'];
            $report[$contact->getKind()]['advance'] += $account['advance'];
        }

        return $report + ['movements' => $this->movements($from, $to)];
    }

    /**
     * Derniers mouvements de la période (versements et marchandises, non annulés), les plus récents d'abord.
     *
     * @return array{items: list<array<string, mixed>>, truncated: bool}
     */
    private function movements(string $from, string $to): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT * FROM (
                SELECT 'payment' AS type, p.id, p.paid_on AS day, p.created_at, p.amount, p.method AS detail, c.id AS contact_id, c.name, c.kind
                FROM gestion_payments p INNER JOIN gestion_contacts c ON c.id = p.contact_id
                WHERE p.paid_on BETWEEN ? AND ? AND p.cancelled_at IS NULL AND (p.origin = 'shop' OR p.confirmation = 'confirmed')
                UNION ALL
                SELECT 'debt' AS type, d.id, d.taken_on AS day, d.created_at, d.amount, d.label AS detail, c.id AS contact_id, c.name, c.kind
                FROM gestion_debts d INNER JOIN gestion_contacts c ON c.id = d.contact_id
                WHERE d.taken_on BETWEEN ? AND ? AND d.cancelled_at IS NULL
             ) m ORDER BY m.day DESC, m.created_at DESC, m.id DESC LIMIT " . (self::MOVEMENTS + 1),
            [$from, $to, $from, $to],
        );
        $truncated = \count($rows) > self::MOVEMENTS;

        return [
            'items' => array_map(static fn (array $row): array => [
                'type'    => (string) $row['type'],
                'id'      => (string) $row['id'],
                'day'     => substr((string) $row['day'], 0, 10),
                'amount'  => (int) $row['amount'],
                'method'  => $row['type'] === 'payment' ? (string) $row['detail'] : null,
                'label'   => $row['type'] === 'debt' ? (string) $row['detail'] : null,
                'contact' => ['id' => (string) $row['contact_id'], 'name' => (string) $row['name'], 'kind' => (string) $row['kind']],
            ], \array_slice($rows, 0, self::MOVEMENTS)),
            'truncated' => $truncated,
        ];
    }
}
